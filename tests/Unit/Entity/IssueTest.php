<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\IssueStatus;
use App\Enum\Level;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IssueTest extends TestCase
{
    public function testRecordsEventsAndDetectsRegressions(): void
    {
        $issue = $this->issue();

        self::assertFalse($issue->recordEvent('New title', 'culprit', Level::Fatal, 'v2', new \DateTimeImmutable('2026-09-02')));
        self::assertSame(0, $issue->getEventCount());
        self::assertSame('New title', $issue->getTitle());
        self::assertSame('culprit', $issue->getCulprit());
        self::assertSame(Level::Fatal, $issue->getLevel());
        self::assertSame('v2', $issue->getLastRelease());
        self::assertEquals(new \DateTimeImmutable('2026-09-02'), $issue->getLastSeen());

        $issue->recordEvent('New title', null, Level::Error, null, new \DateTimeImmutable('2026-08-01'));
        self::assertEquals(new \DateTimeImmutable('2026-08-01'), $issue->getFirstSeen());
        self::assertEquals(new \DateTimeImmutable('2026-09-02'), $issue->getLastSeen());
        self::assertSame('v2', $issue->getLastRelease());

        $issue->resolve(new \DateTimeImmutable('2026-09-02 12:00'));
        self::assertSame(IssueStatus::Resolved, $issue->getStatus());
        self::assertNull($issue->getRegressedAt());
        self::assertTrue($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03')));
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-09-03'), $issue->getRegressedAt());
    }

    #[TestWith(['09:54:59', '10:05:00'], 'older than the tolerance')]
    #[TestWith(['10:01:00', '09:59:30'], 'received before, from a fast clock')]
    public function testEventsFromBeforeResolvingDoNotReopen(string $seenAt, string $receivedAt): void
    {
        $issue = $this->issue();
        $issue->resolve(new \DateTimeImmutable('2026-09-03 10:00'));

        self::assertFalse($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03 '.$seenAt), new \DateTimeImmutable('2026-09-03 '.$receivedAt), 'e2'));
        self::assertSame(IssueStatus::Resolved, $issue->getStatus());
        self::assertNull($issue->getRegressedAt());
        self::assertNull($issue->getPendingEventId());
    }

    #[TestWith(['09:59:30', '10:00:30'], 'from a slow clock')]
    #[TestWith(['09:55:00', '10:05:00'], 'at the tolerance')]
    #[TestWith(['10:00:00', '10:00:00'], 'in the same second')]
    public function testEventsThatMayBeFromAfterResolvingReopen(string $seenAt, string $receivedAt): void
    {
        $issue = $this->issue();
        $issue->resolve(new \DateTimeImmutable('2026-09-03 10:00'));

        self::assertTrue($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03 '.$seenAt), new \DateTimeImmutable('2026-09-03 '.$receivedAt), 'e2'));
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-09-03 '.$receivedAt), $issue->getRegressedAt());
        self::assertSame('e2', $issue->getPendingEventId());
    }

    public function testStaysResolvedForReleasesKnownWhenResolvedInTheNextOne(): void
    {
        $issue = $this->issue();
        $issue->resolveInNextRelease(5, new \DateTimeImmutable('2026-09-02'));
        self::assertTrue($issue->isResolvedInNextRelease());

        self::assertFalse($issue->recordEvent('t', null, Level::Error, 'v4', new \DateTimeImmutable('2026-09-03'), releaseId: 4));
        self::assertFalse($issue->recordEvent('t', null, Level::Error, 'v5', new \DateTimeImmutable('2026-09-04'), releaseId: 5));
        self::assertSame(IssueStatus::Resolved, $issue->getStatus());
        self::assertNull($issue->getRegressedAt());
        self::assertEquals(new \DateTimeImmutable('2026-09-04'), $issue->getLastSeen());

        self::assertTrue($issue->recordEvent('t', null, Level::Error, 'v1', new \DateTimeImmutable('2026-09-05'), releaseId: 6));
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertFalse($issue->isResolvedInNextRelease());
        self::assertEquals(new \DateTimeImmutable('2026-09-05'), $issue->getRegressedAt());
    }

    public function testEventsWithoutAReleaseReopenIssuesResolvedInTheNextOne(): void
    {
        $issue = $this->issue();
        $issue->resolveInNextRelease(5, new \DateTimeImmutable('2026-09-02'));

        self::assertTrue($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03')));
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
    }

    public function testAnOlderEventWithoutAReleaseDoesNotReopenAnIssueResolvedInTheNextOne(): void
    {
        $issue = $this->issue();
        $issue->resolveInNextRelease(5, new \DateTimeImmutable('2026-09-03 10:00'));

        self::assertFalse($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03 09:00'), new \DateTimeImmutable('2026-09-03 09:00')));
        self::assertTrue($issue->isResolvedInNextRelease());
    }

    public function testAnyReleaseReopensWhenNoneWasKnown(): void
    {
        $issue = $this->issue();
        $issue->resolveInNextRelease(0, new \DateTimeImmutable('2026-09-02'));

        self::assertTrue($issue->recordEvent('t', null, Level::Error, 'v1', new \DateTimeImmutable('2026-09-03'), releaseId: 1));
    }

    public function testOtherStatusChangesForgetTheNextRelease(): void
    {
        foreach (['resolve', 'ignore', 'reopen'] as $action) {
            $issue = $this->issue();
            $issue->resolveInNextRelease(5, new \DateTimeImmutable('2026-09-02'));
            match ($action) {
                'resolve' => $issue->resolve(new \DateTimeImmutable('2026-09-02')),
                'ignore' => $issue->ignore(),
                'reopen' => $issue->reopen(),
            };
            self::assertFalse($issue->isResolvedInNextRelease(), $action);
        }
    }

    public function testKeepsTheTimeOfReceiptNextToTheEventTime(): void
    {
        $project = new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable('2026-01-01'));
        $issue = new Issue($project, 'abc', 'Title', null, Level::Error, new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2026-09-03'));

        self::assertEquals(new \DateTimeImmutable('2026-09-01'), $issue->getFirstSeen());
        self::assertEquals(new \DateTimeImmutable('2026-09-03'), $issue->getFirstReceivedAt());
    }

    public function testIgnoredIssuesStayIgnored(): void
    {
        $issue = $this->issue();
        $issue->ignore();

        self::assertFalse($issue->recordEvent('t', null, Level::Error, null, new \DateTimeImmutable('2026-09-03')));
        self::assertSame(IssueStatus::Ignored, $issue->getStatus());

        $issue->reopen();
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
    }

    private function issue(): Issue
    {
        $project = new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable('2026-01-01'));

        return new Issue($project, 'abc', 'Title', null, Level::Error, new \DateTimeImmutable('2026-09-01'));
    }
}
