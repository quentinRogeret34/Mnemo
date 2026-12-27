<?php

namespace App\Usage;

use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Session\SessionInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Records every tool call received by the MCP server.
 */
final class McpCallListener implements ResetInterface
{
    /** @var array<string|int, float> */
    private array $startedAt = [];

    public function __construct(
        private readonly CallRecorder $recorder,
    ) {
    }

    #[AsEventListener]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->getRequest() instanceof CallToolRequest) {
            $this->startedAt[$event->getRequest()->getId()] = microtime(true);
        }
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $result = $event->getResponse()->result;
        $this->record($event->getRequest(), $event->getSession(), $result instanceof CallToolResult ? $result : null, false);
    }

    #[AsEventListener]
    public function onError(ErrorEvent $event): void
    {
        $this->record($event->getRequest(), $event->getSession(), null, true);
    }

    public function reset(): void
    {
        $this->startedAt = [];
    }

    private function record(Request $request, SessionInterface $session, ?CallToolResult $result, bool $failed): void
    {
        if (!$request instanceof CallToolRequest) {
            return;
        }
        $startedAt = $this->startedAt[$request->getId()] ?? microtime(true);
        unset($this->startedAt[$request->getId()]);
        $client = $session->get('client_info')['name'] ?? null;

        $this->recorder->record($request->name, $request->arguments, self::payload($result), $failed || true === $result?->isError, $startedAt, \is_string($client) ? $client : null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(?CallToolResult $result): array
    {
        if (\is_array($result?->structuredContent)) {
            return $result->structuredContent;
        }
        $first = $result?->content[0] ?? null;
        $decoded = $first instanceof TextContent ? json_decode((string) $first->text, true) : null;

        return \is_array($decoded) ? $decoded : [];
    }
}
