<?php

namespace App\Learn;

use App\Enum\MemoryType;

final readonly class Candidate
{
    /**
     * @param bool                  $personal how the user likes to work, wherever they are, rather than something the project decided
     * @param list<string>          $files
     * @param array<string, string> $record   context, decision, alternatives and consequences of a decision
     */
    public function __construct(
        public string $lesson,
        public string $evidence,
        public MemoryType $type,
        public bool $personal,
        public int $durability,
        public int $reuse,
        public int $projectFit,
        public int $risk,
        public array $files,
        public array $record,
    ) {
    }

    /**
     * A personal preference is not about the project: that axis is left out.
     */
    public function score(): float
    {
        $axes = [$this->durability, $this->reuse, $this->risk, ...($this->personal ? [] : [$this->projectFit])];

        return round(array_sum($axes) / \count($axes), 1);
    }
}
