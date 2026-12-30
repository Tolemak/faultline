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
use App\Repository\IssueSkippedCountRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EventRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private IssueRepository $issues,
        private EventRepository $events,
        private IssueDailyCountRepository $dailyCounts,
        private IssueSkippedCountRepository $skippedCounts,
        #[Autowire(env: 'int:ISSUE_DAILY_EVENT_LIMIT')]
        private int $dailyLimit,
    ) {
    }

    /**
     * Returns null for a duplicate, unless it is the event that opened or reopened the issue and its alert has not been sent yet.
     *
     * Over the daily limit only the counters grow. An event that opens or reopens the issue is always stored, because its alert refers to it.
     * The lock on the issue makes workers with events of the same issue take turns, so none of them overwrites last_seen or the status with older data.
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
            } else {
                $this->entityManager->refresh($issue, LockMode::PESSIMISTIC_WRITE);
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt, $receivedAt, $event->eventId)) {
                $change = IssueChange::Regression;
            }

            $this->entityManager->flush();

            $this->issues->incrementEventCount($issue);
            $receivedToday = $this->dailyCounts->increment($issue, $receivedAt);

            if (null === $change && $this->dailyLimit > 0 && $receivedToday > $this->dailyLimit) {
                $this->skippedCounts->increment($issue, $receivedAt);
            } else {
                $this->entityManager->persist(new Event($project, $issue, $event, $receivedAt));
                $this->entityManager->flush();
            }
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
