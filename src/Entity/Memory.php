<?php

namespace App\Entity;

use App\Enum\MemoryStatus;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One short, self-contained fact, with its type, the code files it is about and the history of its changes.
 * A memory replaced or withdrawn is archived rather than deleted, so that extraction does not learn it again.
 */
#[ORM\Entity]
#[ORM\Index(name: 'memory_status_updated_idx', columns: ['status', 'updated_at'])]
#[ORM\Index(name: 'memory_created_idx', columns: ['created_at'])]
class Memory
{
    public const MAX_LENGTH = 1000;
    public const RECORD_FIELDS = ['context', 'decision', 'alternatives', 'consequences'];
    private const MAX_FILES = 50;
    private const MAX_PATH_LENGTH = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: MemoryStatus::class, options: ['default' => 'active'])]
    private MemoryStatus $status = MemoryStatus::Active;

    #[ORM\Column(length: 20, enumType: MemoryVisibility::class, options: ['default' => 'project'])]
    private MemoryVisibility $visibility = MemoryVisibility::Project;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $owner = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?UserGroup $group = null;

    /**
     * @var Collection<int, Project>
     */
    #[ORM\ManyToMany(targetEntity: Project::class)]
    #[ORM\JoinTable(name: 'memory_project')]
    private Collection $projects;

    /**
     * Paths relative to the root of the repository.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $files = [];

    /**
     * @var list<array{event: string, text: string, at: string, previous?: string, replacement?: string, record?: array<string, string>}>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $history;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?self $supersededBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param string               $source   where it comes from: manual, mcp, api, learn...
     * @param string|null          $agent    name of the agent that wrote it, e.g. claude-code
     * @param string|null          $session  session of that agent
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        #[ORM\Column(type: Types::TEXT)]
        private string $text,
        #[ORM\Column(length: 30, enumType: MemoryType::class)]
        private MemoryType $type,
        #[ORM\Column(length: 50)]
        private string $source,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $agent = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $session = null,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $metadata = [],
    ) {
        $this->text = trim($text);
        $this->projects = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->history = [];
        $this->record('ADD');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getType(): MemoryType
    {
        return $this->type;
    }

    public function edit(string $text, MemoryType $type): void
    {
        $text = trim($text);
        if ($text === $this->text && $type === $this->type) {
            return;
        }
        $previous = $this->text;
        $this->text = $text;
        $this->type = $type;
        $this->record('UPDATE', ['previous' => $previous]);
        $this->touch();
    }

    /**
     * Says the same thing in another language: the memory keeps its date, and the original stays in the history.
     *
     * @param array<string, string> $record translated fields of the decision record
     */
    public function translate(string $text, array $record): void
    {
        $previous = $this->text;
        $original = $this->getDecisionRecord();
        $this->text = trim($text);
        if ([] !== $original) {
            $this->metadata['adr'] = array_intersect_key($record, $original) + $original;
        }
        $this->record('TRANSLATE', ['previous' => $previous] + ([] === $original ? [] : ['record' => $original]));
    }

    public function getStatus(): MemoryStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return MemoryStatus::Active === $this->status;
    }

    public function supersede(self $replacement): void
    {
        $this->supersededBy = $replacement;
        $this->close(MemoryStatus::Superseded, ['replacement' => $replacement->getText()]);
    }

    public function retract(): void
    {
        $this->close(MemoryStatus::Retracted);
    }

    public function restore(): void
    {
        if ($this->isActive()) {
            return;
        }
        $this->status = MemoryStatus::Active;
        $this->supersededBy = null;
        $this->record('RESTORED');
        $this->touch();
    }

    public function getSupersededBy(): ?self
    {
        return $this->supersededBy;
    }

    public function getVisibility(): MemoryVisibility
    {
        return $this->visibility;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getGroup(): ?UserGroup
    {
        return $this->group;
    }

    /**
     * The first owner stays the owner: sharing a memory does not take it from its author.
     */
    public function share(MemoryVisibility $visibility, ?User $owner, ?UserGroup $group): void
    {
        $this->visibility = $visibility;
        $this->owner ??= $owner;
        $this->group = MemoryVisibility::Group === $visibility ? $group : null;
    }

    /**
     * @return Collection<int, Project>
     */
    public function getProjects(): Collection
    {
        return $this->projects;
    }

    public function addProject(Project $project): void
    {
        if (!$this->projects->contains($project)) {
            $this->projects->add($project);
        }
    }

    public function removeProject(Project $project): void
    {
        $this->projects->removeElement($project);
    }

    /**
     * @return list<string>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * @param list<string> $files
     */
    public function setFiles(array $files): void
    {
        $files = array_map(static fn (string $path): string => preg_replace('#^(\./|/)+#', '', trim($path)) ?? '', $files);
        $files = array_values(array_unique(array_filter($files, static fn (string $path): bool => '' !== $path && mb_strlen($path) <= self::MAX_PATH_LENGTH)));
        sort($files);
        $files = \array_slice($files, 0, self::MAX_FILES);
        if ($files !== $this->files) {
            $this->files = $files;
            $this->touch();
        }
    }

    /**
     * @param list<string> $files
     */
    public function addFiles(array $files): void
    {
        $this->setFiles([...$this->files, ...$files]);
    }

    /**
     * @return list<array{event: string, text: string, at: string, previous?: string, replacement?: string, record?: array<string, string>}>
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    /**
     * Context, decision, rejected alternatives and consequences of a decision.
     *
     * @return array<string, string>
     */
    public function getDecisionRecord(): array
    {
        return $this->metadata['adr'] ?? [];
    }

    /**
     * Empty fields are dropped; no field at all removes the record.
     *
     * @param array<string, string> $record
     */
    public function setDecisionRecord(array $record): void
    {
        $record = array_filter(array_map(trim(...), array_intersect_key($record, array_flip(self::RECORD_FIELDS))), static fn (string $value): bool => '' !== $value);
        if ($record === $this->getDecisionRecord()) {
            return;
        }
        $this->metadata = ([] === $record ? [] : ['adr' => $record]) + array_diff_key($this->metadata, ['adr' => true]);
        $this->touch();
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getAgent(): ?string
    {
        return $this->agent;
    }

    public function getSession(): ?string
    {
        return $this->session;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param array{replacement?: string} $details
     */
    private function close(MemoryStatus $status, array $details = []): void
    {
        if (!$this->isActive()) {
            return;
        }
        $this->status = $status;
        $this->record(strtoupper($status->value), $details);
        $this->touch();
    }

    /**
     * @param array{previous?: string, replacement?: string, record?: array<string, string>} $details
     */
    private function record(string $event, array $details = []): void
    {
        $this->history[] = ['event' => $event, 'text' => $this->text, 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM)] + $details;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
