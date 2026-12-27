<?php

namespace App\Twig\Components;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryType;
use App\Security\MemoryAccess;
use App\Security\ProjectScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class MemoryEditor
{
    use DefaultActionTrait;

    #[LiveProp]
    public Memory $memory;

    #[LiveProp(writable: true)]
    public string $text = '';

    #[LiveProp(writable: true)]
    public string $type = '';

    #[LiveProp(writable: true)]
    public string $newFile = '';

    /**
     * Decision record, shown for decisions only: context, decision, alternatives, consequences.
     *
     * @var array<string, string>
     */
    #[LiveProp(writable: true)]
    public array $adr = [];

    public ?string $error = null;

    public bool $saved = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryAccess $memoryAccess,
        private readonly ProjectScope $projectScope,
    ) {
    }

    public function mount(Memory $memory): void
    {
        $this->memory = $memory;
        $this->guard();
        $this->reset();
    }

    /**
     * A live action rebuilds the component from the memory id sent by the browser: checked again each time.
     */
    #[PostHydrate]
    public function guard(): void
    {
        if (!$this->memoryAccess->canSee($this->memory)) {
            throw new NotFoundHttpException('Memory not found.');
        }
    }

    public function isDirty(): bool
    {
        return trim($this->text) !== $this->memory->getText()
            || $this->type !== $this->memory->getType()->value
            || (MemoryType::Decision->value === $this->type && array_map(trim(...), $this->adr) !== $this->storedRecord());
    }

    /**
     * @return array<string, string> field => label, in display order
     */
    public function getAdrFields(): array
    {
        return ['context' => 'memory.adr.context', 'decision' => 'enum.memory_type.decision', 'alternatives' => 'memory.adr.alternatives', 'consequences' => 'memory.adr.consequences'];
    }

    /**
     * @return list<MemoryType>
     */
    public function getTypes(): array
    {
        return MemoryType::cases();
    }

    /**
     * @return list<Project>
     */
    public function getProjects(): array
    {
        return $this->projectScope->projects();
    }

    /**
     * @return list<array{event: string, text: string, previous?: string, replacement?: string, at: string}>
     */
    public function getHistory(): array
    {
        return array_reverse($this->memory->getHistory());
    }

    #[LiveAction]
    public function save(): void
    {
        $text = trim($this->text);
        if ('' === $text || mb_strlen($text) > Memory::MAX_LENGTH) {
            $this->error = 'memory.editor.length';

            return;
        }
        $type = MemoryType::tryFrom($this->type);
        if (null === $type) {
            $this->error = 'memory.editor.unknown_type';

            return;
        }

        $this->memory->edit($text, $type);
        if (MemoryType::Decision === $type) {
            $this->memory->setDecisionRecord(array_map(strval(...), $this->adr));
        }
        $this->entityManager->flush();
        $this->reset();
        $this->saved = true;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->text = $this->memory->getText();
        $this->type = $this->memory->getType()->value;
        $this->adr = $this->storedRecord();
        $this->error = null;
        $this->saved = false;
    }

    #[LiveAction]
    public function toggleProject(#[LiveArg] int $projectId): void
    {
        $project = $this->entityManager->find(Project::class, $projectId);
        if (null === $project || !$this->projectScope->allows($project)) {
            throw new \InvalidArgumentException('Unknown project.');
        }
        $this->memory->getProjects()->contains($project) ? $this->memory->removeProject($project) : $this->memory->addProject($project);
        $this->entityManager->flush();
    }

    #[LiveAction]
    public function addFile(): void
    {
        $this->memory->addFiles([$this->newFile]);
        $this->entityManager->flush();
        $this->newFile = '';
    }

    #[LiveAction]
    public function removeFile(#[LiveArg] string $path): void
    {
        $this->memory->setFiles(array_values(array_diff($this->memory->getFiles(), [$path])));
        $this->entityManager->flush();
    }

    /**
     * @return array<string, string> every field, empty when not filled
     */
    private function storedRecord(): array
    {
        return array_merge(array_fill_keys(Memory::RECORD_FIELDS, ''), $this->memory->getDecisionRecord());
    }
}
