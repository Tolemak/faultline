<?php

declare(strict_types=1);

namespace App\Query;

use Doctrine\DBAL\Connection;

final readonly class PipelineQuery
{
    private const string FAILED_QUEUE = 'failed';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Reads only columns of the queue index. A message waits from the moment it is due until it is
     * handled, so one held by a crashed worker still counts and a planned retry does not. Every queue
     * but the failed one counts, because the transport DSN can set any queue name.
     */
    public function queue(\DateTimeImmutable $now): QueueStatus
    {
        $utc = new \DateTimeZone('UTC');
        $waiting = $this->connection->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE available_at <= :now) AS waiting,
                    COUNT(*) FILTER (WHERE available_at > :now) AS delayed,
                    MIN(available_at) FILTER (WHERE available_at <= :now) AS oldest
             FROM messenger_messages WHERE queue_name <> :failed',
            ['now' => $now->setTimezone($utc)->format('Y-m-d H:i:s'), 'failed' => self::FAILED_QUEUE],
        ) ?: [];
        $failed = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS failed, MAX(available_at) AS newest FROM messenger_messages WHERE queue_name = :queue',
            ['queue' => self::FAILED_QUEUE],
        ) ?: [];

        return new QueueStatus(
            self::integer($waiting['waiting'] ?? null),
            self::age($waiting['oldest'] ?? null, $utc, $now),
            self::integer($waiting['delayed'] ?? null),
            self::integer($failed['failed'] ?? null),
            self::age($failed['newest'] ?? null, $utc, $now),
        );
    }

    /**
     * The last event or check-in received, without the incidents that Faultline makes itself for monitors (platform "cron").
     * One probe of the (issue_id, received_at) index per issue instead of a scan of the event table.
     * Events over the daily limit are not stored, so their time of receipt counts too.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function lastEvents(\DateTimeZone $timezone): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT seen.project_id, MAX(seen.received_at) AS received_at
             FROM (
                 SELECT i.project_id, last.received_at
                 FROM issue i
                 CROSS JOIN LATERAL (
                     (SELECT e.received_at FROM event e WHERE e.issue_id = i.id AND e.platform <> 'cron' ORDER BY e.received_at DESC LIMIT 1)
                     UNION ALL
                     SELECT s.last_received_at FROM issue_skipped_count s
                     WHERE s.issue_id = i.id AND NOT EXISTS (SELECT 1 FROM event c WHERE c.issue_id = i.id AND c.platform = 'cron')
                 ) last
                 UNION ALL
                 SELECT project_id, last_check_in_at FROM monitor
             ) seen
             GROUP BY seen.project_id",
        );

        $lastEvents = [];
        foreach ($rows as $row) {
            $receivedAt = self::time($row['received_at'] ?? null, $timezone);
            if (null !== $receivedAt) {
                $lastEvents[self::integer($row['project_id'] ?? null)] = $receivedAt;
            }
        }

        return $lastEvents;
    }

    public function databaseBytes(): int
    {
        return self::integer($this->connection->fetchOne('SELECT pg_database_size(current_database())'));
    }

    private static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('The database returned no number.');
        }

        return (int) $value;
    }

    private static function age(mixed $value, \DateTimeZone $timezone, \DateTimeImmutable $now): ?int
    {
        $time = self::time($value, $timezone);

        return null === $time ? null : max(0, $now->getTimestamp() - $time->getTimestamp());
    }

    private static function time(mixed $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value, $timezone) : null;
    }
}
