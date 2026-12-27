<?php

namespace App\Memory;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\UserGroup;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use App\Repository\MemoryRepository;
use App\Security\MemoryAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What an agent does with memories, whether it comes through MCP or the REST API. Flushes.
 *
 * @phpstan-import-type MemoryRow from MemoryRepository
 */
final class MemoryService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryStore $store,
        private readonly MemoryRepository $memories,
        private readonly MemoryAccess $access,
    ) {
    }

    /**
     * An identical active memory is not duplicated: the projects and files are added to it.
     *
     * @param list<Project> $projects
     * @param list<string>  $files
     *
     * @return array{memory: Memory, created: bool}
     */
    public function add(string $text, MemoryType $type, string $source, array $projects = [], array $files = [], ?string $agent = null, ?string $session = null, MemoryVisibility $visibility = MemoryVisibility::Project, ?string $group = null): array
    {
        $this->checkText($text);
        $memory = $this->store->findByText($text, $projects, $visibility);
        $created = null === $memory;
        if (null === $memory) {
            $memory = new Memory($text, $type, $source, self::shorten($agent, 100), self::shorten($session, 255));
            $this->access->share($memory, $visibility, null === $group ? null : $this->entityManager->getRepository(UserGroup::class)->findOneBy(['name' => $group]));
            $this->entityManager->persist($memory);
        }
        foreach ($projects as $project) {
            $memory->addProject($project);
        }
        $memory->addFiles($files);
        $this->entityManager->flush();

        return ['memory' => $memory, 'created' => $created];
    }

    /**
     * What is null stays as it is; the previous text is kept in the history.
     *
     * @param list<string>|null $files
     */
    public function update(Memory $memory, ?string $text = null, ?MemoryType $type = null, ?array $files = null): void
    {
        if (null !== $text) {
            $this->checkText($text);
        }
        $memory->edit($text ?? $memory->getText(), $type ?? $memory->getType());
        if (null !== $files) {
            $memory->setFiles($files);
        }
        $this->entityManager->flush();
    }

    /**
     * Archives the memory: it leaves every search and is not learned again, and a human can restore it.
     */
    public function delete(Memory $memory): void
    {
        if (!$this->access->canRemove($memory)) {
            throw new \InvalidArgumentException('This memory is shared with a project out of reach.');
        }
        $memory->retract();
        $this->entityManager->flush();
    }

    /**
     * @return MemoryRow
     */
    public function row(Memory $memory): array
    {
        return $this->memories->byIds([(int) $memory->getId()])[0];
    }

    private function checkText(string $text): void
    {
        if ('' === trim($text) || mb_strlen(trim($text)) > Memory::MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('The memory text must contain between 1 and %d characters.', Memory::MAX_LENGTH));
        }
    }

    private static function shorten(?string $value, int $length): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : mb_substr($value, 0, $length);
    }
}
