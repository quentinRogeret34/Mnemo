<?php

namespace App\MessageHandler;

use App\Entity\Memory;
use App\Message\IndexMemory;
use App\Search\MemoryIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class IndexMemoryHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryIndexer $indexer,
    ) {
    }

    public function __invoke(IndexMemory $message): void
    {
        $memory = $this->entityManager->find(Memory::class, $message->memoryId);
        if (null !== $memory) {
            $this->indexer->index($memory);
        }
    }
}
