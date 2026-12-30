<?php

declare(strict_types=1);

namespace App\Processing;

use App\Enum\Level;

/**
 * @phpstan-import-type Breadcrumb from NormalizedEvent
 */
final class EventNormalizer
{
    private const int MAX_EXCEPTIONS = 10;
    private const int MAX_FRAMES = 250;
    private const int MAX_CONTEXT_LINES = 10;
    private const int MAX_TAGS = 100;
    private const int MAX_NAME_LENGTH = 200;
    private const int MAX_FINGERPRINT_PARTS = 20;
    private const int MAX_BREADCRUMBS = 50;
    private const int MAX_DATA_ITEMS = 50;
    private const int MAX_DATA_DEPTH = 3;
    private const string TOO_DEEP = '…';
    private const int EARLIEST_TIMESTAMP = 946684800;
    private const int MAX_CLOCK_SKEW = 3600;
    private const string ISO_DATE = '/^(?<date>\d{4}-\d{2}-\d{2})[T ](?<time>\d{2}:\d{2})(?::(?<second>\d{2})(?:[.,](?<fraction>\d+))?)?(?<zone>Z|[+-](?:[01]\d|2[0-3])(?::?[0-5]\d)?)?$/D';

    /**
     * @param array<mixed> $payload
     */
    public function normalize(string $eventId, array $payload, \DateTimeImmutable $receivedAt): NormalizedEvent
    {
        $payload = self::storable($payload);
        [$message, $template] = $this->message($payload);
        $occurredAt = $this->timestamp($payload['timestamp'] ?? null, $receivedAt) ?? $receivedAt;

        return new NormalizedEvent(
            eventId: $eventId,
            occurredAt: $occurredAt,
            level: Level::fromSentry($payload['level'] ?? null),
            platform: Text::of($payload['platform'] ?? null, 64) ?? 'other',
            environment: Text::of($payload['environment'] ?? null, 64),
            release: Text::of($payload['release'] ?? null, 200),
            transaction: Text::of($payload['transaction'] ?? null, 200),
            message: $message,
            messageTemplate: $template,
            exceptions: $this->exceptions($payload['exception'] ?? null),
            tags: $this->tags($payload['tags'] ?? null),
            contexts: $this->map($payload['contexts'] ?? null),
            request: $this->request($payload['request'] ?? null),
            user: $this->user($payload['user'] ?? null),
            extra: $this->map($payload['extra'] ?? null),
            breadcrumbs: $this->breadcrumbs($payload['breadcrumbs'] ?? null, $occurredAt, $receivedAt),
            fingerprint: $this->fingerprint($payload['fingerprint'] ?? null),
        );
    }

    private function timestamp(mixed $value, \DateTimeImmutable $receivedAt): ?\DateTimeImmutable
    {
        $timestamp = match (true) {
            \is_int($value), \is_float($value) => (float) $value,
            \is_string($value) && is_numeric($value) => (float) $value,
            \is_string($value) => self::isoSeconds($value),
            default => null,
        };

        if (null === $timestamp || $timestamp < self::EARLIEST_TIMESTAMP || $timestamp > $receivedAt->getTimestamp() + self::MAX_CLOCK_SKEW) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp));

        return false === $date ? null : $date->setTimezone($receivedAt->getTimezone());
    }

    /**
     * Reads a date without a zone as UTC, as the protocol says.
     */
    private static function isoSeconds(string $value): ?float
    {
        if (1 !== preg_match(self::ISO_DATE, strtoupper($value), $match, \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        $fraction = substr(str_pad($match['fraction'] ?? '', 6, '0'), 0, 6);
        $text = \sprintf('%s %s:%s.%s %s', $match['date'], $match['time'], $match['second'] ?? '00', $fraction, $match['zone'] ?? 'Z');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u P', $text);

        return false === $date || false !== \DateTimeImmutable::getLastErrors() ? null : (float) $date->format('U.u');
    }

    private static function secondsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): float
    {
        $microseconds = (int) $to->format('Uu') - (int) $from->format('Uu');

        return round($microseconds / 1000) / 1000;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array{?string, ?string}
     */
    private function message(array $payload): array
    {
        $logentry = $payload['logentry'] ?? null;
        $message = $payload['message'] ?? null;

        $formatted = null;
        $template = null;

        if (\is_array($logentry)) {
            $formatted = Text::of($logentry['formatted'] ?? null, 8192);
            $template = Text::of($logentry['message'] ?? null, 8192);
        }

        if (\is_array($message)) {
            $formatted ??= Text::of($message['formatted'] ?? null, 8192);
            $template ??= Text::of($message['message'] ?? null, 8192);
        } elseif (\is_string($message)) {
            $formatted ??= Text::of($message, 8192);
        }

        return [$formatted ?? $template, $template ?? $formatted];
    }

    /**
     * @return list<array{type: ?string, value: ?string, module: ?string, mechanism: ?array<string, mixed>, frames: list<array<string, mixed>>}>
     */
    private function exceptions(mixed $value): array
    {
        $exceptions = [];
        foreach (\array_slice($this->values($value), -self::MAX_EXCEPTIONS) as $exception) {
            if (!\is_array($exception)) {
                continue;
            }

            $stacktrace = $exception['stacktrace'] ?? null;
            $exceptions[] = [
                'type' => Text::of($exception['type'] ?? null, 256),
                'value' => Text::of($exception['value'] ?? null, 4096),
                'module' => Text::of($exception['module'] ?? null, 256),
                'mechanism' => $this->nullableMap($exception['mechanism'] ?? null),
                'frames' => $this->frames(\is_array($stacktrace) ? ($stacktrace['frames'] ?? null) : null),
            ];
        }

        return $exceptions;
    }

    /**
     * Reads both shapes the protocol allows: a plain list and a list under "values".
     *
     * @return list<mixed>
     */
    private function values(mixed $value): array
    {
        if (\is_array($value) && \is_array($value['values'] ?? null)) {
            $value = $value['values'];
        }

        return \is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * The offset is kept next to the time, because the event itself is stored with whole seconds only.
     *
     * @return list<Breadcrumb>
     */
    private function breadcrumbs(mixed $value, \DateTimeImmutable $occurredAt, \DateTimeImmutable $receivedAt): array
    {
        $breadcrumbs = [];
        foreach (\array_slice($this->values($value), -self::MAX_BREADCRUMBS) as $breadcrumb) {
            if (!\is_array($breadcrumb)) {
                continue;
            }

            $time = $this->timestamp($breadcrumb['timestamp'] ?? null, $receivedAt);
            $level = $breadcrumb['level'] ?? null;
            $breadcrumbs[] = [
                'timestamp' => $time?->format('Y-m-d\TH:i:s.vP'),
                'offset' => null === $time ? null : self::secondsBetween($occurredAt, $time),
                'type' => Text::of($breadcrumb['type'] ?? null, 64),
                'category' => Text::of($breadcrumb['category'] ?? null, 64),
                'level' => (\is_string($level) ? Level::fromSentry($level) : Level::Info)->value,
                'message' => Text::of($breadcrumb['message'] ?? null, 1024),
                'data' => $this->smallMap($breadcrumb['data'] ?? null),
            ];
        }

        return $breadcrumbs;
    }

    /**
     * @return array<string, mixed>
     */
    private function smallMap(mixed $value): array
    {
        $itemsLeft = self::MAX_DATA_ITEMS;

        return $this->map(\is_array($value) ? $this->limited($value, self::MAX_DATA_DEPTH, $itemsLeft) : null);
    }

    /**
     * Counts the items of all levels together, so nesting cannot multiply the limit.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function limited(array $value, int $depth, int &$itemsLeft): array
    {
        $limited = [];
        foreach ($value as $key => $item) {
            if ($itemsLeft <= 0) {
                break;
            }
            --$itemsLeft;
            if (self::isTooLongKey($key)) {
                continue;
            }

            $limited[\is_string($key) ? (Text::of($key, self::MAX_NAME_LENGTH) ?? '') : $key] = match (true) {
                \is_array($item) => $depth > 1 ? $this->limited($item, $depth - 1, $itemsLeft) : self::TOO_DEEP,
                \is_string($item) => Text::of($item, 1024) ?? '',
                default => $item,
            };
        }

        return $limited;
    }

    /**
     * An item with such a key is dropped, because a cut key could lose the word that marks its value as a secret.
     */
    private static function isTooLongKey(mixed $key): bool
    {
        return \is_string($key) && mb_strlen($key, 'UTF-8') > self::MAX_NAME_LENGTH;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function frames(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return [];
        }

        $frames = [];
        foreach (\array_slice($value, -self::MAX_FRAMES) as $frame) {
            if (!\is_array($frame)) {
                continue;
            }

            $frames[] = [
                'filename' => Text::of($frame['filename'] ?? null, 1024),
                'abs_path' => Text::of($frame['abs_path'] ?? null, 1024),
                'module' => Text::of($frame['module'] ?? null, 256),
                'function' => Text::of($frame['function'] ?? null, 256),
                'lineno' => \is_int($frame['lineno'] ?? null) ? $frame['lineno'] : null,
                'colno' => \is_int($frame['colno'] ?? null) ? $frame['colno'] : null,
                'in_app' => \is_bool($frame['in_app'] ?? null) ? $frame['in_app'] : null,
                'context_line' => Text::of($frame['context_line'] ?? null, 1024),
                'pre_context' => $this->lines($frame['pre_context'] ?? null),
                'post_context' => $this->lines($frame['post_context'] ?? null),
                'vars' => $this->nullableMap($frame['vars'] ?? null),
            ];
        }

        return $frames;
    }

    /**
     * @return list<string>
     */
    private function lines(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $lines = [];
        foreach (\array_slice(array_values($value), -self::MAX_CONTEXT_LINES) as $line) {
            $lines[] = \is_string($line) ? Text::cut($line, 1024) : '';
        }

        return $lines;
    }

    /**
     * Unlike tags, a header can have a list of values, so a list under a name is never a [name, value] pair.
     *
     * @return array<string, string>
     */
    private function headers(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $headers = [];
        foreach ($value as $key => $header) {
            if (\is_int($key)) {
                if (!\is_array($header) || !array_is_list($header) || 2 !== \count($header)) {
                    continue;
                }
                [$key, $header] = $header;
            }
            if (\is_array($header)) {
                $header = implode(', ', array_filter(array_map(static fn (mixed $item): ?string => Text::of($item, 200), $header), \is_string(...)));
            }
            $name = Text::of($key, self::MAX_NAME_LENGTH);
            $text = $this->namedText($key, $header);
            if (null !== $name && null !== $text) {
                $headers[$name] = $text;
            }
            if (\count($headers) >= self::MAX_TAGS) {
                break;
            }
        }

        return $headers;
    }

    /**
     * @return array<string, string>
     */
    private function tags(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $pairs = [];
        foreach ($value as $key => $tag) {
            if (\is_array($tag) && array_is_list($tag) && 2 === \count($tag)) {
                [$key, $tag] = $tag;
            }
            $name = Text::of($key, self::MAX_NAME_LENGTH);
            $text = $this->namedText($key, $tag);
            if (null !== $name && null !== $text) {
                $pairs[$name] = $text;
            }
            if (\count($pairs) >= self::MAX_TAGS) {
                break;
            }
        }

        return $pairs;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function request(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }

        $request = [
            'url' => Text::of($value['url'] ?? null, 2048),
            'method' => Text::of($value['method'] ?? null, 16),
            'query_string' => \is_array($value['query_string'] ?? null) ? $value['query_string'] : Text::of($value['query_string'] ?? null, 4096),
            'headers' => $this->headers($value['headers'] ?? null),
            'data' => $value['data'] ?? null,
            'env' => $this->nullableMap($value['env'] ?? null),
        ];

        return array_filter($request, static fn (mixed $item): bool => null !== $item && [] !== $item);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function user(mixed $value): ?array
    {
        $user = $this->nullableMap($value);
        if (null === $user) {
            return null;
        }

        unset($user['ip_address']);

        return [] === $user ? null : $user;
    }

    /**
     * @return list<string>|null
     */
    private function fingerprint(mixed $value): ?array
    {
        if (!\is_array($value) || [] === $value) {
            return null;
        }

        $parts = [];
        foreach (\array_slice(array_values($value), 0, self::MAX_FINGERPRINT_PARTS) as $part) {
            $text = Text::of($part, 512);
            if (null !== $text) {
                $parts[] = $text;
            }
        }

        return [] === $parts ? null : $parts;
    }

    /**
     * PostgreSQL rejects NUL bytes and JSON has no infinite numbers.
     *
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private static function storable(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            $key = \is_string($key) ? str_replace("\0", '', $key) : $key;
            $clean[$key] = match (true) {
                \is_string($value) => str_replace("\0", '', $value),
                \is_array($value) => self::storable($value),
                \is_float($value) && !is_finite($value) => (string) $value,
                default => $value,
            };
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function map(mixed $value): array
    {
        return $this->nullableMap($value) ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nullableMap(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * Masks a secret under a name longer than the limit, because the cut name may no longer show that it is one.
     */
    private function namedText(mixed $name, mixed $value): ?string
    {
        $text = Text::of($value, 200);
        if (null === $text || !\is_string($name) || mb_strlen($name) <= self::MAX_NAME_LENGTH) {
            return $text;
        }

        return (new Scrubber())->isSecret($name, $text) ? Scrubber::FILTERED : $text;
    }
}
