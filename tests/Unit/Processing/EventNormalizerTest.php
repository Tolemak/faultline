<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Enum\Level;
use App\Processing\EventNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventNormalizerTest extends TestCase
{
    public function testMapsAFullEvent(): void
    {
        $event = EventFactory::normalized([
            'timestamp' => 1790500000.25,
            'level' => 'warning',
            'platform' => 'php',
            'environment' => 'production',
            'release' => 'shop@1.2.0',
            'transaction' => 'GET /orders',
            'logentry' => ['message' => 'Order %s failed', 'formatted' => 'Order 42 failed'],
            'exception' => ['values' => [[
                'type' => 'RuntimeException',
                'value' => 'Boom',
                'module' => 'App',
                'mechanism' => ['type' => 'generic', 'handled' => true],
                'stacktrace' => ['frames' => [[
                    'filename' => 'src/Order.php',
                    'function' => 'load',
                    'lineno' => 10,
                    'colno' => 3,
                    'in_app' => true,
                    'context_line' => '$x = 1;',
                    'pre_context' => ['a', 1],
                    'post_context' => ['b'],
                    'vars' => ['id' => 42],
                ], 'not a frame']],
            ], 'not an exception']],
            'tags' => [['browser', 'Firefox'], ['os', 'Linux']],
            'contexts' => ['os' => ['name' => 'Linux']],
            'request' => ['url' => 'https://shop.example.com/a', 'method' => 'GET', 'headers' => ['Accept' => 'text/html'], 'query_string' => 'a=1', 'data' => ['q' => 1], 'env' => ['REMOTE_ADDR' => '192.0.2.1'], 'cookies' => ['sid' => 'x']],
            'user' => ['id' => '7', 'ip_address' => '192.0.2.10'],
            'extra' => ['k' => 'v'],
            'fingerprint' => ['{{ default }}', 'checkout', 3, ['bad']],
        ]);

        self::assertSame('2026-09-27T09:06:40.250000+00:00', $event->occurredAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(Level::Warning, $event->level);
        self::assertSame('php', $event->platform);
        self::assertSame('production', $event->environment);
        self::assertSame('shop@1.2.0', $event->release);
        self::assertSame('GET /orders', $event->transaction);
        self::assertSame('Order 42 failed', $event->message);
        self::assertSame('Order %s failed', $event->messageTemplate);
        self::assertCount(1, $event->exceptions);
        self::assertSame('RuntimeException', $event->exceptions[0]['type']);
        self::assertSame(['type' => 'generic', 'handled' => true], $event->exceptions[0]['mechanism']);
        self::assertCount(1, $event->exceptions[0]['frames']);
        self::assertSame(['a', ''], $event->exceptions[0]['frames'][0]['pre_context']);
        self::assertSame(10, $event->exceptions[0]['frames'][0]['lineno']);
        self::assertTrue($event->exceptions[0]['frames'][0]['in_app']);
        self::assertSame(['browser' => 'Firefox', 'os' => 'Linux'], $event->tags);
        self::assertSame(['os' => ['name' => 'Linux']], $event->contexts);
        self::assertSame(['url' => 'https://shop.example.com/a', 'method' => 'GET', 'query_string' => 'a=1', 'headers' => ['Accept' => 'text/html'], 'data' => ['q' => 1], 'env' => ['REMOTE_ADDR' => '192.0.2.1']], $event->request);
        self::assertSame(['id' => '7'], $event->user);
        self::assertSame(['k' => 'v'], $event->extra);
        self::assertSame(['{{ default }}', 'checkout', '3'], $event->fingerprint);
    }

    public function testFillsDefaultsForAnEmptyEvent(): void
    {
        $event = EventFactory::normalized(['user' => ['ip_address' => '192.0.2.1'], 'exception' => 'bad', 'fingerprint' => [['x']]]);

        self::assertSame('2026-09-27 12:00:00', $event->occurredAt->format('Y-m-d H:i:s'));
        self::assertSame(Level::Error, $event->level);
        self::assertSame('other', $event->platform);
        self::assertNull($event->message);
        self::assertSame([], $event->exceptions);
        self::assertSame([], $event->tags);
        self::assertNull($event->request);
        self::assertNull($event->user);
        self::assertNull($event->fingerprint);
    }

    public function testAcceptsPlainMessagesAndMessageObjects(): void
    {
        self::assertSame('Plain', EventFactory::normalized(['message' => 'Plain'])->message);

        $event = EventFactory::normalized(['message' => ['message' => 'User %s', 'formatted' => 'User 5']]);
        self::assertSame('User 5', $event->message);
        self::assertSame('User %s', $event->messageTemplate);

        self::assertSame('Only template', EventFactory::normalized(['logentry' => ['message' => 'Only template']])->message);
    }

    public function testAcceptsExceptionListsAndLimitsTags(): void
    {
        $tags = [];
        for ($i = 0; $i < 150; ++$i) {
            $tags['t'.$i] = (string) $i;
        }

        $event = EventFactory::normalized(['exception' => [['type' => 'E']], 'tags' => $tags]);

        self::assertSame('E', $event->exceptions[0]['type']);
        self::assertCount(100, $event->tags);
    }

    public function testDropsALongNumberThatTheLengthLimitWouldCut(): void
    {
        $prefix = str_repeat('a', 188);
        $request = EventFactory::normalized(['request' => ['headers' => [
            'X-List' => [$prefix.'4111111111111111'],
            'X-Text' => $prefix.'4111 1111 1111 1111',
            'X-Year' => str_repeat('a', 197).'-2026',
        ]]])->request;

        self::assertSame(['X-List' => $prefix, 'X-Text' => $prefix, 'X-Year' => str_repeat('a', 197).'-20'], $request['headers'] ?? null);
    }

    public function testJoinsHeaderValueListsAndReadsPairsOnlyByPosition(): void
    {
        $map = EventFactory::normalized(['request' => ['headers' => [
            'Host' => ['shop.example.com'],
            'Accept' => ['text/html', 'application/json'],
            'Cookie' => ['sid=abc', 'x=1'],
        ]]])->request;
        $pairs = EventFactory::normalized(['request' => ['headers' => [['Accept', 'text/html'], ['Host', ['a', 'b']], ['broken'], 'loose']]])->request;

        self::assertSame(['Host' => 'shop.example.com', 'Accept' => 'text/html, application/json', 'Cookie' => 'sid=abc, x=1'], $map['headers'] ?? null);
        self::assertSame(['Accept' => 'text/html', 'Host' => 'a, b'], $pairs['headers'] ?? null);
    }

    public function testStoresInfiniteNumbersAsText(): void
    {
        $event = EventFactory::normalized(['extra' => ['x' => \INF, 'y' => [-\INF]], 'request' => ['data' => \INF]]);

        self::assertSame(['x' => 'INF', 'y' => ['-INF']], $event->extra);
        self::assertSame(['data' => 'INF'], $event->request);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function timestamps(): iterable
    {
        yield 'iso string' => ['2026-09-27T10:00:00Z', '2026-09-27 10:00:00'];
        yield 'numeric string' => ['1790500000', '2026-09-27 09:06:40'];
        yield 'integer' => [1790500000, '2026-09-27 09:06:40'];
        yield 'empty string' => ['', '2026-09-27 12:00:00'];
        yield 'garbage' => ['yesterday-ish', '2026-09-27 12:00:00'];
        yield 'too old' => [100, '2026-09-27 12:00:00'];
        yield 'future' => [1990000000, '2026-09-27 12:00:00'];
        yield 'wrong type' => [['x'], '2026-09-27 12:00:00'];
    }

    #[DataProvider('timestamps')]
    public function testParsesTimestamps(mixed $timestamp, string $expected): void
    {
        self::assertSame($expected, EventFactory::normalized(['timestamp' => $timestamp])->occurredAt->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textDates(): iterable
    {
        yield 'UTC' => ['2026-09-27T10:00:00Z', '10:00:00.000000'];
        yield 'lower case letters' => ['2026-09-27t10:00:00z', '10:00:00.000000'];
        yield 'zone with a colon' => ['2026-09-27T10:00:00+02:00', '08:00:00.000000'];
        yield 'zone without a colon' => ['2026-09-27T08:30:00-0130', '10:00:00.000000'];
        yield 'zone with hours only' => ['2026-09-27 10:00:00+02', '08:00:00.000000'];
        yield 'no zone' => ['2026-09-27T10:00:00', '10:00:00.000000'];
        yield 'space and no zone' => ['2026-09-27 10:00:00.5', '10:00:00.500000'];
        yield 'no seconds' => ['2026-09-27T10:00Z', '10:00:00.000000'];
        yield 'fraction of three digits' => ['2026-09-27T10:00:00.123Z', '10:00:00.123000'];
        yield 'fraction of nine digits' => ['2026-09-27T10:00:00.123456789Z', '10:00:00.123456'];
        yield 'fraction after a comma' => ['2026-09-27T10:00:00,25+00:00', '10:00:00.250000'];
    }

    #[DataProvider('textDates')]
    public function testReadsAbsoluteTextDates(string $timestamp, string $expected): void
    {
        self::assertSame('2026-09-27 '.$expected, EventFactory::normalized(['timestamp' => $timestamp])->occurredAt->format('Y-m-d H:i:s.u'));
    }

    public function testReadsADateWithoutAZoneAsUtcInAnyZoneOfTheWorker(): void
    {
        $workerZone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $event = (new EventNormalizer())->normalize('9ec79c33ec9942ab8353589fcb2e04dc', ['timestamp' => '2026-09-27T10:00:00'], new \DateTimeImmutable('2026-09-27T12:00:00Z'));
        } finally {
            date_default_timezone_set($workerZone);
        }

        self::assertSame('2026-09-27T10:00:00+00:00', $event->occurredAt->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTextDates(): iterable
    {
        yield 'day that does not exist' => ['2026-02-31T10:00:00Z'];
        yield 'month that does not exist' => ['2026-13-01T10:00:00Z'];
        yield 'hour that does not exist' => ['2026-09-27T25:00:00Z'];
        yield 'minute that does not exist' => ['2026-09-27T10:61:00Z'];
        yield 'zone that does not exist' => ['2026-09-27T10:00:00+99:00'];
        yield 'relative day' => ['yesterday'];
        yield 'relative time' => ['-1 hour'];
        yield 'relative part after a date' => ['2026-09-27T10:00:00Z -1 day'];
        yield 'time only' => ['10:00:00'];
        yield 'day only' => ['2026-09-26'];
        yield 'other format' => ['Sat, 26 Sep 2026 10:00:00 GMT'];
        yield 'line break at the end' => ["2026-09-27T10:00:00Z\n"];
    }

    #[DataProvider('refusedTextDates')]
    public function testUsesTheReceiveTimeInsteadOfARefusedTextDate(string $timestamp): void
    {
        $event = EventFactory::normalized(['timestamp' => $timestamp, 'breadcrumbs' => [['timestamp' => $timestamp]]]);

        self::assertSame('2026-09-27 12:00:00', $event->occurredAt->format('Y-m-d H:i:s'));
        self::assertNull($event->breadcrumbs[0]['timestamp']);
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function breadcrumbOffsets(): iterable
    {
        yield 'half a millisecond later' => ['2026-09-27T10:00:00.000500Z', 0.001];
        yield 'less than half a millisecond later' => ['2026-09-27T10:00:00.000499Z', 0.0];
        yield 'one and a half milliseconds earlier' => ['2026-09-27T09:59:59.998500Z', -0.002];
    }

    #[DataProvider('breadcrumbOffsets')]
    public function testRoundsTheBreadcrumbOffsetOnceFromWholeMicroseconds(string $timestamp, float $offset): void
    {
        $event = EventFactory::normalized(['timestamp' => '2026-09-27T10:00:00Z', 'breadcrumbs' => [['timestamp' => $timestamp]]]);

        self::assertSame($offset, $event->breadcrumbs[0]['offset']);
    }

    public function testReadsBreadcrumbsInBothShapesInTheOrderTheyWereSent(): void
    {
        $sent = [
            ['timestamp' => 1790499998.75, 'type' => 'http', 'category' => 'fetch', 'level' => 'warning', 'message' => 'Slow answer', 'data' => ['method' => 'GET', 'status_code' => 200, 'cached' => false, 'tags' => ['a', 'b']]],
            ['timestamp' => 1790500000.5, 'category' => 'ui.click'],
        ];
        $stored = [
            ['timestamp' => '2026-09-27T09:06:38.750+00:00', 'offset' => -1.5, 'type' => 'http', 'category' => 'fetch', 'level' => 'warning', 'message' => 'Slow answer', 'data' => ['method' => 'GET', 'status_code' => 200, 'cached' => false, 'tags' => ['a', 'b']]],
            ['timestamp' => '2026-09-27T09:06:40.500+00:00', 'offset' => 0.25, 'type' => null, 'category' => 'ui.click', 'level' => 'info', 'message' => null, 'data' => []],
        ];

        self::assertSame($stored, EventFactory::normalized(['timestamp' => 1790500000.25, 'breadcrumbs' => ['values' => $sent]])->breadcrumbs);
        self::assertSame($stored, EventFactory::normalized(['timestamp' => 1790500000.25, 'breadcrumbs' => $sent])->breadcrumbs);
    }

    public function testKeepsFractionsOfASecondInTextTimestamps(): void
    {
        $event = EventFactory::normalized(['timestamp' => '2026-09-27T10:00:00.500000Z', 'breadcrumbs' => [['timestamp' => '2026-09-27T09:59:59.250000Z']]]);

        self::assertSame(-1.25, $event->breadcrumbs[0]['offset']);
    }

    public function testKeepsTheLastBreadcrumbsAndCutsTheirTexts(): void
    {
        $sent = [];
        for ($i = 0; $i < 60; ++$i) {
            $sent[] = ['message' => 'step '.$i];
        }
        $sent[] = ['message' => str_repeat('m', 2000), 'category' => str_repeat('c', 100), 'type' => str_repeat('t', 100), 'data' => ['body' => str_repeat('b', 2000), str_repeat('k', 200) => 1]];

        $breadcrumbs = EventFactory::normalized(['breadcrumbs' => $sent])->breadcrumbs;

        self::assertCount(50, $breadcrumbs);
        self::assertSame('step 11', $breadcrumbs[0]['message']);
        self::assertSame(str_repeat('m', 1024), $breadcrumbs[49]['message']);
        self::assertSame(str_repeat('c', 64), $breadcrumbs[49]['category']);
        self::assertSame(str_repeat('t', 64), $breadcrumbs[49]['type']);
        self::assertSame(['body' => str_repeat('b', 1024), str_repeat('k', 200) => 1], $breadcrumbs[49]['data']);
    }

    public function testDropsItemsWithATooLongKeyInsteadOfCuttingTheKey(): void
    {
        $long = str_repeat('k', 200).'password';
        $items = [$long => 'hunter2', 'step' => '2'];
        $event = EventFactory::normalized([
            'breadcrumbs' => [['data' => [...$items, 'nested' => $items]]],
            'tags' => $items,
            'request' => ['headers' => $items],
            'extra' => $items,
            'contexts' => ['app' => $items],
        ]);
        $pairs = EventFactory::normalized([
            'tags' => [[$long, 'hunter2'], ['step', '2']],
            'request' => ['headers' => [[$long, 'hunter2'], ['step', '2']]],
        ]);

        self::assertSame(['step' => '2', 'nested' => ['step' => '2']], $event->breadcrumbs[0]['data']);
        self::assertSame(['step' => '2'], $event->tags);
        self::assertSame(['headers' => ['step' => '2']], $event->request);
        self::assertSame(['step' => '2'], $pairs->tags);
        self::assertSame(['headers' => ['step' => '2']], $pairs->request);
        self::assertSame($items, $event->extra);
        self::assertSame(['app' => $items], $event->contexts);
    }

    public function testLimitsBreadcrumbDataInDepthAndInTheNumberOfItemsOfAllLevels(): void
    {
        $breadcrumbs = EventFactory::normalized(['breadcrumbs' => [
            ['data' => ['a' => ['b' => ['c' => ['d' => 1], 'text' => 'kept']]]],
            ['data' => ['list' => range(1, 80), 'after' => 1]],
        ]])->breadcrumbs;

        self::assertSame(['a' => ['b' => ['c' => '…', 'text' => 'kept']]], $breadcrumbs[0]['data']);
        self::assertSame(['list' => range(1, 49)], $breadcrumbs[1]['data']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableBreadcrumbs(): iterable
    {
        yield 'text' => ['bad'];
        yield 'number' => [5];
        yield 'map' => [['message' => 'x']];
        yield 'values as text' => [['values' => 'bad']];
        yield 'values as a map' => [['values' => ['a' => ['message' => 'x']]]];
        yield 'list without maps' => [['x', 5, null]];
    }

    #[DataProvider('unreadableBreadcrumbs')]
    public function testIgnoresUnreadableBreadcrumbs(mixed $breadcrumbs): void
    {
        $event = EventFactory::normalized(['message' => 'Boom', 'breadcrumbs' => $breadcrumbs]);

        self::assertSame('Boom', $event->message);
        self::assertSame([], $event->breadcrumbs);
    }

    public function testReplacesBreadcrumbFieldsOfAWrongType(): void
    {
        $event = EventFactory::normalized(['breadcrumbs' => [['timestamp' => ['x'], 'type' => ['x'], 'category' => null, 'level' => 5, 'message' => ['x'], 'data' => 'x']]]);

        self::assertSame([['timestamp' => null, 'offset' => null, 'type' => null, 'category' => null, 'level' => 'info', 'message' => null, 'data' => []]], $event->breadcrumbs);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableTimestamps(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'garbage' => ['yesterday-ish'];
        yield 'too old' => [100];
        yield 'future' => [1990000000];
        yield 'infinite' => [\INF];
    }

    #[DataProvider('unreadableTimestamps')]
    public function testBreadcrumbWithAnUnreadableTimestampHasNoTime(mixed $timestamp): void
    {
        $breadcrumb = EventFactory::normalized(['breadcrumbs' => [['timestamp' => $timestamp, 'message' => 'kept']]])->breadcrumbs[0];

        self::assertNull($breadcrumb['timestamp']);
        self::assertNull($breadcrumb['offset']);
        self::assertSame('kept', $breadcrumb['message']);
    }

    public function testTruncatesLongStrings(): void
    {
        $event = EventFactory::normalized(['platform' => str_repeat('p', 100), 'environment' => true]);

        self::assertSame(64, mb_strlen($event->platform));
        self::assertSame('true', $event->environment);
    }
}
