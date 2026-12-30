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
use Doctrine\ORM\EntityManagerInterface;

final readonly class EventRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private IssueRepository $issues,
        private EventRepository $events,
        private IssueDailyCountRepository $dailyCounts,
    ) {
    }

    public function record(Project $project, NormalizedEvent $event, string $fingerprint, IssueSummary $summary, \DateTimeImmutable $receivedAt, ?string $previousFingerprint = null): ?RecordedEvent
    {
        return $this->entityManager->wrapInTransaction(function () use ($project, $event, $fingerprint, $summary, $receivedAt, $previousFingerprint): ?RecordedEvent {
            if ($this->events->existsForProject($project, $event->eventId)) {
                return null;
            }

            $issue = $this->findIssue($project, $fingerprint, $previousFingerprint ?? $fingerprint);
            $change = null;
            if (null === $issue) {
                $issue = new Issue($project, $fingerprint, $summary->title, $summary->culprit, $event->level, $event->occurredAt);
                $this->entityManager->persist($issue);
                $change = IssueChange::New;
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt)) {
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

    /**
     * Moves an issue stored under the previous fingerprint to the current one. When both exist, the newer issue goes on
     * and the older one keeps its events. A second worker that moves another issue hits the unique index and is retried.
     */
    private function findIssue(Project $project, string $fingerprint, string $previousFingerprint): ?Issue
    {
        $current = $this->issues->findOneByFingerprint($project, $fingerprint);
        if ($previousFingerprint === $fingerprint) {
            return $current;
        }

        $previous = $this->issues->findOneByFingerprint($project, $previousFingerprint);
        if (null === $previous) {
            return $current;
        }

        if (null !== $current) {
            if ($current->getId() > $previous->getId()) {
                return $current;
            }
            $current->changeFingerprint(hash('sha256', 'replaced:'.$current->getId()));
            $this->entityManager->flush();
        }

        $previous->changeFingerprint($fingerprint);
        $this->entityManager->flush();

        return $previous;
    }
}
