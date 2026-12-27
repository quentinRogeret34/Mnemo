<?php

namespace App\Message;

final readonly class IndexMemory
{
    public function __construct(
        public int $memoryId,
    ) {
    }
}
