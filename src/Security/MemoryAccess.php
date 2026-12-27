<?php

namespace App\Security;

use App\Entity\ApiKey;
use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Enum\MemoryVisibility;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who sees a memory: a project memory follows its projects, a group memory is for the members of one group, a private
 * one for its author. A caller limited to some projects only sees what is attached to them, and the private or group
 * memories of its owner attached to no project.
 * Super admins, and anything running without a login (local machine, console, worker), see every memory.
 */
final class MemoryAccess
{
    public function __construct(
        private readonly Security $security,
        private readonly ProjectScope $projectScope,
    ) {
    }

    /**
     * SQL condition on the memory table, to append to every query that lists memories. Only integers are inlined.
     */
    public function sql(string $alias): string
    {
        if (!$this->isRestricted()) {
            return 'TRUE';
        }

        $audience = $alias.".visibility = 'project'";
        if (null !== $viewer = $this->projectScope->viewer()) {
            $audience .= \sprintf(
                " OR (%1\$s.visibility = 'private' AND %1\$s.owner_id = %2\$d) OR (%1\$s.visibility = 'group' AND %1\$s.group_id IN (%3\$s))",
                $alias, $viewer->getId(), self::ids($viewer->getGroups()->getValues()),
            );
        }
        $projects = $this->projectScope->reachable();
        if (null === $projects) {
            return "({$audience})";
        }

        return \sprintf(
            "((%1\$s) AND (EXISTS (SELECT 1 FROM memory_project reach WHERE reach.memory_id = %2\$s.id AND reach.project_id IN (%3\$s))
              OR (%2\$s.visibility <> 'project' AND NOT EXISTS (SELECT 1 FROM memory_project reach WHERE reach.memory_id = %2\$s.id))))",
            $audience, $alias, self::ids($projects),
        );
    }

    /**
     * Condition keeping only the memories shared with the whole project: what an LLM pass may mix together.
     */
    public function sharedSql(string $alias): string
    {
        return $alias.".visibility = 'project'";
    }

    public function canSee(Memory $memory): bool
    {
        if (!$this->isRestricted()) {
            return true;
        }
        $viewer = $this->projectScope->viewer();
        $visible = match ($memory->getVisibility()) {
            MemoryVisibility::Project => true,
            MemoryVisibility::Personal => null !== $viewer && $memory->getOwner()?->getId() === $viewer->getId(),
            MemoryVisibility::Group => self::isMember($viewer, $memory->getGroup()),
        };
        if (!$visible || null === $this->projectScope->reachable()) {
            return $visible;
        }

        return $memory->getProjects()->isEmpty()
            ? MemoryVisibility::Project !== $memory->getVisibility()
            : $memory->getProjects()->exists(fn (int $key, Project $project): bool => $this->projectScope->allows($project));
    }

    /**
     * Whether the caller reaches every project of the memory: withdrawing it takes it away from all of them.
     */
    public function canRemove(Memory $memory): bool
    {
        return $this->canSee($memory) && $memory->getProjects()->forAll(fn (int $key, Project $project): bool => $this->projectScope->allows($project));
    }

    /**
     * Sets who sees a memory the caller writes. A group must be one of the caller's; a private memory needs an author.
     */
    public function share(Memory $memory, MemoryVisibility $visibility, ?UserGroup $group = null): void
    {
        $viewer = $this->projectScope->viewer();
        if (MemoryVisibility::Personal === $visibility && null === $viewer) {
            throw new \InvalidArgumentException('Une mémoire privée a besoin d\'un auteur : se connecter, ou utiliser une clé d\'API rattachée à un utilisateur.');
        }
        if (MemoryVisibility::Group === $visibility && (null === $group || (null !== $viewer && !$viewer->isSuperAdmin() && !self::isMember($viewer, $group)))) {
            throw new \InvalidArgumentException('Choisir un de ses groupes pour une mémoire de groupe.');
        }
        $memory->share($visibility, $viewer, $group);
    }

    private static function isMember(?User $viewer, ?UserGroup $group): bool
    {
        return null !== $group && null !== $viewer && $viewer->getGroups()->exists(static fn (int $key, UserGroup $own): bool => $own->getId() === $group->getId());
    }

    /**
     * @param list<Project|UserGroup> $entities
     */
    private static function ids(array $entities): string
    {
        return implode(', ', [0, ...array_map(static fn (Project|UserGroup $entity): int => (int) $entity->getId(), $entities)]);
    }

    private function isRestricted(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof ApiKey || ($user instanceof User && !$user->isSuperAdmin());
    }
}
