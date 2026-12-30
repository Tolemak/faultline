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

    /**
     * Returns null for a duplicate, unless it is a redelivery of the message that opened or reopened the issue: its notification may not have been sent.
     */
    public function record(Project $project, NormalizedEvent $event, string $fingerprint, IssueSummary $summary, \DateTimeImmutable $receivedAt): ?RecordedEvent
    {
        return $this->entityManager->wrapInTransaction(function () use ($project, $event, $fingerprint, $summary, $receivedAt): ?RecordedEvent {
            $recordedIssue = $this->events->findOneByEventId($project, $event->eventId)?->getIssue();
            if (null !== $recordedIssue) {
                $change = self::changeReceivedAt($recordedIssue, $receivedAt);

                return null === $change ? null : new RecordedEvent($recordedIssue, $change);
            }

            $issue = $this->issues->findOneByFingerprint($project, $fingerprint);
            $change = null;
            if (null === $issue) {
                $issue = new Issue($project, $fingerprint, $summary->title, $summary->culprit, $event->level, $event->occurredAt, $receivedAt);
                $this->entityManager->persist($issue);
                $change = IssueChange::New;
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt, $receivedAt)) {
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

    private static function changeReceivedAt(Issue $issue, \DateTimeImmutable $receivedAt): ?IssueChange
    {
        return match ($receivedAt->getTimestamp()) {
            $issue->getRegressedAt()?->getTimestamp() => IssueChange::Regression,
            $issue->getFirstReceivedAt()?->getTimestamp() => IssueChange::New,
            default => null,
        };
    }
}
