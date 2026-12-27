<?php

namespace App\Learn;

/**
 * What a learning does to the memories already stored.
 */
final readonly class Reconciliation
{
    public const NEW = 'new';
    public const COVERED = 'covered';
    public const UPDATES = 'updates';
    public const SUPERSEDES = 'supersedes';
    public const RETRACTS = 'retracts';
    public const VERDICTS = [self::NEW, self::COVERED, self::UPDATES, self::SUPERSEDES, self::RETRACTS];

    public function __construct(
        public string $verdict = self::NEW,
        public ?int $targetId = null,
        public ?string $targetText = null,
        public string $reason = '',
    ) {
    }
}
