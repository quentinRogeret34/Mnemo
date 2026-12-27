<?php

namespace App\Llm;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The models a model field offers: the catalogue of the configured server, and the favourites of the instance.
 *
 * @phpstan-type ModelData array{id: string, name: string, context: ?int, prompt: ?float, completion: ?float}
 */
final class ModelDirectory
{
    public const FAVORITES = 'llm.favorite_models';
    private const TTL = 3600;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly LlmSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<ModelData>
     */
    public function chatModels(): array
    {
        return array_values(array_filter($this->catalogue('/models'), static fn (array $model): bool => !self::isEmbedding($model)));
    }

    /**
     * OpenRouter lists its embedding models apart; elsewhere only their name tells them from the others.
     *
     * @return list<ModelData>
     */
    public function embeddingModels(): array
    {
        return $this->settings->isOpenRouter()
            ? $this->catalogue('/embeddings/models')
            : array_values(array_filter($this->catalogue('/models'), self::isEmbedding(...)));
    }

    /**
     * @return list<string>
     */
    public function favorites(): array
    {
        $setting = $this->entityManager->find(Setting::class, self::FAVORITES);
        $favorites = null === $setting ? [] : json_decode($setting->getValue(), true);

        return \is_array($favorites) ? array_values(array_filter($favorites, 'is_string')) : [];
    }

    /**
     * When the server cannot be reached the list is empty, and the field still takes any identifier.
     *
     * @return list<ModelData>
     */
    private function catalogue(string $path): array
    {
        $url = $this->settings->baseUrl().$path;
        try {
            return $this->cache->get('llm_models_'.hash('xxh128', $url), function (ItemInterface $item) use ($url, $path): array {
                $item->expiresAfter(self::TTL);
                $key = $this->settings->apiKey();
                $models = [];
                foreach ($this->httpClient->request('GET', $url, ['timeout' => 10] + ('' === $key ? [] : ['auth_bearer' => $key]))->toArray()['data'] ?? [] as $model) {
                    // Only OpenRouter says it: extraction asks for an answer in JSON.
                    if (isset($model['supported_parameters']) && !str_starts_with($path, '/embeddings') && [] === array_intersect(['response_format', 'structured_outputs'], $model['supported_parameters'])) {
                        continue;
                    }
                    $models[] = [
                        'id' => (string) $model['id'],
                        'name' => (string) ($model['name'] ?? $model['id']),
                        'context' => isset($model['context_length']) ? (int) $model['context_length'] : null,
                        'prompt' => self::perMillion($model['pricing']['prompt'] ?? null),
                        'completion' => self::perMillion($model['pricing']['completion'] ?? null),
                    ];
                }
                usort($models, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

                return $models;
            });
        } catch (\Throwable $exception) {
            $this->logger->warning('Model catalogue unavailable at {url}: {error}', ['url' => $url, 'error' => $exception->getMessage()]);

            return [];
        }
    }

    /**
     * @param ModelData $model
     */
    private static function isEmbedding(array $model): bool
    {
        return 1 === preg_match('/embed|\bbge\b|\be5\b|\bgte\b|minilm/i', $model['id']);
    }

    private static function perMillion(mixed $perToken): ?float
    {
        return is_numeric($perToken) ? round((float) $perToken * 1e6, 4) : null;
    }
}
