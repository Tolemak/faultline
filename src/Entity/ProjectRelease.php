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
    use BelongsToProject;

    /**
     * A release is kept after its events are gone and is not masked, so only a plain version name is stored:
     * no "=", slash, space or "user:password@". The migration that copies old releases applies the same rule.
     */
    public const string SAFE_VERSION = '^(?![^@]*:.*@)[A-Za-z0-9._+@~:()-]+$';

    #[ORM\Column(length: 200)]
    private string $version;

    public function __construct(Project $project, string $version)
    {
        $this->project = $project;
        $this->version = $version;
    }

    public function getVersion(): string
    {
        return $this->version;
    }
}
