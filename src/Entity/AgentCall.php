<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One call of an agent, through MCP or the REST API, kept for the usage figures. Rows are written by CallRecorder.
 */
#[ORM\Entity]
#[ORM\Index(name: 'agent_call_created_idx', columns: ['created_at'])]
#[ORM\Index(name: 'agent_call_project_created_idx', columns: ['project', 'created_at'])]
class AgentCall
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?ApiKey $apiKey = null;

    /**
     * How a search matched: "keyword" or "hybrid".
     */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $mode = null;

    public function __construct(
        #[ORM\Column(length: 50)]
        private string $tool,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $project = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $query = null,
        #[ORM\Column]
        private int $memories = 0,
        #[ORM\Column]
        private bool $failed = false,
        #[ORM\Column]
        private int $durationMs = 0,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $client = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTool(): string
    {
        return $this->tool;
    }

    public function getProject(): ?string
    {
        return $this->project;
    }

    public function getQuery(): ?string
    {
        return $this->query;
    }

    public function getMemories(): int
    {
        return $this->memories;
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getClient(): ?string
    {
        return $this->client;
    }

    public function getMode(): ?string
    {
        return $this->mode;
    }

    public function getApiKey(): ?ApiKey
    {
        return $this->apiKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
