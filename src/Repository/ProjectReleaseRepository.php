<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use App\Entity\ProjectRelease;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends EntityRepository<ProjectRelease>
 */
class ProjectReleaseRepository extends EntityRepository
{
    public const int MAX_PER_PROJECT = 5000;

    public function __construct(ManagerRegistry $registry, private readonly ProjectRepository $projects)
    {
        parent::__construct($registry);
    }

    protected function entity(): string
    {
        return ProjectRelease::class;
    }

    public function isKnown(Project $project, string $version): bool
    {
        return null !== $this->findIdByVersion($project, $version);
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
        $this->projects->lock($project);

        return (int) $this->createQueryBuilder('r')
            ->select('MAX(r.id)')
            ->where('r.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function registerNew(Project $project, string $version): ?int
    {
        $this->projects->lock($project);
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
