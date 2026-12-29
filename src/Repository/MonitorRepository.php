<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Monitor;
use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Enum\MonitorState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Monitor>
 */
class MonitorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Monitor::class);
    }

    public function lock(int $id): ?Monitor
    {
        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * Workers that meet a new monitor at the same time queue on its project, so only one of them creates it.
     */
    public function lockOrCreate(Project $project, string $slug, string $environment, \DateTimeImmutable $at): Monitor
    {
        $criteria = ['project' => $project, 'slug' => $slug, 'environment' => $environment];

        $id = $this->findOneBy($criteria)?->getId();
        if (null === $id) {
            $this->getEntityManager()->lock($project, LockMode::PESSIMISTIC_WRITE);
            $id = $this->findOneBy($criteria)?->getId();
        }

        $monitor = null === $id ? null : $this->lock($id);
        if (null === $monitor) {
            $monitor = new Monitor($project, $slug, $environment, $at);
            $this->getEntityManager()->persist($monitor);
        }

        return $monitor;
    }

    /**
     * @return list<int>
     */
    public function findDueIds(\DateTimeImmutable $at, \DateTimeImmutable $watchedSince): array
    {
        /** @var list<int> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT m.id FROM monitor m
             WHERE m.next_expected_at + make_interval(mins => m.margin_minutes) <= :at
                OR EXISTS (
                    SELECT 1 FROM monitor_run r
                    WHERE r.monitor_id = m.id AND r.status = :open AND r.times_out_at < :at AND r.started_at >= :watchedSince
                )
             ORDER BY m.id',
            ['at' => $at, 'watchedSince' => $watchedSince, 'open' => CheckInStatus::InProgress->value],
            ['at' => Types::DATETIME_IMMUTABLE, 'watchedSince' => Types::DATETIME_IMMUTABLE],
        );

        return $ids;
    }

    /**
     * @return list<Monitor>
     */
    public function findForListing(Project $project): array
    {
        return $this->createQueryBuilder('m')
            ->addSelect('CASE WHEN m.state IN (:calm) THEN 1 ELSE 0 END AS HIDDEN calm')
            ->where('m.project = :project')
            ->orderBy('calm', 'ASC')
            ->addOrderBy('m.slug', 'ASC')
            ->addOrderBy('m.environment', 'ASC')
            ->setParameter('project', $project)
            ->setParameter('calm', [MonitorState::Waiting, MonitorState::Ok])
            ->getQuery()
            ->getResult();
    }
}
