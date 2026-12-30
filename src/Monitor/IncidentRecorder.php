<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Enum\IssueStatus;
use App\Enum\Level;
use App\Enum\MonitorState;
use App\Ingest\EventId;
use App\Processing\EventRecorder;
use App\Processing\IssueSummary;
use App\Processing\NormalizedEvent;
use App\Processing\RecordedEvent;
use App\Repository\IssueRepository;

/**
 * Every failure of a monitor becomes an event of its only issue, so it is counted, notified and purged like any other.
 */
final readonly class IncidentRecorder
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s T';

    public function __construct(
        private EventRecorder $events,
        private IssueRepository $issues,
    ) {
    }

    public function missed(Monitor $monitor, \DateTimeImmutable $expectedAt, \DateTimeImmutable $at): ?RecordedEvent
    {
        return $this->record($monitor, MonitorState::Missed, $at, \sprintf(
            "Missed check-in: %s\nExpected at %s (%s), margin %d min.",
            $monitor->getSlug(),
            $expectedAt->format(self::TIME_FORMAT),
            $monitor->getSchedule()?->describe(),
            $monitor->getMarginMinutes(),
        ));
    }

    public function timedOut(MonitorRun $run, \DateTimeImmutable $at): ?RecordedEvent
    {
        if ($run->isTimeoutOutdated()) {
            return null;
        }

        $monitor = $run->getMonitor();

        return $this->record($monitor, MonitorState::Timeout, $at, \sprintf(
            "Run over its maximum time: %s\nStarted at %s, maximum %d min.",
            $monitor->getSlug(),
            $run->getStartedAt()->format(self::TIME_FORMAT),
            $monitor->getMaxRuntimeMinutes(),
        ));
    }

    public function failed(Monitor $monitor, ?string $release, \DateTimeImmutable $at): ?RecordedEvent
    {
        return $this->record($monitor, MonitorState::Error, $at, \sprintf("Failed run: %s\nThe job reported an error.", $monitor->getSlug()), $release);
    }

    public function recovered(Monitor $monitor, \DateTimeImmutable $at): void
    {
        $monitor->changeState(MonitorState::Ok, $at);

        $issue = $this->issues->findOneByFingerprint($monitor->getProject(), $monitor->getFingerprint());
        if (null === $issue) {
            return;
        }
        $this->issues->lock($issue);
        if (IssueStatus::Unresolved === $issue->getStatus()) {
            $issue->resolve($at);
        }
    }

    private function record(Monitor $monitor, MonitorState $state, \DateTimeImmutable $at, string $message, ?string $release = null): ?RecordedEvent
    {
        $monitor->changeState($state, $at);

        $event = new NormalizedEvent(
            eventId: EventId::generate(),
            occurredAt: $at,
            level: Level::Error,
            platform: 'cron',
            environment: $monitor->getEnvironment(),
            release: $release,
            transaction: $monitor->getSlug(),
            message: $message,
            messageTemplate: null,
            exceptions: [],
            tags: ['monitor' => $monitor->getSlug(), 'incident' => $state->value],
            contexts: [],
            request: null,
            user: null,
            extra: [],
            breadcrumbs: [],
            fingerprint: null,
        );

        return $this->events->record($monitor->getProject(), $event, $monitor->getFingerprint(), IssueSummary::of($event), $at);
    }
}
