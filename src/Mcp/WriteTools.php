<?php

namespace App\Mcp;

use App\Entity\Memory;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use App\Learn\Learner;
use App\Learn\Source;
use App\Learn\SourceKind;
use App\Llm\LlmUnavailable;
use App\Memory\MemoryService;
use App\Memory\MemoryStore;
use App\Memory\MemoryView;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @phpstan-import-type MemoryData from MemoryView
 */
final class WriteTools
{
    private const MAX_SOURCE_BYTES = 1_000_000;

    public function __construct(
        private readonly ProjectArgument $projects,
        private readonly MemoryService $memories,
        private readonly MemoryStore $store,
        private readonly MemoryView $view,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Learner $learner,
    ) {
    }

    /**
     * @param string       $text       one self-contained fact, decision, convention or learning, in English whatever the language of the user, in one or two short sentences; code, paths and quoted words stay as they are
     * @param string       $type       kind of memory
     * @param list<string> $projects   slug, git remote or absolute directory of each project the memory is about; an unknown one is created
     * @param list<string> $files      paths, relative to the repository root, of the files the memory is about
     * @param string|null  $agent      name of the calling agent, e.g. claude-code
     * @param string|null  $session    id of the session the memory comes from
     * @param string       $visibility who sees the memory: project (everyone on its projects), private (the key's owner only) or group
     * @param string|null  $group      name of the group, for the group visibility
     *
     * @return array{id: int, event: string, memory: MemoryData}
     */
    #[McpTool(name: 'add_memory', description: 'Store a memory. Shared with the project by default; use visibility "private" for a personal preference of the user. An identical memory is not duplicated: event NONE is returned, and the projects and files are added to it.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true))]
    public function addMemory(
        #[Schema(minLength: 1, maxLength: Memory::MAX_LENGTH)]
        string $text,
        #[Schema(enum: MemoryType::VALUES)]
        string $type = 'fact',
        #[Schema(items: ['type' => 'string'])]
        array $projects = [],
        #[Schema(items: ['type' => 'string'])]
        array $files = [],
        ?string $agent = null,
        ?string $session = null,
        #[Schema(enum: ['project', 'private', 'group'])]
        string $visibility = 'project',
        ?string $group = null,
    ): array {
        $visibilityEnum = MemoryVisibility::tryFrom($visibility) ?? throw new ToolCallException(\sprintf('Unknown visibility "%s". Use project, private or group.', $visibility));
        $projectEntities = $this->projects->allForWriting($projects, optional: MemoryVisibility::Personal === $visibilityEnum);
        try {
            ['memory' => $memory, 'created' => $created] = $this->memories->add($text, $this->type($type), 'mcp', $projectEntities, $files, $agent, $session, $visibilityEnum, $group);
        } catch (\InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage());
        }

        return ['id' => (int) $memory->getId(), 'event' => $created ? 'ADD' : 'NONE', 'memory' => $this->view->one($this->memories->row($memory))];
    }

    /**
     * @param int               $id    memory id
     * @param string|null       $text  the new text, in English; the previous one stays in the history
     * @param string|null       $type  the new kind of memory
     * @param list<string>|null $files the paths the memory is about, replacing the previous ones
     *
     * @return MemoryData
     */
    #[McpTool(name: 'update_memory', description: 'Correct a memory that became inaccurate, instead of adding a second one. What is left out stays as it is.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true))]
    public function updateMemory(
        int $id,
        #[Schema(minLength: 1, maxLength: Memory::MAX_LENGTH)]
        ?string $text = null,
        #[Schema(enum: MemoryType::VALUES)]
        ?string $type = null,
        #[Schema(items: ['type' => 'string'])]
        ?array $files = null,
    ): array {
        $memory = $this->memory($id);
        try {
            $this->memories->update($memory, $text, null === $type ? null : $this->type($type), $files);
        } catch (\InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage());
        }

        return $this->view->one($this->memories->row($memory));
    }

    /**
     * @param int $id memory id
     *
     * @return array{id: int, event: string}
     */
    #[McpTool(name: 'delete_memory', description: 'Withdraw a memory that is no longer true. It leaves every search and is not learned again; a human can restore it from the interface.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true))]
    public function deleteMemory(int $id): array
    {
        try {
            $this->memories->delete($this->memory($id));
        } catch (\InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage());
        }

        return ['id' => $id, 'event' => 'DELETE'];
    }

    /**
     * @param string      $text    the source: a conversation transcript, a file, a diff or a code review
     * @param string      $kind    kind of source
     * @param string      $label   stable label shown with the learnings, e.g. a branch range or a transcript name
     * @param string      $project slug, git remote or absolute directory of the project the learnings belong to; an unknown one is created
     * @param string|null $agent   name of the calling agent, e.g. claude-code
     * @param string|null $session id of the session the source comes from
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'learn', description: 'Extract the durable learnings (decisions, conventions, pitfalls) of a conversation, diff, file or code review. What is new is stored; what contradicts a memory waits for a human. Call it at the end of a session or after a merge.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function learn(
        string $text,
        #[Schema(enum: ['conversation', 'file', 'diff', 'review'])]
        string $kind,
        #[Schema(minLength: 1, maxLength: 255)]
        string $label,
        string $project,
        ?string $agent = null,
        ?string $session = null,
    ): array {
        if ('' === trim($text) || \strlen($text) > self::MAX_SOURCE_BYTES) {
            throw new ToolCallException('The source must contain between 1 byte and 1 MB.');
        }
        $sourceKind = SourceKind::tryFrom($kind) ?? throw new ToolCallException(\sprintf('Unknown kind "%s".', $kind));
        $label = mb_substr(trim($label), 0, 255);

        $target = $this->projects->forWriting($project);
        try {
            $report = $this->learner->learn(new Source($sourceKind, '' === $label ? $kind : $label, $text, $agent, $session), $target);
        } catch (LlmUnavailable $exception) {
            throw new ToolCallException($exception->getMessage());
        }

        return $report + ['review_url' => $this->urlGenerator->generate('proposal_index', ['project' => $target->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL)];
    }

    private function memory(int $id): Memory
    {
        return $this->store->find($id) ?? throw new ToolCallException(\sprintf('Memory %d not found.', $id));
    }

    private function type(string $type): MemoryType
    {
        return MemoryType::tryFrom($type) ?? throw new ToolCallException(\sprintf('Unknown type "%s". Use one of: %s.', $type, implode(', ', MemoryType::VALUES)));
    }
}
