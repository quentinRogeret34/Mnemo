<?php

namespace App\Security;

use App\Entity\ApiKey;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Which projects the caller may read and write.
 * A user reaches the projects of their groups, a super admin all of them, an API key those of its owner narrowed
 * to its own list. Without any login (local machine, console, worker) nothing is restricted.
 */
final class ProjectScope
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function key(): ?ApiKey
    {
        $user = $this->security->getUser();

        return $user instanceof ApiKey ? $user : null;
    }

    /**
     * The person behind the request: the signed-in user, or the owner of the API key.
     */
    public function viewer(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof ApiKey ? $user->getOwner() : ($user instanceof User ? $user : null);
    }

    /**
     * @return list<Project>|null projects the caller is limited to, null when it reaches every project
     */
    public function reachable(): ?array
    {
        $viewer = $this->viewer();
        $projects = null;
        if (null !== $viewer && !$viewer->isSuperAdmin()) {
            $projects = [];
            foreach ($viewer->getGroups() as $group) {
                foreach ($group->getProjects() as $project) {
                    $projects[(int) $project->getId()] = $project;
                }
            }
        }

        $own = [];
        foreach ($this->key()?->getProjects() ?? [] as $project) {
            $own[(int) $project->getId()] = $project;
        }
        if ([] === $own) {
            return null === $projects ? null : array_values($projects);
        }

        return array_values(null === $projects ? $own : array_intersect_key($projects, $own));
    }

    /**
     * @return list<string>|null slugs the caller is limited to, null when it reaches every project
     */
    public function slugs(): ?array
    {
        $projects = $this->reachable();

        return null === $projects ? null : array_map(static fn (Project $project): string => $project->getSlug(), $projects);
    }

    public function allows(Project $project): bool
    {
        $slugs = $this->slugs();

        return null === $slugs || \in_array($project->getSlug(), $slugs, true);
    }

    /**
     * @return list<Project> the projects the caller may see, by name: those in use, or the archived ones
     */
    public function projects(bool $archived = false): array
    {
        return array_values(array_filter(
            $this->entityManager->getRepository(Project::class)->findBy([], ['name' => 'ASC']),
            fn (Project $project): bool => $archived === $project->isArchived() && $this->allows($project),
        ));
    }

    /**
     * The project of a "?project=slug" filter; a project out of reach does not exist for the caller.
     */
    public function bySlug(?string $slug): ?Project
    {
        if (null === $slug || '' === $slug) {
            return null;
        }
        $project = $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $slug]);

        return null !== $project && $this->allows($project) ? $project : throw new NotFoundHttpException(\sprintf('Project "%s" not found.', $slug));
    }
}
