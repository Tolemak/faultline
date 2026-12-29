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

    public function forProject(Project $project, int $page): MonitorPage
    {
        $total = $this->monitors->count(['project' => $project]);
        $pages = max(1, (int) ceil($total / MonitorPage::PER_PAGE));
        $page = max(1, min($page, $pages));
        $monitors = $this->monitors->findForListing($project, MonitorPage::PER_PAGE, ($page - 1) * MonitorPage::PER_PAGE);

        return new MonitorPage($this->overviews($project, $monitors), $total, $page, $pages);
    }

    /**
     * @param list<Monitor> $monitors
     *
     * @return list<MonitorOverview>
     */
    private function overviews(Project $project, array $monitors): array
    {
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
