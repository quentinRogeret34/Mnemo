<?php

namespace App\Tests\Search;

use App\Entity\Project;
use App\Llm\LlmSettings;
use App\Memory\MemoryFilter;
use App\Message\IndexMemory;
use App\MessageHandler\IndexMemoryHandler;
use App\Search\Embedder;
use App\Search\HybridSearch;
use App\Search\MemoryIndexer;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class HybridSearchTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
    }

    public function testWithoutEmbeddingsTheSearchStaysOnKeywords(): void
    {
        $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);

        $found = self::getContainer()->get(HybridSearch::class)->search('remises', new MemoryFilter($this->project), 10);
        self::assertSame(HybridSearch::KEYWORD, $found['mode']);
        self::assertCount(1, $found['results']);
    }

    public function testIndexedMemoriesAreFoundByMeaningAndReindexedOnlyWhenTheyChange(): void
    {
        // Two axes stand in for meaning: pricing words and deployment words.
        $embedder = new class(self::getContainer()->get(LlmSettings::class)) extends Embedder {
            public int $calls = 0;

            public function isAvailable(): bool
            {
                return true;
            }

            public function model(?Project $project = null): string
            {
                return 'test/axes';
            }

            public function embed(string $text, ?Project $project = null): array
            {
                ++$this->calls;
                $count = static fn (string $pattern): float => (float) preg_match_all($pattern, mb_strtolower($text));

                return [$count('/remise|rabais|réduction|prix/u') + 0.01, $count('/déploi|production|serveur/u') + 0.01];
            }
        };
        self::getContainer()->set(Embedder::class, $embedder);

        $pricing = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);
        $deploy = $this->givenMemory('Le déploiement en production passe par la CI.', $this->project);
        $queued = array_map(static fn ($envelope): object => $envelope->getMessage(), self::getContainer()->get('messenger.transport.async')->getSent());
        self::assertEquals([new IndexMemory((int) $pricing->getId()), new IndexMemory((int) $deploy->getId())], $queued);

        foreach ([$pricing, $deploy] as $memory) {
            self::getContainer()->get(IndexMemoryHandler::class)(new IndexMemory((int) $memory->getId()));
        }
        self::assertSame(2, $embedder->calls);
        self::assertSame(['indexed' => 0, 'unchanged' => 2], self::getContainer()->get(MemoryIndexer::class)->indexAll($this->project));
        self::assertSame(2, $embedder->calls);

        $search = self::getContainer()->get(HybridSearch::class);
        $filter = new MemoryFilter($this->entityManager->find(Project::class, $this->project->getId()));
        $found = $search->search('rabais', $filter, 10);
        self::assertSame(HybridSearch::HYBRID, $found['mode']);
        self::assertSame($pricing->getId(), $found['results'][0]['id']);
        self::assertSame($deploy->getId(), $search->related('Mise en production du serveur', $filter, 1)[0]['id']);
        self::assertSame([], $search->related('Mise en production du serveur', new MemoryFilter($filter->project, agent: 'codex'), 1));
    }
}
