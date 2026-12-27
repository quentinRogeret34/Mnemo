<?php

namespace App\Repository;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryVisibility;
use App\Memory\MemoryFilter;
use App\Security\MemoryAccess;
use App\Security\ProjectScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

/**
 * Every query that lists memories, limited to what the caller may see.
 *
 * @phpstan-type MemoryRow array{id: int, text: string, type: string, status: string, visibility: string, source: string, agent: ?string, session: ?string, files: list<string>, projects: list<array{slug: string, name: string}>, decision: ?string, demo: bool, created_at: string, updated_at: string}
 */
final readonly class MemoryRepository
{
    private const IN_PROJECT = 'EXISTS (SELECT 1 FROM memory_project mp WHERE mp.memory_id = m.id AND mp.project_id = :project)';

    public function __construct(
        private Connection $connection,
        private MemoryAccess $memoryAccess,
        private ProjectScope $projectScope,
    ) {
    }

    public function countActive(?Project $project = null): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM memory m WHERE m.status = 'active' AND {$this->memoryAccess->sql('m')}".(null === $project ? '' : ' AND '.self::IN_PROJECT),
            null === $project ? [] : ['project' => $project->getId()],
        );
    }

    /**
     * Active memories and date of the last change, by project id. A project without memory is absent.
     *
     * @return array<int, array{memories: int, updated_at: string}>
     */
    public function statsByProject(): array
    {
        $stats = [];
        foreach ($this->connection->fetchAllAssociative(
            <<<SQL
                SELECT mp.project_id, COUNT(*) AS memories, MAX(m.updated_at) AS updated_at
                FROM memory_project mp JOIN memory m ON m.id = mp.memory_id
                WHERE m.status = 'active' AND {$this->memoryAccess->sql('m')}
                GROUP BY mp.project_id
                SQL,
        ) as $row) {
            $stats[(int) $row['project_id']] = ['memories' => (int) $row['memories'], 'updated_at' => $row['updated_at']];
        }

        return $stats;
    }

    /**
     * Last changed first.
     *
     * @return array{items: list<MemoryRow>, total: int}
     */
    public function list(MemoryFilter $filter, int $limit, int $offset = 0): array
    {
        [$where, $parameters, $types] = $this->where($filter);
        if ('' !== trim($filter->query)) {
            $where .= ' AND m.text ILIKE :like';
            $parameters['like'] = '%'.addcslashes(trim($filter->query), '\\%_').'%';
        }

        return [
            'items' => $this->rows("WHERE {$where} ORDER BY m.updated_at DESC, m.id DESC LIMIT {$limit} OFFSET {$offset}", $parameters, $types),
            'total' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM memory m WHERE {$where}", $parameters, $types),
        ];
    }

    /**
     * Memories sharing words with a text: those holding the exact phrase first, then by relevance.
     *
     * @param int $minLength shorter words are ignored: 2 for a typed query, more for a whole prompt
     *
     * @return list<MemoryRow>
     */
    public function matching(string $text, MemoryFilter $filter, int $limit, int $minLength = 2): array
    {
        preg_match_all('/[\p{L}\p{N}_]{'.$minLength.',}/u', mb_strtolower($text), $words);
        // The end of long words is cut so that "facture" finds "facturation": the "simple" configuration does no stemming.
        $words = \array_slice(array_unique(array_map(static fn (string $word): string => (mb_strlen($word) > 4 ? mb_substr($word, 0, max(4, min(6, mb_strlen($word) - 1))) : $word).':*', $words[0])), 0, 40);
        if ([] === $words) {
            return [];
        }
        [$where, $parameters, $types] = $this->where($filter);
        $vector = "to_tsvector('simple', m.text || ' ' || COALESCE(m.metadata->'adr'->>'decision', '') || ' ' || translate(m.files::text, '/.-_', '    '))";

        return $this->rows(
            <<<SQL
                WHERE {$where} AND {$vector} @@ to_tsquery('simple', :words)
                ORDER BY (m.text ILIKE :like) DESC, ts_rank({$vector}, to_tsquery('simple', :words)) DESC, m.id DESC
                LIMIT {$limit}
                SQL,
            ['words' => implode(' | ', $words), 'like' => '%'.addcslashes(trim($text), '\\%_').'%'] + $parameters,
            $types,
        );
    }

    public function hasEmbeddings(string $model): bool
    {
        return (bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM memory_embedding WHERE model = :model)', ['model' => $model]);
    }

    /**
     * Memories nearest in meaning to an embedded text.
     *
     * @param string $vector pgvector literal
     *
     * @return list<MemoryRow>
     */
    public function nearest(string $vector, string $model, MemoryFilter $filter, int $limit): array
    {
        [$where, $parameters, $types] = $this->where($filter);

        return $this->rows(
            <<<SQL
                JOIN memory_embedding v ON v.memory_id = m.id AND v.model = :model
                WHERE {$where}
                ORDER BY v.embedding <=> CAST(:vector AS vector)
                LIMIT {$limit}
                SQL,
            ['model' => $model, 'vector' => $vector] + $parameters,
            $types,
        );
    }

    /**
     * @param list<int> $ids
     *
     * @return list<MemoryRow>
     */
    public function byIds(array $ids): array
    {
        return [] === $ids ? [] : $this->rows("WHERE m.id IN (:ids) AND {$this->memoryAccess->sql('m')} ORDER BY m.id", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);
    }

    /**
     * Id of the active memory with this exact text (case-insensitive).
     *
     * @param list<Project> $projects when given, only memories attached to one of them
     */
    public function idByText(string $text, array $projects, MemoryVisibility $visibility): ?int
    {
        $sql = "SELECT m.id FROM memory m WHERE m.status = 'active' AND lower(m.text) = lower(:text) AND m.visibility = :visibility AND {$this->memoryAccess->sql('m')}";
        $sql .= [] === $projects
            ? ' AND NOT EXISTS (SELECT 1 FROM memory_project mp WHERE mp.memory_id = m.id)'
            : ' AND EXISTS (SELECT 1 FROM memory_project mp WHERE mp.memory_id = m.id AND mp.project_id IN (:projects))';
        $id = $this->connection->fetchOne(
            $sql.' ORDER BY m.id LIMIT 1',
            ['text' => trim($text), 'visibility' => $visibility->value] + ([] === $projects ? [] : ['projects' => array_map(static fn (Project $project): int => (int) $project->getId(), $projects)]),
            [] === $projects ? [] : ['projects' => ArrayParameterType::INTEGER],
        );

        return false === $id ? null : (int) $id;
    }

    /**
     * What an agent reads when it starts on a project, newest first.
     *
     * @param bool $sharedOnly leave out private and group memories
     *
     * @return list<MemoryRow>
     */
    public function forContext(Project $project, string $type, bool $sharedOnly): array
    {
        $visible = $sharedOnly ? $this->memoryAccess->sharedSql('m') : $this->memoryAccess->sql('m');
        $attached = $sharedOnly ? self::IN_PROJECT : '('.self::IN_PROJECT." OR (m.visibility = 'private' AND NOT EXISTS (SELECT 1 FROM memory_project mp WHERE mp.memory_id = m.id)))";

        return $this->rows("WHERE m.status = 'active' AND m.type = :type AND {$visible} AND {$attached} ORDER BY m.created_at DESC, m.id DESC", ['type' => $type, 'project' => $project->getId()]);
    }

    /**
     * Texts of the active memories shared with a project, by id: what an LLM pass compares.
     *
     * @return array<int, string>
     */
    public function sharedTexts(Project $project, int $limit): array
    {
        return $this->connection->fetchAllKeyValue(
            "SELECT m.id, m.text FROM memory m WHERE m.status = 'active' AND {$this->memoryAccess->sharedSql('m')} AND ".self::IN_PROJECT." ORDER BY m.id LIMIT {$limit}",
            ['project' => $project->getId()],
        );
    }

    public function countSharedChanges(Project $project, ?\DateTimeImmutable $since): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM memory m WHERE m.status = 'active' AND {$this->memoryAccess->sharedSql('m')} AND ".self::IN_PROJECT.' AND (CAST(:since AS timestamp) IS NULL OR m.updated_at >= :since)',
            ['project' => $project->getId(), 'since' => $since],
            ['since' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * Active memories whose last change is not a translation, the oldest first.
     *
     * @return list<int>
     */
    public function untranslatedIds(?Project $project): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT m.id FROM memory m WHERE m.status = 'active' AND COALESCE(m.history->-1->>'event', '') <> 'TRANSLATE'".(null === $project ? '' : ' AND '.self::IN_PROJECT).' ORDER BY m.id',
            null === $project ? [] : ['project' => $project->getId()],
        ));
    }

    /**
     * @return list<int>
     */
    public function ids(?Project $project): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT m.id FROM memory m WHERE m.status = 'active'".(null === $project ? '' : ' AND '.self::IN_PROJECT).' ORDER BY m.id',
            null === $project ? [] : ['project' => $project->getId()],
        ));
    }

    /**
     * Values the memories of the caller hold in a column, to offer them as filters.
     *
     * @param 'source'|'agent' $column
     *
     * @return list<string>
     */
    public function values(string $column): array
    {
        return $this->connection->fetchFirstColumn("SELECT DISTINCT m.{$column} FROM memory m WHERE m.{$column} IS NOT NULL AND {$this->memoryAccess->sql('m')} ORDER BY 1");
    }

    /**
     * Memories a memory took the place of.
     *
     * @return list<MemoryRow>
     */
    public function replacedBy(Memory $memory): array
    {
        return $this->rows("WHERE m.superseded_by_id = :memory AND {$this->memoryAccess->sql('m')} ORDER BY m.created_at", ['memory' => $memory->getId()]);
    }

    /**
     * @return array{string, array<string, mixed>, array<string, ArrayParameterType|ParameterType>}
     */
    private function where(MemoryFilter $filter): array
    {
        $where = $this->memoryAccess->sql('m').' AND (m.status = \'active\') = :active';
        $parameters = ['active' => !$filter->archived];
        if (null !== $filter->project) {
            $where .= ' AND '.self::IN_PROJECT;
            $parameters['project'] = $filter->project->getId();
        }
        if ($filter->sharedOnly) {
            $where .= ' AND '.$this->memoryAccess->sharedSql('m');
        }
        foreach (['type' => $filter->type?->value, 'source' => $filter->source, 'agent' => $filter->agent, 'session' => $filter->session] as $column => $value) {
            if (null !== $value && '' !== $value) {
                $where .= " AND m.{$column} = :{$column}";
                $parameters[$column] = $value;
            }
        }
        if (null !== $filter->file && '' !== $filter->file) {
            $where .= ' AND m.files @> CAST(:file AS jsonb)';
            $parameters['file'] = json_encode([$filter->file], \JSON_THROW_ON_ERROR);
        }

        return [$where, $parameters, ['active' => ParameterType::BOOLEAN]];
    }

    /**
     * @param array<string, mixed>                            $parameters
     * @param array<string, ArrayParameterType|ParameterType> $types
     *
     * @return list<MemoryRow>
     */
    private function rows(string $sql, array $parameters, array $types = []): array
    {
        // The names of the projects out of the caller's reach stay hidden.
        $slugs = $this->projectScope->slugs();
        $named = null === $slugs ? '' : ' AND p.slug IN (:reachable)';
        if (null !== $slugs) {
            $parameters['reachable'] = ['', ...$slugs];
            $types['reachable'] = ArrayParameterType::STRING;
        }

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'files' => json_decode($row['files'], true),
                'projects' => json_decode($row['projects'], true),
                'demo' => (bool) $row['demo'],
            ] + $row,
            $this->connection->fetchAllAssociative(
                <<<SQL
                    SELECT m.id, m.text, m.type, m.status, m.visibility, m.source, m.agent, m.session, m.files, m.created_at, m.updated_at,
                           m.metadata->'adr'->>'decision' AS decision, COALESCE((m.metadata->>'demo')::boolean, false) AS demo,
                           (SELECT COALESCE(jsonb_agg(jsonb_build_object('slug', p.slug, 'name', p.name) ORDER BY p.name), '[]')
                            FROM memory_project mp JOIN project p ON p.id = mp.project_id WHERE mp.memory_id = m.id{$named}) AS projects
                    FROM memory m {$sql}
                    SQL,
                $parameters,
                $types,
            ),
        );
    }
}
