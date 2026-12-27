<?php

namespace App\Controller;

use App\Entity\Memory;
use App\Entity\UserGroup;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use App\Form\MemoryFormType;
use App\Memory\MemoryFilter;
use App\Memory\MemoryGalaxy;
use App\Memory\MemoryService;
use App\Memory\MemoryStore;
use App\Pagination\Page;
use App\Repository\MemoryRepository;
use App\Security\MemoryAccess;
use App\Security\ProjectScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MemoryController extends AbstractController
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly MemoryRepository $memories,
        private readonly MemoryStore $memoryStore,
        private readonly MemoryService $memoryService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryGalaxy $memoryGalaxy,
        private readonly ProjectScope $projectScope,
        private readonly MemoryAccess $memoryAccess,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/memories', name: 'memory_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        #[MapQueryParameter] ?string $project = null,
        #[MapQueryParameter] ?string $type = null,
        #[MapQueryParameter] string $q = '',
        #[MapQueryParameter] bool $archived = false,
        #[MapQueryParameter] ?string $source = null,
        #[MapQueryParameter] ?string $agent = null,
        #[MapQueryParameter] ?string $session = null,
        #[MapQueryParameter] ?string $file = null,
        #[MapQueryParameter] int $page = 1,
    ): Response {
        $page = max(1, $page);
        $filter = new MemoryFilter($this->projectScope->bySlug($project), null === $type ? null : MemoryType::tryFrom($type), trim($q), $archived, $source ?: null, $agent ?: null, $session ?: null, $file ?: null);

        $projects = $this->projectScope->projects();
        $form = $this->createForm(
            MemoryFormType::class,
            ['type' => $filter->type ?? MemoryType::Decision, 'visibility' => MemoryVisibility::Project->value, 'project' => $filter->project ?? (1 === \count($projects) ? $projects[0] : null)],
            ['visibilities' => $this->visibilities(), 'projects' => $projects, 'needs_project' => null !== $this->projectScope->reachable()],
        );
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            [$visibility, $group] = $this->audience((string) $form->get('visibility')->getData());
            $added = $this->memoryService->add($form->get('text')->getData(), $form->get('type')->getData(), 'manual', array_filter([$form->get('project')->getData()]), visibility: $visibility, group: $group?->getName());

            return $this->redirectToRoute('memory_show', ['id' => $added['memory']->getId()]);
        }

        $found = $this->memories->list($filter, self::PAGE_SIZE, Page::offset($page, self::PAGE_SIZE));

        return $this->render('memory/index.html.twig', [
            'project' => $filter->project,
            'filter' => $filter,
            'types' => MemoryType::cases(),
            'sources' => $this->memories->values('source'),
            'agents' => $this->memories->values('agent'),
            'projects' => $projects,
            'memories' => new Page($found['items'], $found['total'], $page, self::PAGE_SIZE),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/memories/graph', name: 'memory_graph', methods: ['GET'])]
    public function graph(#[MapQueryParameter] ?string $project = null): Response
    {
        $scope = $this->projectScope->bySlug($project);

        return $this->render('memory/graph.html.twig', [
            'project' => $scope,
            'limit' => $this->memories->list(new MemoryFilter($scope), 1)['total'] > MemoryGalaxy::LIMIT ? MemoryGalaxy::LIMIT : null,
        ]);
    }

    #[Route('/memories/graph/data', name: 'memory_graph_data', methods: ['GET'], format: 'json')]
    public function graphData(#[MapQueryParameter] ?string $project = null): JsonResponse
    {
        return $this->json($this->memoryGalaxy->build($this->projectScope->bySlug($project)));
    }

    #[Route('/memories/{id}', name: 'memory_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $memory = $this->findMemory($id);

        return $this->render('memory/show.html.twig', [
            'memory' => $memory,
            'visibilities' => $this->visibilities(),
            'replaces' => $this->memories->replacedBy($memory),
            'removable' => $this->memoryAccess->canRemove($memory),
        ]);
    }

    #[Route('/memories/{id}/delete', name: 'memory_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        $memory = $this->findMemory($id);
        $this->checkToken('delete', $id, $request);
        if (!$this->memoryAccess->canRemove($memory)) {
            throw new AccessDeniedHttpException('Cannot delete a memory shared with projects outside your scope.');
        }

        $this->entityManager->remove($memory);
        $this->entityManager->flush();
        $this->addFlash('success', new TranslatableMessage('flash.memory.deleted'));

        return $this->redirectToRoute('memory_index');
    }

    #[Route('/memories/{id}/archive', name: 'memory_archive', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function archive(int $id, Request $request): Response
    {
        $memory = $this->findMemory($id);
        $this->checkToken('archive', $id, $request);
        try {
            $this->memoryService->delete($memory);
            $this->addFlash('success', new TranslatableMessage('flash.memory.archived'));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('memory_show', ['id' => $id]);
    }

    #[Route('/memories/{id}/restore', name: 'memory_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restore(int $id, Request $request): Response
    {
        $memory = $this->findMemory($id);
        $this->checkToken('restore', $id, $request);
        $memory->restore();
        $this->entityManager->flush();
        $this->addFlash('success', new TranslatableMessage('flash.memory.restored'));

        return $this->redirectToRoute('memory_show', ['id' => $id]);
    }

    #[Route('/memories/{id}/visibility', name: 'memory_visibility', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function visibility(int $id, Request $request): Response
    {
        $memory = $this->findMemory($id);
        $this->checkToken('visibility', $id, $request);
        $viewer = $this->projectScope->viewer();
        if (null !== $viewer && !$viewer->isSuperAdmin() && $memory->getOwner()?->getId() !== $viewer->getId()) {
            $this->addFlash('error', new TranslatableMessage('flash.memory.visibility_denied'));

            return $this->redirectToRoute('memory_show', ['id' => $id]);
        }

        try {
            $this->memoryAccess->share($memory, ...$this->audience($request->getPayload()->getString('visibility')));
            $this->entityManager->flush();
            $this->addFlash('success', new TranslatableMessage('flash.memory.visibility_changed'));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('memory_show', ['id' => $id]);
    }

    /**
     * Choices of the visibility field: project, the caller's groups, and private when there is an author.
     *
     * @return array<string, string> label => value
     */
    private function visibilities(): array
    {
        $viewer = $this->projectScope->viewer();
        $groups = null === $viewer || $viewer->isSuperAdmin() ? $this->entityManager->getRepository(UserGroup::class)->findBy([], ['name' => 'ASC']) : $viewer->getGroups()->getValues();
        $choices = [$this->translator->trans('memory.visibility.project') => MemoryVisibility::Project->value];
        foreach ($groups as $group) {
            $choices[$this->translator->trans('memory.visibility.group', ['name' => $group->getName()])] = 'group:'.$group->getId();
        }

        return $choices + (null === $viewer ? [] : [$this->translator->trans('memory.visibility.private') => MemoryVisibility::Personal->value]);
    }

    /**
     * @return array{MemoryVisibility, ?UserGroup} what a choice of visibilities() stands for
     */
    private function audience(string $choice): array
    {
        return str_starts_with($choice, 'group:')
            ? [MemoryVisibility::Group, $this->entityManager->find(UserGroup::class, (int) substr($choice, 6))]
            : [MemoryVisibility::tryFrom($choice) ?? MemoryVisibility::Project, null];
    }

    private function findMemory(int $id): Memory
    {
        return $this->memoryStore->find($id) ?? throw $this->createNotFoundException(\sprintf('Memory %d not found.', $id));
    }

    private function checkToken(string $action, int $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($action.'-memory-'.$id, $request->getPayload()->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
