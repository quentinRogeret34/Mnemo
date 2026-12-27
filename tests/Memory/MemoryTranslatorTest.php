<?php

namespace App\Tests\Memory;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryType;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MemoryTranslatorTest extends KernelTestCase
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

    public function testMemoriesArePutInEnglishOnceAndKeepTheirDateAndTheirOriginal(): void
    {
        $french = $this->givenMemory('Les prix sont en centimes.', $this->project, MemoryType::Decision);
        $french->setDecisionRecord(['decision' => 'Stocker des entiers.', 'context' => 'Arrondis faux.']);
        $english = (int) $this->givenMemory('Controllers stay thin.', $this->project)->getId();
        $archived = $this->givenMemory('Ancienne règle.', $this->project);
        $archived->retract();
        $this->entityManager->flush();
        [$id, $archivedId] = [(int) $french->getId(), (int) $archived->getId()];
        $this->entityManager->getConnection()->executeStatement("UPDATE memory SET updated_at = '2026-01-01'");
        $this->entityManager->clear();

        $this->scriptLlm(static fn (): array => ['memories' => [
            ['id' => $id, 'text' => 'Prices are in cents.', 'decision' => 'Store integers.', 'context' => '', 'alternatives' => 'Invented.', 'consequences' => ''],
            ['id' => $archivedId, 'text' => 'Old rule.', 'decision' => '', 'context' => '', 'alternatives' => '', 'consequences' => ''],
        ]]);
        self::assertStringContainsString('2 memories read, 1 translated.', $this->translate(Command::SUCCESS));

        $memory = $this->entityManager->find(Memory::class, $id);
        self::assertSame('Prices are in cents.', $memory?->getText());
        self::assertEquals(['decision' => 'Store integers.', 'context' => 'Arrondis faux.'], $memory->getDecisionRecord());
        self::assertSame('2026-01-01', $memory->getUpdatedAt()->format('Y-m-d'));
        $change = $memory->getHistory()[1];
        self::assertSame(['TRANSLATE', 'Les prix sont en centimes.'], [$change['event'], $change['previous'] ?? null]);
        self::assertEquals(['decision' => 'Stocker des entiers.', 'context' => 'Arrondis faux.'], $change['record'] ?? null);
        self::assertSame('Controllers stay thin.', $this->entityManager->find(Memory::class, $english)?->getText());
        self::assertSame('Ancienne règle.', $this->entityManager->find(Memory::class, $archivedId)?->getText());

        self::assertStringContainsString('1 memories read, 0 translated.', $this->translate(Command::SUCCESS));
        self::assertStringNotContainsString('centimes', $this->llmCalls[1]['user']);
    }

    public function testAFailedCallLeavesTheMemoriesAsTheyAre(): void
    {
        $id = (int) $this->givenMemory('Les prix sont en centimes.', $this->project)->getId();
        $this->scriptLlm(static fn (): never => throw new \RuntimeException('Timeout'));

        self::assertStringContainsString('1 memories were left as they are', $this->translate(Command::FAILURE));
        self::assertSame('Les prix sont en centimes.', $this->entityManager->find(Memory::class, $id)?->getText());
    }

    private function translate(int $expected): string
    {
        $command = new CommandTester((new Application(self::$kernel))->find('app:translate'));
        self::assertSame($expected, $command->execute(['project' => 'demo']));

        return preg_replace('/\s+/', ' ', $command->getDisplay()) ?? '';
    }
}
