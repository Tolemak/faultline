<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Entity\Project;
use App\Ingest\BodyDecoder;
use App\Ingest\CheckInParser;
use App\Ingest\Envelope\EnvelopeParser;
use App\Ingest\IngestException;
use App\Ingest\IngestFailureLimiter;
use App\Ingest\Ingestor;
use App\Ingest\IngestRateLimiter;
use App\Ingest\JsonDecoder;
use App\Ingest\SentryKeyExtractor;
use App\Message\ProcessCheckIn;
use App\Message\ProcessEvent;
use App\Tests\Support\LoggerSpy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class IngestorTest extends TestCase
{
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string DSN_HEADER = '{"dsn":"https://'.self::KEY.'@errors.example.com/1"}';
    private const string EVENT_ID = '9ec79c33ec9942ab8353589fcb2e04dc';
    private const string ITEM_EVENT_ID = 'ac8c2f438c394fdc936109b33d4bdcec';
    private const int INFLATED_LIMIT = 4096;

    private Project $project;
    private MockClock $clock;
    private MessageBusInterface&MockObject $bus;
    private RateLimiterFactoryInterface&MockObject $limiter;
    private LoggerSpy $logger;
    private Ingestor $ingestor;

    protected function setUp(): void
    {
        $this->project = self::createConfiguredStub(Project::class, ['getId' => 1, 'getPublicKey' => self::KEY]);
        $this->clock = new MockClock('2026-01-01');
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->limiter = $this->createMock(RateLimiterFactoryInterface::class);
        $this->logger = new LoggerSpy();
        $json = new JsonDecoder(64, 1000);
        $this->ingestor = new Ingestor(
            new BodyDecoder(1_048_576, self::INFLATED_LIMIT),
            $json,
            new EnvelopeParser($json, 100),
            new CheckInParser($json),
            new SentryKeyExtractor(),
            new IngestRateLimiter($this->limiter),
            new IngestFailureLimiter(new RateLimiterFactory(['id' => 'f', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage())),
            $this->bus,
            $this->clock,
            $this->logger,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unauthorizedHeaders(): iterable
    {
        yield 'wrong key' => ['{"dsn":"https://'.str_repeat('b', 32).'@errors.example.com/1"}'];
        yield 'missing key' => ['{}'];
    }

    #[DataProvider('unauthorizedHeaders')]
    public function testRejectsBeforeInflatingTheRestOfAnEnvelope(string $header): void
    {
        $compressed = (string) gzencode($header."\n".str_repeat(' ', 64 * 1024));
        $body = substr_replace($compressed, "\0\0\0\0", -4);
        $request = Request::create('/', 'POST', server: ['HTTP_CONTENT_ENCODING' => 'gzip'], content: $body);
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::never())->method('create');

        $this->assertStatus(401, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    #[DataProvider('unauthorizedHeaders')]
    public function testRejectsBeforeParsingEnvelopeItems(string $header): void
    {
        $request = Request::create('/', 'POST', content: $header."\ninvalid item header\n");
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::never())->method('create');

        $this->assertStatus(401, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    public function testRejectsStoreWithoutKeyBeforeDecoding(): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_CONTENT_ENCODING' => 'gzip'], content: 'invalid gzip');
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::never())->method('create');

        $this->assertStatus(401, $request, Ingestor::ENDPOINT_STORE);
    }

    public function testRejectsOversizedInflatedBodyAfterDsnAuthorization(): void
    {
        $body = (string) gzencode(self::DSN_HEADER."\n".str_repeat(' ', self::INFLATED_LIMIT));
        $request = Request::create('/', 'POST', server: ['HTTP_CONTENT_ENCODING' => 'gzip'], content: $body);
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::once())->method('create')->with('project-1')->willReturn(new NoLimiter());

        $this->assertStatus(413, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function compressedEncodings(): iterable
    {
        yield 'gzip' => ['gzip', \ZLIB_ENCODING_GZIP];
        yield 'zlib deflate' => ['deflate', \ZLIB_ENCODING_DEFLATE];
        yield 'raw deflate' => ['deflate', \ZLIB_ENCODING_RAW];
    }

    #[DataProvider('compressedEncodings')]
    public function testIngestsCompressedEnvelopesWithOnlyADsnKey(string $encoding, int $zlibEncoding): void
    {
        $payload = '{"event_id":"'.self::EVENT_ID.'","message":"hello"}';
        $body = (string) zlib_encode(self::DSN_HEADER."\n{\"type\":\"event\"}\n".$payload, $zlibEncoding);
        $request = Request::create('/', 'POST', server: ['HTTP_CONTENT_ENCODING' => $encoding], content: $body);
        $message = new ProcessEvent(1, self::EVENT_ID, $payload, $this->clock->now());
        $this->bus->expects(self::once())->method('dispatch')->with($message)->willReturn(new Envelope($message));
        $this->limiter->expects(self::once())->method('create')->with('project-1')->willReturn(new NoLimiter());

        self::assertSame(self::EVENT_ID, $this->ingestor->ingest($this->project, $request, Ingestor::ENDPOINT_ENVELOPE));
    }

    #[TestWith([self::EVENT_ID, null])]
    #[TestWith([null, null])]
    #[TestWith([self::EVENT_ID, self::ITEM_EVENT_ID])]
    #[TestWith([null, self::ITEM_EVENT_ID])]
    public function testAssignsEventIdsToEachEnvelopeItem(?string $headerId, ?string $firstItemId): void
    {
        $header = null === $headerId ? '{}' : '{"event_id":"'.$headerId.'"}';
        $first = null === $firstItemId ? '{"message":"first"}' : '{"event_id":"'.$firstItemId.'","message":"first"}';
        $payloads = [$first, '{"message":"second"}', '{"message":"third"}'];
        $separator = "\n{\"type\":\"event\"}\n";
        $request = Request::create('/?sentry_key='.self::KEY, 'POST', content: $header.$separator.implode($separator, $payloads));
        $messages = [];
        $this->bus->expects(self::exactly(3))->method('dispatch')->willReturnCallback(static function (ProcessEvent $message) use (&$messages): Envelope {
            $messages[] = $message;

            return new Envelope($message);
        });
        $this->limiter->expects(self::exactly(2))->method('create')->with('project-1')->willReturn(new NoLimiter());

        $responseId = $this->ingestor->ingest($this->project, $request, Ingestor::ENDPOINT_ENVELOPE);

        self::assertSame($payloads, array_column($messages, 'payload'));
        $ids = array_column($messages, 'eventId');
        self::assertCount(3, array_unique($ids));
        self::assertArrayHasKey(0, $ids);
        self::assertSame($headerId ?? $ids[0], $responseId);
        $expectedFirstId = $firstItemId ?? $headerId;
        if (null !== $expectedFirstId) {
            self::assertSame($expectedFirstId, $ids[0]);
        }
        foreach ($ids as $id) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
        }
        self::assertNotContains($headerId, \array_slice($ids, 1));
    }

    public function testRetriedEnvelopeWithHeaderIdKeepsItemIds(): void
    {
        $separator = '
{"type":"event"}
';
        $content = '{"event_id":"'.self::EVENT_ID.'"}'.$separator.'{"message":"a"}'.$separator.'{"message":"b"}';
        $runs = [];
        $this->bus->method('dispatch')->willReturnCallback(static function (ProcessEvent $message) use (&$runs): Envelope {
            $runs[] = $message->eventId;

            return new Envelope($message);
        });
        $this->limiter->method('create')->willReturn(new NoLimiter());

        $this->ingestor->ingest($this->project, Request::create('/?sentry_key='.self::KEY, 'POST', content: $content), Ingestor::ENDPOINT_ENVELOPE);
        $this->ingestor->ingest($this->project, Request::create('/?sentry_key='.self::KEY, 'POST', content: $content), Ingestor::ENDPOINT_ENVELOPE);

        self::assertCount(4, $runs);
        self::assertSame([$runs[0], $runs[1]], [$runs[2], $runs[3]]);
        self::assertNotSame($runs[0], $runs[1]);
    }

    #[TestWith(['{'])]
    #[TestWith(['[1]'])]
    public function testRejectsEnvelopeWithMalformedLaterEventBeforeDispatching(string $payload): void
    {
        $request = Request::create('/', 'POST', content: self::DSN_HEADER."\n{\"type\":\"event\"}\n{\"message\":\"first\"}\n{\"type\":\"event\"}\n".$payload);
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::exactly(2))->method('create')->with('project-1')->willReturn(new NoLimiter());

        $this->assertStatus(400, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    #[TestWith([6])]
    #[TestWith([7])]
    public function testRefusesAnEnvelopeThatCanNeverFitTheRateLimit(int $events): void
    {
        $request = Request::create('/', 'POST', content: self::DSN_HEADER.str_repeat("\n{\"type\":\"event\"}\n{\"message\":\"x\"}", $events));
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->method('create')->willReturn($this->limitOfFive());

        $this->assertStatus(400, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    public function testAcceptsAnEnvelopeThatUsesTheWholeRateLimit(): void
    {
        $request = Request::create('/', 'POST', content: self::DSN_HEADER.str_repeat("\n{\"type\":\"event\"}\n{\"message\":\"x\"}", 5));
        $this->bus->expects(self::exactly(5))->method('dispatch')->willReturnCallback(static fn (ProcessEvent $message): Envelope => new Envelope($message));
        $this->limiter->method('create')->willReturn($this->limitOfFive());

        $this->ingestor->ingest($this->project, $request, Ingestor::ENDPOINT_ENVELOPE);

        $this->assertStatus(429, $request, Ingestor::ENDPOINT_ENVELOPE);
    }

    public function testRateLimitsRepeatedAuthenticationFailuresPerClientIp(): void
    {
        $request = Request::create('/', 'POST', content: '{}'.'
');
        $this->limiter->expects(self::never())->method('create');

        $this->assertStatus(401, $request, Ingestor::ENDPOINT_ENVELOPE);
        $this->assertStatus(401, $request, Ingestor::ENDPOINT_ENVELOPE);
        $this->assertStatus(429, $request, Ingestor::ENDPOINT_ENVELOPE);
        try {
            $this->ingestor->ingest($this->project, $request, Ingestor::ENDPOINT_ENVELOPE);
            self::fail('Expected an IngestException.');
        } catch (IngestException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertArrayHasKey('Retry-After', $e->headers);
        }
    }

    public function testSuccessfulRequestsDoNotConsumeFailureLimit(): void
    {
        $payload = '{"event_id":"'.self::EVENT_ID.'"}';
        $request = Request::create('/', 'POST', content: self::DSN_HEADER.'
{"type":"event"}
'.$payload);
        $message = new ProcessEvent(1, self::EVENT_ID, $payload, $this->clock->now());
        $this->bus->expects(self::exactly(5))->method('dispatch')->willReturn(new Envelope($message));
        $this->limiter->expects(self::exactly(5))->method('create')->with('project-1')->willReturn(new NoLimiter());

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(self::EVENT_ID, $this->ingestor->ingest($this->project, $request, Ingestor::ENDPOINT_ENVELOPE));
        }
    }

    public function testAnInvalidCheckInDoesNotAffectOtherItems(): void
    {
        $dispatched = $this->collectMessages();
        $this->limiter->expects(self::exactly(2))->method('create')->willReturn(new NoLimiter());

        $id = $this->ingestor->ingest($this->project, self::envelope([
            ['check_in', self::checkIn('99 * * * *')],
            ['event', '{"event_id":"'.self::EVENT_ID.'","message":"hello"}'],
            ['check_in', self::checkIn('0 3 * * *')],
        ]), Ingestor::ENDPOINT_ENVELOPE);

        self::assertSame(self::EVENT_ID, $id);
        self::assertCount(2, $dispatched);
        self::assertInstanceOf(ProcessEvent::class, $dispatched[0]);
        self::assertInstanceOf(ProcessCheckIn::class, $dispatched[1]);
        self::assertSame(1, $dispatched[1]->projectId);
        self::assertSame('nightly-backup', $dispatched[1]->checkIn->slug);
        self::assertEquals($this->clock->now(), $dispatched[1]->receivedAt);
        self::assertCount(1, $this->logger->records);
    }

    public function testAnEnvelopeWithOnlyInvalidCheckInsIsRefused(): void
    {
        $this->bus->expects(self::never())->method('dispatch');
        $this->limiter->expects(self::once())->method('create')->willReturn(new NoLimiter());

        $this->assertStatus(400, self::envelope([['check_in', self::checkIn('99 * * * *')]]), Ingestor::ENDPOINT_ENVELOPE);
    }

    public function testACheckInIsAnsweredWithItsId(): void
    {
        $this->collectMessages();
        $this->limiter->expects(self::once())->method('create')->willReturn(new NoLimiter());

        self::assertSame(self::ITEM_EVENT_ID, $this->ingestor->ingest($this->project, self::envelope([['check_in', self::checkIn('@daily')]]), Ingestor::ENDPOINT_ENVELOPE));
    }

    /**
     * @return \ArrayObject<int, object>
     */
    private function collectMessages(): \ArrayObject
    {
        /** @var \ArrayObject<int, object> $messages */
        $messages = new \ArrayObject();
        $this->bus->expects(self::atLeastOnce())->method('dispatch')->willReturnCallback(static function (object $message) use ($messages): Envelope {
            $messages->append($message);

            return new Envelope($message);
        });

        return $messages;
    }

    /**
     * @param list<array{string, string}> $items
     */
    private static function envelope(array $items): Request
    {
        $lines = array_map(static fn (array $item): string => \sprintf("{\"type\":\"%s\"}\n%s", $item[0], $item[1]), $items);

        return Request::create('/', 'POST', content: self::DSN_HEADER."\n".implode("\n", $lines));
    }

    private static function checkIn(string $crontab): string
    {
        return json_encode([
            'check_in_id' => self::ITEM_EVENT_ID,
            'monitor_slug' => 'nightly-backup',
            'status' => 'ok',
            'monitor_config' => ['schedule' => ['type' => 'crontab', 'value' => $crontab]],
        ], \JSON_THROW_ON_ERROR);
    }

    private function limitOfFive(): LimiterInterface
    {
        return (new RateLimiterFactory(['id' => 'i', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 minute'], new InMemoryStorage()))->create('project-1');
    }

    private function assertStatus(int $status, Request $request, string $endpoint): void
    {
        try {
            $this->ingestor->ingest($this->project, $request, $endpoint);
        } catch (IngestException $e) {
            self::assertSame($status, $e->statusCode);

            return;
        }

        self::fail('Expected an IngestException.');
    }
}
