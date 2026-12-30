<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Issue;
use App\Entity\IssueSkippedCount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IssueSkippedCount>
 */
class IssueSkippedCountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IssueSkippedCount::class);
    }

    public function increment(Issue $issue, \DateTimeImmutable $receivedAt): void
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
