<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Project;
use App\Query\MonitorOverviewQuery;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MonitorController extends AbstractController
{
    #[Route('/projects/{slug}/monitors', name: 'app_monitors', methods: ['GET'])]
    public function index(#[MapEntity(mapping: ['slug' => 'slug'])] Project $project, MonitorOverviewQuery $query): Response
    {
        return $this->render('monitor/index.html.twig', [
            'project' => $project,
            'overviews' => $query->forProject($project),
        ]);
    }
}
