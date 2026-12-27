<?php

namespace App\Learn;

/**
 * What a learning is extracted from.
 */
final readonly class Source
{
    /**
     * @param string $label stable name shown with the learnings, e.g. a branch range or a transcript name
     */
    public function __construct(
        public SourceKind $kind,
        public string $label,
        public string $text,
        public ?string $agent = null,
        public ?string $session = null,
    ) {
    }

    /**
     * @return array{kind: string, label: string, agent: ?string, session: ?string}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'label' => $this->label, 'agent' => $this->agent, 'session' => $this->session];
    }
}
