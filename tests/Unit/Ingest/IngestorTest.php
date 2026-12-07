<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Entity\Project;
use App\Ingest\BodyDecoder;
use App\Ingest\Envelope\EnvelopeParser;
use App\Ingest\IngestException;
use App\Ingest\IngestFailureLimiter;
use App\Ingest\Ingestor;
use App\Ingest\IngestRateLimiter;
use App\Ingest\JsonDecoder;
use App\Ingest\SentryKeyExtractor;
use App\Message\ProcessEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class IngestorTest extends TestCase
{
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string DSN_HEADER = '{"dsn":"https://'.self::KEY.'@errors.example.com/1"}';
    private const string EVENT_ID = '9ec79c33ec9942ab8353589fcb2e04dc';
    private const int INFLATED_LIMIT = 4096;

    private Project $project;
    private MockClock $clock;
    private MessageBusInterface&MockObject $bus;
    private RateLimiterFactoryInterface&MockObject $limiter;
    private Ingestor $ingestor;

    protected function setUp(): void
    {
        $this->project = self::createConfiguredStub(Project::class, ['getId' => 1, 'getPublicKey' => self::KEY]);
        $this->clock = new MockClock('2026-01-01');
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->limiter = $this->createMock(RateLimiterFactoryInterface::class);
        $json = new JsonDecoder(64);
        $this->ingestor = new Ingestor(
            new BodyDecoder(1_048_576, self::INFLATED_LIMIT),
            $json,
            new EnvelopeParser($json, 100),
            new SentryKeyExtractor(),
            new IngestRateLimiter($this->limiter),
            new IngestFailureLimiter(new RateLimiterFactory(['id' => 'f', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage())),
            $this->bus,
            $this->clock,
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
