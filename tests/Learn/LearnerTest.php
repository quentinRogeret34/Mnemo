<?php

namespace App\Tests\Learn;

use App\Entity\Edge;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\Confidence;
use App\Enum\EdgeOrigin;
use App\Enum\MemoryType;
use App\Enum\NodeType;
use App\Enum\ProposalStatus;
use App\Graph\KnowledgeReader;
use App\Ingest\GraphifyImporter;
use App\Learn\Learner;
use App\Learn\SourceKind;
use App\Memory\MemoryStore;
use App\Proposal\ProposalApplier;
use App\Tests\LlmTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LearnerTest extends KernelTestCase
{
    use LlmTestTrait;

    private EntityManagerInterface $entityManager;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->executeStatement('TRUNCATE project, node, edge, folder RESTART IDENTITY CASCADE');

        $this->project = new Project('demo', 'Demo', '/repos/demo');
        $this->entityManager->persist($this->project);
        $this->entityManager->flush();
        self::getContainer()->get(GraphifyImporter::class)->import($this->project, __DIR__.'/../Fixtures/graphify/graph-v1.json');
    }

    public function testDropsLowScoresAndProposesNewLearningsWithoutTouchingTheGraph(): void
    {
        $this->scriptLlm(fn (): array => $this->extraction([
            $this->candidate('Le catalogue est chargé une seule fois au démarrage dans src/domain/catalog.ts.', files: ['src/domain/catalog.ts', 'src/nope.ts']),
            $this->candidate('Il faisait beau ce jour-là.', score: 1),
        ]));

        $report = $this->learn('conversation text');

        self::assertSame(['extracted' => 2, 'dropped_low_score' => 1, 'covered' => 0, 'already_proposed' => 0, 'proposed' => 1, 'auto_applied' => 0, 'truncated' => false], $report);
        self::assertCount(1, $this->llmCalls, 'No neighbour memory: reconciliation must not call the LLM.');
        self::assertSame(0, $this->entityManager->getRepository(Node::class)->count(['type' => NodeType::Memory]));

        $proposal = $this->entityManager->getRepository(Proposal::class)->findOneBy([]);
        self::assertSame('new', $proposal->getPayload()['reconciliation']);
        self::assertSame(7.0, $proposal->getPayload()['score']);
    }

    public function testAppliedNewLearningIsAttachedAndLinkedAsInferred(): void
    {
        $this->scriptLlm(fn (): array => $this->extraction([
            $this->candidate('Le catalogue est chargé une seule fois au démarrage.', files: ['src/domain/catalog.ts', 'src/nope.ts']),
        ]));
        $this->learn('conversation text');

        $memory = self::getContainer()->get(ProposalApplier::class)->apply($this->entityManager->getRepository(Proposal::class)->findOneBy([]), ['lesson' => '  Le catalogue est chargé au démarrage.  ']);

        self::assertSame('Le catalogue est chargé au démarrage.', $memory->getLabel());
        self::assertSame('learn', $memory->getMetadata()['source']);
        self::assertTrue($memory->getProjects()->contains($this->project));
        $edge = $this->entityManager->getRepository(Edge::class)->findOneBy(['source' => $memory, 'relation' => 'about']);
        self::assertSame('src/domain/catalog.ts', $edge->getTarget()->getPath());
        self::assertSame(Confidence::Inferred, $edge->getConfidence());
        self::assertSame(EdgeOrigin::Llm, $edge->getOrigin());
    }

    public function testCoveredLearningIsNotProposed(): void
    {
        $existing = $this->givenMemory('Les remises sont plafonnées à 10 % sur tout le catalogue.');
        $this->scriptLlm(fn (string $system): array => str_contains($system, 'Tu compares')
            ? ['verdict' => 'covered', 'target_id' => $existing->getId(), 'reason' => 'Déjà connu.']
            : $this->extraction([$this->candidate('Les remises du catalogue sont plafonnées à 10 %.')]));

        $report = $this->learn('conversation text');

        self::assertSame(1, $report['covered']);
        self::assertSame(0, $report['proposed']);
        self::assertStringContainsString(\sprintf('[%d] Les remises sont plafonnées', $existing->getId()), $this->llmCalls[1]['user']);
    }

    public function testSupersedingLearningArchivesTheOldMemoryWithALink(): void
    {
        $existing = $this->givenMemory('Les remises sont plafonnées à 10 % sur tout le catalogue.');
        $this->scriptLlm(fn (string $system): array => str_contains($system, 'Tu compares')
            ? ['verdict' => 'supersedes', 'target_id' => $existing->getId(), 'reason' => 'Le plafond change.']
            : $this->extraction([$this->candidate('Les remises du catalogue sont plafonnées à 15 %.', type: 'decision', adr: ['context' => 'Concurrence', 'decision' => 'Plafond à 15 %', 'alternatives' => '', 'consequences' => 'Marges réduites'])]));
        $this->learn('diff text');

        $memory = self::getContainer()->get(ProposalApplier::class)->apply($this->entityManager->getRepository(Proposal::class)->findOneBy([]));

        self::assertSame(MemoryStore::STATUS_SUPERSEDED, $existing->getMetadata()['status']);
        self::assertSame('SUPERSEDED', end($existing->getMetadata()['history'])['event']);
        self::assertSame(['context' => 'Concurrence', 'decision' => 'Plafond à 15 %', 'consequences' => 'Marges réduites'], $memory->getMetadata()['adr']);
        self::assertNotNull($this->entityManager->getRepository(Edge::class)->findOneBy(['source' => $memory, 'target' => $existing, 'relation' => 'supersedes']));

        $reader = self::getContainer()->get(KnowledgeReader::class);
        self::assertSame([$memory->getId()], array_column($reader->memories($this->project), 'id'));
        self::assertSame([$existing->getId()], array_column($reader->memories($this->project, archived: true), 'id'));
        self::assertSame([['id' => $existing->getId(), 'text' => $existing->getLabel(), 'status' => 'superseded']], $reader->supersession($memory)['replaces']);
        self::assertNull(self::getContainer()->get(MemoryStore::class)->findByText($existing->getLabel()));
    }

    public function testTargetOutsideTheNeighboursFallsBackToNew(): void
    {
        $this->givenMemory('Les remises sont plafonnées à 10 % sur tout le catalogue.');
        $this->scriptLlm(fn (string $system): array => str_contains($system, 'Tu compares')
            ? ['verdict' => 'updates', 'target_id' => 9999, 'reason' => 'Inventé.']
            : $this->extraction([$this->candidate('Les remises du catalogue sont plafonnées à 10 % hors soldes.')]));

        $this->learn('conversation text');

        $payload = $this->entityManager->getRepository(Proposal::class)->findOneBy([])->getPayload();
        self::assertSame('new', $payload['reconciliation']);
        self::assertNull($payload['target_id']);
    }

    public function testAPendingLessonIsNotProposedTwice(): void
    {
        $this->scriptLlm(fn (): array => $this->extraction([$this->candidate('Le catalogue est chargé une seule fois au démarrage.')]));

        $this->learn('first run');
        $report = $this->learn('second run');

        self::assertSame(1, $report['already_proposed']);
        self::assertSame(1, $this->entityManager->getRepository(Proposal::class)->count([]));
    }

    public function testHumanRejectionsAndEditsCalibrateFutureExtractions(): void
    {
        $call = 0;
        $this->scriptLlm(function () use (&$call): array {
            ++$call;

            return 1 === $call ? $this->extraction([
                $this->candidate('Ne pas oublier de lancer phpunit.'),
                $this->candidate('Le cache des prix dure 10 minutes.'),
            ]) : $this->extraction([]);
        });

        $applier = self::getContainer()->get(ProposalApplier::class);
        $this->learn('session 1');

        $proposals = $this->entityManager->getRepository(Proposal::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $proposals);

        $applier->reject($proposals[0], 'too_obvious');
        $applier->apply($proposals[1], ['lesson' => 'Le cache catalogue expire après 10 minutes dans PriceCache.']);

        self::assertSame(['rejected_reason' => 'too_obvious'], $proposals[0]->getPayload()['human_feedback']);
        self::assertSame([
            'edited' => true,
            'original_lesson' => 'Le cache des prix dure 10 minutes.',
            'applied_lesson' => 'Le cache catalogue expire après 10 minutes dans PriceCache.',
        ], $proposals[1]->getPayload()['human_feedback']);

        $this->learn('session 2');

        self::assertCount(2, $this->llmCalls);
        self::assertStringContainsString('<team_calibration>', $this->llmCalls[1]['user']);
        self::assertStringContainsString('Rejeté (too_obvious) : Ne pas oublier de lancer phpunit.', $this->llmCalls[1]['user']);
        self::assertStringContainsString('Le cache catalogue expire après 10 minutes dans PriceCache.', $this->llmCalls[1]['user']);
    }

    public function testLearningsBetweenEightAndTenAreAutoAppliedAcrossAllReconciliations(): void
    {
        $toUpdate = $this->givenMemory('Les remises sont plafonnées à 10 %.');
        $toSupersede = $this->givenMemory('Les sessions expirent après 1 heure.');
        $toRetract = $this->givenMemory('Le mode maintenance coupe les webhooks.');

        $this->scriptLlm(function (string $system, string $user) use ($toUpdate, $toSupersede, $toRetract): array {
            if (str_contains($system, 'Tu compares')) {
                return match (true) {
                    str_contains($user, 'plafonnées à 10 % hors VIP') => ['verdict' => 'updates', 'target_id' => $toUpdate->getId(), 'reason' => 'Précision VIP.'],
                    str_contains($user, 'expirent après 2 heures') => ['verdict' => 'supersedes', 'target_id' => $toSupersede->getId(), 'reason' => 'Nouvelle politique.'],
                    str_contains($user, 'mode maintenance ne coupe plus') => ['verdict' => 'retracts', 'target_id' => $toRetract->getId(), 'reason' => 'Obsolète.'],
                    default => ['verdict' => 'new', 'target_id' => 0, 'reason' => 'Nouveau.'],
                };
            }

            return $this->extraction([
                $this->candidateAxes('Sous le seuil 8 reste en attente.', 8, 8, 8, 7),
                $this->candidateAxes('Le catalogue est chargé au démarrage.', 8, 8, 8, 8, files: ['src/domain/catalog.ts']),
                $this->candidateAxes('Les remises sont plafonnées à 10 % hors VIP.', 9, 9, 8, 8),
                $this->candidateAxes('Les sessions expirent après 2 heures.', 10, 10, 9, 9, type: 'decision'),
                $this->candidateAxes('Le mode maintenance ne coupe plus les webhooks.', 10, 10, 10, 10),
            ]);
        });

        $report = $this->learn('conversation text');

        self::assertSame([
            'extracted' => 5,
            'dropped_low_score' => 0,
            'covered' => 0,
            'already_proposed' => 0,
            'proposed' => 1,
            'auto_applied' => 4,
            'truncated' => false,
        ], $report);

        $proposals = $this->entityManager->getRepository(Proposal::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(5, $proposals);
        self::assertSame(ProposalStatus::Pending, $proposals[0]->getStatus());
        self::assertSame(7.8, $proposals[0]->getPayload()['score']);
        self::assertArrayNotHasKey('auto_applied', $proposals[0]->getPayload());

        self::assertSame(8.0, $proposals[1]->getPayload()['score']);
        foreach (\array_slice($proposals, 1) as $autoProposal) {
            self::assertSame(ProposalStatus::Applied, $autoProposal->getStatus());
            self::assertTrue($autoProposal->getPayload()['auto_applied'] ?? false);
        }

        // new: created and linked to catalog.ts
        $created = $this->entityManager->getRepository(Node::class)->findOneBy(['type' => NodeType::Memory, 'label' => 'Le catalogue est chargé au démarrage.']);
        self::assertNotNull($created);
        $edge = $this->entityManager->getRepository(Edge::class)->findOneBy(['source' => $created, 'relation' => 'about']);
        self::assertSame('src/domain/catalog.ts', $edge?->getTarget()->getPath());

        // updates: target updated in place
        self::assertSame('Les remises sont plafonnées à 10 % hors VIP.', $toUpdate->getLabel());

        // supersedes: old archived, new created
        self::assertSame(MemoryStore::STATUS_SUPERSEDED, $toSupersede->getMetadata()['status']);
        self::assertNotNull($this->entityManager->getRepository(Node::class)->findOneBy(['type' => NodeType::Memory, 'label' => 'Les sessions expirent après 2 heures.']));

        // retracts: target archived
        self::assertSame(MemoryStore::STATUS_RETRACTED, $toRetract->getMetadata()['status']);
    }

    /**
     * @return array{extracted: int, dropped_low_score: int, covered: int, already_proposed: int, proposed: int, auto_applied: int, truncated: bool}
     */
    private function learn(string $text): array
    {
        return self::getContainer()->get(Learner::class)->learn(SourceKind::Conversation, 'test', $text, $this->project);
    }

    private function givenMemory(string $text): Node
    {
        $memory = self::getContainer()->get(MemoryStore::class)->add($text, MemoryType::Convention, 'manual');
        $memory->addProject($this->project);
        $this->entityManager->flush();

        return $memory;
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
    private function candidate(string $lesson, int $score = 7, string $type = 'convention', array $files = [], array $adr = []): array
    {
        return $this->candidateAxes($lesson, $score, $score, $score, $score, $type, $files, $adr);
    }

    /**
     * @param list<string>          $files
     * @param array<string, string> $adr
     *
     * @return array<string, mixed>
     */
    private function candidateAxes(string $lesson, int $durability, int $reuse, int $projectFit, int $risk, string $type = 'convention', array $files = [], array $adr = []): array
    {
        return [
            'lesson' => $lesson,
            'evidence' => 'cité dans la source',
            'type' => $type,
            'durability' => $durability,
            'reuse' => $reuse,
            'project_fit' => $projectFit,
            'risk' => $risk,
            'files' => $files,
            'rules' => [],
            'adr' => $adr + ['context' => '', 'decision' => '', 'alternatives' => '', 'consequences' => ''],
        ];
    }
}
