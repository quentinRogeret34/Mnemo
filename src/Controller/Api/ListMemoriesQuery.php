<?php

namespace App\Controller\Api;

use App\Enum\MemoryType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListMemoriesQuery
{
    public function __construct(
        public ?string $project = null,
        public ?MemoryType $type = null,
        public string $q = '',
        public ?string $agent = null,
        public ?string $session = null,
        public ?string $file = null,
        public bool $archived = false,
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 50,
        #[Assert\PositiveOrZero]
        public int $offset = 0,
    ) {
    }
}
