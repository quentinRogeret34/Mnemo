<?php

namespace App\Twig\Components;

use App\Entity\Project;
use App\Project\ProjectResolver;
use App\Repository\MemoryRepository;
use App\Repository\ProposalRepository;
use App\Security\ProjectScope;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent]
final class Sidebar
{
    public ?Project $project = null;

    public function __construct(
        private readonly MemoryRepository $memories,
        private readonly ProposalRepository $proposals,
        private readonly ProjectScope $projectScope,
        private readonly ProjectResolver $projectResolver,
    ) {
    }

    public function mayCreate(): bool
    {
        return $this->projectResolver->mayCreate();
    }

    /**
     * @return list<Project>
     */
    public function getProjects(): array
    {
        return $this->projectScope->projects();
    }

    public function getMemoryCount(): int
    {
        return $this->memories->countActive($this->project);
    }

    public function getPendingProposals(): int
    {
        return $this->proposals->countPending($this->project);
    }
}
