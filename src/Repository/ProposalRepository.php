<?php

namespace App\Repository;

use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\ProposalKind;
use App\Enum\ProposalStatus;
use App\Proposal\ProposalApplier;
use App\Security\ProjectScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Proposal>
 */
final class ProposalRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ProjectScope $projectScope,
    ) {
        parent::__construct($registry, Proposal::class);
    }

    /**
     * @return array<string, int>
     */
    public function countPendingByKind(?Project $project): array
    {
        $counts = [];
        foreach (ProposalKind::cases() as $case) {
            $counts[$case->value] = 0;
        }
        $ids = $this->projectIds($project);
        $sql = 'SELECT kind, COUNT(*) FROM proposal WHERE status = :pending'.(null === $ids ? '' : ' AND project_id IN (:projects)').' GROUP BY kind';

        foreach ($this->getEntityManager()->getConnection()->fetchAllKeyValue($sql, ['pending' => ProposalStatus::Pending->value] + (null === $ids ? [] : ['projects' => $ids]), null === $ids ? [] : ['projects' => ArrayParameterType::INTEGER]) as $rowKind => $count) {
            $counts[(string) $rowKind] = (int) $count;
        }

        return $counts;
    }

    /**
     * @return list<Proposal>
     */
    public function findPending(?Project $project, ?ProposalKind $kind, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('p')
            ->where('p.status = :status')
            ->setParameter('status', ProposalStatus::Pending)
            ->orderBy('p.createdAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        if (null !== $ids = $this->projectIds($project)) {
            $qb->andWhere('IDENTITY(p.project) IN (:projects)')->setParameter('projects', $ids);
        }
        if (null !== $kind) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }

        /** @var list<Proposal> $results */
        $results = $qb->getQuery()->getResult();

        return $results;
    }

    public function countPending(?Project $project, ?ProposalKind $kind = null): int
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.status = :status')
            ->setParameter('status', ProposalStatus::Pending);

        if (null !== $ids = $this->projectIds($project)) {
            $qb->andWhere('IDENTITY(p.project) IN (:projects)')->setParameter('projects', $ids);
        }
        if (null !== $kind) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<int> $projectIds
     *
     * @return array<int, int>
     */
    public function countPendingByProject(array $projectIds): array
    {
        if ([] === $projectIds) {
            return [];
        }
        $counts = array_fill_keys($projectIds, 0);
        foreach ($this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT project_id, COUNT(*) AS total FROM proposal WHERE status = :pending AND project_id IN (:projects) GROUP BY project_id',
            ['pending' => ProposalStatus::Pending->value, 'projects' => $projectIds],
            ['projects' => ArrayParameterType::INTEGER],
        ) as $row) {
            $counts[(int) $row['project_id']] = (int) $row['total'];
        }

        return $counts;
    }

    public function countPendingAutoApplicable(?Project $project): int
    {
        [$sql, $params, $types] = $this->autoApplicableSql('SELECT COUNT(*)', $project);

        return (int) $this->getEntityManager()->getConnection()->fetchOne($sql, $params, $types);
    }

    /**
     * @return list<Proposal>
     */
    public function findPendingAutoApplicable(?Project $project): array
    {
        [$sql, $params, $types] = $this->autoApplicableSql('SELECT id', $project);
        $ids = array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn($sql.' ORDER BY created_at ASC, id ASC', $params, $types));
        if ([] === $ids) {
            return [];
        }

        /** @var list<Proposal> $proposals */
        $proposals = $this->findBy(['id' => $ids], ['createdAt' => 'ASC', 'id' => 'ASC']);

        return $proposals;
    }

    /**
     * @return array{string, array<string, mixed>, array<string, ArrayParameterType>}
     */
    private function autoApplicableSql(string $select, ?Project $project): array
    {
        $ids = $this->projectIds($project);
        $sql = $select." FROM proposal WHERE status = :pending AND kind = :kind AND (COALESCE(payload->>'reconciliation', 'new') IN (:without_conflict) OR (jsonb_typeof(payload->'score') = 'number' AND (payload->>'score')::double precision BETWEEN :threshold AND :max_score))".(null === $ids ? '' : ' AND project_id IN (:projects)');
        $params = [
            'pending' => ProposalStatus::Pending->value,
            'kind' => ProposalKind::Learning->value,
            'threshold' => ProposalApplier::AUTO_APPLY_SCORE_THRESHOLD,
            'max_score' => ProposalApplier::AUTO_APPLY_SCORE_MAX,
            'without_conflict' => ProposalApplier::WITHOUT_CONFLICT,
        ] + (null === $ids ? [] : ['projects' => $ids]);

        return [$sql, $params, ['without_conflict' => ArrayParameterType::STRING] + (null === $ids ? [] : ['projects' => ArrayParameterType::INTEGER])];
    }

    /**
     * @return list<int>|null the project asked for, else those the caller is limited to; null for every project
     */
    private function projectIds(?Project $project): ?array
    {
        $projects = null === $project ? $this->projectScope->reachable() : [$project];

        return null === $projects ? null : [0, ...array_map(static fn (Project $reached): int => (int) $reached->getId(), $projects)];
    }
}
