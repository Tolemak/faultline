<?php

declare(strict_types=1);

namespace App\Ingest;

use App\Entity\Project;
use App\Ingest\Envelope\Envelope;
use App\Ingest\Envelope\EnvelopeParser;
use App\Message\ProcessCheckIn;
use App\Message\ProcessEvent;
use App\Monitor\CheckIn;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class Ingestor
{
    public const string ENDPOINT_ENVELOPE = 'envelope';
    public const string ENDPOINT_STORE = 'store';

    public function __construct(
        private BodyDecoder $bodyDecoder,
        private JsonDecoder $json,
        private EnvelopeParser $envelopeParser,
        private CheckInParser $checkInParser,
        private SentryKeyExtractor $keys,
        private IngestRateLimiter $rateLimiter,
        private IngestFailureLimiter $failures,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function ingest(Project $project, Request $request, string $endpoint): string
    {
        $this->bodyDecoder->assertDeclaredLength($request->headers->get('Content-Length'));

        $key = $this->keys->fromRequest($request);
        $encoding = $request->headers->get('Content-Encoding');
        $headerLine = null;
        if (null === $key) {
            if (self::ENDPOINT_STORE === $endpoint) {
                $this->failures->assertAllowed($request);
                $this->failures->hit($request);
                throw IngestException::unauthorized();
            }

            $this->failures->assertAllowed($request);
            try {
                $headerLine = $this->bodyDecoder->decodeFirstLine($request->getContent(), $encoding);
                $headers = $this->envelopeParser->parseHeader($headerLine);
            } catch (IngestException $e) {
                $this->failures->hit($request);
                throw $e;
            }
            $key = $this->keys->fromDsn($headers['dsn'] ?? null);
            if (null === $key) {
                $this->failures->hit($request);
                throw IngestException::unauthorized();
            }
        }
        if (!hash_equals($project->getPublicKey(), $key)) {
            $this->failures->hit($request);
            throw IngestException::unauthorized();
        }
        $this->rateLimiter->consume($project);

        $body = $this->bodyDecoder->decode($request->getContent(), $encoding);
        if (null !== $headerLine && $body !== $headerLine && !str_starts_with($body, $headerLine."\n")) {
            throw IngestException::invalidPayload('Envelope header changed during decompression.');
        }

        return self::ENDPOINT_STORE === $endpoint
            ? $this->ingestStore($project, $body)
            : $this->ingestEnvelope($project, $body);
    }

    private function ingestStore(Project $project, string $body): string
    {
        $event = $this->json->decodeObject($body);
        $eventId = EventId::normalize($event['event_id'] ?? null) ?? EventId::generate();
        $this->dispatch($project, $eventId, $body);

        return $eventId;
    }

    private function ingestEnvelope(Project $project, string $body): string
    {
        $envelope = $this->envelopeParser->parse($body);

        $events = $envelope->eventItems();
        $tokens = \count($events) + \count($envelope->checkInItems());
        if ($tokens > 1) {
            $this->rateLimiter->consume($project, $tokens - 1, alreadyTaken: 1);
        }

        $headerId = EventId::normalize($envelope->header('event_id'));
        $pending = [];

        foreach ($events as $index => $item) {
            $event = $this->json->decodeObject($item->payload);
            $eventId = EventId::normalize($event['event_id'] ?? null) ?? self::fallbackId($headerId, $index);
            $pending[] = ['id' => $eventId, 'payload' => $item->payload];
        }

        $checkIns = $this->checkIns($project, $envelope, required: [] === $pending);

        foreach ($pending as $event) {
            $this->dispatch($project, $event['id'], $event['payload']);
        }
        foreach ($checkIns as $checkIn) {
            $this->bus->dispatch(new ProcessCheckIn(self::projectId($project), $checkIn, $this->clock->now()));
        }

        return $headerId ?? $pending[0]['id'] ?? $checkIns[0]->id ?? '';
    }

    /**
     * An invalid check-in does not affect the rest of the envelope. The client gets an error only when nothing else is left.
     *
     * @return list<CheckIn>
     */
    private function checkIns(Project $project, Envelope $envelope, bool $required): array
    {
        $checkIns = [];
        $refusal = null;
        foreach ($envelope->checkInItems() as $item) {
            try {
                $checkIns[] = $this->checkInParser->parse($item->payload);
            } catch (IngestException $e) {
                $refusal ??= $e;
                $this->logger->warning('Refused a check-in for project {project_id}: {reason}', ['project_id' => $project->getId(), 'reason' => $e->getMessage()]);
            }
        }

        if ($required && [] === $checkIns && null !== $refusal) {
            throw $refusal;
        }

        return $checkIns;
    }

    private static function fallbackId(?string $headerId, int $index): string
    {
        if (null === $headerId) {
            return EventId::generate();
        }

        return 0 === $index ? $headerId : EventId::derive($headerId, $index);
    }

    private function dispatch(Project $project, string $eventId, string $payload): void
    {
        $this->bus->dispatch(new ProcessEvent(self::projectId($project), $eventId, $payload, $this->clock->now()));
    }

    private static function projectId(Project $project): int
    {
        return $project->getId() ?? throw new \LogicException('Project is not persisted.');
    }
}
