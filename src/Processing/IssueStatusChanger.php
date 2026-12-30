<?php

declare(strict_types=1);

namespace App\Processing;

use App\Entity\Issue;
use App\Enum\IssueAction;
use App\Repository\IssueRepository;
use App\Repository\ProjectReleaseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class IssueStatusChanger
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private IssueRepository $issues,
        private ProjectReleaseRepository $releases,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Locks the project before the issue, in the same order as EventRecorder. Returns false when the issue no longer exists.
     */
    public function change(Issue $issue, IssueAction $action): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($issue, $action): bool {
            $latestReleaseId = IssueAction::ResolveInNextRelease === $action ? $this->releases->lockLatestId($issue->getProject()) : 0;
            $locked = $this->issues->lockById((int) $issue->getId());
            if (null === $locked) {
                return false;
            }

            $now = $this->clock->now();
            match ($action) {
                IssueAction::Resolve => $locked->resolve($now),
                IssueAction::ResolveInNextRelease => $locked->resolveInNextRelease($latestReleaseId, $now),
                IssueAction::Ignore => $locked->ignore(),
                IssueAction::Reopen => $locked->reopen(),
            };

            return true;
        });
    }
}
