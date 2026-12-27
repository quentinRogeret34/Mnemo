<?php

namespace App\Controller;

use App\Pagination\Page;
use App\Security\ProjectScope;
use App\Usage\UsageReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Every call the agents made: what they asked, and how many memories they got.
 */
final class ActivityController extends AbstractController
{
    private const PAGE_SIZE = 50;
    private const KINDS = ['read', 'write', 'failed'];

    public function __construct(
        private readonly UsageReader $usage,
        private readonly ProjectScope $projectScope,
    ) {
    }

    #[Route('/activity', name: 'activity', methods: ['GET'])]
    public function __invoke(#[MapQueryParameter] ?string $project = null, #[MapQueryParameter] ?string $kind = null, #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1): Response
    {
        $project = $this->projectScope->bySlug($project);
        $kind = \in_array($kind, self::KINDS, true) ? $kind : null;
        $page = max(1, $page);
        $calls = $this->usage->calls($project, self::PAGE_SIZE, Page::offset($page, self::PAGE_SIZE), $kind, $q);

        return $this->render('activity/index.html.twig', [
            'project' => $project,
            'projects' => $this->projectScope->projects(),
            'kind' => $kind,
            'kinds' => self::KINDS,
            'q' => trim($q),
            'calls' => new Page($calls['items'], $calls['total'], $page, self::PAGE_SIZE),
        ]);
    }
}
