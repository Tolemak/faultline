<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Event;
use App\Entity\Issue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EventQuery
{
    public const int TAG_EVENTS = 1000;
    private const int TAG_KEYS = 8;
    private const int TAG_VALUES = 5;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
    ) {
    }

    /**
     * Events over the daily limit, which were counted but not stored. Purged together with the events of the same age.
     */
    public function countSkipped(Issue $issue): int
    {
        return (int) $this->connection->fetchOne('SELECT COALESCE(SUM(count), 0) FROM issue_skipped_count WHERE issue_id = :issue', ['issue' => $issue->getId()]);
    }

    /**
     * Counts stored events only, for paging through them. Issue::getEventCount() has all of them.
     */
    public function count(Issue $issue): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(Event::class, 'e')
            ->where('e.issue = :issue')
            ->setParameter('issue', $issue)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function nth(Issue $issue, int $offset): ?Event
    {
        /** @var Event|null $event */
        $event = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(Event::class, 'e')
            ->where('e.issue = :issue')
            ->setParameter('issue', $issue)
            ->orderBy('e.receivedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $event;
    }

    /**
     * Covers the newest TAG_EVENTS stored events.
     *
     * @return array<string, list<array{value: string, count: int, share: float}>>
     */
    public function tagBreakdown(Issue $issue): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT ranked.key, ranked.value, ranked.hits, ranked.total
                FROM (
                    SELECT t.key, t.value, COUNT(*) AS hits,
                        SUM(COUNT(*)) OVER (PARTITION BY t.key) AS total,
                        DENSE_RANK() OVER (ORDER BY t.key) AS key_rank,
                        ROW_NUMBER() OVER (PARTITION BY t.key ORDER BY COUNT(*) DESC, t.value) AS value_rank
                    FROM (
                        SELECT tags FROM event WHERE issue_id = :issue ORDER BY received_at DESC, id DESC LIMIT :events
                    ) e, LATERAL (
                        SELECT o.key, o.value
                        FROM jsonb_each_text(CASE WHEN jsonb_typeof(e.tags) = 'object' THEN e.tags ELSE '{}'::jsonb END) AS o(key, value)
                        UNION ALL
                        SELECT (l.position - 1)::text, l.value
                        FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(e.tags) = 'array' THEN e.tags ELSE '[]'::jsonb END) WITH ORDINALITY AS l(value, position)
                    ) AS t(key, value)
                    GROUP BY t.key, t.value
                ) ranked
                WHERE ranked.key_rank <= :keys AND ranked.value_rank <= :values
                ORDER BY ranked.key_rank, ranked.value_rank
                SQL,
            ['issue' => $issue->getId(), 'events' => self::TAG_EVENTS, 'keys' => self::TAG_KEYS, 'values' => self::TAG_VALUES],
        );

        $breakdown = [];
        foreach ($rows as $row) {
            $hits = (int) $row['hits'];
            $breakdown[(string) $row['key']][] = ['value' => (string) $row['value'], 'count' => $hits, 'share' => (float) ($hits / (int) $row['total'])];
        }

        return $breakdown;
    }
}
