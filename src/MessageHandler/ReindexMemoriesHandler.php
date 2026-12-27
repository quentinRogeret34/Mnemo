<?php

namespace App\MessageHandler;

use App\Entity\Project;
use App\Message\ReindexMemories;
use App\Search\MemoryIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ReindexMemoriesHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryIndexer $indexer,
    ) {
    }

    public function __invoke(ReindexMemories $message): void
    {
        $project = null === $message->projectId ? null : $this->entityManager->find(Project::class, $message->projectId);
        if (null === $message->projectId || null !== $project) {
            $this->indexer->indexAll($project);
        }
    }
}
