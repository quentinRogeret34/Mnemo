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
    public function testQualifiesForAutoApplyEvaluatesInclusiveEightToTenRange(mixed $score, bool $expected): void
    {
        $project = new Project('demo', 'Demo', '/repos/demo');
        $proposal = new Proposal($project, ProposalKind::Learning, ['score' => $score]);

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

    public function testQualifiesForAutoApplyRejectsNonLearningOrDecidedProposals(): void
    {
        $project = new Project('demo', 'Demo', '/repos/demo');

        $ruleDraft = new Proposal($project, ProposalKind::RuleDraft, ['score' => 9.0]);
        self::assertFalse(ProposalApplier::qualifiesForAutoApply($ruleDraft));

        $applied = new Proposal($project, ProposalKind::Learning, ['score' => 8.0]);
        $applied->decide(ProposalStatus::Applied);
        self::assertFalse(ProposalApplier::qualifiesForAutoApply($applied));

        $rejected = new Proposal($project, ProposalKind::Learning, ['score' => 10.0]);
        $rejected->decide(ProposalStatus::Rejected);
        self::assertFalse(ProposalApplier::qualifiesForAutoApply($rejected));
    }
}
