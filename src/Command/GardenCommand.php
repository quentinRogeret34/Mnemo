<?php

namespace App\Command;

use App\Entity\Project;
use App\Garden\DuplicateFinder;
use App\Llm\LlmUnavailable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:garden', description: 'Look for duplicate and contradicting memories in a project, and propose what to keep')]
final class GardenCommand
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DuplicateFinder $duplicateFinder,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Project slug')]
        string $project,
    ): int {
        $projectEntity = $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $project]);
        if (null === $projectEntity) {
            $io->error(\sprintf('Project "%s" not found.', $project));

            return Command::FAILURE;
        }

        try {
            $report = $this->duplicateFinder->find($projectEntity);
        } catch (LlmUnavailable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d memories compared: %d new proposals, %d already proposed.', $report['compared'], $report['proposed'], $report['already_proposed']));

        return Command::SUCCESS;
    }
}
