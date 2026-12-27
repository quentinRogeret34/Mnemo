<?php

namespace App\Tests\Controller;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryStatus;
use App\Enum\MemoryType;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class MemoryTest extends WebTestCase
{
    use DatabaseTestTrait;
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
    }

    public function testMemoryCreatedFromAProjectIsAttachedAndListed(): void
    {
        $crawler = $this->client->request('GET', '/memories?project=demo');
        $this->client->submit($crawler->selectButton('Ajouter la mémoire')->form([
            'memory_form[text]' => '  Les remises sont plafonnées à 10 %.  ',
            'memory_form[type]' => 'convention',
        ]));

        self::assertResponseRedirects();
        self::assertSame('Les remises sont plafonnées à 10 %.', $this->client->followRedirect()->filter('#memory-text')->text());

        $memory = $this->entityManager->getRepository(Memory::class)->findOneBy([]);
        self::assertSame(['Demo project'], $memory->getProjects()->map(static fn (Project $project): string => $project->getName())->getValues());
        self::assertSame('manual', $memory->getSource());
        self::assertSame('ADD', $memory->getHistory()[0]['event']);

        self::assertSame(['Les remises sont plafonnées à 10 %.'], $this->listed('/memories?type=convention&q=remises'));
        self::assertSame([], $this->listed('/memories?type=decision'));
    }

    public function testAMemoryIsAttachedToTheProjectChosenInTheForm(): void
    {
        $this->givenProject('other', 'Other project');
        $crawler = $this->client->request('GET', '/memories');
        $this->client->submit($crawler->selectButton('Ajouter la mémoire')->form(['memory_form[text]' => 'Une remise se cumule.', 'memory_form[project]' => 'other']));
        self::assertResponseRedirects();
        self::assertSame(['Une remise se cumule.'], $this->listed('/memories?project=other'));
        self::assertSame([], $this->listed('/memories?project=demo'));
    }

    public function testMemoriesAreFilteredByWhereTheyComeFrom(): void
    {
        $this->givenMemory('Les remises passent par catalog.ts.', $this->project, files: ['src/domain/catalog.ts'], source: 'mcp', agent: 'claude-code', session: 'abc');
        $this->givenMemory('Le projet vise les petites équipes.', $this->project, MemoryType::Fact);
        $this->givenMemory('Sans projet.');

        self::assertCount(3, $this->listed('/memories'));
        self::assertCount(2, $this->listed('/memories?project=demo'));
        foreach (['source=mcp', 'agent=claude-code', 'session=abc', 'file=src/domain/catalog.ts', 'type=convention&project=demo'] as $filter) {
            self::assertSame(['Les remises passent par catalog.ts.'], $this->listed('/memories?'.$filter), $filter);
        }

        $crawler = $this->client->request('GET', '/memories?project=demo&agent=claude-code&session=abc');
        self::assertSame(['claude-code', 'Session abc'], $crawler->filter('.chip:not(.chip--reset)')->each(static fn (Crawler $chip): string => trim(str_replace('Retirer ce filtre', '', $chip->text()))));
        self::assertSame('/memories?project=demo&session=abc', $crawler->filter('.chip')->first()->attr('href'));
        self::assertSame('/memories?project=demo', $crawler->filter('.chip--reset')->attr('href'));
    }

    public function testTheGraphDrawsMemoriesAroundTheirFiles(): void
    {
        $this->givenMemory('Les remises passent par catalog.ts.', $this->project, files: ['src/domain/catalog.ts']);
        $this->givenMemory('Le projet vise les petites équipes.', $this->project, MemoryType::Fact);

        $this->client->request('GET', '/memories/graph?project=demo');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/memories/graph/data?project=demo');
        $graph = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEquals(['code_file' => 'src/domain/catalog.ts', 'project' => 'Demo project'], array_column(array_filter($graph['nodes'], static fn (array $node): bool => 'memory' !== $node['kind']), 'label', 'kind'));
        self::assertCount(2, $graph['edges']);
    }

    public function testEmptyMemoryIsRejectedInTheOpenDialog(): void
    {
        $crawler = $this->client->request('GET', '/memories');
        $this->client->submit($crawler->selectButton('Ajouter la mémoire')->form(['memory_form[text]' => '   ']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#memory-new[open] .form-error', 'Écrire la mémoire.');
    }

    public function testTheEditorChangesTextFilesAndProjectsAndKeepsTheHistory(): void
    {
        $other = $this->givenProject('other', 'Other', '/repos/other');
        $memory = $this->givenMemory('Panier : remises recalculées.', $this->project, MemoryType::Decision);
        $component = $this->createLiveComponent('MemoryEditor', ['memory' => $memory]);

        $component->set('text', 'Le panier recalcule les remises à chaque ajout.');
        $component->set('type', 'fact');
        $component->call('save');
        $component->set('newFile', ' ./src/domain/catalog.ts ');
        $component->call('addFile');
        $component->set('newFile', 'src/main.ts');
        $component->call('addFile');
        $component->call('removeFile', ['path' => 'src/main.ts']);
        $component->call('toggleProject', ['projectId' => $other->getId()]);

        $memory = $this->reload($memory);
        self::assertSame('Le panier recalcule les remises à chaque ajout.', $memory->getText());
        self::assertSame(MemoryType::Fact, $memory->getType());
        self::assertSame(['ADD', 'UPDATE'], array_column($memory->getHistory(), 'event'));
        self::assertSame('Panier : remises recalculées.', $memory->getHistory()[1]['previous'] ?? null);
        self::assertSame(['src/domain/catalog.ts'], $memory->getFiles());
        self::assertCount(2, $memory->getProjects());
    }

    public function testDecisionRecordIsEditedAndShown(): void
    {
        $memory = $this->givenMemory('Panier : remises recalculées.', $this->project, MemoryType::Decision);
        $component = $this->createLiveComponent('MemoryEditor', ['memory' => $memory]);

        $component->set('adr.context', '  Recalcul trop lent sur les gros paniers.  ');
        $component->set('adr.decision', 'Recalcul à chaque ajout, en mémoire.');
        $component->call('save');

        self::assertSame(['context' => 'Recalcul trop lent sur les gros paniers.', 'decision' => 'Recalcul à chaque ajout, en mémoire.'], $this->reload($memory)->getDecisionRecord());
        self::assertSame('Recalcul trop lent sur les gros paniers.', $this->client->request('GET', '/memories/'.$memory->getId())->filter('#adr-context')->text());
    }

    public function testAnArchivedMemoryLeavesTheListAndIsRestored(): void
    {
        $memory = $this->givenMemory('Le cache dure 10 minutes.', $this->project);
        $page = '/memories/'.$memory->getId();

        $this->client->submit($this->client->request('GET', $page)->selectButton('Archiver')->form());
        self::assertSame(MemoryStatus::Retracted, $this->reload($memory)->getStatus());
        self::assertSame([], $this->listed('/memories?project=demo'));
        self::assertSame(['Le cache dure 10 minutes.'], $this->listed('/memories?project=demo&archived=1'));

        $crawler = $this->client->request('GET', $page);
        self::assertCount(0, $crawler->selectButton('Archiver'));
        $this->client->submit($crawler->selectButton('Restaurer')->form());
        self::assertTrue($this->reload($memory)->isActive());
        self::assertSame(['ADD', 'RETRACTED', 'RESTORED'], array_column($this->reload($memory)->getHistory(), 'event'));
    }

    public function testDeletionRequiresItsTokenAndIsFinal(): void
    {
        $id = $this->givenMemory('Le cache dure 10 minutes.', $this->project)->getId();

        $this->client->request('POST', "/memories/$id/delete", ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->submit($this->client->request('GET', "/memories/$id")->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/memories');
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Memory::class, $id));
    }

    /**
     * @return list<string>
     */
    private function listed(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter('.content .memory-row__text')->each(static fn (Crawler $text): string => $text->text());
    }
}
