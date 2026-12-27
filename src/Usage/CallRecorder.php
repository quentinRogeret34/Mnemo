<?php

namespace App\Usage;

use App\Security\ProjectScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;

/**
 * Writes the calls of the agents with DBAL, not the entity manager: flushing here would also write whatever a failed
 * call left pending.
 */
final class CallRecorder
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly ProjectScope $projectScope,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments what the agent sent
     * @param array<string, mixed> $answer    what it got back
     */
    public function record(string $tool, array $arguments, array $answer, bool $failed, float $startedAt, ?string $client): void
    {
        $project = $answer['project'] ?? $arguments['project'] ?? $arguments['projects'][0] ?? null;
        $query = $arguments['query'] ?? $arguments['prompt'] ?? $arguments['q'] ?? $arguments['path'] ?? $arguments['file'] ?? $arguments['text'] ?? null;
        $mode = $answer['mode'] ?? null;

        try {
            $this->connection->insert('agent_call', [
                'tool' => mb_substr($tool, 0, 50),
                'project' => \is_string($project) ? mb_substr($project, 0, 100) : null,
                'query' => \is_string($query) ? mb_substr($query, 0, 255) : null,
                'memories' => self::recalled($answer),
                'failed' => $failed,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'client' => null === $client ? null : mb_substr($client, 0, 100),
                'api_key_id' => $this->projectScope->key()?->getId(),
                'mode' => \is_string($mode) ? mb_substr($mode, 0, 10) : null,
                'created_at' => new \DateTimeImmutable(),
            ], ['failed' => Types::BOOLEAN, 'created_at' => Types::DATETIME_IMMUTABLE]);
        } catch (\Throwable $exception) {
            $this->logger->warning('Agent call not recorded: {message}', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * Memories handed back to the agent.
     *
     * @param array<string, mixed> $answer
     */
    private static function recalled(array $answer): int
    {
        $list = $answer['results'] ?? $answer['memories'] ?? null;

        return $answer['recalled'] ?? (\is_array($list) ? \count($list) : 0);
    }
}
