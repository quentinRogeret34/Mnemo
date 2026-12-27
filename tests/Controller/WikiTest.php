<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class WikiTest extends WebTestCase
{
    use DatabaseTestTrait;

    public function testEveryHelpLinkPointsToAWikiSection(): void
    {
        $client = self::createClient();
        $this->emptyDatabase();

        $crawler = $client->request('GET', '/wiki');
        self::assertResponseIsSuccessful();
        $sections = $crawler->filter('.wiki__section')->each(static fn ($section): string => $section->attr('id'));

        foreach (['/', '/dashboard', '/memories', '/memories/graph', '/proposals', '/activity', '/settings/keys', '/settings/llm'] as $url) {
            $help = $client->request('GET', $url)->filter('.header__actions a[href^="/wiki#"]');
            self::assertCount(1, $help, $url);
            self::assertContains(substr($help->attr('href'), 6), $sections, $url);
        }
    }
}
