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
     * Workers that meet a new monitor at the same time queue on its project, so only one of them creates it
     * and the project never gets more monitors than allowed. Returns null when there is no room for a new one.
     */
    public function lockOrCreate(Project $project, string $slug, string $environment, \DateTimeImmutable $at): ?Monitor
    {
        $monitor = $this->lockKnown($project, $slug, $environment);
        if (null !== $monitor) {
            return $monitor;
        }

        $this->getEntityManager()->lock($project, LockMode::PESSIMISTIC_WRITE);

        return $this->lockKnown($project, $slug, $environment) ?? $this->create($project, $slug, $environment, $at);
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
    public function findForListing(Project $project, int $limit, int $offset): array
    {
        return $this->createQueryBuilder('m')
            ->addSelect('CASE WHEN m.state IN (:calm) THEN 1 ELSE 0 END AS HIDDEN calm')
            ->where('m.project = :project')
            ->orderBy('calm', 'ASC')
            ->addOrderBy('m.slug', 'ASC')
            ->addOrderBy('m.environment', 'ASC')
            ->setParameter('project', $project)
            ->setParameter('calm', [MonitorState::Waiting, MonitorState::Ok])
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    private function lockKnown(Project $project, string $slug, string $environment): ?Monitor
    {
        $id = $this->findOneBy(['project' => $project, 'slug' => $slug, 'environment' => $environment])?->getId();

        return null === $id ? null : $this->lock($id);
    }

    private function create(Project $project, string $slug, string $environment, \DateTimeImmutable $at): ?Monitor
    {
        if ($this->count(['project' => $project]) >= Monitor::MAX_PER_PROJECT) {
            return null;
        }

        $monitor = new Monitor($project, $slug, $environment, $at);
        $this->getEntityManager()->persist($monitor);

        return $monitor;
    }
}
