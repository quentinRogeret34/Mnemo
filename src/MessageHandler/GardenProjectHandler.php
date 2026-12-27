<?php

namespace App\MessageHandler;

use App\Entity\Project;
use App\Garden\DuplicateFinder;
use App\Llm\LlmUnavailable;
use App\Message\GardenProject;
use App\Repository\MemoryRepository;
use App\Search\MemoryIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nightly bounded self-improvement pass on one opt-in project:
 * 1) Re-indexes any missing/changed embeddings;
 * 2) Runs duplicate/contradiction detection once enough new memories accumulated since the last pass.
 */
#[AsMessageHandler]
final class GardenProjectHandler
{
    public const MIN_NEW_MEMORIES_FOR_DUPLICATES = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemoryIndexer $indexer,
        private readonly MemoryRepository $memories,
        private readonly DuplicateFinder $duplicateFinder,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(GardenProject $message): void
    {
        $project = $this->entityManager->find(Project::class, $message->projectId);
        if (null === $project || $project->isArchived() || !$project->isAutoGarden()) {
            return;
        }

        $lock = $this->lockFactory->createLock('auto-garden-'.$project->getId(), 600);
        if (!$lock->acquire()) {
            return;
        }

        try {
            $slug = $project->getSlug();
            $lastRun = $project->getLastAutoGardenAt();

            try {
                $indexed = $this->indexer->indexAll($project);
            } catch (LlmUnavailable) {
                $indexed = ['indexed' => 0, 'unchanged' => 0];
            }

            // indexAll clears the EntityManager between memories: re-fetch the managed Project reference.
            $project = $this->entityManager->find(Project::class, $message->projectId);
            if (null === $project) {
                return;
            }

            $duplicates = ['proposed' => 0];
            try {
                if ($this->shouldRunDuplicatePass($project, $lastRun)) {
                    $duplicates = $this->duplicateFinder->find($project);
                }
            } catch (LlmUnavailable) {
                $this->logger->info('Auto-gardening skipped the duplicates for project {slug}: LLM not configured.', ['slug' => $slug]);
            }

            $project->markAutoGardened();
            $this->entityManager->flush();

            $this->logger->info('Auto-gardening completed for project {slug}: indexed={indexed}, duplicates={duplicates}.', [
                'slug' => $slug,
                'indexed' => $indexed['indexed'],
                'duplicates' => $duplicates['proposed'],
            ]);
        } finally {
            $lock->release();
        }
    }

    private function shouldRunDuplicatePass(Project $project, ?\DateTimeImmutable $lastRun): bool
    {
        return $this->memories->countSharedChanges($project, $lastRun) >= (null === $lastRun ? 2 : self::MIN_NEW_MEMORIES_FOR_DUPLICATES);
    }
}
