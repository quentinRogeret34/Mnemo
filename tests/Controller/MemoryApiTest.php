<?php

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\Memory;
use App\Entity\Project;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MemoryApiTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;
    private ?string $token = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->emptyDatabase();
    }

    public function testAMemoryIsAddedReadChangedAndWithdrawn(): void
    {
        $added = $this->call('POST', '/api/memories', ['text' => 'Les remises passent par catalog.ts.', 'type' => 'convention', 'project' => 'shop', 'files' => ['src/catalog.ts'], 'agent' => 'codex', 'session' => 's1'], 201);
        self::assertSame(['active', ['shop'], ['src/catalog.ts'], 'api', 'codex', 's1'], [$added['status'], $added['projects'], $added['files'], $added['source'], $added['agent'], $added['session']]);
        self::assertStringEndsWith('/memories/'.$added['id'], $added['url']);
        self::assertSame(1, $this->entityManager->getRepository(Project::class)->count(['slug' => 'shop']), 'An unknown project is accepted.');

        $again = $this->call('POST', '/api/memories', ['text' => 'les remises passent par CATALOG.ts.', 'project' => 'shop', 'files' => ['src/cart.ts']]);
        self::assertSame([$added['id'], ['src/cart.ts', 'src/catalog.ts']], [$again['id'], $again['files']]);

        $url = '/api/memories/'.$added['id'];
        $changed = $this->call('PATCH', $url, ['text' => 'Les remises passent par pricing.ts.', 'files' => ['src/pricing.ts']]);
        self::assertSame(['Les remises passent par pricing.ts.', 'convention', ['src/pricing.ts']], [$changed['text'], $changed['type'], $changed['files']]);

        $history = $this->call('GET', $url.'/history')['history'];
        self::assertSame(['ADD', 'UPDATE'], array_column($history, 'event'));
        self::assertSame('Les remises passent par catalog.ts.', $history[1]['previous']);

        $this->call('DELETE', $url, status: 204);
        self::assertSame('retracted', $this->call('GET', $url)['status']);
        self::assertSame([], $this->call('GET', '/api/memories?project=shop')['memories']);
        self::assertSame([$added['id']], array_column($this->call('GET', '/api/memories?project=shop&archived=1')['memories'], 'id'));
        self::assertSame([], $this->call('POST', '/api/search', ['query' => 'remises pricing', 'project' => 'shop'])['results']);
    }

    public function testMemoriesAreFilteredAndPaged(): void
    {
        $project = $this->givenProject();
        $this->givenMemory('Le cache dure 10 minutes.', $project, files: ['src/Cache.php'], agent: 'codex', session: 's1');
        $this->givenMemory('Le panier expire après une heure.', $project, agent: 'claude-code', session: 's2');
        $this->givenMemory('Sans projet.');

        self::assertSame(3, $this->call('GET', '/api/memories')['total']);
        foreach (['agent=codex', 'session=s1', 'file=src/Cache.php', 'q=cache'] as $filter) {
            self::assertSame(['Le cache dure 10 minutes.'], array_column($this->call('GET', '/api/memories?project=demo&'.$filter)['memories'], 'text'), $filter);
        }
        $page = $this->call('GET', '/api/memories?limit=1&offset=1');
        self::assertSame([1, 3], [\count($page['memories']), $page['total']]);

        $found = $this->call('POST', '/api/search', ['query' => 'panier heure', 'project' => 'demo', 'agent' => 'claude-code']);
        self::assertSame(['Le panier expire après une heure.'], array_column($found['results'], 'text'));
        self::assertSame([], $this->call('POST', '/api/search', ['query' => 'panier heure', 'project' => 'demo', 'agent' => 'codex'])['results']);
    }

    public function testReadingAnUnknownProjectIsEmptyAndCreatesNothing(): void
    {
        $this->givenMemory('Sans projet.');

        self::assertSame(['memories' => [], 'total' => 0], $this->call('GET', '/api/memories?project=unknown'));
        self::assertSame([], $this->call('POST', '/api/search', ['query' => 'projet', 'project' => 'unknown'])['results']);
        self::assertSame(0, $this->entityManager->getRepository(Project::class)->count([]));
    }

    public function testInvalidRequestsAreRefused(): void
    {
        $this->call('POST', '/api/memories', ['text' => '   ', 'project' => 'shop'], 422);
        $this->call('POST', '/api/memories', ['text' => str_repeat('a', Memory::MAX_LENGTH + 1), 'project' => 'shop'], 422);
        $this->call('POST', '/api/memories', ['text' => 'Texte.', 'type' => 'unknown'], 422);
        $this->call('GET', '/api/memories/404', status: 404);
        self::assertSame(0, $this->entityManager->getRepository(Memory::class)->count([]));
    }

    public function testAKeyLimitedToAProjectReachesNoOther(): void
    {
        $hidden = $this->givenMemory('Le tarif B2B reste confidentiel.', $this->givenProject());
        $shared = $this->givenMemory('Partagée.', $this->givenProject('shop', 'Shop', '/repos/shop'));
        $shared->addProject($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']) ?? throw new \LogicException());
        [$key, $this->token] = ApiKey::generate('laptop');
        $key->addProject($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'shop']) ?? throw new \LogicException());
        $this->entityManager->persist($key);
        $this->entityManager->flush();

        self::assertSame(['Partagée.'], array_column($this->call('GET', '/api/memories')['memories'], 'text'));
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->call($method, '/api/memories/'.$hidden->getId(), 'PATCH' === $method ? ['text' => 'Pris.'] : [], 404);
        }
        $this->call('DELETE', '/api/memories/'.$shared->getId(), status: 409);
        foreach ([['project' => 'demo'], ['project' => 'unknown'], []] as $target) {
            $this->call('POST', '/api/memories', ['text' => 'Hors périmètre.'] + $target, 422);
        }
        self::assertSame(['shop'], $this->call('POST', '/api/memories', ['text' => 'Dans le périmètre.', 'project' => 'shop'], 201)['projects']);
        self::assertSame(2, $this->entityManager->getRepository(Project::class)->count([]));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $url, array $body = [], int $status = 200): array
    {
        $headers = null === $this->token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
        [] === $body ? $this->client->request($method, $url, server: $headers) : $this->client->jsonRequest($method, $url, $body, $headers);
        self::assertResponseStatusCodeSame($status, $method.' '.$url);
        $content = (string) $this->client->getResponse()->getContent();

        return $status < 300 && '' !== $content ? json_decode($content, true, flags: \JSON_THROW_ON_ERROR) : [];
    }
}
