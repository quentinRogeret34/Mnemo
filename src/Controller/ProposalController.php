<?php

namespace App\Controller;

use App\Entity\GroomingRun;
use App\Entity\Proposal;
use App\Enum\ProposalKind;
use App\Grooming\GroomingRunRepository;
use App\Pagination\Page;
use App\Proposal\ProposalApplier;
use App\Repository\ProposalRepository;
use App\Security\ProjectScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

final class ProposalController extends AbstractController
{
    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly ProposalRepository $proposalRepository,
        private readonly GroomingRunRepository $groomingRunRepository,
        private readonly ProjectScope $projectScope,
        private readonly ProposalApplier $applier,
    ) {
    }

    #[Route('/proposals', name: 'proposal_index', methods: ['GET'])]
    public function index(
        #[MapQueryParameter] ?string $project = null,
        #[MapQueryParameter] ?string $kind = null,
        #[MapQueryParameter] ?int $grooming = null,
        #[MapQueryParameter] int $page = 1,
    ): Response {
        $page = max(1, $page);
        $projectEntity = $this->projectScope->bySlug($project);
        $kindEnum = null === $kind ? null : ProposalKind::tryFrom($kind);

        $groomingRun = null;
        $onlyIds = null;
        if (null !== $grooming) {
            $groomingRun = $this->resolveGroomingRun($grooming, $projectEntity);
            $projectEntity ??= $groomingRun->getProject();
            $onlyIds = $groomingRun->getCreatedProposalIds();
        }

        $kindCounts = $this->proposalRepository->countPendingByKind($projectEntity, $onlyIds);

        return $this->render('proposal/index.html.twig', [
            'project' => $projectEntity,
            'projects' => $this->projectScope->projects(),
            'kind' => $kindEnum,
            'kinds' => ProposalKind::cases(),
            'kind_counts' => $kindCounts,
            'all_count' => array_sum($kindCounts),
            'auto_applicable_count' => $this->proposalRepository->countPendingAutoApplicable($projectEntity, $onlyIds),
            'auto_apply_threshold' => (int) ProposalApplier::AUTO_APPLY_SCORE_THRESHOLD,
            'auto_apply_max' => (int) ProposalApplier::AUTO_APPLY_SCORE_MAX,
            'grooming_run' => $groomingRun,
            'proposals' => new Page(
                $this->proposalRepository->findPending($projectEntity, $kindEnum, self::PAGE_SIZE, Page::offset($page, self::PAGE_SIZE), $onlyIds),
                $this->proposalRepository->countPending($projectEntity, $kindEnum, $onlyIds),
                $page,
                self::PAGE_SIZE,
            ),
        ]);
    }

    #[Route('/proposals/auto-apply', name: 'proposal_auto_apply', methods: ['POST'])]
    public function autoApply(
        Request $request,
        #[MapQueryParameter] ?string $project = null,
        #[MapQueryParameter] ?int $grooming = null,
    ): Response {
        if (!$this->isCsrfTokenValid('proposal-auto-apply', $request->getPayload()->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $projectEntity = $this->projectScope->bySlug($project);
        $onlyIds = null;
        if (null !== $grooming) {
            $groomingRun = $this->resolveGroomingRun($grooming, $projectEntity);
            $projectEntity ??= $groomingRun->getProject();
            $onlyIds = $groomingRun->getCreatedProposalIds();
        }
        if (null === $projectEntity && null !== $this->projectScope->slugs()) {
            throw new AccessDeniedHttpException('Project scope required.');
        }

        $applied = 0;
        $skipped = 0;
        foreach ($this->proposalRepository->findPendingAutoApplicable($projectEntity, $onlyIds) as $proposal) {
            $allowed = null === $proposal->getProject()
                ? null === $this->projectScope->slugs()
                : $this->projectScope->allows($proposal->getProject());
            if (!$allowed) {
                continue;
            }

            if ($this->applier->autoApply($proposal)) {
                ++$applied;
            } else {
                ++$skipped;
            }
        }

        $threshold = (int) ProposalApplier::AUTO_APPLY_SCORE_THRESHOLD;
        $max = (int) ProposalApplier::AUTO_APPLY_SCORE_MAX;
        if ($applied > 0) {
            $this->addFlash('success', new TranslatableMessage('flash.proposal.auto_applied', [
                'count' => $applied,
                'threshold' => $threshold,
                'max' => $max,
            ]));
        } elseif ($skipped > 0) {
            $this->addFlash('error', new TranslatableMessage('flash.proposal.auto_apply_skipped', [
                'count' => $skipped,
            ]));
        } else {
            $this->addFlash('success', new TranslatableMessage('flash.proposal.auto_apply_none', [
                'threshold' => $threshold,
                'max' => $max,
            ]));
        }

        return $this->back($request);
    }

    #[Route('/proposals/{id}/apply', name: 'proposal_apply', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apply(Proposal $proposal, Request $request): Response
    {
        $this->checkToken($proposal, $request);
        $payload = $request->getPayload();
        $input = array_filter([
            'lesson' => $payload->has('lesson') ? $payload->getString('lesson') : null,
            'keep' => $payload->has('keep') ? $payload->getInt('keep') : null,
            'title' => $payload->has('title') ? $payload->getString('title') : null,
            'statement' => $payload->has('statement') ? $payload->getString('statement') : null,
            'name' => $payload->has('name') ? $payload->getString('name') : null,
            'description' => $payload->has('description') ? $payload->getString('description') : null,
            'content' => $payload->has('content') ? $payload->getString('content') : null,
        ], static fn (mixed $value): bool => null !== $value);

        try {
            $result = $this->applier->applyWithResult($proposal, $input);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->back($request);
        }

        $this->addFlash('success', $result->flash);

        return $this->back($request);
    }

    #[Route('/proposals/{id}/reject', name: 'proposal_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reject(Proposal $proposal, Request $request): Response
    {
        $this->checkToken($proposal, $request);
        $reason = trim($request->getPayload()->getString('reason'));
        try {
            $this->applier->reject($proposal, '' === $reason ? null : $reason);
            $this->addFlash('success', new TranslatableMessage('flash.proposal.rejected'));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->back($request);
    }

    private function resolveGroomingRun(int $id, ?\App\Entity\Project $project): GroomingRun
    {
        $run = null !== $project
            ? $this->groomingRunRepository->findForProject($project, $id)
            : $this->groomingRunRepository->find($id);

        if (null === $run || !$this->projectScope->allows($run->getProject())) {
            throw $this->createNotFoundException('Grooming run not found.');
        }

        return $run;
    }

    private function checkToken(Proposal $proposal, Request $request): void
    {
        $allowed = null === $proposal->getProject()
            ? null === $this->projectScope->slugs()
            : $this->projectScope->allows($proposal->getProject());
        if (!$allowed) {
            throw $this->createNotFoundException('Proposal not found.');
        }
        if (!$this->isCsrfTokenValid('proposal-'.$proposal->getId(), $request->getPayload()->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * Back to the list with the same filters.
     */
    private function back(Request $request): Response
    {
        $filters = array_filter([
            'project' => $request->query->get('project'),
            'kind' => $request->query->get('kind'),
            'grooming' => $request->query->get('grooming'),
        ]);

        return $this->redirectToRoute('proposal_index', $filters);
    }
}
