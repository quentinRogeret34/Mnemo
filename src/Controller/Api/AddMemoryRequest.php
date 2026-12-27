<?php

namespace App\Controller\Api;

use App\Entity\Memory;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AddMemoryRequest
{
    /**
     * @param list<string> $files
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: Memory::MAX_LENGTH)]
        public string $text = '',
        public MemoryType $type = MemoryType::Fact,
        #[Assert\Length(max: 100)]
        public string $project = '',
        #[Assert\Length(max: 255)]
        public string $repository = '',
        public string $cwd = '',
        #[Assert\All([new Assert\Type('string')])]
        public array $files = [],
        #[Assert\Length(max: 100)]
        public ?string $agent = null,
        #[Assert\Length(max: 255)]
        public ?string $session = null,
        public MemoryVisibility $visibility = MemoryVisibility::Project,
        public ?string $group = null,
    ) {
    }
}
