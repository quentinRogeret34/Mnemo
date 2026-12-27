<?php

namespace App\Search;

use App\Memory\MemoryFilter;
use App\Repository\MemoryRepository;
use Psr\Log\LoggerInterface;

/**
 * Keyword search merged with vector search when embeddings exist; keyword alone otherwise.
 *
 * @phpstan-import-type MemoryRow from MemoryRepository
 */
final class HybridSearch
{
    public const KEYWORD = 'keyword';
    public const HYBRID = 'hybrid';
    /** Reciprocal rank fusion constant: the usual value, which keeps the first ranks from crushing the rest. */
    private const RRF = 60;
    /** A whole prompt is full of short words that match everything. */
    private const PROMPT_WORD_LENGTH = 4;

    public function __construct(
        private readonly MemoryRepository $memories,
        private readonly Embedder $embedder,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{mode: string, results: list<MemoryRow>}
     */
    public function search(string $query, MemoryFilter $filter, int $limit): array
    {
        $keyword = $this->memories->matching($query, $filter, $limit);
        $semantic = $this->nearest($query, $filter, $limit);
        if (null === $semantic) {
            return ['mode' => self::KEYWORD, 'results' => $keyword];
        }

        $scores = $rows = [];
        foreach ([$keyword, $semantic] as $list) {
            foreach ($list as $rank => $row) {
                $rows[$row['id']] ??= $row;
                $scores[$row['id']] = ($scores[$row['id']] ?? 0) + 1 / (self::RRF + $rank + 1);
            }
        }
        arsort($scores);

        return ['mode' => self::HYBRID, 'results' => array_map(static fn (int $id): array => $rows[$id], \array_slice(array_keys($scores), 0, $limit))];
    }

    /**
     * Memories close to a text, nearest in meaning first, completed by the ones sharing words with it.
     *
     * @return list<MemoryRow>
     */
    public function related(string $text, MemoryFilter $filter, int $limit): array
    {
        $rows = [];
        foreach ([...($this->nearest($text, $filter, $limit) ?? []), ...$this->memories->matching($text, $filter, $limit, self::PROMPT_WORD_LENGTH)] as $row) {
            $rows[$row['id']] ??= $row;
        }

        return \array_slice(array_values($rows), 0, $limit);
    }

    /**
     * @return list<MemoryRow>|null null when vector search cannot run: no model, nothing indexed, or the embedding call failed
     */
    private function nearest(string $text, MemoryFilter $filter, int $limit): ?array
    {
        if ('' === trim($text) || !$this->embedder->isAvailable() || !$this->memories->hasEmbeddings($this->embedder->model($filter->project))) {
            return null;
        }

        try {
            $vector = MemoryIndexer::literal($this->embedder->embed($text, $filter->project));
        } catch (\Throwable $exception) {
            $this->logger->warning('Vector search skipped, the embedding call failed: {message}', ['message' => $exception->getMessage()]);

            return null;
        }

        return $this->memories->nearest($vector, $this->embedder->model($filter->project), $filter, $limit);
    }
}
