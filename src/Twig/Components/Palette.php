<?php

namespace App\Twig\Components;

use App\Entity\Project;
use App\Project\ProjectResolver;
use App\Security\ProjectScope;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The ⌘K command palette: projects, pages and actions are rendered here and filtered in the browser,
 * memories come from the palette endpoint as the user types.
 */
#[AsTwigComponent]
final class Palette
{
    public ?Project $project = null;

    public function __construct(
        private readonly ProjectScope $projectScope,
        private readonly ProjectResolver $projectResolver,
    ) {
    }

    /**
     * @return list<Project>
     */
    public function getProjects(): array
    {
        return $this->projectScope->projects();
    }

    public function mayCreate(): bool
    {
        return $this->projectResolver->mayCreate();
    }
}
