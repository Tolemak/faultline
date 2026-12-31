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

    public function testALateEventDoesNotTurnTheDescriptionBack(): void
    {
        $issue = $this->issue();
        $issue->recordEvent('Newer', 'new()', Level::Error, 'v2', new \DateTimeImmutable('2026-09-03'));

        $issue->recordEvent('Older', 'old()', Level::Fatal, 'v1', new \DateTimeImmutable('2026-09-02'));
        self::assertSame(['Newer', 'new()', Level::Error, 'v2'], [$issue->getTitle(), $issue->getCulprit(), $issue->getLevel(), $issue->getLastRelease()]);

        $issue->recordEvent('Same time', 'same()', Level::Warning, 'v3', new \DateTimeImmutable('2026-09-03'));
        self::assertSame(['Same time', 'same()', Level::Warning, 'v3'], [$issue->getTitle(), $issue->getCulprit(), $issue->getLevel(), $issue->getLastRelease()]);
    }

    public function testARegressionFromASlowClockKeepsTheNewerDescription(): void
    {
        $issue = $this->issue();
        $issue->recordEvent('Before', null, Level::Error, 'v1', new \DateTimeImmutable('2026-09-03 10:00'));
        $issue->resolve(new \DateTimeImmutable('2026-09-03 10:00'));

        self::assertTrue($issue->recordEvent('Again', 'again()', Level::Fatal, 'v2', new \DateTimeImmutable('2026-09-03 09:59'), new \DateTimeImmutable('2026-09-03 10:01')));
        self::assertSame(['Before', null, Level::Error, 'v1'], [$issue->getTitle(), $issue->getCulprit(), $issue->getLevel(), $issue->getLastRelease()]);
        self::assertEquals(new \DateTimeImmutable('2026-09-03 10:00'), $issue->getLastSeen());
    }

    public function testAClockRunningAheadDoesNotBlockTheDescription(): void
    {
        $project = new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable('2026-01-01'));
        $received = new \DateTimeImmutable('2026-09-03 12:00');
        $issue = new Issue($project, 'abc', 'Title', null, Level::Error, new \DateTimeImmutable('2026-09-03 12:50'), $received);
        self::assertEquals($received, $issue->getFirstSeen());
        self::assertEquals($received, $issue->getLastSeen());

        $issue->recordEvent('Ahead', null, Level::Error, 'v1', new \DateTimeImmutable('2026-09-03 12:55'), new \DateTimeImmutable('2026-09-03 12:05'));
        self::assertEquals(new \DateTimeImmutable('2026-09-03 12:05'), $issue->getLastSeen());

        $issue->recordEvent('On time', 'now()', Level::Fatal, 'v2', new \DateTimeImmutable('2026-09-03 12:06'), new \DateTimeImmutable('2026-09-03 12:06'));
        self::assertSame(['On time', 'now()', Level::Fatal, 'v2'], [$issue->getTitle(), $issue->getCulprit(), $issue->getLevel(), $issue->getLastRelease()]);
        self::assertEquals($received, $issue->getFirstSeen());
    }

    public function testEventsWithinOneSecondCountAsEqual(): void
    {
        $issue = $this->issue();
        $issue->recordEvent('First', null, Level::Error, 'v1', new \DateTimeImmutable('2026-09-03 10:00:00.900000'));

        $issue->recordEvent('Second', 'second()', Level::Fatal, 'v2', new \DateTimeImmutable('2026-09-03 10:00:00.100000'));
        self::assertSame(['Second', 'second()', Level::Fatal, 'v2'], [$issue->getTitle(), $issue->getCulprit(), $issue->getLevel(), $issue->getLastRelease()]);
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

    public function testTracksNotifications(): void
    {
        $issue = $this->issue();
        self::assertNull($issue->getLastNotifiedAt());

        $issue->markNotified(new \DateTimeImmutable('2026-09-03 10:00'));
        self::assertEquals(new \DateTimeImmutable('2026-09-03 10:00'), $issue->getLastNotifiedAt());
        self::assertSame('abc', $issue->getFingerprint());
        self::assertSame('Shop', $issue->getProject()->getName());
        self::assertNull($issue->getId());
    }

    private function issue(): Issue
    {
        $project = new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable('2026-01-01'));

        return new Issue($project, 'abc', 'Title', null, Level::Error, new \DateTimeImmutable('2026-09-01'));
    }
}
