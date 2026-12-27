<?php

namespace App\Search;

use App\Entity\Memory;
use App\Message\IndexMemory;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Queues the embedding of a memory after flush (so uncommitted/rolled-back writes never queue messages).
 * The handler decides whether an embedding model is configured: reading the LLM settings here would build them on every write.
 */
#[AsEntityListener(event: Events::postPersist, entity: Memory::class)]
#[AsEntityListener(event: Events::postUpdate, entity: Memory::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class IndexOnWriteListener implements ResetInterface
{
    /** @var array<int, true> */
    private array $pendingIds = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function postPersist(Memory $memory): void
    {
        $this->collect($memory);
    }

    public function postUpdate(Memory $memory): void
    {
        $this->collect($memory);
    }

    public function postFlush(): void
    {
        if ([] === $this->pendingIds) {
            return;
        }
        $ids = array_keys($this->pendingIds);
        $this->pendingIds = [];
        foreach ($ids as $id) {
            $this->bus->dispatch(new IndexMemory($id));
        }
    }

    public function reset(): void
    {
        $this->pendingIds = [];
    }

    private function collect(Memory $memory): void
    {
        $id = $memory->getId();
        if (null !== $id) {
            $this->pendingIds[$id] = true;
        }
    }
}
