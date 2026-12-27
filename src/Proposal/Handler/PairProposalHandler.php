<?php

namespace App\Proposal\Handler;

use App\Entity\Proposal;
use App\Enum\ProposalKind;
use App\Memory\MemoryStore;
use Symfony\Component\Translation\TranslatableMessage;

final readonly class PairProposalHandler implements ProposalHandlerInterface
{
    public function __construct(
        private MemoryStore $memoryStore,
    ) {
    }

    public function supports(ProposalKind $kind): bool
    {
        return \in_array($kind, [ProposalKind::Duplicate, ProposalKind::Contradiction], true);
    }

    public function apply(Proposal $proposal, array $input): ProposalApplyResult
    {
        $payload = $proposal->getPayload();
        $keep = $input['keep'] ?? null;
        if (!\in_array($keep, [$payload['a_id'], $payload['b_id']], true)) {
            throw new \InvalidArgumentException('Choisir la mémoire à garder.');
        }

        $kept = $this->memoryStore->findActive((int) $keep);
        $dropped = $this->memoryStore->findActive((int) ($keep === $payload['a_id'] ? $payload['b_id'] : $payload['a_id']));

        ProposalKind::Duplicate === $proposal->getKind()
            ? $this->memoryStore->merge($kept, $dropped)
            : $dropped->supersede($kept);

        return new ProposalApplyResult($kept, new TranslatableMessage('flash.proposal.applied_memory', ['memory' => $kept->getText()]));
    }
}
