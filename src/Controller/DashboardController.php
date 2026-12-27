<?php

namespace App\Controller;

use App\Memory\MemoryFilter;
use App\Repository\MemoryRepository;
use App\Repository\ProposalRepository;
use App\Security\ProjectScope;
use App\Usage\UsageReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    private const PERIODS = ['24h' => '-24 hours', '7d' => '-7 days', '30d' => '-30 days', '90d' => '-90 days', 'all' => null];
    private const LATEST = 6;

    public function __construct(
        private readonly UsageReader $usage,
        private readonly MemoryRepository $memories,
        private readonly ProposalRepository $proposals,
        private readonly ProjectScope $projectScope,
    ) {
    }

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function __invoke(#[MapQueryParameter] ?string $project = null, #[MapQueryParameter] string $period = '7d'): Response
    {
        $project = $this->projectScope->bySlug($project);
        $period = \array_key_exists($period, self::PERIODS) ? $period : '7d';
        $from = null === self::PERIODS[$period] ? null : new \DateTimeImmutable(self::PERIODS[$period]);
        $hourly = '24h' === $period;
        $pending = $this->proposals->countPending($project);

        return $this->render('dashboard/show.html.twig', [
            'project' => $project,
            'period' => $period,
            'periods' => array_keys(self::PERIODS),
            'hourly' => $hourly,
            'summary' => $this->usage->summary($project, $from),
            'previous' => null === $from ? null : $this->usage->summary($project, $from->sub($from->diff(new \DateTimeImmutable())), $from),
            'series' => $this->usage->series($project, $from ?? $this->usage->firstActivity() ?? new \DateTimeImmutable('-7 days'), $hourly),
            'types' => $this->usage->types($project),
            'pending' => $pending,
            'latest' => $this->memories->list(new MemoryFilter($project), self::LATEST)['items'],
            'calls' => $this->usage->calls($project, self::LATEST)['items'],
        ]);
    }
}
