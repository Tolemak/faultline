<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\Level;
use App\Ingest\EventId;
use App\Message\ProcessEvent;
use App\Message\RetryNotification;
use App\Messenger\WaitingAlerts;
use App\Notification\IssueChange;
use App\Notification\RetryNotificationHandler;
use App\Notification\TelegramBackoff;
use App\Notification\TelegramNotifier;
use App\Notification\ThrottledIssueNotifier;
use App\Processing\ProcessEventHandler;
use App\Repository\EventRepository;
use App\Repository\IssueRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\LoggerSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class NotificationClaimTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private IssueRepository $issues;
    private MockClock $clock;
    private ArrayAdapter $cache;
    private ?Project $project = null;

    /**
     * @var list<string>
     */
    private array $texts = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-09-27 10:00:00');
        $this->cache = new ArrayAdapter();
        $this->issues = self::getContainer()->get(IssueRepository::class);
        $this->seed('Boom');
    }

    public function testAKillBetweenSendAndStoreRepeatsTheAlertOnceAndMarksIt(): void
    {
        $this->sendAndDie();

        $notifier = $this->notifier($this->telegram());
        $notifier->flush();
        self::assertSame(1, $this->sent());

        $this->clock->modify(\sprintf('+%d seconds', ThrottledIssueNotifier::LEASE_SECONDS));
        $notifier->flush();
        $this->clock->modify('+2 hours');
        $notifier->flush();

        self::assertSame(2, $this->sent());
        self::assertStringStartsNotWith('<i>Possible repeat</i>', $this->texts[0]);
        self::assertStringStartsWith("<i>Possible repeat</i>\n<b>New issue</b>", $this->texts[1]);
        self::assertNull($this->load()->getPendingEventId());
    }

    public function testAnAlertIsGivenUpWhenTheRepeatLeavesNoResultEither(): void
    {
        $this->sendAndDie();
        $this->clock->modify('+2 minutes');
        $this->sendAndDie();
        $this->clock->modify('+2 minutes');

        $this->notifier($this->telegram())->flush();

        self::assertSame(2, $this->sent());
        self::assertNull($this->load()->getPendingEventId());
    }

    public function testAGivenUpAlertStaysSilentWhenItsEventIsRedelivered(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]) ?? throw new \LogicException('Event was not recorded.');
        $message = new ProcessEvent($event->getIssue()->getProject()->getId() ?? 0, $event->getEventId(), '{"message":"Boom"}', $this->clock->now());
        $this->sendAndDie();
        $this->clock->modify('+2 minutes');
        $this->sendAndDie();
        $this->clock->modify('+2 minutes');
        $this->notifier($this->telegram())->flush();

        self::getContainer()->get(ProcessEventHandler::class)($message);

        self::assertNull($this->load()->getPendingEventId());
    }

    public function testAnAlertWaitsThroughALongOutage(): void
    {
        $down = $this->notifier($this->telegram(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])));
        for ($minute = 0; $minute < 48 * 60; $minute += 15) {
            $down->flush();
            $this->clock->modify('+15 minutes');
        }
        self::assertGreaterThan(100, $this->sent());
        self::assertNotNull($this->load()->getPendingEventId());

        $this->texts = [];
        $this->notifier($this->telegram())->flush();

        self::assertSame(1, $this->sent());
        self::assertStringStartsWith('<b>New issue</b>', $this->texts[0]);
        self::assertNull($this->load()->getPendingEventId());
        self::assertEquals($this->clock->now(), $this->load()->getLastNotifiedAt());
    }

    public function testATimeoutAfterTheRequestLeftKeepsTheAlertAndMarksTheNextSend(): void
    {
        $this->notifier($this->telegram(static fn (): MockResponse => new MockResponse('', ['error' => 'Idle timeout', 'pretransfer_time' => 0.2])))->flush();
        $this->clock->modify('+1 minute');

        $this->notifier($this->telegram())->flush();

        self::assertStringStartsWith('<i>Possible repeat</i>', $this->texts[1] ?? '');
        self::assertNull($this->load()->getPendingEventId());
    }

    public function testThePauseGrowsAndASendStillInItDoesNothing(): void
    {
        $notifier = $this->notifier($this->telegram(static fn (): MockResponse => new MockResponse('', ['http_code' => 500])));

        foreach ([[0, 1], [59, 1], [1, 2], [119, 2], [1, 3]] as [$seconds, $requests]) {
            $this->clock->modify(\sprintf('+%d seconds', $seconds));
            $notifier->flush();
            self::assertSame($requests, $this->sent());
        }
    }

    public function testRetryAfterOfTooManyRequestsIsRespected(): void
    {
        $this->notifier($this->telegram(static fn (): MockResponse => new MockResponse('{"ok":false,"error_code":429,"parameters":{"retry_after":300}}', ['http_code' => 429])))->flush();
        $notifier = $this->notifier($this->telegram());

        $this->clock->modify('+299 seconds');
        $this->seed('Another');
        $notifier->flush();
        self::assertSame(1, $this->sent());

        $this->clock->modify('+1 second');
        $notifier->flush();
        self::assertSame(2, $this->sent());
    }

    public function testAlertsThatPiledUpAreSentAsOneSummary(): void
    {
        for ($i = 1; $i < 20; ++$i) {
            $this->clock->modify('+1 second');
            $this->seed('Failure '.str_repeat(\chr(70 + $i), 200));
        }
        $notifier = $this->notifier($this->telegram());

        $notifier->flush();
        $notifier->flush();

        self::assertSame(1, $this->sent());
        self::assertStringStartsWith("<b>20 alerts</b>\n<b>New issue</b> · Shop · M4 · Boom\nhttps://", $this->texts[0]);
        self::assertStringEndsWith("\n…and 5 more", $this->texts[0]);
        self::assertLessThan(4096, mb_strlen($this->texts[0]));
        self::assertSame(20, $this->issues->count(['pendingEventId' => null]));
    }

    public function testAlertsOverTheAgeAndCountLimitsAreDropped(): void
    {
        $this->clock->modify(\sprintf('+%d seconds', ThrottledIssueNotifier::MAX_AGE_SECONDS + 1));
        for ($i = 0; $i <= ThrottledIssueNotifier::MAX_WAITING; ++$i) {
            $this->seed('Failure '.str_repeat('x', $i + 1));
        }
        $logger = new LoggerSpy();

        $this->notifier($this->telegram(), $logger)->flush();

        self::assertStringStartsWith(\sprintf('<b>%d alerts</b>', ThrottledIssueNotifier::MAX_WAITING), $this->texts[0] ?? '');
        self::assertStringNotContainsString('Boom', $this->texts[0]);
        self::assertSame(2, $logger->records[0][1]['count'] ?? null);
    }

    public function testARegressionHeldByTheLimitIsSentOnceAtItsEnd(): void
    {
        $notifier = $this->notifier($this->telegram());

        $notifier->notify($this->load(), IssueChange::New);
        $this->clock->modify('+50 minutes');
        $notifier->notify($this->regress(), IssueChange::Regression);
        $this->clock->modify('+9 minutes');
        $notifier->flush();
        self::assertSame(1, $this->sent());

        $this->clock->modify('+1 minute');
        $notifier->flush();
        $this->clock->modify('+2 hours');
        $notifier->flush();

        self::assertSame(2, $this->sent());
        self::assertStringStartsWith('<b>Regression</b>', $this->texts[1]);
    }

    #[TestWith([true], 'resolved')]
    #[TestWith([false], 'ignored')]
    public function testAWaitingAlertStaysSilentOnceTheIssueIsClosed(bool $resolved): void
    {
        $issue = $this->load();
        if ($resolved) {
            $issue->resolve($this->clock->now());
        } else {
            $issue->ignore();
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->notifier($this->telegram())->flush();

        self::assertSame([], $this->texts);
    }

    public function testAChangeRecordedDuringSendingStaysPending(): void
    {
        $regressed = null;
        $client = $this->telegram(function () use (&$regressed): MockResponse {
            $regressed = $this->regress()->getPendingEventId();

            return new MockResponse('{"ok":true}');
        });

        $this->notifier($client)->flush();

        self::assertNotNull($regressed);
        self::assertSame($regressed, $this->load()->getPendingEventId());
        self::assertEquals($this->clock->now(), $this->load()->getLastNotifiedAt());
    }

    #[TestWith([200], 'its send succeeded')]
    #[TestWith([500], 'its send failed')]
    public function testAWorkerWhoseLeaseRanOutLeavesTheNextLeaseAlone(int $status): void
    {
        $next = null;
        $this->notifier($this->telegram(function () use (&$next, $status): MockResponse {
            $this->clock->modify('+61 seconds');
            $issue = $this->load();
            $now = $this->clock->now();
            $next = $now->modify('+60 seconds');
            self::assertSame(1, $this->issues->claimAlert($issue, $now, $now->modify('-1 hour'), $next));

            return new MockResponse('', ['http_code' => $status]);
        }))->flush();

        self::assertEquals($next, $this->column('alert_claimed_until'));
        self::assertSame(200 === $status, null === $this->load()->getPendingEventId());
    }

    public function testARegressionDuringASendWaitsForTheLeaseAndTheHourlyLimit(): void
    {
        $second = $this->notifier($this->telegram());
        $first = $this->notifier($this->telegram(function () use ($second): MockResponse {
            $this->regress();
            $second->flush();

            return new MockResponse('{"ok":true}');
        }));

        $first->flush();
        $this->clock->modify('+59 minutes');
        $second->flush();
        self::assertSame(1, $this->sent());

        $this->clock->modify('+1 minute');
        $second->flush();
        self::assertSame(2, $this->sent());
        self::assertStringStartsWith('<b>Regression</b>', $this->texts[1]);
    }

    public function testASendKilledForTheOldChangeDoesNotMarkTheNewOne(): void
    {
        $this->sendAndDie();
        $this->regress();
        $this->clock->modify('+2 minutes');

        $this->notifier($this->telegram())->flush();

        self::assertStringStartsWith('<b>Regression</b>', $this->texts[1] ?? '');
    }

    public function testAlertsBeingSentOrHeldByTheHourlyLimitAreNotDropped(): void
    {
        $this->notifier($this->telegram())->flush();
        $this->clock->modify('+10 minutes');
        $held = $this->regress()->getPendingEventId();
        $this->seed('Leased');
        $this->seed('Due');
        $now = $this->clock->now();
        $notSince = $now->modify('-1 hour');
        [, $leased] = $this->issues->findBy([], ['id' => 'ASC']);
        self::assertSame(0, $this->issues->claimAlert($leased, $now, $notSince, $now->modify('+60 seconds')));

        self::assertSame(1, $this->issues->dropWaitingAlerts($now->modify('+1 day'), 0, $now, $notSince));

        self::assertSame($held, $this->load()->getPendingEventId());
        self::assertSame(1, $this->issues->count(['pendingEventId' => null]));
    }

    public function testAParallelSendDoesNotCutRetryAfterShort(): void
    {
        $limited = new TelegramBackoff($this->cache, $this->clock);
        $other = new TelegramBackoff($this->cache, $this->clock);
        $limited->start(300);
        $other->start(null);
        $other->reset();

        $this->clock->modify('+299 seconds');
        self::assertTrue($other->isActive());
        $this->clock->modify('+1 second');
        self::assertFalse($other->isActive());
    }

    public function testAClockSetBackDoesNotStretchThePause(): void
    {
        $backoff = new TelegramBackoff($this->cache, $this->clock);
        $backoff->start(300);
        $this->clock->modify('-1 day');

        self::assertTrue($backoff->isActive());
        $this->clock->modify('+300 seconds');
        self::assertFalse($backoff->isActive());
    }

    public function testAClockSetBackDoesNotStopTheWorkerFromLooking(): void
    {
        $listener = new WaitingAlerts($this->notifier($this->telegram()), $this->clock, new NullLogger());
        $event = new WorkerRunningEvent(new Worker(['async' => new InMemoryTransport()], $this->createStub(MessageBusInterface::class)), true);
        $listener($event);
        $this->clock->modify('-1 day');
        $this->seed('Another');

        $listener($event);

        self::assertSame(2, $this->sent());
    }

    public function testAnotherWorkerSkipsWhileTheFirstIsStillSending(): void
    {
        $second = $this->notifier($this->telegram());
        $client = $this->telegram(static function () use ($second): MockResponse {
            $second->flush();

            return new MockResponse('{"ok":true}');
        });

        $this->notifier($client)->flush();

        self::assertSame(1, $this->sent());
    }

    public function testTheWorkerSendsWaitingAlertsEveryFewSeconds(): void
    {
        $listener = new WaitingAlerts($this->notifier($this->telegram()), $this->clock, new NullLogger());
        $event = new WorkerRunningEvent(new Worker(['async' => new InMemoryTransport()], $this->createStub(MessageBusInterface::class)), true);

        $listener($event);
        $this->seed('Another');
        $this->clock->modify('+9 seconds');
        $listener($event);
        self::assertSame(1, $this->sent());

        $this->clock->modify('+1 second');
        $listener($event);
        self::assertSame(2, $this->sent());
    }

    public function testAFailureToSendWaitingAlertsDoesNotStopTheWorker(): void
    {
        $logger = new LoggerSpy();
        $listener = new WaitingAlerts($this->notifier($this->telegram(static fn (): MockResponse => throw new \LogicException('Broken'))), $this->clock, $logger);

        $listener(new WorkerRunningEvent(new Worker(['async' => new InMemoryTransport()], $this->createStub(MessageBusInterface::class)), true));

        self::assertSame('Broken', $logger->records[0][1]['error'] ?? null);
    }

    public function testTheWorkerListenerIsRegistered(): void
    {
        $listeners = self::getContainer()->get('event_dispatcher')->getListeners(WorkerRunningEvent::class);

        self::assertNotSame([], array_filter($listeners, static fn (mixed $listener): bool => \is_array($listener) && $listener[0] instanceof WaitingAlerts));
    }

    public function testRetryMessagesFromBeforeAreReadAndSendNothing(): void
    {
        $message = unserialize('O:29:"App\Message\RetryNotification":2:{s:7:"issueId";i:0;s:6:"change";E:32:"App\Notification\IssueChange:New";}');
        self::assertInstanceOf(RetryNotification::class, $message);

        (new RetryNotificationHandler())($message);

        self::assertSame([], $this->texts);
    }

    private function column(string $name): ?\DateTimeImmutable
    {
        $value = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT '.$name.' FROM issue ORDER BY id LIMIT 1');

        return \is_string($value) ? new \DateTimeImmutable($value) : null;
    }

    /**
     * @phpstan-impure
     */
    private function sent(): int
    {
        return \count($this->texts);
    }

    private function seed(string $message): void
    {
        self::seedEvent(self::getContainer(), $this->project ??= self::createProject(self::getContainer()), ['message' => $message], $this->clock->now());
    }

    private function sendAndDie(): void
    {
        try {
            $this->notifier($this->telegram(static fn (): MockResponse => throw new \LogicException('Killed')))->flush();
            self::fail('The send was not attempted.');
        } catch (\LogicException) {
        }
    }

    private function load(): Issue
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $issue = $this->issues->findOneBy([], ['id' => 'ASC']) ?? throw new \LogicException('Issue was not recorded.');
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

    /**
     * @param ?\Closure(): MockResponse $respond
     */
    private function telegram(?\Closure $respond = null): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($respond): MockResponse {
            $this->texts[] = json_decode((string) $options['body'], true, 8, \JSON_THROW_ON_ERROR)['text'];

            return null === $respond ? new MockResponse('{"ok":true}') : $respond();
        });
    }

    private function notifier(MockHttpClient $client, ?LoggerSpy $logger = null): ThrottledIssueNotifier
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/1');

        return new ThrottledIssueNotifier(
            new TelegramNotifier($client, $urls, new NullLogger(), '1:x', '-1'),
            $this->issues,
            $this->clock,
            new TelegramBackoff($this->cache, $this->clock),
            $logger ?? new NullLogger(),
        );
    }
}
