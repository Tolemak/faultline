<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\Level;
use App\Message\RetryNotification;
use App\Notification\IssueChange;
use App\Notification\RetryNotificationHandler;
use App\Notification\TelegramNotifier;
use App\Notification\ThrottledIssueNotifier;
use App\Repository\IssueRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ThrottledIssueNotifierTest extends TestCase
{
    public function testSendsAtMostOncePerHourPerIssue(): void
    {
        $client = new MockHttpClient();
        $clock = new MockClock('2026-09-27 10:00:00');
        $issues = $this->createMock(IssueRepository::class);
        $issues->expects(self::exactly(4))->method('claimNotification')->willReturnCallback(static fn (Issue $issue, \DateTimeImmutable $at, \DateTimeImmutable $notSince): bool => null === $issue->getLastNotifiedAt() || $issue->getLastNotifiedAt() <= $notSince);
        $issues->expects(self::never())->method('releaseNotification');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, $clock, $bus);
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

    public function testFailedSendIsRetriedLater(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"ok":false}', ['http_code' => 429]),
            new MockResponse('{"ok":true}'),
        ]);
        $clock = new MockClock('2026-09-27 10:00:00');
        $issues = $this->createMock(IssueRepository::class);
        $issues->expects(self::exactly(2))->method('claimNotification')->willReturn(true);
        $issues->expects(self::once())->method('releaseNotification');
        $issues->expects(self::once())->method('confirmNotification');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(new RetryNotification(0, IssueChange::New), [new DelayStamp(ThrottledIssueNotifier::RETRY_DELAY_MS)])
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, $clock, $bus);
        $issue = $this->issue();
        $issues->method('find')->willReturn($issue);

        $notifier->notify($issue, IssueChange::New);
        self::assertNull($issue->getLastNotifiedAt());

        $clock->modify('+1 minute');
        (new RetryNotificationHandler($notifier, $issues))(new RetryNotification(0, IssueChange::New));

        self::assertSame(2, $client->getRequestsCount());
        self::assertEquals($clock->now(), $issue->getLastNotifiedAt());
    }

    public function testFailedRetryThrowsSoMessengerTriesAgain(): void
    {
        $issues = $this->createStub(IssueRepository::class);
        $issues->method('find')->willReturn($this->issue());
        $issues->method('claimNotification')->willReturn(true);
        $client = new MockHttpClient(new MockResponse('{"ok":false}', ['http_code' => 500]));
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, new MockClock(), $this->createStub(MessageBusInterface::class));

        $this->expectException(\RuntimeException::class);

        (new RetryNotificationHandler($notifier, $issues))(new RetryNotification(0, IssueChange::New));
    }

    #[TestWith([null, 1], 'nothing else is waiting')]
    #[TestWith(['e2', 0], 'a newer change is waiting')]
    public function testReadsRetriesQueuedBeforeTheEventIdWasAdded(?string $pendingEventId, int $sent): void
    {
        $message = unserialize('O:29:"App\Message\RetryNotification":2:{s:7:"issueId";i:0;s:6:"change";E:32:"App\Notification\IssueChange:New";}');
        self::assertInstanceOf(RetryNotification::class, $message);
        $issues = $this->createStub(IssueRepository::class);
        $issues->method('find')->willReturn($this->issue($pendingEventId));
        $issues->method('claimNotification')->willReturn(true);
        $client = new MockHttpClient();
        $notifier = new ThrottledIssueNotifier($this->telegram($client), $issues, new MockClock(), $this->createStub(MessageBusInterface::class));

        (new RetryNotificationHandler($notifier, $issues))($message);

        self::assertSame($sent, $client->getRequestsCount());
    }

    public function testQueuesNothingWhenTelegramIsNotConfigured(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $notifier = new ThrottledIssueNotifier($this->telegram(new MockHttpClient(), ''), $this->createStub(IssueRepository::class), new MockClock(), $bus);

        $notifier->notify($this->issue(), IssueChange::New);
    }

    private function telegram(MockHttpClient $client, string $token = '1:x'): TelegramNotifier
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/0');

        return new TelegramNotifier($client, $urls, new NullLogger(), $token, '-1');
    }

    private function issue(?string $pendingEventId = null): Issue
    {
        return new Issue(new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable()), 'f', 'Boom', null, Level::Error, new \DateTimeImmutable(), null, $pendingEventId);
    }
}
