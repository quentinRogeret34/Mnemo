<?php

namespace App\Tests\Mcp;

use App\Entity\ApiKey;
use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Enum\UserStatus;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class McpServerTest extends WebTestCase
{
    use DatabaseTestTrait;
    use LlmTestTrait;

    private KernelBrowser $client;
    private string $sessionId;
    private int $requestId = 0;
    private ?string $token = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->emptyDatabase();
        $this->givenProject();

        $this->client->request('POST', '/mcp', server: $this->headers(), content: json_encode(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'phpunit', 'version' => '1']]], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $this->sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->client->request('POST', '/mcp', server: $this->headers(), content: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], \JSON_THROW_ON_ERROR));
    }

    public function testExposesOnlyTheMemoryTools(): void
    {
        self::assertEqualsCanonicalizing(
            ['list_projects', 'search', 'list_memories', 'get_memory', 'file_context', 'memory_block', 'add_memory', 'update_memory', 'delete_memory', 'learn'],
            array_column($this->rpc('tools/list')['tools'], 'name'),
        );
    }

    public function testAddMemoryKeepsItsFilesAndDoesNotDuplicate(): void
    {
        $first = $this->tool('add_memory', ['text' => 'Les remises passent par catalog.ts.', 'type' => 'convention', 'projects' => ['demo'], 'files' => ['src/domain/catalog.ts'], 'agent' => 'claude-code', 'session' => 's1']);
        self::assertSame('ADD', $first['event']);
        self::assertSame(['mcp', 'claude-code', 's1'], [$first['memory']['source'], $first['memory']['agent'], $first['memory']['session']]);

        $second = $this->tool('add_memory', ['text' => 'les remises passent par CATALOG.ts.', 'projects' => ['demo'], 'files' => ['src/cart.ts']]);
        self::assertSame(['NONE', $first['id']], [$second['event'], $second['id']]);
        self::assertSame(['src/cart.ts', 'src/domain/catalog.ts'], $second['memory']['files']);

        self::assertSame(['Les remises passent par catalog.ts.'], array_column($this->tool('file_context', ['project' => 'demo', 'path' => 'src/domain/catalog.ts'])['memories'], 'text'));
        self::assertSame([], $this->tool('file_context', ['project' => 'demo', 'path' => 'src/main.ts'])['memories']);
    }

    public function testAnAgentNamesItsProjectByItsRemote(): void
    {
        $remote = 'git@github.com:acme/shop.git';
        self::assertSame([], $this->tool('search', ['query' => 'remises', 'project' => $remote])['results']);
        $added = $this->tool('add_memory', ['text' => 'Les remises se cumulent.', 'projects' => [$remote, 'https://github.com/acme/shop']]);
        self::assertSame(['shop'], $added['memory']['projects']);
        self::assertSame('github.com/acme/shop', array_column($this->tool('list_projects', []), 'repository', 'slug')['shop']);
        self::assertSame('shop', $this->tool('file_context', ['project' => $remote, 'path' => 'src/main.ts'])['project']);
    }

    public function testAMemoryIsReadChangedAndWithdrawn(): void
    {
        $id = $this->tool('add_memory', ['text' => 'Le cache dure 10 minutes.', 'projects' => ['demo'], 'agent' => 'codex'])['id'];

        $changed = $this->tool('update_memory', ['id' => $id, 'text' => 'Le cache dure 5 minutes.', 'files' => ['src/Cache.php']]);
        self::assertSame(['Le cache dure 5 minutes.', 'fact', ['src/Cache.php']], [$changed['text'], $changed['type'], $changed['files']]);
        self::assertSame(['ADD', 'UPDATE'], array_column($this->tool('get_memory', ['id' => $id])['history'], 'event'));
        self::assertSame([$id], array_column($this->tool('list_memories', ['project' => 'demo', 'agent' => 'codex', 'file' => 'src/Cache.php'])['memories'], 'id'));

        self::assertSame('DELETE', $this->tool('delete_memory', ['id' => $id])['event']);
        self::assertSame([], $this->tool('search', ['query' => 'cache minutes', 'project' => 'demo'])['results']);
        self::assertSame(0, $this->tool('list_memories', ['project' => 'demo'])['total']);
        self::assertSame([$id], array_column($this->tool('list_memories', ['project' => 'demo', 'archived' => true])['memories'], 'id'));
    }

    public function testAnUnknownProjectIsAcceptedAndCreatedByItsFirstMemory(): void
    {
        self::assertSame([], $this->tool('search', ['query' => 'remises', 'project' => 'unseen'])['results']);
        self::assertSame([], $this->tool('file_context', ['project' => 'unseen', 'path' => 'x'])['memories']);
        self::assertSame(['demo'], array_column($this->tool('list_projects', []), 'slug'), 'Reading creates nothing.');

        self::assertSame(['unseen'], $this->tool('add_memory', ['text' => 'Première mémoire.', 'projects' => ['unseen']])['memory']['projects']);
        self::assertEqualsCanonicalizing([['demo', 0], ['unseen', 1]], array_map(static fn (array $project): array => [$project['slug'], $project['memories']], $this->tool('list_projects', [])));
    }

    public function testToolCallsAreRecordedAndShownOnTheActivityPage(): void
    {
        $this->tool('add_memory', ['text' => 'Les remises passent par catalog.ts.', 'projects' => ['demo'], 'files' => ['src/domain/catalog.ts']]);
        $this->tool('search', ['query' => 'remises', 'project' => 'demo']);
        $this->tool('file_context', ['project' => 'demo', 'path' => 'src/domain/catalog.ts']);

        $calls = $this->entityManager->getConnection()->fetchAllAssociative('SELECT tool, project, query, memories, failed, client FROM agent_call ORDER BY id');
        self::assertSame(['add_memory', 'search', 'file_context'], array_column($calls, 'tool'));
        self::assertSame(['tool' => 'search', 'project' => 'demo', 'query' => 'remises', 'memories' => 1, 'failed' => false, 'client' => 'phpunit'], $calls[1]);
        self::assertSame(1, $calls[2]['memories']);

        self::assertCount(3, $this->client->request('GET', '/activity?project=demo')->filter('.content tbody tr'));
        self::assertResponseIsSuccessful();
    }

    public function testAKeyLimitedToAProjectCannotReachTheOthers(): void
    {
        $this->givenMemory('Le catalogue est dans demo.', $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']));
        $other = $this->givenProject('other', 'Other project', '/repos/other');
        [$key, $this->token] = ApiKey::generate('laptop');
        $key->addProject($other);
        $this->entityManager->persist($key);
        $this->entityManager->flush();

        self::assertSame(['other'], array_column($this->tool('list_projects', []), 'slug'));
        self::assertSame([], $this->tool('search', ['query' => 'catalogue'])['results']);
        self::assertSame([], $this->tool('search', ['query' => 'catalogue', 'project' => 'demo'])['results']);
        foreach ([['text' => 'Sans projet.'], ['text' => 'Ailleurs.', 'projects' => ['demo']], ['text' => 'Inconnu.', 'projects' => ['unseen']]] as $arguments) {
            self::assertTrue($this->rpc('tools/call', ['name' => 'add_memory', 'arguments' => $arguments])['isError'], $arguments['text']);
        }
        self::assertSame('ADD', $this->tool('add_memory', ['text' => 'Dans le périmètre.', 'projects' => ['other']])['event']);
        self::assertSame($key->getId(), $this->entityManager->getConnection()->fetchOne('SELECT api_key_id FROM agent_call ORDER BY id DESC LIMIT 1'));
    }

    public function testAMemoryOfAProjectOutOfReachIsNotTakenOver(): void
    {
        $this->givenProject('other', 'Other project', '/repos/other');
        $hidden = $this->tool('add_memory', ['text' => 'Le tarif B2B reste confidentiel.', 'projects' => ['other']]);

        [$key, $this->token] = ApiKey::generate('laptop');
        $key->addProject($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']));
        $this->entityManager->persist($key);
        $this->entityManager->flush();

        $added = $this->tool('add_memory', ['text' => 'Le tarif B2B reste confidentiel.', 'projects' => ['demo']]);
        self::assertSame('ADD', $added['event']);
        self::assertNotSame($hidden['id'], $added['id']);
        self::assertTrue($this->rpc('tools/call', ['name' => 'get_memory', 'arguments' => ['id' => $hidden['id']]])['isError']);
        self::assertTrue($this->rpc('tools/call', ['name' => 'delete_memory', 'arguments' => ['id' => $hidden['id']]])['isError']);
        self::assertSame(['other'], $this->entityManager->getConnection()->fetchFirstColumn('SELECT p.slug FROM memory_project mp JOIN project p ON p.id = mp.project_id WHERE mp.memory_id = ?', [$hidden['id']]));
    }

    public function testAPrivateMemoryIsOnlyRecalledForItsOwner(): void
    {
        $tokens = [];
        foreach (['alice', 'bob'] as $name) {
            $user = new User($name.'@example.com', ucfirst($name), 'github', $name);
            $user->setStatus(UserStatus::Active);
            $user->setSuperAdmin('alice' === $name);
            [$key, $tokens[$name]] = ApiKey::generate($name);
            $key->setOwner($user);
            $this->entityManager->persist($user);
            $this->entityManager->persist($key);
        }
        $this->entityManager->flush();
        $group = new UserGroup('Tous');
        $group->setUsers($this->entityManager->getRepository(User::class)->findAll());
        $group->setProjects($this->entityManager->getRepository(Project::class)->findAll());
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $this->token = $tokens['alice'];
        $this->tool('add_memory', ['text' => 'Alice veut des réponses courtes.', 'type' => 'preference', 'visibility' => 'private']);
        self::assertCount(1, $this->tool('search', ['query' => 'réponses courtes'])['results']);

        $this->token = $tokens['bob'];
        self::assertCount(0, $this->tool('search', ['query' => 'réponses courtes'])['results']);
        self::assertSame('ADD', $this->tool('add_memory', ['text' => 'Alice veut des réponses courtes.', 'projects' => ['demo']])['event']);
        self::assertTrue($this->rpc('tools/call', ['name' => 'add_memory', 'arguments' => ['text' => 'Pour un groupe inconnu.', 'projects' => ['demo'], 'visibility' => 'group', 'group' => 'Inconnu']])['isError']);
    }

    public function testLearnStoresWhatIsNewInTheNamedProject(): void
    {
        $this->client->disableReboot();
        $this->scriptLlm(static fn (): array => ['candidates' => [[
            'lesson' => 'Les remises passent toujours par catalog.ts.', 'evidence' => 'vu dans la session', 'type' => 'convention', 'personal' => false,
            'durability' => 8, 'reuse' => 8, 'project_fit' => 8, 'risk' => 6, 'files' => ['src/domain/catalog.ts'],
            'adr' => ['context' => '', 'decision' => '', 'alternatives' => '', 'consequences' => ''],
        ]]]);

        $result = $this->tool('learn', ['text' => 'transcript', 'kind' => 'conversation', 'label' => 'session 1', 'project' => 'unseen', 'agent' => 'codex', 'session' => 's9']);

        self::assertSame([1, 0], [$result['auto_applied'], $result['proposed']]);
        self::assertStringEndsWith('/proposals?project=unseen', $result['review_url']);
        self::assertEquals(['kind' => 'conversation', 'label' => 'session 1', 'agent' => 'codex', 'session' => 's9'], $this->entityManager->getRepository(Proposal::class)->findOneBy([])->getPayload()['source']);
        $memory = $this->entityManager->getRepository(Memory::class)->findOneBy([]);
        self::assertSame(['learn', 'codex', 's9'], [$memory->getSource(), $memory->getAgent(), $memory->getSession()]);
    }

    public function testToolErrorsAreReportedToTheAgent(): void
    {
        $result = $this->rpc('tools/call', ['name' => 'get_memory', 'arguments' => ['id' => 404]]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Memory 404 not found.', $result['content'][0]['text']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        self::assertFalse($result['isError'] ?? false, $result['content'][0]['text'] ?? '');

        return json_decode($result['content'][0]['text'], true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = []): array
    {
        $this->client->request('POST', '/mcp', server: $this->headers() + ['HTTP_MCP_SESSION_ID' => $this->sessionId, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'], content: json_encode(['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => $method, 'params' => (object) $params], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['result'];
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'] + (null === $this->token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
    }
}
