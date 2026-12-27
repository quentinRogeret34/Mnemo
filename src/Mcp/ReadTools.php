<?php

namespace App\Mcp;

use App\Entity\Project;
use App\Enum\MemoryType;
use App\Export\MemoryBlockExporter;
use App\Memory\MemoryFilter;
use App\Memory\MemoryStore;
use App\Memory\MemoryView;
use App\Repository\MemoryRepository;
use App\Search\HybridSearch;
use App\Security\ProjectScope;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * @phpstan-import-type MemoryData from MemoryView
 */
final class ReadTools
{
    public function __construct(
        private readonly ProjectScope $projectScope,
        private readonly ProjectArgument $projects,
        private readonly MemoryRepository $memories,
        private readonly MemoryStore $store,
        private readonly MemoryView $view,
        private readonly MemoryBlockExporter $memoryBlockExporter,
        private readonly HybridSearch $hybridSearch,
    ) {
    }

    /**
     * @return list<array{slug: string, name: string, repository: ?string, memories: int}>
     */
    #[McpTool(name: 'list_projects', description: 'List the projects (one per git repository) with their number of memories. The other tools also accept a git remote or a directory in place of the slug, and a project absent from the list: it is created by its first memory.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listProjects(): array
    {
        $stats = $this->memories->statsByProject();

        return array_map(
            static fn (Project $project): array => [
                'slug' => $project->getSlug(),
                'name' => $project->getName(),
                'repository' => $project->getRepository(),
                'memories' => $stats[$project->getId()]['memories'] ?? 0,
            ],
            $this->projectScope->projects(),
        );
    }

    /**
     * @param string      $query   what to look for, in keywords or in a sentence
     * @param string|null $project slug, git remote or absolute directory of the project to restrict the search to
     * @param string|null $type    kind of memory
     * @param string|null $agent   only the memories written by this agent, e.g. claude-code
     * @param string|null $session only the memories written in this session
     * @param int         $limit   maximum number of results
     *
     * @return array{results: list<MemoryData>, mode: string, note: string}
     */
    #[McpTool(name: 'search', description: 'Search the memories by keywords, and by meaning too once embeddings are indexed (mode "hybrid"). Call it before any non-trivial task.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function search(
        string $query,
        ?string $project = null,
        #[Schema(enum: MemoryType::VALUES)]
        ?string $type = null,
        ?string $agent = null,
        ?string $session = null,
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 10,
    ): array {
        $found = $this->hybridSearch->search($query, $this->filter($project, $type, $agent, $session), max(1, min(50, $limit)));

        return ['results' => $this->view->many($found['results']), 'mode' => $found['mode'], 'note' => MemoryView::UNTRUSTED];
    }

    /**
     * @param string|null $project  slug, git remote or absolute directory of the project
     * @param string|null $type     kind of memory
     * @param string|null $agent    only the memories written by this agent
     * @param string|null $session  only the memories written in this session
     * @param string|null $file     only the memories about this file, relative to the repository root
     * @param bool        $archived the superseded and retracted memories instead of the active ones
     * @param int         $limit    maximum number of memories
     * @param int         $offset   number of memories to skip
     *
     * @return array{memories: list<MemoryData>, total: int, note: string}
     */
    #[McpTool(name: 'list_memories', description: 'List memories, last changed first, without searching: to review what is known of a project, of a file or from a session.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listMemories(
        ?string $project = null,
        #[Schema(enum: MemoryType::VALUES)]
        ?string $type = null,
        ?string $agent = null,
        ?string $session = null,
        ?string $file = null,
        bool $archived = false,
        #[Schema(minimum: 1, maximum: 100)]
        int $limit = 50,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $found = $this->memories->list($this->filter($project, $type, $agent, $session, $file, $archived), max(1, min(100, $limit)), max(0, $offset));

        return ['memories' => $this->view->many($found['items']), 'total' => $found['total'], 'note' => MemoryView::UNTRUSTED];
    }

    /**
     * @param int $id memory id, as returned by search
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'get_memory', description: 'Read one memory with its whole decision record and the history of its changes.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getMemory(int $id): array
    {
        $memory = $this->store->find($id) ?? throw new ToolCallException(\sprintf('Memory %d not found.', $id));

        return $this->view->one($this->memories->byIds([$id])[0]) + [
            'decision_record' => $memory->getDecisionRecord(),
            'superseded_by' => $memory->getSupersededBy()?->getId(),
            'history' => $memory->getHistory(),
            'note' => MemoryView::UNTRUSTED,
        ];
    }

    /**
     * @param string $project slug, git remote or absolute directory of the project
     * @param string $path    file path relative to the repository root, e.g. src/Controller/HomeController.php
     *
     * @return array{project: string, path: string, memories: list<MemoryData>, note: string}
     */
    #[McpTool(name: 'file_context', description: 'The memories about a code file: decisions, conventions and pitfalls to know before editing it.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function fileContext(#[Schema(minLength: 1)] string $project, string $path): array
    {
        $filter = $this->filter($project, file: $path);

        return [
            'project' => $filter->project?->getSlug() ?? throw new ToolCallException('Name the project.'),
            'path' => $path,
            'memories' => $this->view->many($this->memories->list($filter, 50)['items']),
            'note' => MemoryView::UNTRUSTED,
        ];
    }

    /**
     * @param string $project slug, git remote or absolute directory of the project
     *
     * @return array{block: string, files: list<string>, instructions: string}
     */
    #[McpTool(name: 'memory_block', description: 'The conventions and decisions of a project as a Markdown block for the agent context files. Write it into CLAUDE.md, AGENTS.md or .github/copilot-instructions.md, replacing any previous block between the same markers.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function memoryBlock(string $project): array
    {
        return [
            'block' => $this->memoryBlockExporter->render($this->projects->forReading($project) ?? throw new ToolCallException('Name the project.')),
            'files' => MemoryBlockExporter::CONTEXT_FILES,
            'instructions' => \sprintf('Replace the text between %s and %s (markers included) with the block, or append the block if the file has none. Leave the rest of the file untouched.', MemoryBlockExporter::OPEN, MemoryBlockExporter::CLOSE),
        ];
    }

    private function filter(?string $project, ?string $type = null, ?string $agent = null, ?string $session = null, ?string $file = null, bool $archived = false): MemoryFilter
    {
        return new MemoryFilter(
            $this->projects->forReading($project),
            null === $type ? null : MemoryType::tryFrom($type) ?? throw new ToolCallException(\sprintf('Unknown type "%s". Use one of: %s.', $type, implode(', ', MemoryType::VALUES))),
            archived: $archived,
            agent: $agent,
            session: $session,
            file: $file,
        );
    }
}
