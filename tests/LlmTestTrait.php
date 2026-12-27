<?php

namespace App\Tests;

use App\Llm\LlmSettings;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Answers in place of the LLM server; every text gets the same embedding. Call it before the first service using the LLM is built; in a WebTestCase, disable
 * the kernel reboot so that the replacement survives between requests.
 */
trait LlmTestTrait
{
    /** @var list<array{system: string, user: string, model: string}> */
    private array $llmCalls = [];

    /**
     * @param \Closure(string $system, string $user): array<string, mixed> $answer
     */
    private function scriptLlm(\Closure $answer): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): JsonMockResponse {
            if (str_ends_with($url, '/embeddings')) {
                return new JsonMockResponse(['data' => [['embedding' => [0.1, 0.2], 'index' => 0]]]);
            }
            $request = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $system = $request['messages'][0]['content'];
            $user = $request['messages'][1]['content'];
            $this->llmCalls[] = ['system' => $system, 'user' => $user, 'model' => $request['model']];

            return new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => json_encode($answer($system, $user), \JSON_THROW_ON_ERROR)], 'finish_reason' => 'stop']]]);
        });
        self::getContainer()->set(LlmSettings::class, new LlmSettings('https://llm.test/v1', 'test-key', 'test-model', 'test-embedding', $client, self::getContainer()->get('event_dispatcher')));
    }

    private function forbidLlm(): void
    {
        $this->scriptLlm(static fn (): never => throw new \LogicException('The LLM must not be called here.'));
    }
}
