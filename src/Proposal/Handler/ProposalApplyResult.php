<?php

namespace App\Proposal\Handler;

use App\Entity\Memory;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Outcome of applying a single Proposal: the memory created or kept (if any) and the user-facing flash message.
 */
final readonly class ProposalApplyResult
{
    public function __construct(
        public ?Memory $memory,
        public TranslatableMessage $flash,
    ) {
    }
}
