<?php

namespace App\Tests\Controller;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ClientHookControllerTest extends WebTestCase
{
    use DatabaseTestTrait;
    use LlmTestTrait;

    private KernelBrowser $client;
    private Memory $memory;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->emptyDatabase();
        $this->memory = $this->givenMemory('Les remises passent par catalog.ts.', $this->givenProject(), files: ['src/domain/catalog.ts']);
    }

    public function testSessionContextIsTheProjectMemoryWithoutMarkers(): void
    {
        $context = $this->get('/api/context?cwd=/repos/demo');

        self::assertSame(['demo', false, 1], [$context['project'], $context['created'], $context['memories']]);
        self::assertStringContainsString('Les remises passent par catalog.ts.', $context['context']);
        self::assertStringNotContainsString('<!--', $context['context']);
        self::assertSame(['project' => null, 'created' => false, 'memories' => 0, 'context' => ''], $this->get('/api/context'));
    }

    public function testAnUnknownProjectIsCreatedFromItsRepositoryElseItsDirectory(): void
    {
        $created = $this->get('/api/context?cwd=/home/dev/shop&repository=GitHub.com/Acme/Shop.git');
        self::assertSame(['shop', true, 0], [$created['project'], $created['created'], $created['memories']]);
        $shop = $this->project('shop');
        self::assertSame(['github.com/acme/shop', '/home/dev/shop'], [$shop?->getRepository(), $shop?->getRepositoryPath()]);

        $again = $this->get('/api/context?cwd=/workspace&repository=github.com/acme/shop');
        self::assertSame(['shop', false], [$again['project'], $again['created']]);
        self::assertSame('acme-fork-shop', $this->get('/api/context?cwd=/workspace&repository=github.com/acme-fork/shop')['project']);

        self::assertSame('demo-other', $this->get('/api/context?cwd=/repos/Demo%20Other')['project']);
        self::assertNull($this->project('demo-other')?->getRepository());

        self::assertSame('', $this->get('/api/file-context?cwd=/repos/unseen&repository=github.com/acme/unseen&path=/repos/unseen/a.ts')['context']);
        self::assertNull($this->project('unseen'), 'Reading a file creates nothing.');
    }

    public function testAProjectIsNotCapturedByTheOneOfAParentDirectory(): void
    {
        $this->givenProject('home', 'Home', '/home/dev');

        self::assertSame(['shop', true], array_values(array_intersect_key($this->get('/api/context?cwd=/home/dev/shop'), ['project' => 1, 'created' => 1])));
        self::assertSame('home', $this->get('/api/context?cwd=/home/dev/')['project']);
        self::assertSame('home', $this->get('/api/context?cwd=/home/dev&repository=github.com/acme/billing')['project'], 'The same directory, whose project has no repository yet.');

        $this->project('home')?->setRepository('github.com/acme/home');
        $this->entityManager->flush();
        self::assertSame('billing', $this->get('/api/context?cwd=/home/dev&repository=github.com/acme/billing')['project']);
    }

    public function testEveryFormOfARemoteIsTheSameRepositoryWithoutItsCredentials(): void
    {
        foreach (['git@github.com:Acme/Shop.git', 'https://bob:secret@github.com/acme/shop.git', 'ssh://git@github.com:22/acme/shop', 'github.com/acme/shop/'] as $remote) {
            self::assertSame('shop', $this->get('/api/context?'.http_build_query(['repository' => $remote]))['project'], $remote);
            self::assertSame('shop', $this->get('/api/context?'.http_build_query(['project' => $remote]))['project'], $remote);
        }
        self::assertSame('github.com/acme/shop', $this->project('shop')?->getRepository());
    }

    public function testAnUnknownNameIsLookedForAmongTheRepositories(): void
    {
        $this->project('demo')?->setRepository('github.com/acme/storefront');
        $this->entityManager->flush();
        foreach (['storefront', 'acme/storefront', 'Storefront', '/repos/demo'] as $name) {
            self::assertSame('demo', $this->get('/api/context?'.http_build_query(['project' => $name]))['project'], $name);
        }

        $this->givenProject('fork', 'Fork', '', 'github.com/bob/storefront');
        self::assertSame('demo', $this->get('/api/context?project=acme/storefront')['project']);
        self::assertSame(['storefront', true], array_values(array_intersect_key($this->get('/api/context?project=storefront'), ['project' => 1, 'created' => 1])), 'Two repositories bear the name: neither is guessed.');
    }

    public function testAProjectCreatedByItsNameIsTheOneOfTheRepositoryOpenedLater(): void
    {
        self::assertTrue($this->get('/api/context?project=shop')['created']);
        self::assertSame(['shop', false], array_values(array_intersect_key($this->get('/api/context?cwd=/home/dev/app&repository=github.com/acme/shop'), ['project' => 1, 'created' => 1])));
        self::assertTrue($this->get('/api/context?project=notes')['created']);
        self::assertSame('notes', $this->get('/api/context?cwd=/home/dev/notes')['project']);

        $this->entityManager->clear();
        self::assertSame('github.com/acme/shop', $this->project('shop')?->getRepository());
        self::assertSame('/home/dev/notes', $this->project('notes')?->getRepositoryPath());
        self::assertSame('other-shop', $this->get('/api/context?cwd=/tmp/shop&repository=github.com/other/shop')['project']);
    }

    public function testAnArchivedProjectIsNeitherFoundNorCreatedAgain(): void
    {
        $demo = $this->project('demo');
        $demo?->setRepository('github.com/acme/demo');
        $demo?->archive();
        $this->entityManager->flush();

        foreach (['cwd=/home/dev/shop&project=demo', 'cwd=/home/dev/shop&repository=github.com/acme/demo'] as $query) {
            self::assertSame(['project' => null, 'created' => false, 'memories' => 0, 'context' => ''], $this->get('/api/context?'.$query), $query);
        }
        $this->client->jsonRequest('POST', '/api/learn', ['project' => 'demo', 'text' => 'transcript', 'label' => 'x']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->entityManager->getRepository(Project::class)->count([]));
    }

    public function testTheSlugOfTheCreationFormIsNeverGivenToAProject(): void
    {
        self::assertSame('new-project', $this->get('/api/context?cwd=/home/dev/new')['project']);
    }

    public function testFileContextListsTheMemoriesOfTheFileOrNothing(): void
    {
        $context = $this->get('/api/file-context?cwd=/repos/demo&path=/repos/demo/src/domain/catalog.ts');

        self::assertSame(['demo', 'src/domain/catalog.ts', 1], [$context['project'], $context['path'], $context['recalled']]);
        self::assertStringContainsString(\sprintf('- [%d] (convention) Les remises passent par catalog.ts.', $this->memory->getId()), $context['context']);

        self::assertSame('', $this->get('/api/file-context?cwd=/repos/demo&path=src/main.ts')['context']);
        self::assertSame('', $this->get('/api/file-context?cwd=/repos/demo&path=/etc/passwd')['context']);
    }

    public function testPromptContextListsTheMemoriesCloseToThePrompt(): void
    {
        $prompt = function (array $body): array {
            $this->client->jsonRequest('POST', '/api/prompt-context', $body);
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };

        $context = $prompt(['cwd' => '/repos/demo', 'prompt' => 'Comment sont calculées les remises ?']);
        self::assertSame(['demo', 1], [$context['project'], $context['recalled']]);
        self::assertStringContainsString('Les remises passent par catalog.ts.', $context['context']);

        self::assertSame('', $prompt(['cwd' => '/repos/demo', 'prompt' => 'ok'])['context']);
        self::assertSame('', $prompt(['cwd' => '/elsewhere', 'prompt' => 'Comment sont calculées les remises ?'])['context']);
    }

    public function testAClientOnAnotherMachineNamesItsProject(): void
    {
        self::assertSame('demo', $this->get('/api/context?cwd=/home/dev/shop&project=demo')['project']);
        self::assertSame('not-a-slug', $this->get('/api/context?cwd=/repos/demo&project=Not%20A%20Slug')['project']);

        $named = $this->get('/api/context?cwd=/home/dev/billing&project=billing&repository=github.com/acme/monolith');
        self::assertSame(['billing', true], [$named['project'], $named['created']]);
        self::assertSame('demo', $this->get('/api/context?cwd=/home/dev/shop&project=demo&repository=github.com/acme/demo')['project']);
        $this->entityManager->clear();
        self::assertSame('github.com/acme/demo', $this->project('demo')?->getRepository());

        $context = $this->get('/api/file-context?cwd=/home/dev/shop&project=demo&path=/home/dev/shop/src/domain/catalog.ts');
        self::assertSame(['src/domain/catalog.ts', 1], [$context['path'], $context['recalled']]);

        $this->client->jsonRequest('POST', '/api/learn', ['text' => 'transcript', 'label' => 'x']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testLearnStoresWhatIsNewWithItsAgentAndSession(): void
    {
        $this->scriptLlm(static fn (string $system): array => str_contains($system, 'You compare') ? ['verdicts' => []] : ['candidates' => [[
            'lesson' => 'Le catalogue est chargé une seule fois au démarrage.', 'evidence' => 'vu', 'type' => 'fact', 'personal' => false,
            'durability' => 7, 'reuse' => 7, 'project_fit' => 7, 'risk' => 7, 'files' => ['src/domain/catalog.ts'],
            'adr' => ['context' => '', 'decision' => '', 'alternatives' => '', 'consequences' => ''],
        ]]]);

        $this->client->jsonRequest('POST', '/api/learn', ['cwd' => '/repos/demo', 'text' => 'transcript', 'label' => 'session', 'agent' => 'claude-code', 'session' => 'abc']);

        self::assertResponseIsSuccessful();
        $report = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['demo', 1, 0], [$report['project'], $report['auto_applied'], $report['proposed']]);
        $memory = $this->entityManager->getRepository(Memory::class)->findOneBy(['source' => 'learn']);
        self::assertSame(['claude-code', 'abc', ['src/domain/catalog.ts']], [$memory?->getAgent(), $memory?->getSession(), $memory?->getFiles()]);
    }

    public function testLearnRejectsAnInvalidPayloadAndCreatesAnUnknownProject(): void
    {
        $this->scriptLlm(static fn (): array => ['candidates' => []]);
        $this->client->jsonRequest('POST', '/api/learn', ['cwd' => '/repos/demo', 'text' => '', 'label' => 'x', 'kind' => 'chat']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager->getRepository(Proposal::class)->count([]));

        $this->client->jsonRequest('POST', '/api/learn', ['cwd' => '/elsewhere', 'repository' => 'gitlab.com/acme/tools/cli', 'text' => 'transcript', 'label' => 'x']);
        self::assertResponseIsSuccessful();
        self::assertSame('cli', json_decode((string) $this->client->getResponse()->getContent(), true)['project']);
    }

    private function project(string $slug): ?Project
    {
        return $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $slug]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
