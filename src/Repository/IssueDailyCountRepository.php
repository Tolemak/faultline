<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Issue;
use App\Entity\IssueDailyCount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IssueDailyCount>
 */
class IssueDailyCountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IssueDailyCount::class);
    }

    /**
     * Returns the new count of the day. The row stays locked until the transaction ends, so no two workers get the same number.
     */
    public function increment(Issue $issue, \DateTimeImmutable $day): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'INSERT INTO issue_daily_count (issue_id, day, count) VALUES (:issue, :day, 1)
             ON CONFLICT (issue_id, day) DO UPDATE SET count = issue_daily_count.count + 1
             RETURNING count',
            ['issue' => $issue->getId(), 'day' => $day->format('Y-m-d')],
            ['issue' => ParameterType::INTEGER, 'day' => ParameterType::STRING],
        );
    }

    /**
     * Counts an event over the daily limit in the hour it was received.
     */
    public function incrementSkipped(Issue $issue, \DateTimeImmutable $receivedAt): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO issue_skipped_count (issue_id, hour, count, last_received_at) VALUES (:issue, :hour, 1, :receivedAt)
             ON CONFLICT (issue_id, hour) DO UPDATE SET count = issue_skipped_count.count + 1,
                 last_received_at = GREATEST(issue_skipped_count.last_received_at, EXCLUDED.last_received_at)',
            ['issue' => $issue->getId(), 'hour' => $receivedAt->format('Y-m-d H:00:00'), 'receivedAt' => $receivedAt->format('Y-m-d H:i:s')],
            ['issue' => ParameterType::INTEGER],
        );
    }
}
