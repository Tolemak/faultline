<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\IssueSkippedCount;
use App\Entity\Project;
use App\Enum\IssueStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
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

    public function findOneByFingerprint(Project $project, string $fingerprint): ?Issue
    {
        return $this->findOneBy(['project' => $project, 'fingerprint' => $fingerprint]);
    }

    /**
     * Locks the issue until the transaction ends and loads its current state.
     * NO KEY UPDATE still blocks every other update of the row, but not the foreign key check of an inserted event, which could end in a deadlock.
     */
    public function lock(Issue $issue): void
    {
        $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM issue WHERE id = :issue FOR NO KEY UPDATE',
            ['issue' => $issue->getId()],
            ['issue' => ParameterType::INTEGER],
        );
        $this->getEntityManager()->refresh($issue);
    }

    public function incrementEventCount(Issue $issue): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE issue SET event_count = event_count + 1 WHERE id = :issue',
            ['issue' => $issue->getId()],
            ['issue' => ParameterType::INTEGER],
        );
    }

    /**
     * An issue that was notified and has no pending event has nothing new to say, however long ago that was.
     * Fails when the pending event is no longer the one in $issue, or when the issue was resolved or ignored.
     */
    public function claimNotification(Issue $issue, \DateTimeImmutable $at, \DateTimeImmutable $notSince): bool
    {
        $eventId = $issue->getPendingEventId();
        $builder = $this->createQueryBuilder('i')
            ->update()
            ->set('i.lastNotifiedAt', ':at')
            ->where('i = :issue')
            ->andWhere('i.status = :status')
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('issue', $issue)
            ->setParameter('status', IssueStatus::Unresolved);

        if (null === $eventId) {
            $builder->andWhere('i.lastNotifiedAt IS NULL AND i.pendingEventId IS NULL');
        } else {
            $builder->andWhere('i.lastNotifiedAt IS NULL OR i.lastNotifiedAt <= :notSince')
                ->andWhere('i.pendingEventId = :event')
                ->setParameter('notSince', $notSince, Types::DATETIME_IMMUTABLE)
                ->setParameter('event', $eventId, Types::STRING);
        }

        return 1 === $builder->getQuery()->execute();
    }

    /**
     * After a failed claim tells an alert held by the limit, returned with its current state, from one that is not needed any more.
     */
    public function findAwaitingNotification(Issue $issue): ?Issue
    {
        $query = $this->createQueryBuilder('i')
            ->where('i = :issue')
            ->andWhere('i.status = :status')
            ->andWhere('i.pendingEventId = :event')
            ->setParameter('issue', $issue)
            ->setParameter('status', IssueStatus::Unresolved)
            ->setParameter('event', $issue->getPendingEventId(), Types::STRING)
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);

        return $query->getOneOrNullResult();
    }

    /**
     * Compares the event, so that a change recorded while the alert was being sent stays pending.
     */
    public function confirmNotification(Issue $issue): void
    {
        $this->createQueryBuilder('i')
            ->update()
            ->set('i.pendingEventId', 'NULL')
            ->where('i = :issue')
            ->andWhere('i.pendingEventId = :event')
            ->setParameter('event', $issue->getPendingEventId(), Types::STRING)
            ->setParameter('issue', $issue)
            ->getQuery()
            ->execute();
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
    public function findForListing(?Project $project, ?\DateTimeImmutable $since, bool $onlyNew, ?IssueStatus $status, int $limit): array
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
            $received = \sprintf(
                'EXISTS (SELECT e.id FROM %s e WHERE e.issue = i AND e.receivedAt >= :since) OR EXISTS (SELECT s.id FROM %s s WHERE s.issue = i AND s.lastReceivedAt >= :since)',
                Event::class,
                IssueSkippedCount::class,
            );
            $builder->andWhere($onlyNew ? 'i.firstReceivedAt >= :since' : $received)
                ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $status) {
            $builder->andWhere('i.status = :status')->setParameter('status', $status);
        }

        return $builder->getQuery()->getResult();
    }
}
