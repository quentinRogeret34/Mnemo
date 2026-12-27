<?php

namespace App\Search;

use App\Entity\Memory;
use App\Entity\Project;
use App\Repository\MemoryRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the embeddings of the memories in the memory_embedding table (pgvector): one per memory with the model of the
 * instance, plus one with the model of each of its projects that names its own.
 * A memory is embedded again only when its text or a model changed.
 */
final class MemoryIndexer
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Embedder $embedder,
        private readonly MemoryRepository $memories,
    ) {
    }

    /**
     * @return bool whether an embedding was written
     */
    public function index(Memory $memory): bool
    {
        if (!$memory->isActive() || !$this->embedder->isAvailable()) {
            return false;
        }
        $text = trim($memory->getText()."\n".($memory->getDecisionRecord()['decision'] ?? ''));
        $models = [$this->embedder->model() => null];
        foreach ($memory->getProjects() as $project) {
            $models[$this->embedder->model($project)] ??= $project;
        }
        $connection = $this->entityManager->getConnection();
        $hashes = $connection->fetchAllKeyValue('SELECT model, content_hash FROM memory_embedding WHERE memory_id = :memory', ['memory' => $memory->getId()]);
        $connection->executeStatement(
            'DELETE FROM memory_embedding WHERE memory_id = :memory AND model NOT IN (:models)',
            ['memory' => $memory->getId(), 'models' => array_keys($models)],
            ['models' => ArrayParameterType::STRING],
        );

        $written = false;
        foreach ($models as $model => $project) {
            $hash = hash('sha256', $model."\n".$text);
            if ($hash === ($hashes[$model] ?? null)) {
                continue;
            }
            $connection->executeStatement(
                <<<'SQL'
                    INSERT INTO memory_embedding (memory_id, model, content_hash, embedding, updated_at)
                    VALUES (:memory, :model, :hash, CAST(:vector AS vector), now())
                    ON CONFLICT (memory_id, model) DO UPDATE SET content_hash = EXCLUDED.content_hash, embedding = EXCLUDED.embedding, updated_at = now()
                    SQL,
                ['memory' => $memory->getId(), 'model' => $model, 'hash' => $hash, 'vector' => self::literal($this->embedder->embed($text, $project))],
            );
            $written = true;
        }

        return $written;
    }

    /**
     * @return array{indexed: int, unchanged: int}
     */
    public function indexAll(?Project $project): array
    {
        $report = ['indexed' => 0, 'unchanged' => 0];
        foreach ($this->memories->ids($project) as $id) {
            $memory = $this->entityManager->find(Memory::class, $id);
            ++$report[null !== $memory && $this->index($memory) ? 'indexed' : 'unchanged'];
            $this->entityManager->clear();
        }

        return $report;
    }

    /**
     * @param list<float> $vector
     */
    public static function literal(array $vector): string
    {
        return '['.implode(',', $vector).']';
    }
}
