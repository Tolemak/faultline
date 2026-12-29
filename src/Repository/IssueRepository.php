<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\IssueStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Issue>
 */
class IssueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Issue::class);
    }

    public function lockByFingerprint(Project $project, string $fingerprint): ?Issue
    {
        return $this->lockOne(
            $this->createQueryBuilder('i')
                ->where('i.project = :project')
                ->andWhere('i.fingerprint = :fingerprint')
                ->setParameter('project', $project)
                ->setParameter('fingerprint', $fingerprint),
        );
    }

    public function lockById(int $id): ?Issue
    {
        return $this->lockOne($this->createQueryBuilder('i')->where('i.id = :id')->setParameter('id', $id));
    }

    public function incrementEventCount(Issue $issue): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE issue SET event_count = event_count + 1 WHERE id = :issue',
            ['issue' => $issue->getId()],
            ['issue' => ParameterType::INTEGER],
        );
    }

    public function claimNotification(Issue $issue, \DateTimeImmutable $at, \DateTimeImmutable $notSince): bool
    {
        $claimed = $this->createQueryBuilder('i')
            ->update()
            ->set('i.lastNotifiedAt', ':at')
            ->where('i = :issue')
            ->andWhere('i.lastNotifiedAt IS NULL OR i.lastNotifiedAt <= :notSince')
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('notSince', $notSince, Types::DATETIME_IMMUTABLE)
            ->setParameter('issue', $issue)
            ->getQuery()
            ->execute();

        return 1 === $claimed;
    }

    public function releaseNotification(Issue $issue, \DateTimeImmutable $claimedAt): void
    {
        $this->createQueryBuilder('i')
            ->update()
            ->set('i.lastNotifiedAt', 'NULL')
            ->where('i = :issue')
            ->andWhere('i.lastNotifiedAt = :claimedAt')
            ->setParameter('claimedAt', $claimedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('issue', $issue)
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<Issue>
     */
    public function findForListing(?Project $project, ?\DateTimeImmutable $since, bool $bySinceFirstSeen, ?IssueStatus $status, int $limit): array
    {
        $builder = $this->createQueryBuilder('i')
            ->addSelect('p')
            ->join('i.project', 'p')
            ->orderBy('i.lastSeen', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $project) {
            $builder->andWhere('i.project = :project')->setParameter('project', $project);
        }
        if (null !== $since) {
            $builder->andWhere($bySinceFirstSeen ? 'i.firstSeen >= :since' : 'i.lastSeen >= :since')
                ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $status) {
            $builder->andWhere('i.status = :status')->setParameter('status', $status);
        }

        return $builder->getQuery()->getResult();
    }

    /**
     * Holds the row until the transaction ends and overwrites a managed entity with the stored values.
     */
    private function lockOne(QueryBuilder $builder): ?Issue
    {
        return $builder->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
