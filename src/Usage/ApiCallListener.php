<?php

namespace App\Usage;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Records every call of the REST API, the hooks of the agent clients included.
 */
#[AsEventListener]
final readonly class ApiCallListener
{
    private const PREFIX = 'api_';

    public function __construct(
        private CallRecorder $recorder,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/api/') || !str_starts_with($route, self::PREFIX)) {
            return;
        }

        $response = $event->getResponse();
        $answer = $response instanceof JsonResponse ? json_decode((string) $response->getContent(), true) : [];
        $arguments = $request->query->all() + ('json' === $request->getContentTypeFormat() ? (array) json_decode($request->getContent(), true) : []);
        $this->recorder->record(
            str_replace('_', '-', substr($route, \strlen(self::PREFIX))),
            $arguments,
            \is_array($answer) ? $answer : [],
            $response->getStatusCode() >= 400,
            (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(true)),
            $request->headers->get('X-Mnemo-Client'),
        );
    }
}
