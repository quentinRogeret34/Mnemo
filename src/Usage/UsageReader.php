<?php

namespace App\Usage;

use App\Entity\Project;
use App\Security\MemoryAccess;
use App\Security\ProjectScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * What the agents ask and what they get back, and how the memory grows.
 *
 * @phpstan-type CallRow array{id: int, created_at: string, tool: string, project: ?string, query: ?string, memories: int, failed: bool, duration_ms: int, mode: ?string, client: ?string}
 */
final readonly class UsageReader
{
    private const WRITES = ['add_memory', 'update_memory', 'delete_memory', 'learn', 'memory-add', 'memory-update', 'memory-delete'];

    public function __construct(
        private Connection $connection,
        private MemoryAccess $memoryAccess,
        private ProjectScope $projectScope,
    ) {
    }

    /**
     * @param ?\DateTimeImmutable $from start of the period, null for everything
     * @param ?\DateTimeImmutable $to   end of the period, excluded
     *
     * @return array{memories: int, added: int, recalled: int, calls: int, failed: int}
     */
    public function summary(?Project $project, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to = null): array
    {
        $memories = "FROM memory m WHERE m.status = 'active' AND {$this->memoryAccess->sql('m')} AND {$this->inProject()}";
        [$scope, $parameters, $types] = $this->callScope($project);

        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT (SELECT COUNT(*) {$memories}) AS memories,
                       (SELECT COUNT(*) {$memories} AND (CAST(:from AS timestamp) IS NULL OR m.created_at >= :from) AND (CAST(:to AS timestamp) IS NULL OR m.created_at < :to)) AS added,
                       COALESCE(SUM(c.memories), 0) AS recalled, COUNT(*) AS calls, COUNT(*) FILTER (WHERE c.failed) AS failed
                FROM agent_call c
                WHERE {$scope} AND (CAST(:from AS timestamp) IS NULL OR c.created_at >= :from) AND (CAST(:to AS timestamp) IS NULL OR c.created_at < :to)
                SQL,
            ['project' => $project?->getId(), 'from' => $from, 'to' => $to] + $parameters,
            ['from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE] + $types,
        ) ?: [];

        return [
            'memories' => (int) ($row['memories'] ?? 0),
            'added' => (int) ($row['added'] ?? 0),
            'recalled' => (int) ($row['recalled'] ?? 0),
            'calls' => (int) ($row['calls'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
        ];
    }

    /**
     * Memories handed to the agents and memories added per hour or day, empty ones included.
     *
     * @return list<array{at: string, recalled: int, added: int}>
     */
    public function series(?Project $project, \DateTimeImmutable $from, bool $hourly): array
    {
        $unit = $hourly ? 'hour' : 'day';
        [$scope, $parameters, $types] = $this->callScope($project);

        return array_map(
            static fn (array $row): array => ['at' => $row['at'], 'recalled' => (int) $row['recalled'], 'added' => (int) $row['added']],
            $this->connection->fetchAllAssociative(
                <<<SQL
                    SELECT to_char(b.at, 'YYYY-MM-DD"T"HH24:MI') AS at, COALESCE(c.value, 0) AS recalled, COALESCE(m.value, 0) AS added
                    FROM generate_series(date_trunc('{$unit}', CAST(:from AS timestamp)), date_trunc('{$unit}', CAST(:to AS timestamp)), INTERVAL '1 {$unit}') AS b(at)
                    LEFT JOIN (SELECT date_trunc('{$unit}', c.created_at) AS at, SUM(c.memories) AS value FROM agent_call c WHERE {$scope} GROUP BY 1) c ON c.at = b.at
                    LEFT JOIN (SELECT date_trunc('{$unit}', m.created_at) AS at, COUNT(*) AS value FROM memory m WHERE {$this->memoryAccess->sql('m')} AND {$this->inProject()} GROUP BY 1) m ON m.at = b.at
                    ORDER BY b.at
                    SQL,
                ['project' => $project?->getId(), 'from' => $from, 'to' => new \DateTimeImmutable()] + $parameters,
                ['from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE] + $types,
            ),
        );
    }

    public function firstActivity(): ?\DateTimeImmutable
    {
        $first = $this->connection->fetchOne('SELECT LEAST((SELECT MIN(created_at) FROM agent_call), (SELECT MIN(created_at) FROM memory))');

        return \is_string($first) ? new \DateTimeImmutable($first) : null;
    }

    /**
     * @return list<array{label: string, value: int}>
     */
    public function types(?Project $project): array
    {
        return array_map(
            static fn (array $row): array => ['label' => $row['label'], 'value' => (int) $row['value']],
            $this->connection->fetchAllAssociative(
                "SELECT m.type AS label, COUNT(*) AS value FROM memory m WHERE m.status = 'active' AND {$this->memoryAccess->sql('m')} AND {$this->inProject()} GROUP BY 1 ORDER BY 2 DESC, 1",
                ['project' => $project?->getId()],
            ),
        );
    }

    /**
     * Calls of the agents, newest first.
     *
     * @param 'read'|'write'|'failed'|null $kind
     *
     * @return array{items: list<CallRow>, total: int}
     */
    public function calls(?Project $project, int $limit, int $offset = 0, ?string $kind = null, string $query = ''): array
    {
        [$where, $parameters, $types] = $this->callScope($project);
        $where .= match ($kind) {
            'read' => ' AND c.tool NOT IN (:writes)',
            'write' => ' AND c.tool IN (:writes)',
            'failed' => ' AND c.failed',
            default => '',
        };
        if (\in_array($kind, ['read', 'write'], true)) {
            $parameters['writes'] = self::WRITES;
            $types['writes'] = ArrayParameterType::STRING;
        }
        if ('' !== trim($query)) {
            $where .= ' AND c.query ILIKE :like';
            $parameters['like'] = '%'.addcslashes(trim($query), '\\%_').'%';
        }

        return [
            'items' => array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'memories' => (int) $row['memories'], 'failed' => (bool) $row['failed'], 'duration_ms' => (int) $row['duration_ms']] + $row,
                $this->connection->fetchAllAssociative(
                    <<<SQL
                        SELECT c.id, c.created_at, c.tool, c.project, c.query, c.memories, c.failed, c.duration_ms, c.mode, COALESCE(c.client, k.name) AS client
                        FROM agent_call c LEFT JOIN api_key k ON k.id = c.api_key_id
                        WHERE {$where} ORDER BY c.created_at DESC, c.id DESC LIMIT {$limit} OFFSET {$offset}
                        SQL,
                    $parameters,
                    $types,
                ),
            ),
            'total' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM agent_call c WHERE {$where}", $parameters, $types),
        ];
    }

    private function inProject(): string
    {
        return '(CAST(:project AS int) IS NULL OR EXISTS (SELECT 1 FROM memory_project mp WHERE mp.memory_id = m.id AND mp.project_id = :project))';
    }

    /**
     * A caller limited to some projects does not see what was asked about the others.
     *
     * @return array{string, array<string, mixed>, array<string, ArrayParameterType>}
     */
    private function callScope(?Project $project): array
    {
        if (null !== $project) {
            return ['c.project = :slug', ['slug' => $project->getSlug()], []];
        }
        $slugs = $this->projectScope->slugs();

        return null === $slugs ? ['TRUE', [], []] : ['c.project IN (:slugs)', ['slugs' => ['', ...$slugs]], ['slugs' => ArrayParameterType::STRING]];
    }
}
