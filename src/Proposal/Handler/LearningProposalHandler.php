<?php

namespace App\Proposal\Handler;

use App\Entity\Memory;
use App\Entity\Proposal;
use App\Enum\MemoryType;
use App\Enum\ProposalKind;
use App\Learn\Reconciliation;
use App\Memory\MemoryStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;

final readonly class LearningProposalHandler implements ProposalHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MemoryStore $memoryStore,
    ) {
    }

    public function supports(ProposalKind $kind): bool
    {
        return ProposalKind::Learning === $kind;
    }

    public function apply(Proposal $proposal, array $input): ProposalApplyResult
    {
        $payload = $proposal->getPayload();
        $original = trim((string) $payload['lesson']);
        $lesson = trim($input['lesson'] ?? $original);
        if ('' === $lesson || mb_strlen($lesson) > Memory::MAX_LENGTH) {
            throw new \InvalidArgumentException('La mémoire doit contenir entre 1 et 1000 caractères.');
        }

        $type = MemoryType::from($payload['type']);
        $reconciliation = $payload['reconciliation'] ?? Reconciliation::NEW;
        $target = Reconciliation::NEW === $reconciliation ? null : $this->memoryStore->findActive((int) $payload['target_id']);

        if (Reconciliation::RETRACTS === $reconciliation) {
            $target?->retract();

            return new ProposalApplyResult(null, new TranslatableMessage('flash.proposal.applied'));
        }

        if (Reconciliation::UPDATES === $reconciliation && null !== $target) {
            $memory = $target;
            $memory->edit($lesson, $type);
        } else {
            $memory = $this->memoryStore->findByText($lesson, null === $proposal->getProject() ? [] : [$proposal->getProject()]) ?? $this->create($lesson, $type, $payload);
            $target?->supersede($memory);
        }

        if (MemoryType::Decision === $type && [] !== ($payload['adr'] ?? [])) {
            $memory->setDecisionRecord($payload['adr']);
        }
        if (null !== $proposal->getProject()) {
            $memory->addProject($proposal->getProject());
        }
        $memory->addFiles($payload['files'] ?? []);

        $proposal->annotatePayload(['human_feedback' => $lesson === $original ? ['edited' => false] : ['edited' => true, 'original_lesson' => $original, 'applied_lesson' => $lesson]]);

        return new ProposalApplyResult($memory, new TranslatableMessage('flash.proposal.applied_memory', ['memory' => $memory->getText()]));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function create(string $lesson, MemoryType $type, array $payload): Memory
    {
        $memory = new Memory($lesson, $type, 'learn', $payload['source']['agent'] ?? null, $payload['source']['session'] ?? null, [
            'score' => $payload['score'] ?? null,
            'evidence' => $payload['evidence'] ?? null,
            'learned_from' => $payload['source'] ?? null,
        ]);
        $this->entityManager->persist($memory);

        return $memory;
    }
}
