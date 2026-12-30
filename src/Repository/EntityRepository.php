<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * A repository names its entity instead of repeating the constructor.
 *
 * @template TEntity of object
 *
 * @extends ServiceEntityRepository<TEntity>
 */
abstract class EntityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, $this->entity());
    }

    /**
     * @return class-string<TEntity>
     */
    abstract protected function entity(): string;
}
