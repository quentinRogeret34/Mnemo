<?php

namespace App\Project;

use App\Entity\Project;
use App\Security\ProjectScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Which project an agent client works on, from what it sends: its slug, else the remote of its repository, else its
 * working directory (same machine only). A directory never belongs to the project of a parent directory: a project
 * opened once on a home directory would swallow every repository below it.
 * An unknown project is accepted: it is created by what writes, and simply empty for what reads.
 */
final class ProjectResolver
{
    private const RESERVED = 'new';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjectScope $projectScope,
        private readonly LockFactory $lockFactory,
        private readonly SluggerInterface $slugger,
    ) {
    }

    /**
     * An archived project is not found: agent clients stop reading and feeding it.
     */
    public function find(string $cwd, string $slug = '', string $repository = ''): ?Project
    {
        $project = $this->locate($cwd, $this->slug($slug), $this->normalize($repository));

        return null === $project || $project->isArchived() || !$this->projectScope->allows($project) ? null : $project;
    }

    /**
     * The project an agent names to read it. An unknown one, or one out of its reach, is an unsaved project without memory.
     */
    public function forReading(string $slug): Project
    {
        return $this->find('', $slug) ?? new Project($this->slug($slug), $slug, '');
    }

    /**
     * The project found, else a new one named after the slug sent, else the repository, else the directory.
     * Nothing is created for a project that exists but is archived or out of reach, nor for a caller that may not create.
     *
     * @return array{0: ?Project, 1: bool} the project, and whether this call created it
     */
    public function findOrCreate(string $cwd, string $slug = '', string $repository = ''): array
    {
        $slug = $this->slug($slug);
        $repository = $this->normalize($repository);
        $lock = null;
        try {
            if (null === $project = $this->locate($cwd, $slug, $repository)) {
                if ('' === $slug.$repository.$cwd || !$this->mayCreate()) {
                    return [null, false];
                }
                // Two sessions opened together on a new repository would both create it: looked for again once alone.
                $lock = $this->lockFactory->createLock('project-create');
                $lock->acquire(true);
                $project = $this->locate($cwd, $slug, $repository);
            }
            if (null === $project) {
                $project = $this->create($cwd, $slug, $repository);

                return [$project, true];
            }
            if ($project->isArchived() || !$this->projectScope->allows($project)) {
                return [null, false];
            }
            if ('' !== $slug && '' !== $repository && null === $project->getRepository() && null === $this->byRepository($repository)) {
                $project->setRepository($repository);
                $this->entityManager->flush();
            }

            return [$project, false];
        } finally {
            $lock?->release();
        }
    }

    /**
     * Saves a new project in the groups of the caller, who reaches it at once.
     */
    public function register(Project $project): void
    {
        $this->entityManager->persist($project);
        foreach ($this->projectScope->viewer()?->getGroups() ?? [] as $group) {
            $group->getProjects()->add($project);
        }
        $this->entityManager->flush();
    }

    public function mayCreate(): bool
    {
        if (false === $this->projectScope->key()?->getProjects()->isEmpty()) {
            return false;
        }
        $viewer = $this->projectScope->viewer();

        return null === $viewer || $viewer->isSuperAdmin() || !$viewer->getGroups()->isEmpty();
    }

    public function slug(string $name): string
    {
        $slug = trim($this->slugger->slug($name)->lower()->truncate(100)->toString(), '-');

        // "/projects/new" is the creation form.
        return self::RESERVED === $slug ? 'new-project' : $slug;
    }

    public function normalize(string $repository): string
    {
        $repository = strtolower(trim($repository, " \t\n\r/"));

        return \strlen($repository) > 255 ? '' : (str_ends_with($repository, '.git') ? substr($repository, 0, -4) : $repository);
    }

    /**
     * Whatever its state and the rights of the caller, so that a project out of reach is not created a second time.
     *
     * @phpstan-impure
     */
    private function locate(string $cwd, string $slug, string $repository): ?Project
    {
        if ('' !== $slug) {
            return $this->bySlug($slug);
        }
        if ('' !== $repository && null !== $project = $this->byRepository($repository)) {
            return $project;
        }
        $cwd = rtrim($cwd, '/');
        if ('' === $cwd) {
            return null;
        }

        $projects = $this->entityManager->getRepository(Project::class)->findBy(['repositoryPath' => [$cwd, $cwd.'/']], ['id' => 'ASC']);

        return array_find($projects, fn (Project $project): bool => $this->projectScope->allows($project) && ('' === $repository || null === $project->getRepository()));
    }

    private function create(string $cwd, string $slug, string $repository): Project
    {
        $segments = explode('/', '' === $repository ? rtrim($cwd, '/') : $repository);
        $names = '' !== $slug ? [$slug] : array_filter([
            $this->slug(end($segments)),
            '' === $repository ? '' : $this->slug(implode('-', \array_slice($segments, -2))),
        ]);
        $names = [] === $names ? ['project'] : array_values($names);
        $name = array_find($names, fn (string $name): bool => null === $this->bySlug($name));
        for ($suffix = 2; null === $name; ++$suffix) {
            $candidate = mb_substr($names[0], 0, 95).'-'.$suffix;
            $name = null === $this->bySlug($candidate) ? $candidate : null;
        }

        $project = new Project($name, $name, mb_substr(rtrim($cwd, '/'), 0, 1024));
        $project->setRepository('' === $repository || null !== $this->byRepository($repository) ? null : $repository);
        $this->register($project);

        return $project;
    }

    private function bySlug(string $slug): ?Project
    {
        return $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $slug]);
    }

    private function byRepository(string $repository): ?Project
    {
        return $this->entityManager->getRepository(Project::class)->findOneBy(['repository' => $repository]);
    }
}
