<?php

namespace App\Command;

use App\Entity\Project;
use App\Llm\LlmUnavailable;
use App\Memory\MemoryTranslator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:translate', description: 'Put the memories in English; the original stays in their history')]
final class TranslateCommand
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryTranslator $translator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Project slug; every project without it')]
        ?string $project = null,
        #[Option(description: 'Read at most this many memories, to try it first')]
        ?int $limit = null,
    ): int {
        $projectEntity = null === $project ? null : $this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $project]);
        if (null !== $project && null === $projectEntity) {
            $io->error(\sprintf('Project "%s" not found.', $project));

            return Command::FAILURE;
        }

        $pending = \count($this->translator->pending($projectEntity));
        $io->progressStart(null === $limit ? $pending : min($pending, $limit));
        try {
            $report = $this->translator->translate($projectEntity, $limit, $io->progressAdvance(...));
        } catch (LlmUnavailable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
        $io->progressFinish();
        $io->success(\sprintf('%d memories read, %d translated.', $report['read'], $report['translated']));
        if ($report['failed'] > 0) {
            $io->warning(\sprintf('%d memories were left as they are, the LLM call failed. Run the command again.', $report['failed']));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
