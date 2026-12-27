<?php

namespace App\Llm;

use App\Entity\Project;
use App\Entity\Setting;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Single place that says which server, key and models the application uses for chat and for embeddings: any server with
 * the OpenAI API (OpenRouter, OpenAI, Mistral, Ollama, LM Studio, vLLM...).
 * What is set from the interface wins over the environment; a project may name its own models.
 */
final class LlmSettings implements ResetInterface
{
    public const BASE_URL = 'llm.base_url';
    public const KEY = 'llm.api_key';
    public const CHAT_MODEL = 'llm.chat_model';
    public const EMBEDDING_MODEL = 'llm.embedding_model';

    private const OPENROUTER_HOST = 'openrouter.ai';

    /** @var array<string, string>|null */
    private ?array $stored = null;

    public function __construct(
        #[Autowire(env: 'LLM_BASE_URL')]
        public readonly string $defaultBaseUrl,
        #[Autowire(env: 'default:app.openrouter_key:LLM_API_KEY')]
        #[\SensitiveParameter]
        private readonly ?string $defaultKey,
        #[Autowire(env: 'LLM_MODEL')]
        public readonly string $defaultChatModel,
        #[Autowire(env: 'EMBEDDING_MODEL')]
        public readonly string $defaultEmbeddingModel,
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?EntityManagerInterface $entityManager = null,
        private readonly ?SecretBox $secretBox = null,
    ) {
    }

    public function baseUrl(): string
    {
        return rtrim($this->stored()[self::BASE_URL] ?? $this->defaultBaseUrl, '/');
    }

    /**
     * The key of the environment is only sent to the server of the environment.
     */
    public function apiKey(): string
    {
        $encrypted = $this->stored()[self::KEY] ?? null;
        if (null !== $encrypted && null !== $this->secretBox) {
            return $this->secretBox->decrypt($encrypted);
        }

        return rtrim($this->defaultBaseUrl, '/') === $this->baseUrl() ? trim((string) $this->defaultKey) : '';
    }

    public function chatModel(?Project $project = null): string
    {
        return $project?->getChatModel() ?? $this->stored()[self::CHAT_MODEL] ?? $this->defaultChatModel;
    }

    public function embeddingModel(?Project $project = null): string
    {
        return $project?->getEmbeddingModel() ?? $this->stored()[self::EMBEDDING_MODEL] ?? $this->defaultEmbeddingModel;
    }

    /**
     * @param string|null $baseUrl a server to try before it is saved; the configured one otherwise
     * @param string|null $key     a key to try before it is saved; the configured one otherwise
     */
    public function chatPlatform(?string $baseUrl = null, #[\SensitiveParameter] ?string $key = null): PlatformInterface
    {
        return $this->platform(new AnyModelCatalog(CompletionsModel::class), $baseUrl, $key);
    }

    /**
     * @param string|null $baseUrl a server to try before it is saved; the configured one otherwise
     * @param string|null $key     a key to try before it is saved; the configured one otherwise
     */
    public function embeddingPlatform(?string $baseUrl = null, #[\SensitiveParameter] ?string $key = null): PlatformInterface
    {
        return $this->platform(new AnyModelCatalog(EmbeddingsModel::class), $baseUrl, $key);
    }

    /**
     * A local server needs no key; OpenRouter, the default, refuses every call without one.
     */
    public function isConfigured(): bool
    {
        return '' !== $this->apiKey() || !$this->isOpenRouter();
    }

    public function isOpenRouter(): bool
    {
        return self::OPENROUTER_HOST === parse_url($this->baseUrl(), \PHP_URL_HOST);
    }

    /**
     * @return string|null "interface", "environment", or null when there is no key
     */
    public function keySource(): ?string
    {
        return match (true) {
            isset($this->stored()[self::KEY]) => 'interface',
            '' !== $this->apiKey() => 'environment',
            default => null,
        };
    }

    /**
     * The worker lives longer than a change made in the interface: the stored settings are read again for each message.
     */
    public function reset(): void
    {
        $this->stored = null;
    }

    private function platform(AnyModelCatalog $catalog, ?string $baseUrl, #[\SensitiveParameter] ?string $key): PlatformInterface
    {
        $key ??= $this->apiKey();

        return Factory::createPlatform(
            $baseUrl ?? $this->baseUrl(),
            '' === $key ? null : $key,
            $this->httpClient,
            $catalog,
            eventDispatcher: $this->eventDispatcher,
            completionsPath: '/chat/completions',
            embeddingsPath: '/embeddings',
        );
    }

    /**
     * @return array<string, string>
     */
    private function stored(): array
    {
        if (null === $this->stored) {
            $this->stored = [];
            foreach ($this->entityManager?->getRepository(Setting::class)->findBy(['name' => [self::BASE_URL, self::KEY, self::CHAT_MODEL, self::EMBEDDING_MODEL]]) ?? [] as $setting) {
                $this->stored[$setting->getName()] = $setting->getValue();
            }
        }

        return $this->stored;
    }
}
