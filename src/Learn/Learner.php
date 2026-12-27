<?php

namespace App\Learn;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\MemoryVisibility;
use App\Enum\ProposalKind;
use App\Enum\ProposalStatus;
use App\Memory\MemoryStore;
use App\Proposal\ProposalApplier;
use App\Security\MemoryAccess;
use App\Security\ProjectScope;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Source to memories: extraction, scoring, reconciliation.
 * What completes the memory is stored at once; what contradicts it waits for a human in /proposals, unless its signal is
 * high enough. A personal habit of the user goes to their private memory and never to the project.
 */
final class Learner
{
    public function __construct(
        private readonly LearningExtractor $extractor,
        private readonly LearningReconciler $reconciler,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProposalApplier $applier,
        private readonly MemoryStore $memoryStore,
        private readonly MemoryAccess $memoryAccess,
        private readonly ProjectScope $projectScope,
    ) {
    }

    /**
     * @return array{extracted: int, dropped_low_score: int, covered: int, already_proposed: int, proposed: int, auto_applied: int, private: int, truncated: bool}
     */
    public function learn(Source $source, Project $project): array
    {
        $extraction = $this->extractor->extract($source, $project);
        $report = [
            'extracted' => \count($extraction['candidates']) + $extraction['dropped'],
            'dropped_low_score' => $extraction['dropped'],
            'covered' => 0,
            'already_proposed' => 0,
            'proposed' => 0,
            'auto_applied' => 0,
            'private' => 0,
            'truncated' => $extraction['truncated'],
        ];

        $candidates = [];
        $pending = $this->pendingLessons($project);
        foreach ($extraction['candidates'] as $candidate) {
            if ($candidate->personal) {
                ++$report[$this->remember($candidate, $source)];
                continue;
            }
            $key = mb_strtolower($candidate->lesson);
            if (isset($pending[$key])) {
                ++$report['already_proposed'];
                continue;
            }
            $pending[$key] = true;
            $candidates[] = $candidate;
        }

        foreach ($this->reconciler->reconcile($candidates, $project) as $index => $reconciliation) {
            if (Reconciliation::COVERED === $reconciliation->verdict) {
                ++$report['covered'];
                continue;
            }
            $proposal = $this->proposal($candidates[$index], $reconciliation, $source, $project);
            $this->entityManager->persist($proposal);
            $this->applier->autoApply($proposal) ? ++$report['auto_applied'] : ++$report['proposed'];
        }
        $this->entityManager->flush();

        return $report;
    }

    /**
     * @return 'private'|'covered'|'dropped_low_score' the line of the report it counts in: without an author, nobody could read it
     */
    private function remember(Candidate $candidate, Source $source): string
    {
        if (null === $this->projectScope->viewer()) {
            return 'dropped_low_score';
        }
        if (null !== $this->memoryStore->findByText($candidate->lesson, [], MemoryVisibility::Personal)) {
            return 'covered';
        }
        $memory = new Memory($candidate->lesson, $candidate->type, 'learn', $source->agent, $source->session, [
            'score' => $candidate->score(),
            'evidence' => $candidate->evidence,
            'learned_from' => $source->toArray(),
        ]);
        $this->memoryAccess->share($memory, MemoryVisibility::Personal);
        $this->entityManager->persist($memory);

        return 'private';
    }

    private function proposal(Candidate $candidate, Reconciliation $reconciliation, Source $source, Project $project): Proposal
    {
        return new Proposal($project, ProposalKind::Learning, [
            'lesson' => $candidate->lesson,
            'evidence' => $candidate->evidence,
            'type' => $candidate->type->value,
            'score' => $candidate->score(),
            'axes' => ['durability' => $candidate->durability, 'reuse' => $candidate->reuse, 'project_fit' => $candidate->projectFit, 'risk' => $candidate->risk],
            'files' => $candidate->files,
            'adr' => $candidate->record,
            'reconciliation' => $reconciliation->verdict,
            'target_id' => $reconciliation->targetId,
            'target_text' => $reconciliation->targetText,
            'reason' => $reconciliation->reason,
            'source' => $source->toArray(),
        ]);
    }

    /**
     * @return array<string, true>
     */
    private function pendingLessons(Project $project): array
    {
        $lessons = [];
        foreach ($this->entityManager->getRepository(Proposal::class)->findBy(['project' => $project, 'kind' => ProposalKind::Learning, 'status' => ProposalStatus::Pending]) as $proposal) {
            $lessons[mb_strtolower($proposal->getPayload()['lesson'])] = true;
        }

        return $lessons;
    }
}
