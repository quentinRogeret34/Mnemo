<?php

namespace App\Controller\Api;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryVisibility;
use App\Memory\MemoryFilter;
use App\Memory\MemoryService;
use App\Memory\MemoryStore;
use App\Memory\MemoryView;
use App\Project\ProjectResolver;
use App\Repository\MemoryRepository;
use App\Search\HybridSearch;
use App\Security\ProjectScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The memories over REST, for what does not speak MCP.
 */
#[Route('/api', format: 'json')]
final class MemoryApiController extends AbstractController
{
    public function __construct(
        private readonly MemoryRepository $memories,
        private readonly MemoryStore $store,
        private readonly MemoryService $service,
        private readonly MemoryView $view,
        private readonly HybridSearch $hybridSearch,
        private readonly ProjectScope $projectScope,
        private readonly ProjectResolver $projectResolver,
    ) {
    }

    #[Route('/memories', name: 'api_memory_list', methods: ['GET'])]
    public function list(#[MapQueryString] ListMemoriesQuery $query = new ListMemoriesQuery()): JsonResponse
    {
        $found = $this->memories->list(
            new MemoryFilter($this->project($query->project), $query->type, $query->q, $query->archived, agent: $query->agent, session: $query->session, file: $query->file),
            $query->limit,
            $query->offset,
        );

        return $this->json(['memories' => $this->view->many($found['items']), 'total' => $found['total']]);
    }

    /**
     * 201 when the memory is new, 200 when an identical one already existed.
     */
    #[Route('/memories', name: 'api_memory_add', methods: ['POST'])]
    public function add(#[MapRequestPayload] AddMemoryRequest $request): JsonResponse
    {
        $named = '' !== $request->project.$request->repository.$request->cwd;
        [$project] = $named ? $this->projectResolver->findOrCreate($request->cwd, $request->project, $request->repository) : [null];
        if (null === $project && ($named || (MemoryVisibility::Personal !== $request->visibility && null !== $this->projectScope->slugs()))) {
            throw new UnprocessableEntityHttpException('No project matches, and this key cannot create it or write outside a project.');
        }

        try {
            ['memory' => $memory, 'created' => $created] = $this->service->add($request->text, $request->type, 'api', null === $project ? [] : [$project], $request->files, $request->agent, $request->session, $request->visibility, $request->group);
        } catch (\InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
        }

        return $this->json($this->view->one($this->service->row($memory)), $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/memories/{id}', name: 'api_memory_get', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function get(int $id): JsonResponse
    {
        $memory = $this->memory($id);

        return $this->json($this->view->one($this->service->row($memory)) + ['decision_record' => (object) $memory->getDecisionRecord(), 'superseded_by' => $memory->getSupersededBy()?->getId()]);
    }

    #[Route('/memories/{id}', name: 'api_memory_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(int $id, #[MapRequestPayload] UpdateMemoryRequest $request): JsonResponse
    {
        $memory = $this->memory($id);
        $this->service->update($memory, $request->text, $request->type, $request->files);

        return $this->json($this->view->one($this->service->row($memory)));
    }

    #[Route('/memories/{id}', name: 'api_memory_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): Response
    {
        try {
            $this->service->delete($this->memory($id));
        } catch (\InvalidArgumentException $exception) {
            throw new ConflictHttpException($exception->getMessage(), $exception);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/memories/{id}/history', name: 'api_memory_history', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function history(int $id): JsonResponse
    {
        return $this->json(['id' => $id, 'history' => $this->memory($id)->getHistory()]);
    }

    #[Route('/search', name: 'api_search', methods: ['POST'])]
    public function search(#[MapRequestPayload] SearchRequest $request): JsonResponse
    {
        $found = $this->hybridSearch->search($request->query, new MemoryFilter($this->project($request->project), $request->type, agent: $request->agent, session: $request->session), $request->limit);

        return $this->json(['results' => $this->view->many($found['results']), 'mode' => $found['mode']]);
    }

    private function project(?string $slug): ?Project
    {
        return null === $slug || '' === $slug ? null : $this->projectResolver->forReading($slug);
    }

    private function memory(int $id): Memory
    {
        return $this->store->find($id) ?? throw $this->createNotFoundException(\sprintf('Memory %d not found.', $id));
    }
}
