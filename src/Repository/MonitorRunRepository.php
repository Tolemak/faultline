<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Enum\CheckInStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MonitorRun>
 */
class MonitorRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MonitorRun::class);
    }

    public function findOneByCheckInId(Monitor $monitor, string $checkInId): ?MonitorRun
    {
        return $this->findOneBy(['monitor' => $monitor, 'checkInId' => $checkInId]);
    }

    /**
     * @return list<MonitorRun>
     */
    public function findOverdue(Monitor $monitor, \DateTimeImmutable $at, \DateTimeImmutable $watchedSince): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.monitor = :monitor')
            ->andWhere('r.status = :open')
            ->andWhere('r.timesOutAt < :at')
            ->andWhere('r.startedAt >= :watchedSince')
            ->orderBy('r.startedAt', 'ASC')
            ->setParameter('monitor', $monitor)
            ->setParameter('open', CheckInStatus::InProgress)
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('watchedSince', $watchedSince, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();
    }
}
