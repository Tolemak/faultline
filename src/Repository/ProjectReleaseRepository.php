<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use App\Entity\ProjectRelease;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProjectRelease>
 */
class ProjectReleaseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectRelease::class);
    }

    public function register(Project $project, string $version): int
    {
        $known = $this->findOneByVersion($project, $version);
        if (null === $known) {
            $this->insert($project, $version);
            $known = $this->findOneByVersion($project, $version);
        }

        return $known?->getId() ?? throw new \LogicException('The release was not stored.');
    }

    public function latestId(Project $project): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('MAX(r.id)')
            ->where('r.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function findOneByVersion(Project $project, string $version): ?ProjectRelease
    {
        return $this->findOneBy(['project' => $project, 'version' => $version]);
    }

    private function insert(Project $project, string $version): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO project_release (project_id, version) VALUES (:project, :version)
             ON CONFLICT (project_id, version) DO NOTHING',
            ['project' => $project->getId(), 'version' => $version],
            ['project' => ParameterType::INTEGER, 'version' => ParameterType::STRING],
        );
    }
}
