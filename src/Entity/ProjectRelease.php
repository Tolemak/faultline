<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectReleaseRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A release the project has reported. A higher id means that the project saw it later.
 */
#[ORM\Entity(repositoryClass: ProjectReleaseRepository::class)]
#[ORM\Table(name: 'project_release')]
#[ORM\UniqueConstraint(name: 'project_release_project_version', columns: ['project_id', 'version'])]
#[ORM\Index(name: 'project_release_project', columns: ['project_id'])]
class ProjectRelease
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Project $project;

    #[ORM\Column(length: 200)]
    private string $version;

    public function __construct(Project $project, string $version)
    {
        $this->project = $project;
        $this->version = $version;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getVersion(): string
    {
        return $this->version;
    }
}
