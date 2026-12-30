<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Issue;
use App\Enum\Level;
use App\Ingest\EventId;
use App\Message\RetryNotification;
use App\Notification\IssueChange;
use App\Notification\RetryNotificationHandler;
use App\Notification\TelegramNotifier;
use App\Notification\ThrottledIssueNotifier;
use App\Repository\IssueRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\MessageBusSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class NotificationClaimTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private IssueRepository $issues;
    private Issue $seenByFirstWorker;
    private Issue $seenBySecondWorker;
    private MockClock $clock;
    private MessageBusSpy $bus;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->bus = new MessageBusSpy();
        $this->clock = new MockClock('2026-09-27 10:00:00');
        $this->issues = $container->get(IssueRepository::class);
        self::seedEvent($container, self::createProject($container), ['message' => 'Boom']);
        $this->seenByFirstWorker = $this->load();
        $this->seenBySecondWorker = $this->load();
    }

    public function testTwoWorkersHoldingTheSameIssueSendOneMessage(): void
    {
        $client = new MockHttpClient();
        $notifier = $this->notifier($client);

        self::assertTrue($notifier->deliver($this->seenByFirstWorker, IssueChange::New));
        self::assertNull($this->seenBySecondWorker->getLastNotifiedAt());
        self::assertTrue($notifier->deliver($this->seenBySecondWorker, IssueChange::Regression));
        self::assertSame(1, $client->getRequestsCount());

        $this->clock->modify('+1 hour');
        self::assertTrue($notifier->deliver($this->regress(), IssueChange::Regression));
        self::assertSame(2, $client->getRequestsCount());
        self::assertEquals($this->clock->now(), $this->load()->getLastNotifiedAt());
    }

    public function testRedeliveryAfterTheLockExpiredDoesNotRepeatASentAlert(): void
    {
        $client = new MockHttpClient();
        $retry = new RetryNotificationHandler($this->notifier($client), $this->issues);
        $message = $this->retryOf($this->load(), IssueChange::New);

        $retry($message);
        $this->clock->modify('+3660 seconds');
        $this->load();
        $retry($message);
        self::assertSame(1, $client->getRequestsCount());

        $retry($this->retryOf($this->regress(), IssueChange::Regression));
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testALateRetryLeavesANewerRegressionToItsOwnMessage(): void
    {
        $client = new MockHttpClient();
        $notifier = $this->notifier($client);
        $retry = new RetryNotificationHandler($notifier, $this->issues);
        $late = $this->retryOf($this->seenByFirstWorker, IssueChange::New);
        $regression = $this->retryOf($this->regress(), IssueChange::Regression);

        $retry($late);
        $retry(new RetryNotification($late->issueId, IssueChange::New));
        self::assertTrue($notifier->deliver($this->seenByFirstWorker, IssueChange::New));

        self::assertSame(0, $client->getRequestsCount());
        self::assertSame([], $this->bus->envelopes);
        $issue = $this->load();
        self::assertSame($regression->eventId, $issue->getPendingEventId());
        self::assertNull($issue->getLastNotifiedAt());

        $retry($regression);
        self::assertSame(1, $client->getRequestsCount());
        self::assertNull($this->load()->getPendingEventId());
    }

    public function testARegressionHeldByTheLimitIsSentOnceAtItsEnd(): void
    {
        $client = new MockHttpClient();
        $notifier = $this->notifier($client);
        $retry = new RetryNotificationHandler($notifier, $this->issues);

        $notifier->notify($this->seenByFirstWorker, IssueChange::New);
        $this->clock->modify('+50 minutes');
        $regressed = $this->regress();
        $notifier->notify($regressed, IssueChange::Regression);

        self::assertSame(1, $client->getRequestsCount());
        self::assertSame(1, $this->bus->dispatched());
        self::assertSame(600_000, $this->bus->envelopes[0]->last(DelayStamp::class)?->getDelay());
        $message = $this->bus->envelopes[0]->getMessage();
        self::assertEquals($this->retryOf($regressed, IssueChange::Regression), $message);
        self::assertInstanceOf(RetryNotification::class, $message);

        $this->clock->modify('+10 minutes');
        $this->load();
        $retry($message);
        self::assertSame(2, $client->getRequestsCount());
        self::assertNull($this->load()->getPendingEventId());

        $retry($message);
        $this->clock->modify('+1 hour');
        $this->load();
        $retry($message);
        self::assertSame(2, $client->getRequestsCount());
        self::assertSame(1, $this->bus->dispatched());
    }

    #[TestWith([true], 'resolved')]
    #[TestWith([false], 'ignored')]
    public function testAHeldRegressionStaysSilentOnceTheIssueIsClosed(bool $resolved): void
    {
        $client = new MockHttpClient();
        $notifier = $this->notifier($client);
        $notifier->notify($this->seenByFirstWorker, IssueChange::New);
        $this->clock->modify('+50 minutes');
        $notifier->notify($this->regress(), IssueChange::Regression);
        self::assertSame(1, $this->bus->dispatched());

        $issue = $this->load();
        if ($resolved) {
            $issue->resolve($this->clock->now());
        } else {
            $issue->ignore();
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->clock->modify('+10 minutes');
        (new RetryNotificationHandler($notifier, $this->issues))($this->retryOf($this->load(), IssueChange::Regression));

        self::assertSame(1, $client->getRequestsCount());
        self::assertSame(1, $this->bus->dispatched());
    }

    public function testRedeliveryAfterACrashBeforeSendingStillAlerts(): void
    {
        $now = $this->clock->now();
        self::assertTrue($this->issues->claimNotification($this->seenByFirstWorker, $now, $now->modify('-1 hour')));

        $this->clock->modify('+3660 seconds');
        $client = new MockHttpClient();
        self::assertTrue($this->notifier($client)->deliver($this->load(), IssueChange::New));
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testAChangeRecordedDuringSendingStaysPending(): void
    {
        $regressed = null;
        $client = new MockHttpClient(function () use (&$regressed): MockResponse {
            $regressed = $this->regress()->getPendingEventId();

            return new MockResponse('{"ok":true}');
        });

        self::assertTrue($this->notifier($client)->deliver($this->seenByFirstWorker, IssueChange::New));

        self::assertNotNull($regressed);
        self::assertSame($regressed, $this->load()->getPendingEventId());
    }

    public function testAnotherWorkerSkipsWhileTheFirstIsStillSending(): void
    {
        $inner = new MockHttpClient();
        $second = $this->notifier($inner);
        $client = new MockHttpClient(function () use ($second): MockResponse {
            $second->deliver($this->seenBySecondWorker, IssueChange::Regression);

            return new MockResponse('{"ok":true}');
        });

        self::assertTrue($this->notifier($client)->deliver($this->seenByFirstWorker, IssueChange::New));
        self::assertSame(1, $client->getRequestsCount());
        self::assertSame(0, $inner->getRequestsCount());
        self::assertSame(1, $this->bus->dispatched());
        self::assertSame(3_600_000, $this->bus->envelopes[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testFailedSendGivesTheTurnBack(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"ok":true}'),
            new MockResponse('{"ok":false}', ['http_code' => 500]),
            new MockResponse('{"ok":true}'),
        ]);
        $notifier = $this->notifier($client);

        self::assertTrue($notifier->deliver($this->seenByFirstWorker, IssueChange::New));
        $this->clock->modify('+2 hours');
        self::assertFalse($notifier->deliver($this->regress(), IssueChange::Regression));
        self::assertNull($this->load()->getLastNotifiedAt());
        self::assertTrue($notifier->deliver($this->load(), IssueChange::Regression));
        self::assertSame(3, $client->getRequestsCount());
    }

    public function testRetryDeliversAfterTwoWorkersFailedOneAfterAnother(): void
    {
        $loadedDuringClaim = null;
        $first = $this->notifier(new MockHttpClient(function () use (&$loadedDuringClaim): MockResponse {
            $loadedDuringClaim = $this->load();

            return new MockResponse('{"ok":false}', ['http_code' => 500]);
        }));
        $second = $this->notifier(new MockHttpClient(new MockResponse('{"ok":false}', ['http_code' => 500])));

        self::assertFalse($first->deliver($this->seenByFirstWorker, IssueChange::New));
        self::assertInstanceOf(Issue::class, $loadedDuringClaim);
        self::assertNotNull($loadedDuringClaim->getLastNotifiedAt());
        self::assertFalse($second->deliver($loadedDuringClaim, IssueChange::Regression));

        $this->clock->modify('+1 minute');
        $client = new MockHttpClient();
        $retry = new RetryNotificationHandler($this->notifier($client), $this->issues);
        $retry($this->retryOf($this->load(), IssueChange::New));

        self::assertSame(1, $client->getRequestsCount());
        self::assertEquals($this->clock->now(), $this->load()->getLastNotifiedAt());
    }

    private function load(): Issue
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $issue = $this->issues->findOneBy([]) ?? throw new \LogicException('Issue was not recorded.');
        $issue->getProject()->getName();

        return $issue;
    }

    private function regress(): Issue
    {
        $issue = $this->load();
        $now = $this->clock->now();
        $issue->resolve($now);
        $issue->recordEvent('Boom', null, Level::Error, null, $now, $now, EventId::generate());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $issue;
    }

    private function retryOf(Issue $issue, IssueChange $change): RetryNotification
    {
        return new RetryNotification($issue->getId() ?? 0, $change, $issue->getPendingEventId());
    }

    private function notifier(MockHttpClient $client): ThrottledIssueNotifier
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/1');

        return new ThrottledIssueNotifier(
            new TelegramNotifier($client, $urls, new NullLogger(), '1:x', '-1'),
            $this->issues,
            $this->clock,
            $this->bus,
        );
    }
}
