<?php

namespace App\Tests\Garden;

use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\ProposalKind;
use App\Garden\DuplicateFinder;
use App\Message\GardenProject;
use App\Message\RunAutoGardening;
use App\MessageHandler\GardenProjectHandler;
use App\MessageHandler\RunAutoGardeningHandler;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class GardenTest extends KernelTestCase
{
    use DatabaseTestTrait;
    use LlmTestTrait;

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
    }

    public function testDuplicatesAreProposedOnceAndOnlyForListedMemories(): void
    {
        $ids = array_map(fn (string $text): int => (int) $this->givenMemory($text, $this->project)->getId(), ['Les remises sont plafonnées à 10 %.', 'Remise maximale : 10 %.', 'Les remises peuvent atteindre 30 %.']);
        $this->scriptLlm(static fn (): array => ['pairs' => [
            ['a_id' => $ids[1], 'b_id' => $ids[0], 'kind' => 'duplicate', 'reason' => 'Même plafond.'],
            ['a_id' => $ids[0], 'b_id' => $ids[2], 'kind' => 'contradiction', 'reason' => '10 % contre 30 %.'],
            ['a_id' => $ids[0], 'b_id' => 999, 'kind' => 'duplicate', 'reason' => 'Inventé.'],
        ]]);

        $finder = self::getContainer()->get(DuplicateFinder::class);
        self::assertSame(['compared' => 3, 'proposed' => 2, 'already_proposed' => 0], $finder->find($this->project));

        $command = new CommandTester((new Application(self::$kernel))->find('app:garden'));
        $command->execute(['project' => 'demo']);
        self::assertStringContainsString('3 memories compared: 0 new proposals, 2 already proposed.', $command->getDisplay());
        self::assertSame(1, $this->entityManager->getRepository(Proposal::class)->count(['kind' => ProposalKind::Contradiction]));
    }

    public function testOneMemoryIsComparedWithNothing(): void
    {
        $this->givenMemory('Seule.', $this->project);
        $this->forbidLlm();

        self::assertSame(['compared' => 1, 'proposed' => 0, 'already_proposed' => 0], self::getContainer()->get(DuplicateFinder::class)->find($this->project));
    }

    public function testTheScheduleOnlyCoversActiveProjectsThatAskForIt(): void
    {
        $this->project->setAutoGarden(true);
        $this->givenProject('opt-out', 'Opt-out', '/repos/opt-out');
        $archived = $this->givenProject('old', 'Old', '/repos/old');
        $archived->setAutoGarden(true);
        $archived->archive();
        $this->entityManager->flush();

        self::getContainer()->get(RunAutoGardeningHandler::class)(new RunAutoGardening());

        self::assertEquals([new GardenProject((int) $this->project->getId())], array_map(static fn ($envelope): object => $envelope->getMessage(), self::getContainer()->get('messenger.transport.async')->getSent()));
    }

    public function testGardeningProposesDuplicatesOnceEnoughHasChanged(): void
    {
        $this->project->setAutoGarden(true);
        $this->entityManager->flush();
        $first = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);
        $second = $this->givenMemory('Remise maximale : 10 %.', $this->project);
        $this->scriptLlm(static fn (): array => ['pairs' => [['a_id' => $first->getId(), 'b_id' => $second->getId(), 'kind' => 'duplicate', 'reason' => 'Même plafond.']]]);
        $handler = self::getContainer()->get(GardenProjectHandler::class);

        $handler(new GardenProject((int) $this->project->getId()));
        self::assertNotNull($this->entityManager->find(Project::class, $this->project->getId())?->getLastAutoGardenAt());
        self::assertSame(1, $this->entityManager->getRepository(Proposal::class)->count(['kind' => ProposalKind::Duplicate]));

        $calls = \count($this->llmCalls);
        $handler(new GardenProject((int) $this->project->getId()));
        self::assertCount($calls, $this->llmCalls, 'Nothing changed: the LLM is not asked again.');
    }
}
