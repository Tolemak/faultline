<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

trait MonitorFixtures
{
    private static function fillMonitors(ContainerInterface $container, Project $project, int $count): void
    {
        $container->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            "INSERT INTO monitor (project_id, slug, environment, margin_minutes, max_runtime_minutes, state, state_since, last_check_in_at)
             SELECT CAST(:project AS INT), 'job-' || LPAD(CAST(n AS TEXT), 3, '0'), 'production', 1, 30, 'ok', TIMESTAMP '2026-06-01 02:00', TIMESTAMP '2026-06-01 02:00'
             FROM GENERATE_SERIES(1, CAST(:count AS INT)) n",
            ['project' => $project->getId(), 'count' => $count],
        );
    }
}
