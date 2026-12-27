<?php

namespace App\Mcp;

use App\Entity\Project;
use App\Project\ProjectResolver;
use App\Security\ProjectScope;
use Mcp\Exception\ToolCallException;

/**
 * Turns what an agent calls a project (its slug, its git remote or its directory) into a project. An unknown one is
 * created by what writes and empty for what reads.
 */
final readonly class ProjectArgument
{
    public function __construct(
        private ProjectResolver $projectResolver,
        private ProjectScope $projectScope,
    ) {
    }

    public function forReading(?string $slug): ?Project
    {
        return null === $slug || '' === trim($slug) ? null : $this->projectResolver->forReading($slug);
    }

    public function forWriting(string $slug): Project
    {
        [$project] = $this->projectResolver->findOrCreate('', $slug);

        return $project ?? throw new ToolCallException(\sprintf('Project "%s" is archived, or this API key cannot reach it or create it.', $slug));
    }

    /**
     * @param list<string> $slugs
     * @param bool         $optional whether a key limited to some projects may name none
     *
     * @return list<Project>
     */
    public function allForWriting(array $slugs, bool $optional): array
    {
        $reachable = $this->projectScope->slugs();
        if (!$optional && null !== $reachable && [] === $slugs) {
            throw new ToolCallException(\sprintf('This API key is limited to the projects: %s. Name one of them.', implode(', ', $reachable)));
        }

        $projects = [];
        foreach ($slugs as $slug) {
            $project = $this->forWriting($slug);
            $projects[(int) $project->getId()] = $project;
        }

        return array_values($projects);
    }
}
