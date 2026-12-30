<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Project>
 */
class ProjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Project::class);
    }

    public function findOneBySlug(string $slug): ?Project
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * @return list<Project>
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    /**
     * Take it before a lock on a monitor or an issue of the project. NO KEY UPDATE lets workers insert events of the project,
     * FOR UPDATE would deadlock with them.
     */
    public function lock(Project $project): void
    {
        $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT id FROM project WHERE id = :project FOR NO KEY UPDATE',
            ['project' => $project->getId()],
            ['project' => ParameterType::INTEGER],
        );
    }

    public function save(Project $project): void
    {
        $this->getEntityManager()->persist($project);
        $this->getEntityManager()->flush();
    }
}
