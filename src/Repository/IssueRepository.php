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
        $this->lockRow((int) $issue->getId());
        $this->getEntityManager()->refresh($issue);
    }

    /**
     * Returns null when the issue no longer exists.
     */
    public function lockById(int $id): ?Issue
    {
        $issue = $this->lockRow($id) ? $this->find($id) : null;
        if (null !== $issue) {
            $this->getEntityManager()->refresh($issue);
        }

        return $issue;
    }

    /**
     * Returns false when the stored issue no longer has the expected fingerprint. A managed issue has to be refreshed.
     */
    public function moveFingerprint(Issue $issue, string $from, string $to): bool
    {
        $moved = $this->createQueryBuilder('i')
            ->update()
            ->set('i.fingerprint', ':to')
            ->where('i = :issue')
            ->andWhere('i.fingerprint = :from')
            ->setParameter('to', $to)
            ->setParameter('from', $from)
            ->setParameter('issue', $issue)
            ->getQuery()
            ->execute();

        return 1 === $moved;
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
     * Unresolved issues with a pending alert that neither the hourly limit nor another send holds back, the longest waiting first.
     *
     * @return list<Issue>
     */
    public function findWaitingAlerts(\DateTimeImmutable $now, \DateTimeImmutable $notSince): array
    {
        $query = $this->createQueryBuilder('i')
            ->addSelect('p')
            ->addSelect('COALESCE(i.regressedAt, i.firstReceivedAt) AS HIDDEN waitingSince')
            ->join('i.project', 'p')
            ->where('i.status = :status')
            ->andWhere('i.pendingEventId IS NOT NULL')
            ->andWhere('i.lastNotifiedAt IS NULL OR i.lastNotifiedAt <= :notSince')
            ->andWhere('i.alertClaimedUntil IS NULL OR i.alertClaimedUntil <= :now')
            ->orderBy('waitingSince')
            ->addOrderBy('i.id')
            ->setParameter('status', IssueStatus::Unresolved)
            ->setParameter('notSince', $notSince, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);

        return $query->getResult();
    }

    /**
     * Fails with null when another send took the alert, or it changed or stopped being due since it was read.
     * A lease for the same event that ran out means a send without a result, which is counted here. Returns that count.
     */
    public function claimAlert(Issue $issue, \DateTimeImmutable $now, \DateTimeImmutable $notSince, \DateTimeImmutable $until): ?int
    {
        $unconfirmed = $this->getEntityManager()->getConnection()->fetchOne(
            <<<'SQL'
                UPDATE issue
                SET alert_unconfirmed = alert_unconfirmed + CASE WHEN alert_claimed_until IS NOT NULL AND alert_claimed_event = pending_event_id THEN 1 ELSE 0 END,
                    alert_claimed_until = :until,
                    alert_claimed_event = pending_event_id
                WHERE id = :issue AND status = 'unresolved' AND pending_event_id = :event
                    AND (last_notified_at IS NULL OR last_notified_at <= :notSince)
                    AND (alert_claimed_until IS NULL OR alert_claimed_until <= :now)
                RETURNING alert_unconfirmed
            SQL,
            ['issue' => $issue->getId(), 'event' => $issue->getPendingEventId(), 'now' => $now, 'notSince' => $notSince, 'until' => $until],
            ['issue' => ParameterType::INTEGER, 'now' => Types::DATETIME_IMMUTABLE, 'notSince' => Types::DATETIME_IMMUTABLE, 'until' => Types::DATETIME_IMMUTABLE],
        );

        return false === $unconfirmed ? null : (int) $unconfirmed;
    }

    /**
     * The delivery is recorded even when the lease ran out and another send holds the alert now, but only the own lease is ended.
     * Compares the event, so that a change recorded while the alert was being sent stays pending.
     * An alert that is given up is confirmed too, as it may have arrived.
     */
    public function confirmAlert(Issue $issue, \DateTimeImmutable $sentAt, \DateTimeImmutable $lease): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE issue
                SET last_notified_at = GREATEST(last_notified_at, :sentAt),
                    alert_claimed_until = CASE WHEN alert_claimed_until = :lease AND alert_claimed_event = :event THEN NULL ELSE alert_claimed_until END,
                    alert_unconfirmed = CASE WHEN pending_event_id = :event THEN 0 ELSE alert_unconfirmed END,
                    pending_event_id = CASE WHEN pending_event_id = :event THEN NULL ELSE pending_event_id END
                WHERE id = :issue
            SQL,
            ['issue' => $issue->getId(), 'event' => $issue->getPendingEventId(), 'sentAt' => $sentAt, 'lease' => $lease],
            ['issue' => ParameterType::INTEGER, 'sentAt' => Types::DATETIME_IMMUTABLE, 'lease' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * Does nothing once another send holds the alert.
     */
    public function releaseAlert(Issue $issue, \DateTimeImmutable $lease, bool $mayHaveArrived): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE issue
                SET alert_claimed_until = NULL,
                    alert_unconfirmed = CASE WHEN :arrived AND pending_event_id = :event THEN 1 ELSE alert_unconfirmed END
                WHERE id = :issue AND alert_claimed_until = :lease AND alert_claimed_event = :event
            SQL,
            ['issue' => $issue->getId(), 'event' => $issue->getPendingEventId(), 'lease' => $lease, 'arrived' => $mayHaveArrived],
            ['issue' => ParameterType::INTEGER, 'lease' => Types::DATETIME_IMMUTABLE, 'arrived' => ParameterType::BOOLEAN],
        );
    }

    /**
     * Drops those of the due alerts that began to wait before $before and all but the newest $keep of the others. Returns how many.
     * An alert with a running lease or held by the hourly limit is not due. The outer conditions are checked again on a row
     * that another transaction changes meanwhile, which the subquery is not.
     */
    public function dropWaitingAlerts(\DateTimeImmutable $before, int $keep, \DateTimeImmutable $now, \DateTimeImmutable $notSince): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE issue
                SET pending_event_id = NULL, alert_claimed_until = NULL, alert_unconfirmed = 0
                FROM (
                    SELECT id, pending_event_id AS event, COALESCE(regressed_at, first_received_at) AS since,
                        ROW_NUMBER() OVER (ORDER BY COALESCE(regressed_at, first_received_at) DESC, id DESC) AS position
                    FROM issue
                    WHERE status = 'unresolved' AND pending_event_id IS NOT NULL
                        AND (last_notified_at IS NULL OR last_notified_at <= :notSince)
                        AND (alert_claimed_until IS NULL OR alert_claimed_until <= :now)
                ) due
                WHERE issue.id = due.id AND (due.since < :before OR due.position > :keep)
                    AND issue.status = 'unresolved' AND issue.pending_event_id = due.event
                    AND (issue.last_notified_at IS NULL OR issue.last_notified_at <= :notSince)
                    AND (issue.alert_claimed_until IS NULL OR issue.alert_claimed_until <= :now)
            SQL,
            ['before' => $before, 'keep' => $keep, 'now' => $now, 'notSince' => $notSince],
            ['before' => Types::DATETIME_IMMUTABLE, 'keep' => ParameterType::INTEGER, 'now' => Types::DATETIME_IMMUTABLE, 'notSince' => Types::DATETIME_IMMUTABLE],
        );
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

    private function lockRow(int $id): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM issue WHERE id = :issue FOR NO KEY UPDATE',
            ['issue' => $id],
            ['issue' => ParameterType::INTEGER],
        );
    }
}
