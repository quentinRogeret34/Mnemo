<?php

namespace App\Memory;

use App\Entity\Project;
use App\Enum\MemoryType;

final readonly class MemoryFilter
{
    /**
     * @param bool $archived   the superseded and retracted memories instead of the active ones
     * @param bool $sharedOnly leave out private and group memories: what an LLM pass on a whole project may mix together
     */
    public function __construct(
        public ?Project $project = null,
        public ?MemoryType $type = null,
        public string $query = '',
        public bool $archived = false,
        public ?string $source = null,
        public ?string $agent = null,
        public ?string $session = null,
        public ?string $file = null,
        public bool $sharedOnly = false,
    ) {
    }
}
