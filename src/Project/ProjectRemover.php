<?php

namespace App\Project;

use App\Entity\Project;
use App\Entity\Proposal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a project with its proposals. Its memories are only detached: they may belong to other projects too.
 */
final class ProjectRemover
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function remove(Project $project): void
    {
        foreach ($this->entityManager->getRepository(Proposal::class)->findBy(['project' => $project]) as $proposal) {
            $this->entityManager->remove($proposal);
        }
        $this->entityManager->remove($project);
        $this->entityManager->flush();
    }
}
