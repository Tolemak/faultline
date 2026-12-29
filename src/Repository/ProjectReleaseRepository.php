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
    public const int MAX_PER_PROJECT = 5000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectRelease::class);
    }

    /**
     * Call it in a transaction: a new release holds the project lock until the end. Returns null for a new release over the limit.
     */
    public function register(Project $project, string $version): ?int
    {
        return $this->findIdByVersion($project, $version) ?? $this->registerNew($project, $version);
    }

    /**
     * Call it in a transaction: no release can be added to the project until the end. Returns 0 when there is none.
     */
    public function lockLatestId(Project $project): int
    {
        $this->lockProject($project);

        return (int) $this->createQueryBuilder('r')
            ->select('MAX(r.id)')
            ->where('r.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function registerNew(Project $project, string $version): ?int
    {
        $this->lockProject($project);
        $id = $this->findIdByVersion($project, $version);
        if (null !== $id || $this->count(['project' => $project]) >= self::MAX_PER_PROJECT) {
            return $id;
        }

        $this->insert($project, $version);

        return $this->findIdByVersion($project, $version) ?? throw new \LogicException('The release was not stored.');
    }

    private function findIdByVersion(Project $project, string $version): ?int
    {
        return $this->findOneBy(['project' => $project, 'version' => $version])?->getId();
    }

    /**
     * NO KEY UPDATE lets other workers insert events of the project, FOR UPDATE would deadlock with them.
     */
    private function lockProject(Project $project): void
    {
        $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT id FROM project WHERE id = :project FOR NO KEY UPDATE',
            ['project' => $project->getId()],
            ['project' => ParameterType::INTEGER],
        );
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
