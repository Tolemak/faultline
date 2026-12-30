<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MonitorWatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MonitorWatch>
 */
class MonitorWatchRepository extends ServiceEntityRepository
{
    public const int TICK_SECONDS = 60;
    public const int BREAK_SECONDS = 120;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MonitorWatch::class);
    }

    /**
     * Only one worker gets each tick. A longer break between ticks starts the watch again.
     */
    public function claimTick(\DateTimeImmutable $at): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO monitor_watch (id, ticked_at, watched_since) VALUES (:id, :at, :at)
             ON CONFLICT (id) DO UPDATE SET
                 ticked_at = excluded.ticked_at,
                 watched_since = CASE WHEN monitor_watch.ticked_at < :break THEN excluded.watched_since ELSE monitor_watch.watched_since END
             WHERE monitor_watch.ticked_at <= :due',
            [
                'id' => MonitorWatch::ID,
                'at' => $at,
                'break' => $at->modify(\sprintf('-%d seconds', self::BREAK_SECONDS)),
                'due' => $at->modify(\sprintf('-%d seconds', self::TICK_SECONDS)),
            ],
            ['at' => Types::DATETIME_IMMUTABLE, 'break' => Types::DATETIME_IMMUTABLE, 'due' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function watchedSince(): ?\DateTimeImmutable
    {
        /** @var array{watchedSince: \DateTimeImmutable}|null $row */
        $row = $this->createQueryBuilder('w')->select('w.watchedSince')->getQuery()->getOneOrNullResult();

        return $row['watchedSince'] ?? null;
    }
}
