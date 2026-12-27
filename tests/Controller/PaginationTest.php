<?php

namespace App\Tests\Controller;

use App\Entity\Memory;
use App\Enum\MemoryType;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PaginationTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->emptyDatabase();
    }

    public function testMemoriesAreSplitInPagesThatKeepTheFilters(): void
    {
        $project = $this->givenProject();
        for ($i = 1; $i <= 55; ++$i) {
            $memory = new Memory(\sprintf('Convention numéro %02d.', $i), MemoryType::Convention, 'manual');
            $memory->addProject($project);
            $this->entityManager->persist($memory);
        }
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/memories?project=demo&type=convention');
        self::assertResponseIsSuccessful();
        self::assertCount(50, $crawler->filter('.content .memory-row'));
        self::assertStringContainsString('55', $crawler->filter('.page-head__count')->text());
        self::assertStringContainsString('Page 1 sur 2', $crawler->filter('.pager__status')->text());
        self::assertCount(0, $crawler->filter('.pager a[rel="prev"]'));

        $crawler = $this->client->click($crawler->filter('.pager a[rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('type=convention', $this->client->getRequest()->getUri());
        self::assertCount(5, $crawler->filter('.content .memory-row'));
        self::assertCount(0, $crawler->filter('.pager a[rel="next"]'));

        $crawler = $this->client->request('GET', '/memories?page=9');
        self::assertCount(0, $crawler->filter('.content .memory-row'));
        self::assertStringEndsWith('page=2', (string) $crawler->filter('.pager a[rel="prev"]')->attr('href'));

        self::assertCount(0, $this->client->request('GET', '/memories?q=num%C3%A9ro+07')->filter('.pager'));
    }

    public function testActivityIsFilteredAndSplitInPages(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO agent_call (created_at, tool, query, memories, failed, duration_ms) SELECT NOW() - make_interval(mins => i), CASE WHEN i % 10 = 0 THEN 'add_memory' ELSE 'search' END, 'question ' || i, i, i = 7, 5 FROM generate_series(1, 53) AS i",
        );

        $crawler = $this->client->request('GET', '/activity');
        self::assertResponseIsSuccessful();
        self::assertCount(50, $crawler->filter('.content tbody tr'));
        $crawler = $this->client->click($crawler->filter('.pager a[rel="next"]')->link());
        self::assertCount(3, $crawler->filter('.content tbody tr'));
        self::assertSame('53', $crawler->filter('.content tbody tr')->last()->filter('td')->eq(3)->text());

        foreach (['kind=write' => 5, 'kind=read' => 48, 'kind=failed' => 1, 'q=question+53' => 1, 'q=none' => 0] as $filter => $expected) {
            self::assertCount($expected, $this->client->request('GET', '/activity?'.$filter)->filter('.content tbody tr'), $filter);
        }
    }
}
