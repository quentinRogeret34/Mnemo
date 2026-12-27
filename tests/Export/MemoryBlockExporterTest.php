<?php

namespace App\Tests\Export;

use App\Entity\Project;
use App\Entity\User;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use App\Export\MemoryBlockExporter;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class MemoryBlockExporterTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
        $this->givenMemory('Controllers stay thin.', $this->project);
        $this->givenMemory('Store everything in Postgres', $this->project, MemoryType::Decision)->setDecisionRecord(['decision' => 'Postgres with pgvector.']);
        $this->givenMemory('Old convention, retracted.', $this->project)->retract();
        $this->givenMemory('A plain fact, not exported.', $this->project, MemoryType::Fact);
        $this->givenMemory('Answer in French.', $this->project, MemoryType::Preference);
        $alice = new User('alice@example.com', 'Alice', 'github', 'alice');
        $this->entityManager->persist($alice);
        $this->givenMemory('Convention of one person.', $this->project)->share(MemoryVisibility::Personal, $alice, null);
        $this->entityManager->flush();
    }

    public function testTheBlockOfAFileHoldsOnlyWhatTheTeamShares(): void
    {
        $exporter = self::getContainer()->get(MemoryBlockExporter::class);
        $block = $exporter->render($this->project);

        self::assertStringStartsWith(MemoryBlockExporter::OPEN."\n## Mémoire projet", $block);
        self::assertStringEndsWith(MemoryBlockExporter::CLOSE."\n", $block);
        self::assertStringContainsString("### Conventions\n\n- Controllers stay thin.\n", $block);
        self::assertStringContainsString('- Store everything in Postgres : Postgres with pgvector.', $block);
        foreach (['retracted', 'plain fact', 'Answer in French', 'one person'] as $absent) {
            self::assertStringNotContainsString($absent, $block);
        }
        self::assertStringContainsString("### Préférences\n\n- Answer in French.\n", $exporter->render($this->project, markers: false));
    }

    public function testCommandWritesTheBlockAndKeepsTheRestOfTheFile(): void
    {
        $dir = sys_get_temp_dir().'/memory-block-'.bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->dumpFile($dir.'/CLAUDE.md', "# Instructions\n\nRun the tests.\n\n".MemoryBlockExporter::OPEN."\nold block\n".MemoryBlockExporter::CLOSE."\n\n## After\n\nKept.\n");
        $command = new CommandTester((new Application(self::$kernel))->find('app:export:memory-block'));

        try {
            $command->execute(['project' => 'demo', '--write' => [$dir.'/CLAUDE.md', $dir.'/AGENTS.md']]);
            $claude = (string) file_get_contents($dir.'/CLAUDE.md');
            $agents = (string) file_get_contents($dir.'/AGENTS.md');
            $command->execute(['project' => 'demo', '--write' => [$dir.'/CLAUDE.md']]);
        } finally {
            $filesystem->remove($dir);
        }

        self::assertStringStartsWith("# Instructions\n\nRun the tests.\n\n".MemoryBlockExporter::OPEN, $claude);
        self::assertStringEndsWith(MemoryBlockExporter::CLOSE."\n\n## After\n\nKept.\n", $claude);
        self::assertStringNotContainsString('old block', $claude);
        self::assertSame(1, substr_count($claude, MemoryBlockExporter::OPEN));
        self::assertStringStartsWith(MemoryBlockExporter::OPEN, $agents);
        self::assertStringContainsString('CLAUDE.md: unchanged', $command->getDisplay());
    }
}
