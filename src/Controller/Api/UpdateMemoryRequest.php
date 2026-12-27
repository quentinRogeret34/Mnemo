<?php

namespace App\Controller\Api;

use App\Entity\Memory;
use App\Enum\MemoryType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateMemoryRequest
{
    /**
     * @param list<string>|null $files
     */
    public function __construct(
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Length(max: Memory::MAX_LENGTH)]
        public ?string $text = null,
        public ?MemoryType $type = null,
        #[Assert\All([new Assert\Type('string')])]
        public ?array $files = null,
    ) {
    }
}
