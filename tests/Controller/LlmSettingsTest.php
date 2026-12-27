<?php

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\Setting;
use App\Entity\User;
use App\Enum\UserStatus;
use App\Llm\LlmSettings;
use App\Llm\ModelDirectory;
use App\Message\ReindexMemories;
use App\MessageHandler\ReindexMemoriesHandler;
use App\Security\SecretBox;
use App\Tests\DatabaseTestTrait;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class LlmSettingsTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;
    /** @var list<array{url: string, key: string, model: string}> calls received by the LLM server */
    private array $calls = [];
    /** @var list<mixed> texts the LLM server was asked to embed */
    private array $embedded = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->emptyDatabase();
    }

    public function testTheKeyAndTheModelsOfTheInstanceAreSetFromTheInterface(): void
    {
        $this->configure();
        $crawler = $this->client->request('GET', '/settings/llm');
        self::assertStringContainsString('Aucune clé.', $crawler->filter('.settings')->text());

        $crawler = $this->client->submit($crawler->selectButton('Enregistrer')->form(['llm_settings[apiKey]' => 'sk-secret', 'llm_settings[chatModel]' => 'acme/unknown-chat']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Le serveur a refusé le modèle de chat avec cette clé', $crawler->filter('.settings')->text());
        self::assertNull($this->entityManager->find(Setting::class, LlmSettings::KEY));

        $this->calls = [];
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['llm_settings[apiKey]' => 'sk-secret', 'llm_settings[chatModel]' => 'acme/chat', 'llm_settings[embeddingModel]' => 'openai/text-embedding-3-small']));
        self::assertResponseRedirects('/settings/llm');
        self::assertSame([
            ['url' => 'https://openrouter.ai/api/v1/chat/completions', 'key' => 'sk-secret', 'model' => 'acme/chat'],
            ['url' => 'https://openrouter.ai/api/v1/embeddings', 'key' => 'sk-secret', 'model' => 'openai/text-embedding-3-small'],
        ], $this->calls);
        self::assertSame(['test'], $this->embedded);
        self::assertEquals([new ReindexMemories()], $this->queued());

        self::assertStringNotContainsString('sk-secret', (string) $this->entityManager->find(Setting::class, LlmSettings::KEY)?->getValue());
        $crawler = $this->client->followRedirect();
        self::assertStringNotContainsString('sk-secret', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Une clé est enregistrée ici, chiffrée.', $crawler->filter('.settings')->text());
        $settings = self::getContainer()->get(LlmSettings::class);
        self::assertSame(['acme/chat', 'openai/text-embedding-3-small', 'sk-secret'], [$settings->chatModel(), $settings->embeddingModel(), $settings->apiKey()]);

        // An empty key keeps the stored one; empty models fall back to those of the environment.
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['llm_settings[chatModel]' => '', 'llm_settings[embeddingModel]' => 'openai/text-embedding-3-small']));
        self::assertResponseRedirects('/settings/llm');
        self::assertSame(['env/chat', 'openai/text-embedding-3-small', 'sk-secret'], [$settings->chatModel(), $settings->embeddingModel(), $settings->apiKey()]);
        // The transport is emptied between requests: the same embedding model asks for no new indexing.
        self::assertSame([], $this->queued());

        $form = $this->client->followRedirect()->selectButton('Enregistrer')->form();
        $form['llm_settings[removeKey]']->tick();
        $this->client->submit($form);
        self::assertFalse($settings->isConfigured());
    }

    public function testAnyOpenAiCompatibleServerIsAcceptedAndNeverReceivesTheKeyOfAnother(): void
    {
        $this->configure('sk-environment');
        $settings = self::getContainer()->get(LlmSettings::class);
        $this->storeKey('sk-openrouter');

        $crawler = $this->client->request('GET', '/settings/llm');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['llm_settings[baseUrl]' => 'http://localhost:11434/v1/', 'llm_settings[chatModel]' => 'qwen3', 'llm_settings[embeddingModel]' => 'nomic-embed-text']));

        self::assertResponseRedirects('/settings/llm');
        self::assertSame([
            ['url' => 'http://localhost:11434/v1/chat/completions', 'key' => '', 'model' => 'qwen3'],
            ['url' => 'http://localhost:11434/v1/embeddings', 'key' => '', 'model' => 'nomic-embed-text'],
        ], $this->calls);
        self::assertSame(['http://localhost:11434/v1', '', true], [$settings->baseUrl(), $settings->apiKey(), $settings->isConfigured()]);

        $this->client->submit($this->client->followRedirect()->selectButton('Enregistrer')->form(['llm_settings[baseUrl]' => '', 'llm_settings[chatModel]' => '', 'llm_settings[embeddingModel]' => '']));
        self::assertSame(['https://openrouter.ai/api/v1', 'sk-environment'], [$settings->baseUrl(), $settings->apiKey()]);
    }

    public function testTheModelFieldsOfferTheFavouritesAndTheModelsOfTheServer(): void
    {
        $this->configure();
        self::getContainer()->set(ModelDirectory::class, new ModelDirectory(
            new MockHttpClient(new JsonMockResponse(['data' => [
                ['id' => 'acme/no-json', 'name' => 'Acme: No JSON', 'supported_parameters' => ['tools']],
                ['id' => 'acme/chat', 'name' => 'Acme: Chat', 'context_length' => 131072, 'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000004'], 'supported_parameters' => ['tools', 'structured_outputs']],
                ['id' => 'acme/free', 'name' => 'Acme: Free', 'pricing' => ['prompt' => '0', 'completion' => '0'], 'supported_parameters' => ['response_format']],
            ]])),
            new ArrayAdapter(),
            $this->entityManager,
            self::getContainer()->get(LlmSettings::class),
            new NullLogger(),
        ));
        $this->storeKey('sk-secret');

        $crawler = $this->client->request('GET', '/settings/llm');
        self::assertSame('model-picker', $crawler->filter('#llm_settings_chatModel')->attr('data-controller'));
        self::assertSame('/settings/llm/models/embedding', $crawler->filter('#llm_settings_embeddingModel')->attr('data-model-picker-url-value'));
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['llm_settings[favoriteModels]' => 'acme/free, acme/chat,acme/free,']));
        self::assertResponseRedirects('/settings/llm');
        self::assertSame('acme/free,acme/chat', $this->client->followRedirect()->filter('#llm_settings_favoriteModels')->attr('value'));

        $this->client->request('GET', '/settings/llm/models/chat');
        self::assertSame([
            'favorites' => ['acme/free', 'acme/chat'],
            'models' => [
                ['id' => 'acme/chat', 'name' => 'Acme: Chat', 'context' => 131072, 'prompt' => 0.1, 'completion' => 0.4],
                ['id' => 'acme/free', 'name' => 'Acme: Free', 'context' => null, 'prompt' => 0, 'completion' => 0],
            ],
        ], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testAProjectNamesItsOwnModelsAndItsMemoriesAreIndexedWithThem(): void
    {
        $this->configure();
        $this->storeKey('sk-secret');
        $this->givenMemory('Les remises passent par catalog.ts.', $this->givenProject());

        $crawler = $this->client->request('GET', '/projects/demo/settings');
        $crawler = $this->client->submit($crawler->selectButton('Enregistrer')->form(['project[embeddingModel]' => 'acme/unknown-embedding']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('No such model', $crawler->filter('form[name="project"]')->text());

        $this->client->submit($crawler->selectButton('Enregistrer')->form(['project[chatModel]' => 'acme/project-chat', 'project[embeddingModel]' => 'baai/bge-m3']));
        self::assertResponseRedirects('/projects/demo/settings');
        $settings = self::getContainer()->get(LlmSettings::class);
        $this->entityManager->clear();
        $project = $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']);
        self::assertSame(['acme/project-chat', 'baai/bge-m3', 'env/chat'], [$settings->chatModel($project), $settings->embeddingModel($project), $settings->chatModel()]);
        self::assertEquals([new ReindexMemories($project?->getId())], $this->queued());

        self::getContainer()->get(ReindexMemoriesHandler::class)(new ReindexMemories($project?->getId()));
        self::assertSame(['baai/bge-m3', 'env/embedding'], $this->entityManager->getConnection()->fetchFirstColumn('SELECT model FROM memory_embedding ORDER BY 1'));
    }

    public function testOnlyASuperAdminChangesTheKeyOnceTheServerIsShared(): void
    {
        $bob = new User('bob@example.com', 'Bob', 'github', 'bob');
        $bob->setStatus(UserStatus::Active);
        $this->entityManager->persist($bob);
        $this->entityManager->flush();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/settings/keys');
        self::assertStringNotContainsString('Modèles de langage', $crawler->filter('.sidebar')->text());
        $this->client->request('GET', '/settings/llm');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/llm');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Modèles de langage', $crawler->filter('.sidebar')->text());
    }

    /**
     * The server is the only thing replaced: the key and the models go through the real platform.
     */
    private function configure(string $environmentKey = ''): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = json_decode($options['body'], true);
            $model = $body['model'];
            $this->calls[] = ['url' => $url, 'key' => substr(implode('', preg_grep('/^Authorization:/i', $options['headers']) ?: []), \strlen('Authorization: Bearer ')), 'model' => $model];
            if (str_contains($model, 'unknown')) {
                return new JsonMockResponse(['error' => ['message' => 'No such model', 'code' => 400]], ['http_code' => 400]);
            }
            if (str_ends_with($url, '/embeddings')) {
                $this->embedded[] = $body['input'];
            }

            return new JsonMockResponse(str_ends_with($url, '/embeddings')
                ? ['data' => [['embedding' => [0.1, 0.2, 0.3], 'index' => 0]]]
                : ['choices' => [['message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']]]);
        });
        self::getContainer()->set(LlmSettings::class, new LlmSettings('https://openrouter.ai/api/v1', $environmentKey, 'env/chat', 'env/embedding', $http, self::getContainer()->get('event_dispatcher'), $this->entityManager, self::getContainer()->get(SecretBox::class)));
    }

    private function storeKey(string $key): void
    {
        $this->entityManager->persist(new Setting(LlmSettings::KEY, self::getContainer()->get(SecretBox::class)->encrypt($key)));
        $this->entityManager->flush();
    }

    /**
     * @return list<object>
     */
    private function queued(): array
    {
        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), self::getContainer()->get('messenger.transport.async')->getSent()),
            static fn (object $message): bool => $message instanceof ReindexMemories,
        ));
    }
}
