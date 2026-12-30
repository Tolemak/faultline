<?php

declare(strict_types=1);

namespace App\Processing;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Entity\ProjectRelease;
use App\Notification\IssueChange;
use App\Repository\EventRepository;
use App\Repository\IssueDailyCountRepository;
use App\Repository\IssueRepository;
use App\Repository\ProjectReleaseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EventRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private IssueRepository $issues,
        private EventRepository $events,
        private IssueDailyCountRepository $dailyCounts,
        private ProjectReleaseRepository $releases,
        private LoggerInterface $logger,
        #[Autowire(env: 'int:ISSUE_DAILY_EVENT_LIMIT')]
        private int $dailyLimit,
    ) {
    }

    /**
     * Returns null for a duplicate, unless it is the event that opened or reopened the issue and its alert has not been sent yet.
     *
     * Over the daily limit only the counters grow. An event that opens or reopens the issue is always stored, because its alert refers to it.
     * The lock on the issue makes workers with events of the same issue take turns, so none of them overwrites last_seen or the status with older data.
     * Another worker may store the same event while this one waits for the lock, so the check for a duplicate is repeated under it.
     */
    public function record(Project $project, NormalizedEvent $event, string $fingerprint, IssueSummary $summary, \DateTimeImmutable $receivedAt, ?string $previousFingerprint = null): ?RecordedEvent
    {
        return $this->entityManager->wrapInTransaction(function () use ($project, $event, $fingerprint, $summary, $receivedAt, $previousFingerprint): ?RecordedEvent {
            $recorded = $this->events->findOneByEventId($project, $event->eventId);
            if (null !== $recorded) {
                return $this->withPendingAlert($recorded);
            }

            $releaseId = $this->registerRelease($project, $event->release);
            $issue = $this->findIssue($project, $fingerprint, $previousFingerprint ?? $fingerprint);
            $change = null;
            if (null === $issue) {
                $issue = new Issue($project, $fingerprint, $summary->title, $summary->culprit, $event->level, $event->occurredAt, $receivedAt, $event->eventId);
                $this->entityManager->persist($issue);
                $change = IssueChange::New;
            } else {
                $this->issues->lock($issue);
                $recorded = $this->events->findOneByEventId($project, $event->eventId);
                if (null !== $recorded) {
                    return $this->withPendingAlert($recorded);
                }
            }

            if ($issue->recordEvent($summary->title, $summary->culprit, $event->level, $event->release, $event->occurredAt, $receivedAt, $event->eventId, $releaseId)) {
                $change = IssueChange::Regression;
            }

            $this->entityManager->flush();

            $this->issues->incrementEventCount($issue);
            $receivedToday = $this->dailyCounts->increment($issue, $receivedAt);

            if (null === $change && $this->dailyLimit > 0 && $receivedToday > $this->dailyLimit) {
                $this->dailyCounts->incrementSkipped($issue, $receivedAt);
            } else {
                $this->entityManager->persist(new Event($project, $issue, $event, $receivedAt));
                $this->entityManager->flush();
            }
            $this->entityManager->refresh($issue);

            return new RecordedEvent($issue, $change);
        });
    }

    private function withPendingAlert(Event $recorded): ?RecordedEvent
    {
        $issue = $recorded->getIssue();
        if ($recorded->getEventId() === $issue->getPendingEventId()) {
            return new RecordedEvent($issue, null === $issue->getRegressedAt() ? IssueChange::New : IssueChange::Regression);
        }

        if (!$this->isOpeningWithoutAlert($recorded)) {
            return null;
        }
        $issue->awaitAlert($recorded->getEventId());

        return new RecordedEvent($issue, IssueChange::New);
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

    private function registerRelease(Project $project, ?string $release): ?int
    {
        if (null === $release || 1 !== preg_match('/'.ProjectRelease::SAFE_VERSION.'/D', $release)) {
            return null;
        }

        $id = $this->releases->register($project, $release);
        if (null === $id) {
            $this->logger->warning('Project {project_id} has reached the limit of {limit} releases, a new release was not stored', ['project_id' => $project->getId(), 'limit' => ProjectReleaseRepository::MAX_PER_PROJECT]);
        }

        return $id;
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
