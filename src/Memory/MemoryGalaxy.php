<?php

namespace App\Memory;

use App\Entity\Project;
use App\Repository\MemoryRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The memories around the code files they are about. A memory about no file is placed around its projects, or on its
 * own when it has none.
 */
final readonly class MemoryGalaxy
{
    private const LIMIT = 1000;

    public function __construct(
        private MemoryRepository $memories,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{source: string, target: string}>}
     */
    public function build(?Project $project): array
    {
        $nodes = $hubs = $edges = [];
        foreach ($this->memories->list(new MemoryFilter($project), self::LIMIT)['items'] as $memory) {
            $id = 'm'.$memory['id'];
            $nodes[] = ['id' => $id, 'kind' => 'memory', 'type' => $memory['type'], 'label' => $memory['text'], 'url' => $this->urlGenerator->generate('memory_show', ['id' => $memory['id']])];
            foreach ($this->hubsOf($memory['files'], $memory['projects'], $project) as $hub) {
                $hubs[$hub['id']] ??= $hub + ['weight' => 0];
                ++$hubs[$hub['id']]['weight'];
                $edges[] = ['source' => $id, 'target' => $hub['id']];
            }
        }

        return ['nodes' => [...$nodes, ...array_values($hubs)], 'edges' => $edges];
    }

    /**
     * @param list<string>                            $files
     * @param list<array{slug: string, name: string}> $projects
     *
     * @return list<array{id: string, kind: string, label: string, url: ?string}>
     */
    private function hubsOf(array $files, array $projects, ?Project $project): array
    {
        if ([] !== $files) {
            return array_map(fn (string $path): array => [
                'id' => 'f'.$path,
                'kind' => 'code_file',
                'label' => $path,
                'url' => $this->urlGenerator->generate('memory_index', array_filter(['project' => $project?->getSlug(), 'file' => $path])),
            ], $files);
        }
        if ([] !== $projects) {
            return array_map(fn (array $attached): array => [
                'id' => 'p'.$attached['slug'],
                'kind' => 'project',
                'label' => $attached['name'],
                'url' => $this->urlGenerator->generate('memory_index', ['project' => $attached['slug']]),
            ], $projects);
        }

        return [['id' => 'none', 'kind' => 'none', 'label' => '', 'url' => null]];
    }
}
