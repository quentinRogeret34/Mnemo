<?php

namespace App\Tests\Controller;

use App\Entity\Proposal;
use App\Enum\MemoryType;
use App\Enum\ProposalKind;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class DashboardTest extends WebTestCase
{
    use DatabaseTestTrait;

    public function testFiguresAreThoseOfThePeriodAndOfTheProject(): void
    {
        $client = self::createClient();
        $this->emptyDatabase();
        $demo = $this->givenProject();
        $this->givenMemory('Les prix sont en centimes.', $demo);
        $this->givenMemory('Le catalogue vient de Postgres.', $demo, MemoryType::Fact);
        $this->givenMemory('Ailleurs.', $this->givenProject('other', 'Other', '/repos/other'), MemoryType::Fact);
        $this->entityManager->persist(new Proposal($demo, ProposalKind::Duplicate, ['a_id' => 1, 'a_text' => 'a', 'b_id' => 2, 'b_text' => 'b', 'reason' => '']));
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("INSERT INTO agent_call (created_at, tool, project, memories, failed, duration_ms) SELECT NOW() - make_interval(hours => i), 'search', 'demo', 2, i = 1, 5 FROM generate_series(1, 3) AS i");
        $connection->executeStatement("INSERT INTO agent_call (created_at, tool, project, memories, failed, duration_ms) SELECT NOW() - make_interval(days => 8, hours => i), 'search', 'demo', 1, false, 5 FROM generate_series(1, 2) AS i");

        $figures = static fn (Crawler $crawler): array => $crawler->filter('.figure__value')->each(static fn (Crawler $value): string => $value->text());

        $crawler = $client->request('GET', '/dashboard?project=demo&period=7d');
        self::assertResponseIsSuccessful();
        self::assertSame(['2', '6', '3', '1'], $figures($crawler));
        self::assertStringContainsString('2', $crawler->filter('.figure')->eq(1)->filter('.figure__note')->text());
        self::assertSame(['Convention 1', 'Fait 1'], $crawler->filter('.bars li')->each(static fn (Crawler $row): string => $row->text()));
        self::assertSame(['Le catalogue vient de Postgres.', 'Les prix sont en centimes.'], $crawler->filter('.memory-row__text')->each(static fn (Crawler $text): string => $text->text()));

        $series = json_decode((string) $crawler->filter('[data-controller="chart"]')->attr('data-chart-series-value'), true);
        self::assertSame([6, 2], array_map(static fn (array $serie): int => (int) array_sum(array_column($serie['points'], 'value')), $series));

        self::assertSame(['3', '8', '5', '1'], $figures($client->request('GET', '/dashboard?period=30d')));
        self::assertSame(['1', '0', '0', '0'], $figures($client->request('GET', '/dashboard?project=other')));
    }
}
