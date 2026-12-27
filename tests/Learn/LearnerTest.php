<?php

namespace App\Tests\Learn;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Entity\User;
use App\Enum\MemoryStatus;
use App\Enum\MemoryVisibility;
use App\Enum\ProposalStatus;
use App\Enum\UserStatus;
use App\Learn\Learner;
use App\Learn\Source;
use App\Learn\SourceKind;
use App\Proposal\ProposalApplier;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class LearnerTest extends KernelTestCase
{
    use DatabaseTestTrait;
    use LlmTestTrait;

    private const REPORT = ['extracted' => 0, 'dropped_low_score' => 0, 'covered' => 0, 'already_proposed' => 0, 'proposed' => 0, 'auto_applied' => 0, 'private' => 0, 'truncated' => false];

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
    }

    public function testStoresWhatIsNewAndDropsLowScoresWithOneCall(): void
    {
        $this->scriptLlm(fn (): array => $this->extraction([
            $this->candidate('Le catalogue est chargé une seule fois au démarrage.', score: 6, files: ['./src/domain/catalog.ts']),
            $this->candidate('Il faisait beau ce jour-là.', score: 5),
        ]));

        self::assertEquals(['extracted' => 2, 'dropped_low_score' => 1, 'auto_applied' => 1] + self::REPORT, $this->learn());
        self::assertCount(1, $this->llmCalls, 'No neighbour memory: reconciliation must not call the LLM.');

        $memory = $this->entityManager->getRepository(Memory::class)->findOneBy([]);
        self::assertSame(['Le catalogue est chargé une seule fois au démarrage.', 'learn', 'claude-code', 's1', ['src/domain/catalog.ts']], [$memory?->getText(), $memory?->getSource(), $memory?->getAgent(), $memory?->getSession(), $memory?->getFiles()]);
        self::assertTrue($memory?->getProjects()->contains($this->project));
        self::assertSame('cité dans la source', $memory->getMetadata()['evidence']);
    }

    public function testCoveredLearningIsLeftOut(): void
    {
        $existing = $this->givenMemory('Les remises sont plafonnées à 10 % sur tout le catalogue.', $this->project);
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [$this->candidate('Les remises du catalogue sont plafonnées à 10 %.')], [['covered', $existing]]));

        self::assertSame(1, $this->learn()['covered']);
        self::assertSame(1, $this->entityManager->getRepository(Memory::class)->count([]));
        self::assertStringContainsString(\sprintf('[%d] Les remises sont plafonnées', $existing->getId()), $this->llmCalls[1]['user']);
    }

    public function testEveryCandidateIsReconciledInOneCallAndOnlyConflictsWait(): void
    {
        $toUpdate = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);
        $toSupersede = $this->givenMemory('Les sessions expirent après 1 heure.', $this->project);
        $toRetract = $this->givenMemory('Le mode maintenance coupe les webhooks.', $this->project);
        $uncertain = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [
            $this->candidate('Les remises sont plafonnées à 10 % hors VIP.', score: 6),
            $this->candidate('Les sessions expirent après 2 heures.', score: 8, type: 'decision', adr: ['context' => 'Plaintes', 'decision' => 'Deux heures']),
            $this->candidate('Le mode maintenance ne coupe plus les webhooks.', score: 10),
            $this->candidate('Le panier expire après une heure.', score: 7),
        ], [['updates', $toUpdate], ['supersedes', $toSupersede], ['retracts', $toRetract], ['supersedes', $uncertain]]));

        self::assertEquals(['extracted' => 4, 'auto_applied' => 3, 'proposed' => 1] + self::REPORT, $this->learn());
        self::assertCount(2, $this->llmCalls);

        self::assertSame('Les remises sont plafonnées à 10 % hors VIP.', $toUpdate->getText());
        self::assertSame('Les remises sont plafonnées à 10 %.', $toUpdate->getHistory()[1]['previous'] ?? null);
        self::assertSame(MemoryStatus::Superseded, $toSupersede->getStatus());
        self::assertSame('Les sessions expirent après 2 heures.', $toSupersede->getSupersededBy()?->getText());
        self::assertSame(['context' => 'Plaintes', 'decision' => 'Deux heures'], $toSupersede->getSupersededBy()->getDecisionRecord());
        self::assertSame(MemoryStatus::Retracted, $toRetract->getStatus());
        self::assertTrue($uncertain->isActive(), 'A conflict under the threshold waits for a human.');

        $pending = $this->entityManager->getRepository(Proposal::class)->findBy(['status' => ProposalStatus::Pending]);
        self::assertCount(1, $pending);
        self::assertSame(['supersedes', $uncertain->getId(), 7], [$pending[0]->getPayload()['reconciliation'], $pending[0]->getPayload()['target_id'], (int) $pending[0]->getPayload()['score']]);
        self::assertCount(3, $this->entityManager->getRepository(Proposal::class)->findBy(['status' => ProposalStatus::Applied]));
    }

    public function testTargetOutsideTheNeighboursIsNeverTouched(): void
    {
        $this->givenMemory('Les remises sont plafonnées à 10 % sur tout le catalogue.', $this->project);
        $elsewhere = $this->givenMemory('Les remises sont plafonnées à 50 % sur tout le catalogue.', $this->givenProject('other', 'Other', '/repos/other'));
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [$this->candidate('Les remises du catalogue sont plafonnées à 10 % hors soldes.', score: 10)], [['supersedes', $elsewhere]]));

        self::assertSame(1, $this->learn()['auto_applied']);
        self::assertTrue($elsewhere->isActive());
        self::assertSame('new', $this->entityManager->getRepository(Proposal::class)->findOneBy([])?->getPayload()['reconciliation']);
    }

    public function testAWithdrawnMemoryIsNotLearnedAgain(): void
    {
        $withdrawn = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);
        $withdrawn->retract();
        $this->entityManager->flush();
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [$this->candidate('Les remises sont plafonnées à 10 %.')], [['covered', $withdrawn]]));

        self::assertSame(1, $this->learn()['covered']);
        self::assertSame(1, $this->entityManager->getRepository(Memory::class)->count([]));
        self::assertFalse($withdrawn->isActive());
    }

    public function testAPendingConflictIsNotProposedTwice(): void
    {
        $existing = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [$this->candidate('Le panier expire après une heure.')], [['supersedes', $existing]]));

        self::assertSame(1, $this->learn()['proposed']);
        self::assertSame(1, $this->learn()['already_proposed']);
        self::assertSame(1, $this->entityManager->getRepository(Proposal::class)->count([]));
    }

    public function testAPersonalPreferenceIsPrivateToItsOwnerAndOutsideTheProject(): void
    {
        $candidate = $this->candidate('Répondre en français.', type: 'preference', personal: true);
        $this->scriptLlm(fn (): array => $this->extraction([$candidate]));
        self::assertSame(1, $this->learn()['dropped_low_score'], 'Without a user, nobody owns the preference.');

        $user = new User('alice@example.com', 'Alice', 'github', 'alice');
        $user->setStatus(UserStatus::Active);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        self::getContainer()->get('security.untracked_token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        self::assertSame(1, $this->learn()['private']);
        self::assertSame(1, $this->learn()['covered']);
        $memory = $this->entityManager->getRepository(Memory::class)->findOneBy([]);
        self::assertSame([MemoryVisibility::Personal, $user, 0], [$memory?->getVisibility(), $memory?->getOwner(), $memory?->getProjects()->count()]);
    }

    public function testHumanRejectionsAndEditsCalibrateFutureExtractions(): void
    {
        $first = $this->givenMemory('Lancer phpunit avant de livrer.', $this->project);
        $second = $this->givenMemory('Le cache des prix dure 5 minutes.', $this->project);
        $this->scriptLlm(fn (string $system): array => $this->answer($system, [
            $this->candidate('Ne pas oublier de lancer phpunit.'),
            $this->candidate('Le cache des prix dure 10 minutes.'),
        ], [['supersedes', $first], ['supersedes', $second]]));
        $this->learn();

        $applier = self::getContainer()->get(ProposalApplier::class);
        $proposals = $this->entityManager->getRepository(Proposal::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $proposals);
        $applier->reject($proposals[0], 'too_obvious');
        $applier->apply($proposals[1], ['lesson' => 'Le cache catalogue expire après 10 minutes dans PriceCache.']);

        self::assertSame(['rejected_reason' => 'too_obvious'], $proposals[0]->getPayload()['human_feedback']);
        self::assertEquals([
            'edited' => true,
            'original_lesson' => 'Le cache des prix dure 10 minutes.',
            'applied_lesson' => 'Le cache catalogue expire après 10 minutes dans PriceCache.',
        ], $proposals[1]->getPayload()['human_feedback']);

        $this->llmCalls = [];
        $this->learn();
        self::assertStringContainsString('<team_calibration>', $this->llmCalls[0]['user']);
        self::assertStringContainsString('Rejected (too_obvious): Ne pas oublier de lancer phpunit.', $this->llmCalls[0]['user']);
        self::assertStringContainsString('Le cache catalogue expire après 10 minutes dans PriceCache.', $this->llmCalls[0]['user']);
    }

    /**
     * @return array{extracted: int, dropped_low_score: int, covered: int, already_proposed: int, proposed: int, auto_applied: int, private: int, truncated: bool}
     */
    private function learn(): array
    {
        return self::getContainer()->get(Learner::class)->learn(new Source(SourceKind::Conversation, 'test', 'transcript', 'claude-code', 's1'), $this->project);
    }

    /**
     * @param list<array<string, mixed>>  $candidates
     * @param list<array{string, Memory}> $verdicts   one per candidate
     *
     * @return array<string, mixed>
     */
    private function answer(string $system, array $candidates, array $verdicts): array
    {
        return str_contains($system, 'You compare')
            ? ['verdicts' => array_map(static fn (int $index, array $verdict): array => ['index' => $index, 'verdict' => $verdict[0], 'target_id' => $verdict[1]->getId(), 'reason' => 'Raison.'], array_keys($verdicts), $verdicts)]
            : $this->extraction($candidates);
    }

    /**
     * @param list<array<string, mixed>> $candidates
     *
     * @return array{candidates: list<array<string, mixed>>}
     */
    private function extraction(array $candidates): array
    {
        return ['candidates' => $candidates];
    }

    /**
     * @param list<string>          $files
     * @param array<string, string> $adr
     *
     * @return array<string, mixed>
     */
    private function candidate(string $lesson, int $score = 7, string $type = 'convention', bool $personal = false, array $files = [], array $adr = []): array
    {
        return [
            'lesson' => $lesson,
            'evidence' => 'cité dans la source',
            'type' => $type,
            'personal' => $personal,
            'durability' => $score,
            'reuse' => $score,
            'project_fit' => $score,
            'risk' => $score,
            'files' => $files,
            'adr' => $adr + ['context' => '', 'decision' => '', 'alternatives' => '', 'consequences' => ''],
        ];
    }
}
