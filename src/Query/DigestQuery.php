<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Issue;
use App\Enum\IssueStatus;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class DigestQuery
{
    public const int WINDOW_HOURS = 24;
    private const int LIMIT = 20;
    private const int TOP = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urls,
        private PipelineQuery $pipeline,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $to = $this->clock->now();
        $from = $to->modify(\sprintf('-%d hours', self::WINDOW_HOURS));
        $recentEvents = $this->recentEventCounts($from, $to);
        $queue = $this->pipeline->queue($to);

        return [
            'generated_at' => $to->format(\DATE_ATOM),
            'window' => ['from' => $from->format(\DATE_ATOM), 'to' => $to->format(\DATE_ATOM), 'hours' => self::WINDOW_HOURS],
            'totals' => [
                'events' => array_sum($recentEvents),
                'open_issues' => $this->openIssues(),
            ],
            'new_issues' => $this->present($this->issuesInWindow('firstReceivedAt', $from, $to), $recentEvents),
            'regressions' => $this->present($this->issuesInWindow('regressedAt', $from, $to), $recentEvents),
            'top_issues' => $this->present($this->loadIssues(array_slice(array_keys($recentEvents), 0, self::TOP)), $recentEvents),
            'pipeline' => [
                'waiting' => $queue->waiting,
                'oldest_waiting_seconds' => $queue->oldestWaitingSeconds,
                'failed' => $queue->failed,
            ],
        ];
    }

    /**
     * @return list<Issue>
     */
    private function issuesInWindow(string $field, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<Issue> $issues */
        $issues = $this->entityManager->createQueryBuilder()
            ->select('i', 'p')
            ->from(Issue::class, 'i')
            ->join('i.project', 'p')
            ->where(\sprintf('i.%s >= :from', $field))
            ->andWhere(\sprintf('i.%s <= :to', $field))
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('i.'.$field, 'DESC')
            ->setMaxResults(self::LIMIT)
            ->getQuery()
            ->getResult();

        return $issues;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Issue>
     */
    private function loadIssues(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Issue> $issues */
        $issues = $this->entityManager->createQueryBuilder()
            ->select('i', 'p')
            ->from(Issue::class, 'i')
            ->join('i.project', 'p')
            ->where('i.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $order = array_flip($ids);
        usort($issues, static fn (Issue $a, Issue $b): int => $order[(int) $a->getId()] <=> $order[(int) $b->getId()]);

        return $issues;
    }

    /**
     * Events over the daily limit are counted per hour, so the hour in which the window starts counts whole.
     *
     * @return array<int, int>
     */
    private function recentEventCounts(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT counted.issue_id, SUM(counted.events) AS events
                FROM (
                    SELECT issue_id, COUNT(*) AS events
                    FROM event
                    WHERE received_at >= :from AND received_at <= :to
                    GROUP BY issue_id
                    UNION ALL
                    SELECT issue_id, count
                    FROM issue_skipped_count
                    WHERE last_received_at >= :from AND hour <= :to
                ) counted
                GROUP BY counted.issue_id
                ORDER BY events DESC, counted.issue_id DESC
                SQL,
            ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')],
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['issue_id']] = (int) $row['events'];
        }

        return $counts;
    }

    private function openIssues(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM issue WHERE status = :status', ['status' => IssueStatus::Unresolved->value]);
    }

    /**
     * @param list<Issue>     $issues
     * @param array<int, int> $recentEvents
     *
     * @return list<array<string, mixed>>
     */
    private function present(array $issues, array $recentEvents): array
    {
        return array_map(fn (Issue $issue): array => [
            'id' => $issue->getId(),
            'project' => ['slug' => $issue->getProject()->getSlug(), 'name' => $issue->getProject()->getName()],
            'title' => $issue->getTitle(),
            'culprit' => $issue->getCulprit(),
            'level' => $issue->getLevel()->value,
            'status' => $issue->getStatus()->value,
            'events' => $issue->getEventCount(),
            'events_in_window' => $recentEvents[(int) $issue->getId()] ?? 0,
            'first_seen' => $issue->getFirstSeen()->format(\DATE_ATOM),
            'last_seen' => $issue->getLastSeen()->format(\DATE_ATOM),
            'url' => $this->urls->generate('app_issue', ['slug' => $issue->getProject()->getSlug(), 'id' => $issue->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
        ], $issues);
    }
}
