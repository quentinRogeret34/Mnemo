<?php

namespace App\Controller;

use App\Memory\MemoryFilter;
use App\Repository\MemoryRepository;
use App\Security\ProjectScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final class PaletteController extends AbstractController
{
    private const LIMIT = 6;

    public function __construct(
        private readonly ProjectScope $projectScope,
        private readonly MemoryRepository $memories,
    ) {
    }

    #[Route('/palette', name: 'palette', methods: ['GET'], format: 'json')]
    public function __invoke(#[MapQueryParameter] string $q = '', #[MapQueryParameter] ?string $project = null): JsonResponse
    {
        $project = $this->projectScope->bySlug($project);
        $found = mb_strlen(trim($q)) < 2 ? [] : $this->memories->matching($q, new MemoryFilter($project), self::LIMIT);

        return $this->json([
            'memories' => array_map(fn (array $memory): array => ['label' => mb_strimwidth($memory['text'], 0, 120, '...'), 'url' => $this->generateUrl('memory_show', ['id' => $memory['id']])], $found),
        ]);
    }
}
