<?php

namespace App\Controller\Api;

use App\Enum\MemoryType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SearchRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 20_000)]
        public string $query = '',
        public ?string $project = null,
        public ?MemoryType $type = null,
        public ?string $agent = null,
        public ?string $session = null,
        #[Assert\Range(min: 1, max: 50)]
        public int $limit = 10,
    ) {
    }
}
