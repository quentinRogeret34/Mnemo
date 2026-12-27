<?php

namespace App\Tests;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryType;
use Doctrine\ORM\EntityManagerInterface;

trait DatabaseTestTrait
{
    private EntityManagerInterface $entityManager;

    private function emptyDatabase(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->executeStatement('TRUNCATE project, memory, proposal, api_key, app_user, user_group, agent_call, setting RESTART IDENTITY CASCADE');
    }

    private function givenProject(string $slug = 'demo', string $name = 'Demo project', string $path = '/repos/demo', ?string $repository = null): Project
    {
        $project = new Project($slug, $name, $path);
        $project->setRepository($repository);
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    /**
     * @param list<string> $files
     */
    private function givenMemory(string $text, ?Project $project = null, MemoryType $type = MemoryType::Convention, array $files = [], string $source = 'manual', ?string $agent = null, ?string $session = null): Memory
    {
        $memory = new Memory($text, $type, $source, $agent, $session);
        if (null !== $project) {
            $memory->addProject($project);
        }
        $memory->setFiles($files);
        $this->entityManager->persist($memory);
        $this->entityManager->flush();

        return $memory;
    }

    private function reload(Memory $memory): Memory
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Memory::class, $memory->getId()) ?? throw new \LogicException('The memory is gone.');
    }
}
