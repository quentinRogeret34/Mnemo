<?php

namespace App\Memory;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryVisibility;
use App\Repository\MemoryRepository;
use App\Security\MemoryAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds and merges memories. Nothing is flushed here.
 */
final class MemoryStore
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryRepository $memories,
        private readonly MemoryAccess $memoryAccess,
    ) {
    }

    /**
     * A memory the caller may see, null otherwise.
     */
    public function find(int $id): ?Memory
    {
        $memory = $this->entityManager->find(Memory::class, $id);

        return null !== $memory && $this->memoryAccess->canSee($memory) ? $memory : null;
    }

    public function findActive(int $id): Memory
    {
        $memory = $this->entityManager->find(Memory::class, $id);
        if (null === $memory || !$memory->isActive()) {
            throw new \InvalidArgumentException('La mémoire visée a été supprimée ou archivée entre-temps : rejeter la proposition.');
        }

        return $memory;
    }

    /**
     * Exact duplicate among the active memories. What says the same thing in other words is left to the LLM.
     *
     * @param list<Project> $projects
     */
    public function findByText(string $text, array $projects, MemoryVisibility $visibility = MemoryVisibility::Project): ?Memory
    {
        $id = $this->memories->idByText($text, $projects, $visibility);

        return null === $id ? null : $this->entityManager->find(Memory::class, $id);
    }

    /**
     * Keeps one memory of a duplicate pair: the projects and files of the other one move to it before it is archived.
     */
    public function merge(Memory $kept, Memory $dropped): void
    {
        foreach ($dropped->getProjects() as $project) {
            $kept->addProject($project);
        }
        $kept->addFiles($dropped->getFiles());
        $dropped->supersede($kept);
    }
}
