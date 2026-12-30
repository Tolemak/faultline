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
     * An issue stored under the previous fingerprint always gets the event, so a resolved one reopens. It moves to the
     * current fingerprint only when no other issue has it. When another worker has moved the issue first, the event goes
     * to the issue with the current fingerprint. Two workers that move different issues to the same fingerprint hit the
     * unique index and the second one is retried.
     */
    private function findIssue(Project $project, string $fingerprint, string $previousFingerprint): ?Issue
    {
        $previous = $previousFingerprint === $fingerprint ? null : $this->issues->findOneByFingerprint($project, $previousFingerprint);
        $current = $this->issues->findOneByFingerprint($project, $fingerprint);
        if (null === $previous) {
            return $current;
        }
        if (null !== $current) {
            return $previous;
        }

        $moved = $this->issues->moveFingerprint($previous, $previousFingerprint, $fingerprint);
        $this->entityManager->refresh($previous);

        return $moved ? $previous : $this->issues->findOneByFingerprint($project, $fingerprint);
    }
}
