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
 * An agent without a hook only names its project: a remote or a directory is read there too, and an unknown name is
 * looked for among the repositories. A project that stays unknown is created by what writes, and empty for what reads.
 */
final class ProjectResolver
{
    private const RESERVED = 'new';
    /** Every form git gives a remote, credentials included: they are never kept. */
    private const REMOTE = '~^(?:[a-z][a-z0-9+.-]*://)?(?:[^@/]+@)?(?<host>[a-z0-9][a-z0-9.-]+)(?::\d+(?=/))?[:/](?<path>[^/?#][^?#]*?)(?:\.git)?/?$~i';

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
        $project = $this->locate(...$this->identify($cwd, $slug, $repository));

        return null === $project || $project->isArchived() || !$this->projectScope->allows($project) ? null : $project;
    }

    /**
     * The project an agent names to read it. An unknown one, or one out of its reach, is an unsaved project without memory.
     */
    public function forReading(string $slug): Project
    {
        if (null !== $project = $this->find('', $slug)) {
            return $project;
        }
        [$cwd, $name, $repository] = $this->identify('', $slug, '');
        $name = '' === $name ? $this->nameOf($cwd, $repository) : $name;

        return new Project($name, $name, '');
    }

    /**
     * The project found, else a new one named after the slug sent, else the repository, else the directory.
     * Nothing is created for a project that exists but is archived or out of reach, nor for a caller that may not create.
     *
     * @return array{0: ?Project, 1: bool} the project, and whether this call created it
     */
    public function findOrCreate(string $cwd, string $slug = '', string $repository = ''): array
    {
        [$cwd, $slug, $repository] = $this->identify($cwd, $slug, $repository);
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
            $located = '' !== $project->getRepositoryPath();
            if ('' !== $repository && ('' !== $slug || !$located) && null === $project->getRepository() && null === $this->byRepository($repository)) {
                $project->setRepository($repository);
            } elseif ('' === $slug.$repository && !$located) {
                $project->setRepositoryPath(mb_substr($cwd, 0, 1024));
            }
            $this->entityManager->flush();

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
        $repository = trim($repository, " \t\n\r/");
        if (1 === preg_match(self::REMOTE, $repository, $remote)) {
            $repository = $remote['host'].'/'.$remote['path'];
        }

        return \strlen($repository) > 255 ? '' : strtolower($repository);
    }

    /**
     * @return array{string, string, string} the directory, the slug and the repository the client designates
     */
    private function identify(string $cwd, string $name, string $repository): array
    {
        $name = trim($name);
        $repository = $this->normalize($repository);
        if (1 === preg_match('~^(?:/|[a-z]:[\\\\/])~i', $name)) {
            return [$name, '', $repository];
        }
        if (1 === preg_match('~^(?:\S+://|[^\s/]+@|[^\s/]+\.[^\s/]+[:/])\S+$~', $name)) {
            return [$cwd, '', $this->normalize($name)];
        }
        $slug = $this->slug($name);
        if ('' !== $slug && '' === $repository && null === $this->bySlug($slug)) {
            $slug = $this->guess($name)?->getSlug() ?? $slug;
        }

        return [$cwd, $slug, $repository];
    }

    /**
     * The only project within reach whose repository, or directory, bears this name ("shop" or "acme/shop").
     */
    private function guess(string $name): ?Project
    {
        $end = '/'.strtolower(trim($name, '/'));
        $projects = array_values(array_filter(
            $this->projectScope->projects(),
            fn (Project $project): bool => str_ends_with('/'.$project->getRepository(), $end)
                || ('' !== $project->getRepositoryPath() && $this->nameOf($project->getRepositoryPath(), '') === $this->slug($name)),
        ));

        return 1 === \count($projects) ? $projects[0] : null;
    }

    private function nameOf(string $cwd, string $repository): string
    {
        return $this->slug(basename(str_replace('\\', '/', '' === $repository ? $cwd : $repository)));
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
        if ('' !== $cwd) {
            $projects = $this->entityManager->getRepository(Project::class)->findBy(['repositoryPath' => [$cwd, $cwd.'/']], ['id' => 'ASC']);
            $project = array_find($projects, fn (Project $project): bool => $this->projectScope->allows($project) && ('' === $repository || null === $project->getRepository()));
            if (null !== $project) {
                return $project;
            }
        }

        // A project created by its name alone, before any hook told where it lives.
        $project = $this->bySlug($this->nameOf($cwd, $repository));

        return null !== $project && null === $project->getRepository() && '' === $project->getRepositoryPath() && !$project->isArchived() && $this->projectScope->allows($project) ? $project : null;
    }

    private function create(string $cwd, string $slug, string $repository): Project
    {
        $names = '' !== $slug ? [$slug] : array_filter([
            $this->nameOf($cwd, $repository),
            '' === $repository ? '' : $this->slug(implode('-', \array_slice(explode('/', $repository), -2))),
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
