<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\Level;
use App\Notification\IssueChange;
use App\Notification\TelegramNotifier;
use App\Notification\ThrottledIssueNotifier;
use App\Repository\IssueRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ThrottledIssueNotifierTest extends TestCase
{
    public function testSendsAtMostOncePerHourPerIssue(): void
    {
        $client = new MockHttpClient();
        $clock = new MockClock('2026-09-27 10:00:00');
        $issues = $this->createMock(IssueRepository::class);
        $issues->expects(self::exactly(3))->method('markNotified')->willReturnCallback(static fn (Issue $issue, \DateTimeImmutable $at) => $issue->markNotified($at));
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, $clock);
        $issue = $this->issue();
        $other = $this->issue();

        $notifier->notify($issue, IssueChange::New);
        $clock->modify('+59 minutes');
        $notifier->notify($issue, IssueChange::Regression);
        $notifier->notify($other, IssueChange::New);
        $clock->modify('+1 minute');
        $notifier->notify($issue, IssueChange::Regression);

        self::assertSame(3, $client->getRequestsCount());
        self::assertEquals(new \DateTimeImmutable('2026-09-27 11:00:00'), $issue->getLastNotifiedAt());
    }

    public function testFailedSendLeavesNextRegressionEligible(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"ok":false}', ['http_code' => 429]),
            new MockResponse('{"ok":true}'),
        ]);
        $clock = new MockClock('2026-09-27 10:00:00');
        $issues = $this->createMock(IssueRepository::class);
        $issues->expects(self::once())->method('markNotified')->willReturnCallback(static fn (Issue $issue, \DateTimeImmutable $at) => $issue->markNotified($at));
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, $clock);
        $issue = $this->issue();

        $notifier->notify($issue, IssueChange::New);
        self::assertNull($issue->getLastNotifiedAt());

        $clock->modify('+1 minute');
        $notifier->notify($issue, IssueChange::Regression);

        self::assertSame(2, $client->getRequestsCount());
        self::assertEquals($clock->now(), $issue->getLastNotifiedAt());
    }

    private function telegram(MockHttpClient $client): TelegramNotifier
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/0');

        return new TelegramNotifier($client, $urls, new NullLogger(), '1:x', '-1');
    }

    private function issue(): Issue
    {
        return new Issue(new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable()), 'f', 'Boom', null, Level::Error, new \DateTimeImmutable());
    }
}
