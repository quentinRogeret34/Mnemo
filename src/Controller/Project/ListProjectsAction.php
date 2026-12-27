<?php

namespace App\Controller\Project;

use App\Entity\Project;
use App\Project\ProjectResolver;
use App\Repository\MemoryRepository;
use App\Repository\ProposalRepository;
use App\Security\ProjectScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/', name: 'project_index', methods: ['GET'])]
final class ListProjectsAction extends AbstractController
{
    private const SORTS = ['name', 'memories', 'updated'];

    public function __construct(
        private readonly ProjectScope $projectScope,
        private readonly ProjectResolver $projectResolver,
        private readonly MemoryRepository $memories,
        private readonly ProposalRepository $proposals,
    ) {
    }

    public function __invoke(#[MapQueryParameter] bool $archived = false, #[MapQueryParameter] string $q = '', #[MapQueryParameter] string $sort = 'name'): Response
    {
        $sort = \in_array($sort, self::SORTS, true) ? $sort : 'name';
        $q = trim($q);
        $all = $this->projectScope->projects($archived);
        $matched = array_values(array_filter($all, static fn (Project $project): bool => '' === $q || false !== mb_stripos($project->getName().' '.$project->getSlug().' '.$project->getRepository(), $q)));
        $stats = $this->memories->statsByProject();
        $pending = $this->proposals->countPendingByProject(array_map(static fn (Project $project): int => (int) $project->getId(), $matched));
        $rows = array_map(static fn (Project $project): array => [
            'project' => $project,
            'memories' => $stats[$project->getId()]['memories'] ?? 0,
            'updated_at' => $stats[$project->getId()]['updated_at'] ?? null,
            'pending' => $pending[$project->getId()] ?? 0,
        ], $matched);
        usort($rows, static fn (array $a, array $b): int => match ($sort) {
            'memories' => $b['memories'] <=> $a['memories'],
            'updated' => ($b['updated_at'] ?? '') <=> ($a['updated_at'] ?? ''),
            default => 0,
        } ?: strcasecmp($a['project']->getName(), $b['project']->getName()));

        return $this->render('project/index.html.twig', [
            'may_create' => $this->projectResolver->mayCreate(),
            'archived' => $archived,
            'other_count' => \count($this->projectScope->projects(!$archived)),
            'q' => $q,
            'sort' => $sort,
            'sorts' => self::SORTS,
            'total' => \count($all),
            'rows' => $rows,
        ]);
    }
}
