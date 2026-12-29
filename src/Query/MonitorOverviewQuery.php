<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Monitor;
use App\Entity\Project;
use App\Repository\IssueRepository;
use App\Repository\MonitorRepository;

final readonly class MonitorOverviewQuery
{
    public function __construct(
        private MonitorRepository $monitors,
        private IssueRepository $issues,
    ) {
    }

    /**
     * @return list<MonitorOverview>
     */
    public function forProject(Project $project): array
    {
        $monitors = $this->monitors->findForListing($project);

        $issues = [];
        $fingerprints = array_map(static fn (Monitor $monitor): string => $monitor->getFingerprint(), $monitors);
        foreach ($this->issues->findBy(['project' => $project, 'fingerprint' => $fingerprints]) as $issue) {
            $issues[$issue->getFingerprint()] = $issue;
        }

        return array_map(
            static fn (Monitor $monitor): MonitorOverview => new MonitorOverview($monitor, $issues[$monitor->getFingerprint()] ?? null),
            $monitors,
        );
    }
}
