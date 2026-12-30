<?php

declare(strict_types=1);

namespace App\Maintenance;

use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Enum\IssueStatus;
use App\Enum\MonitorState;
use App\Notification\ThrottledIssueNotifier;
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
        $monitors = 0;
        foreach ($this->projects->findAllOrdered() as $project) {
            $cutoff = $this->clock->now()->modify(\sprintf('-%d days', $project->getRetentionDays()));
            $events += (int) $this->connection->executeStatement(
                // The event of an alert that is still being retried stays, and with it the issue.
                'DELETE FROM event e WHERE e.project_id = :project AND e.received_at < :cutoff AND NOT EXISTS (
                    SELECT 1 FROM issue i WHERE i.id = e.issue_id AND i.pending_event_id = e.event_id AND i.status = :unresolved
                        AND COALESCE(i.regressed_at, i.first_received_at) >= :alerting)',
                [
                    'project' => $project->getId(),
                    'cutoff' => $cutoff->format('Y-m-d H:i:s'),
                    'unresolved' => IssueStatus::Unresolved->value,
                    'alerting' => $this->clock->now()->modify(\sprintf('-%d seconds', ThrottledIssueNotifier::MAX_AGE_SECONDS))->format('Y-m-d H:i:s'),
                ],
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
            $this->purgeRuns($project, $cutoff);
            $monitors += $this->purgeMonitors($project, $cutoff);
        }

        $issues = $this->connection->transactional($this->deleteEmptyIssues(...));

        $cutoff = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify(\sprintf('-%d days', Project::DEFAULT_RETENTION_DAYS));
        $failed = (int) $this->connection->executeStatement(
            "DELETE FROM messenger_messages WHERE queue_name = 'failed' AND created_at < :cutoff",
            ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );

        return new PurgeResult($events, $issues, $monitors, $failed);
    }

    /**
     * An open run stays until the worker settles its timeout, which never happens to a run older than the watch.
     */
    private function purgeRuns(Project $project, \DateTimeImmutable $cutoff): void
    {
        $this->connection->executeStatement(
            'DELETE FROM monitor_run r USING monitor m
             WHERE r.monitor_id = m.id AND m.project_id = :project AND r.started_at < :cutoff
               AND (r.status <> :open OR (r.times_out_at < :now AND r.started_at < (SELECT w.watched_since FROM monitor_watch w)))',
            [
                'project' => $project->getId(),
                'cutoff' => $cutoff->format('Y-m-d H:i:s'),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'open' => CheckInStatus::InProgress->value,
            ],
            ['project' => ParameterType::INTEGER],
        );
    }

    private function purgeMonitors(Project $project, \DateTimeImmutable $cutoff): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM monitor m
             WHERE m.project_id = :project AND m.last_check_in_at < :cutoff
               AND (m.next_expected_at IS NULL OR (m.state = :missed AND m.state_since < :cutoff))
               AND NOT EXISTS (SELECT 1 FROM monitor_run r WHERE r.monitor_id = m.id AND r.status = :open)',
            [
                'project' => $project->getId(),
                'cutoff' => $cutoff->format('Y-m-d H:i:s'),
                'missed' => MonitorState::Missed->value,
                'open' => CheckInStatus::InProgress->value,
            ],
            ['project' => ParameterType::INTEGER],
        );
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
