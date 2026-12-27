<?php

namespace App\Controller\Api;

use App\Learn\SourceKind;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class LearnRequest
{
    public function __construct(
        public string $cwd = '',
        #[Assert\NotBlank]
        #[Assert\Length(max: 1_000_000)]
        public string $text = '',
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $label = '',
        public SourceKind $kind = SourceKind::Conversation,
        #[Assert\Length(max: 100)]
        public string $project = '',
        #[Assert\Length(max: 255)]
        public string $repository = '',
        #[Assert\Length(max: 100)]
        public ?string $agent = null,
        #[Assert\Length(max: 255)]
        public ?string $session = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Send the project slug, the repository or the working directory.')]
    public function hasProjectOrDirectory(): bool
    {
        return '' !== $this->project || '' !== $this->repository || '' !== $this->cwd;
    }
}
