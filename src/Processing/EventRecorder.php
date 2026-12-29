<?php

declare(strict_types=1);

namespace App\Processing;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Notification\IssueChange;
use App\Repository\EventRepository;
use App\Repository\IssueDailyCountRepository;
use App\Repository\IssueRepository;
use App\Repository\ProjectReleaseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class EventRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private IssueRepository $issues,
        private EventRepository $events,
        private IssueDailyCountRepository $dailyCounts,
        private ProjectReleaseRepository $releases,
        private LoggerInterface $logger,
    ) {
    }

    public function record(Project $project, NormalizedEvent $event, string $fingerprint, IssueSummary $summary, \DateTimeImmutable $receivedAt): ?RecordedEvent
    {
        return $this->entityManager->wrapInTransaction(function () use ($project, $event, $fingerprint, $summary, $receivedAt): ?RecordedEvent {
            if ($this->events->existsForProject($project, $event->eventId)) {
                return null;
            }

            $releaseId = $this->registerRelease($project, $event->release);
            $issue = $this->issues->lockByFingerprint($project, $fingerprint);
            $change = null;
            if (null === $issue) {
                $issue = new Issue($project, $fingerprint, $summary->title, $summary->culprit, $event->level, $event->occurredAt);
                $this->entityManager->persist($issue);
                $change = IssueChange::New;
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt, $releaseId)) {
                $change = IssueChange::Regression;
            }

            $this->entityManager->persist(new Event($project, $issue, $event, $receivedAt));
            $this->entityManager->flush();

            $this->issues->incrementEventCount($issue);
            $this->dailyCounts->increment($issue, $receivedAt);
            $this->entityManager->refresh($issue);

            return new RecordedEvent($issue, $change);
        });
    }

    private function registerRelease(Project $project, ?string $release): ?int
    {
        if (null === $release) {
            return null;
        }

        $id = $this->releases->register($project, $release);
        if (null === $id) {
            $this->logger->warning('Project {project_id} has reached the limit of {limit} releases, a new release was not stored', ['project_id' => $project->getId(), 'limit' => ProjectReleaseRepository::MAX_PER_PROJECT]);
        }

        return $id;
    }
}
