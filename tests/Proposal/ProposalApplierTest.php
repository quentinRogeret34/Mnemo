<?php

namespace App\Tests\Proposal;

use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\ProposalKind;
use App\Enum\ProposalStatus;
use App\Proposal\ProposalApplier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProposalApplierTest extends TestCase
{
    #[DataProvider('scoreCases')]
    public function testQualifiesForAutoApplyEvaluatesTheInclusiveEightToTenRangeForConflicts(mixed $score, bool $expected): void
    {
        $project = new Project('demo', 'Demo', '/repos/demo');
        $proposal = new Proposal($project, ProposalKind::Learning, ['reconciliation' => 'supersedes', 'score' => $score]);

        self::assertSame($expected, ProposalApplier::qualifiesForAutoApply($proposal));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function scoreCases(): iterable
    {
        yield 'below range (7.9)' => [7.9, false];
        yield 'below range int (7)' => [7, false];
        yield 'lower bound int (8)' => [8, true];
        yield 'lower bound float (8.0)' => [8.0, true];
        yield 'lower bound numeric string ("8.0")' => ['8.0', true];
        yield 'middle of range (8.5)' => [8.5, true];
        yield 'nine (9.0)' => [9.0, true];
        yield 'upper bound int (10)' => [10, true];
        yield 'upper bound float (10.0)' => [10.0, true];
        yield 'above range (10.1)' => [10.1, false];
        yield 'missing score (null)' => [null, false];
        yield 'non-numeric string' => ['high', false];
    }

    #[DataProvider('withoutConflict')]
    public function testWhatContradictsNoMemoryNeedsNoScore(string $reconciliation): void
    {
        self::assertTrue(ProposalApplier::qualifiesForAutoApply(new Proposal(new Project('demo', 'Demo', '/repos/demo'), ProposalKind::Learning, ['reconciliation' => $reconciliation, 'score' => 6.0])));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function withoutConflict(): iterable
    {
        yield ['new'];
        yield ['updates'];
    }

    public function testQualifiesForAutoApplyRejectsNonLearningOrDecidedProposals(): void
    {
        $project = new Project('demo', 'Demo', '/repos/demo');

        self::assertFalse(ProposalApplier::qualifiesForAutoApply(new Proposal($project, ProposalKind::Duplicate, ['score' => 9.0])));

        foreach ([ProposalStatus::Applied, ProposalStatus::Rejected] as $status) {
            $decided = new Proposal($project, ProposalKind::Learning, ['reconciliation' => 'new', 'score' => 9.0]);
            $decided->decide($status);
            self::assertFalse(ProposalApplier::qualifiesForAutoApply($decided));
        }
    }
}
