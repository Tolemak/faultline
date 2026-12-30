<?php

declare(strict_types=1);

namespace App\Maintenance;

use App\Entity\Project;
use App\Enum\IssueStatus;
use App\Repository\ProjectRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;

final readonly class Purger
{
    private const int DELETE_BATCH = 1000;
    private const string EMPTY_ISSUE = 'i.status <> :ignored
        AND NOT EXISTS (SELECT 1 FROM event e WHERE e.issue_id = i.id)
        AND NOT EXISTS (SELECT 1 FROM issue_skipped_count s WHERE s.issue_id = i.id)';

    public function __construct(
        private ProjectRepository $projects,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function purge(): PurgeResult
    {
        $events = 0;
        foreach ($this->projects->findAllOrdered() as $project) {
            $cutoff = $this->clock->now()->modify(\sprintf('-%d days', $project->getRetentionDays()));
            $events += (int) $this->connection->executeStatement(
                'DELETE FROM event WHERE project_id = :project AND received_at < :cutoff',
                ['project' => $project->getId(), 'cutoff' => $cutoff->format('Y-m-d H:i:s')],
                ['project' => ParameterType::INTEGER],
            );
            $this->connection->executeStatement(
                'DELETE FROM issue_skipped_count s USING issue i WHERE s.issue_id = i.id AND i.project_id = :project AND s.last_received_at < :cutoff',
                ['project' => $project->getId(), 'cutoff' => $cutoff->format('Y-m-d H:i:s')],
                ['project' => ParameterType::INTEGER],
            );
            $this->connection->executeStatement(
                'DELETE FROM issue_daily_count c USING issue i WHERE c.issue_id = i.id AND i.project_id = :project AND c.day < :cutoff',
                ['project' => $project->getId(), 'cutoff' => $cutoff->format('Y-m-d')],
                ['project' => ParameterType::INTEGER],
            );
        }

        $issues = $this->connection->transactional($this->deleteEmptyIssues(...));

        $cutoff = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify(\sprintf('-%d days', Project::DEFAULT_RETENTION_DAYS));
        $failed = (int) $this->connection->executeStatement(
            "DELETE FROM messenger_messages WHERE queue_name = 'failed' AND created_at < :cutoff",
            ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );

        return new PurgeResult($events, $issues, $failed);
    }

    /**
     * An event may be committed after the first query took its snapshot and before it locked the issue.
     * The second query sees that event, and the lock keeps new ones out until the transaction ends.
     */
    private function deleteEmptyIssues(): int
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT i.id FROM issue i WHERE '.self::EMPTY_ISSUE.' FOR UPDATE OF i SKIP LOCKED',
            ['ignored' => IssueStatus::Ignored->value],
        );

        $deleted = 0;
        foreach (array_chunk($ids, self::DELETE_BATCH) as $batch) {
            $deleted += (int) $this->connection->executeStatement(
                'DELETE FROM issue i WHERE i.id IN (:ids) AND '.self::EMPTY_ISSUE,
                ['ids' => $batch, 'ignored' => IssueStatus::Ignored->value],
                ['ids' => ArrayParameterType::INTEGER],
            );
        }

        return $deleted;
    }
}
