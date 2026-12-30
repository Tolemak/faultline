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
     * Returns null for a duplicate, unless it is the event that opened or reopened the issue and its alert has not been sent yet.
     */
    public function record(Project $project, NormalizedEvent $event, string $fingerprint, IssueSummary $summary, \DateTimeImmutable $receivedAt): ?RecordedEvent
    {
        return $this->entityManager->wrapInTransaction(function () use ($project, $event, $fingerprint, $summary, $receivedAt): ?RecordedEvent {
            $recorded = $this->events->findOneByEventId($project, $event->eventId);
            if (null !== $recorded) {
                $recordedIssue = $recorded->getIssue();
                if ($event->eventId === $recordedIssue->getPendingEventId()) {
                    return new RecordedEvent($recordedIssue, null === $recordedIssue->getRegressedAt() ? IssueChange::New : IssueChange::Regression);
                }

                return $this->isOpeningWithoutAlert($recorded) ? new RecordedEvent($recordedIssue, IssueChange::New) : null;
            }

            $issue = $this->issues->findOneByFingerprint($project, $fingerprint);
            $change = null;
            if (null === $issue) {
                $issue = new Issue($project, $fingerprint, $summary->title, $summary->culprit, $event->level, $event->occurredAt, $receivedAt, $event->eventId);
                $this->entityManager->persist($issue);
                $change = IssueChange::New;
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt, $receivedAt, $event->eventId)) {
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
     * A worker with the code from before pending_event_id stores a new issue without it.
     */
    private function isOpeningWithoutAlert(Event $event): bool
    {
        $issue = $event->getIssue();

        return null === $issue->getPendingEventId()
            && null === $issue->getLastNotifiedAt()
            && $event === $this->events->findOneBy(['issue' => $issue], ['id' => 'ASC']);
    }
}
