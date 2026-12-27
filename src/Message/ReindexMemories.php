<?php

namespace App\Message;

/**
 * Embeds again what an embedding model change left behind: the memories of a project, or all of them.
 */
final readonly class ReindexMemories
{
    public function __construct(
        public ?int $projectId = null,
    ) {
    }
}
