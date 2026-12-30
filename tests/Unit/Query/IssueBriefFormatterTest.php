<?php

declare(strict_types=1);

namespace App\Tests\Unit\Query;

use App\Processing\Scrubber;
use App\Query\IssueBriefFormatter;
use App\Query\IssueBriefQuery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Brief from IssueBriefQuery
 * @phpstan-import-type ExceptionBrief from IssueBriefQuery
 */
final class IssueBriefFormatterTest extends TestCase
{
    public function testPrintsTheWholeBriefAsText(): void
    {
        $outer = self::exception('PaymentError', 'Declined', 1);
        $outer['framesLeftOut'] = 4;
        $cause = self::exception('SocketError', 'Closed', 1);
        $cause['inAppOnly'] = false;
        $brief = self::brief([$outer, $cause]);

        self::assertSame(IssueBriefFormatter::NOTICE.<<<'TEXT'


            Issue 7: PaymentError: Declined
            Project: shop
            Culprit: pay
            Level: error
            Status: unresolved
            Events: 5 (2 stored)
            First seen: 2026-10-01T10:00:00+00:00
            Last seen: 2026-10-02T10:00:00+00:00
            Releases: shop@2, shop@1
            Environments: production

            Newest event: 9ec79c33ec9942ab8353589fcb2e04dc at 2026-10-02T10:00:00+00:00
            Platform: php, release: shop@2, environment: -
            Message: Payment log

            Exception: PaymentError: Declined
              src/File0.php:42 in call0
                     41 | before();
                >    42 | fail();
                     43 | after();
              Frames left out: 4

            Caused by: SocketError: Closed
              No frame is marked as in-app, so all kinds are listed.
              src/File0.php:42 in call0
                     41 | before();
                >    42 | fail();
                     43 | after();

            Stored but never printed here: user
            Tag browser: firefox (2)

            TEXT, self::format($brief, false, 8000));
    }

    public function testKeepsTheWholeBriefWhenItFits(): void
    {
        $data = self::decode(self::format(self::brief([self::exception('PaymentError', 'Declined', 3)]), true, 8000));

        self::assertSame(IssueBriefFormatter::NOTICE, $data['notice']);
        self::assertCount(3, $data['exceptions'][0]['frames']);
        self::assertSame(['before' => ['before();'], 'line' => 'fail();', 'after' => ['after();']], $data['exceptions'][0]['frames'][0]['source']);
        self::assertSame([], $data['cut']);
    }

    public function testCutsOuterFramesThenSourceThenOlderExceptions(): void
    {
        $brief = self::brief([
            self::exception('First', str_repeat('a', 300), 12),
            self::exception('Second', str_repeat('b', 300), 8),
            self::exception('Third', str_repeat('c', 300), 4),
        ]);
        $seen = [];

        for ($limit = 12000; $limit >= IssueBriefFormatter::MIN_BYTES; $limit -= 50) {
            $output = self::format($brief, true, $limit);
            self::assertLessThanOrEqual($limit, \strlen($output));
            $data = self::decode($output);

            $frames = array_map(static fn (array $exception): int => \count($exception['frames']), $data['exceptions']);
            $sources = 0;
            foreach ($data['exceptions'] as $exception) {
                self::assertSame('src/File0.php', $exception['frames'][0]['file']);
                $sources += \count(array_filter(array_column($exception['frames'], 'source')));
            }
            $cut = implode(' ', $data['cut']);

            if (max([0, ...$frames]) < 12) {
                self::assertStringContainsString('outer frames: ', $cut);
                $seen['frames'] = true;
            }
            if ($sources < array_sum($frames)) {
                self::assertSame(1, max([0, ...$frames]));
                self::assertStringContainsString('source context of frames: ', $cut);
                $seen['source'] = true;
            }
            if (\count($frames) < 3) {
                self::assertSame(0, $sources);
                self::assertSame('First', $data['exceptions'][0]['type']);
                self::assertStringContainsString('older exceptions: '.(3 - \count($frames)), $cut);
                $seen['exceptions'] = true;
            }
        }

        self::assertSame(['frames', 'source', 'exceptions'], array_keys($seen));
    }

    public function testCountsCutFramesAsLeftOut(): void
    {
        $data = self::decode(self::format(self::brief([self::exception('PaymentError', 'Declined', 100)]), true, 4000));

        $exception = $data['exceptions'][0];
        self::assertGreaterThan(1, \count($exception['frames']));
        self::assertSame(100, \count($exception['frames']) + $exception['framesLeftOut']);
        self::assertSame(['outer frames: '.$exception['framesLeftOut']], $data['cut']);
    }

    public function testShortensALongEventMessageBeforeDroppingFrames(): void
    {
        $brief = self::brief([self::exception('PaymentError', 'Declined', 3)]);
        $brief['message'] = str_repeat('x', 8000);

        $data = self::decode(self::format($brief, true, 8000));

        self::assertCount(3, $data['exceptions'][0]['frames']);
        self::assertSame(['event message characters: 7500'], $data['cut']);
    }

    #[TestWith(['ż'])]
    #[TestWith(['😀'])]
    #[TestWith(["\u{85}"])]
    #[TestWith(["\n"])]
    #[TestWith(['"'])]
    public function testHoldsTheLimitForLongTextsOfAnyCharacter(string $character): void
    {
        $long = str_repeat($character, 400);
        $exception = self::exception($long, $long, 6);
        $exception['frames'] = array_map(static function (array $frame) use ($long): array {
            $frame['file'] = $long;
            $frame['function'] = $long;

            return $frame;
        }, $exception['frames']);
        $brief = self::brief(array_fill(0, 5, $exception));
        $brief['title'] = $brief['culprit'] = $brief['message'] = $long;
        $brief['releases'] = $brief['environments'] = array_fill(0, 10, $long);
        $brief['tags'] = array_fill(0, 8, ['key' => $long, 'values' => [['value' => $long, 'count' => 1]]]);
        $brief['event'] = ['id' => str_repeat('a', 32), 'occurredAt' => '2026-10-02T10:00:00+00:00', 'platform' => $long, 'release' => $long, 'environment' => $long];

        foreach ([IssueBriefFormatter::MIN_BYTES, 2001, 2002, 2003, 3000, 8000, 20000] as $limit) {
            $json = self::format($brief, true, $limit);
            $text = self::format($brief, false, $limit);

            self::assertLessThanOrEqual($limit, \strlen($json));
            self::assertLessThanOrEqual($limit, \strlen($text));
            self::assertTrue(mb_check_encoding($json, 'UTF-8'));
            self::assertTrue(mb_check_encoding($text, 'UTF-8'));
            self::assertSame(7, self::decode($json)['id']);
            self::assertNotSame([], self::decode($json)['cut']);
            self::assertStringContainsString("\nCut: ", $text);
            self::assertStringStartsWith(IssueBriefFormatter::NOTICE."\n", $text);
        }
    }

    public function testEscapesControlCharacters(): void
    {
        $value = "a\e[2J\x07\tb\nStatus: resolved\r\u{9B}\u{202E}ż";
        $brief = self::brief([self::exception('PaymentError', $value, 0)]);

        $text = self::format($brief, false, 8000);
        $json = self::format($brief, true, 8000);

        self::assertStringContainsString('a\u001B[2J\u0007\tb\nStatus: resolved\r\u009B\u202Eż', $text);
        self::assertStringNotContainsString("\nStatus: resolved", $text);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}\x{202E}]/u', $text.$json);
        self::assertSame($value, self::decode($json)['exceptions'][0]['message']);
    }

    public function testMasksSecretsInEveryText(): void
    {
        $secret = implode('-', ['synthetic', 'value', '42']);
        $text = "GET https://app:$secret@example.invalid/?token=$secret";
        $exception = self::exception($text, $text, 1);
        $exception['frames'][0] = ['file' => $text, 'line' => 1, 'column' => null, 'function' => $text, 'source' => ['before' => [$text], 'line' => $text, 'after' => [$text]]];
        $brief = self::brief([$exception]);
        $brief['project'] = $brief['title'] = $brief['culprit'] = $brief['message'] = $text;
        $brief['releases'] = $brief['environments'] = $brief['notPrinted'] = [$text];
        $brief['event'] = ['id' => str_repeat('a', 32), 'occurredAt' => '2026-10-02T10:00:00+00:00', 'platform' => $text, 'release' => $text, 'environment' => $text];
        $brief['tags'] = [['key' => $text, 'values' => [['value' => $text, 'count' => 1]]]];

        foreach ([true, false] as $asJson) {
            $output = self::format($brief, $asJson, 20000);

            self::assertStringNotContainsString($secret, $output);
            self::assertSame(19, substr_count($output, 'GET https://example.invalid/?token=[filtered]'));
        }
    }

    public function testKeepsAnEventIdThatContainsACardNumber(): void
    {
        $brief = self::brief([]);
        $id = '4111111111111111'.str_repeat('a', 16);
        $brief['event'] = ['id' => $id, 'occurredAt' => '2026-10-02T10:00:00+00:00', 'platform' => 'php', 'release' => null, 'environment' => null];

        self::assertStringContainsString('Newest event: '.$id, self::format($brief, false, 8000));
    }

    public function testKeepsATextWithInvalidUtf8(): void
    {
        $brief = self::brief([]);
        $brief['message'] = "Zo\xEB is lost";

        self::assertStringContainsString('Message: Zo? is lost', self::format($brief, false, 8000));
        self::assertSame('Zo? is lost', self::decode(self::format($brief, true, 8000))['message']);
    }

    public function testKeepsTheLargestBriefThatFitsAnyLimit(): void
    {
        $exceptions = [];
        foreach ([80, 40, 10] as $frameCount) {
            $exception = self::exception('E', 'm', $frameCount);
            $exception['frames'] = array_fill(0, $frameCount, ['file' => 'a', 'line' => null, 'column' => null, 'function' => null, 'source' => null]);
            $exceptions[] = $exception;
        }
        $brief = self::brief($exceptions);
        $larger = self::format($brief, false, 20000);

        for ($limit = \strlen($larger); $limit >= 700; --$limit) {
            $output = self::format($brief, false, $limit);

            self::assertLessThanOrEqual($limit, \strlen($output));
            if (\strlen($larger) <= $limit) {
                self::assertSame($larger, $output);
            }
            $larger = $output;
        }
    }

    public function testCutsManyFramesInTime(): void
    {
        $quarter = self::brief([self::exception('PaymentError', 'Declined', 500)]);
        $whole = self::brief([self::exception('PaymentError', 'Declined', 2000)]);

        $attempts = 0;
        do {
            $startedAt = hrtime(true);
            self::format($quarter, true, IssueBriefFormatter::MIN_BYTES);
            $quarterEndedAt = hrtime(true);
            self::format($whole, true, IssueBriefFormatter::MIN_BYTES);
            $growth = (hrtime(true) - $quarterEndedAt) / ($quarterEndedAt - $startedAt);
        } while ($growth >= 8.0 && ++$attempts < 3);

        self::assertLessThan(8.0, $growth, 'Four times the frames must not take eight times longer.');
    }

    public function testRejectsALimitThatNoBriefFits(): void
    {
        $this->expectException(\LogicException::class);

        self::format(self::brief([]), true, 10);
    }

    /**
     * @param Brief $brief
     */
    private static function format(array $brief, bool $asJson, int $maxBytes): string
    {
        return (new IssueBriefFormatter(new Scrubber()))->format($brief, $asJson, $maxBytes);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }

    /**
     * @return ExceptionBrief
     */
    private static function exception(string $type, string $message, int $frameCount): array
    {
        $frames = [];
        for ($index = 0; $index < $frameCount; ++$index) {
            $frames[] = [
                'file' => \sprintf('src/File%d.php', $index),
                'line' => 42,
                'column' => null,
                'function' => 'call'.$index,
                'source' => ['before' => ['before();'], 'line' => 'fail();', 'after' => ['after();']],
            ];
        }

        return ['type' => $type, 'message' => $message, 'inAppOnly' => true, 'frames' => $frames, 'framesLeftOut' => 0];
    }

    /**
     * @param list<ExceptionBrief> $exceptions
     *
     * @return Brief
     */
    private static function brief(array $exceptions): array
    {
        return [
            'id' => 7,
            'project' => 'shop',
            'title' => 'PaymentError: Declined',
            'culprit' => 'pay',
            'level' => 'error',
            'status' => 'unresolved',
            'events' => 5,
            'storedEvents' => 2,
            'firstSeen' => '2026-10-01T10:00:00+00:00',
            'lastSeen' => '2026-10-02T10:00:00+00:00',
            'releases' => ['shop@2', 'shop@1'],
            'environments' => ['production'],
            'event' => ['id' => '9ec79c33ec9942ab8353589fcb2e04dc', 'occurredAt' => '2026-10-02T10:00:00+00:00', 'platform' => 'php', 'release' => 'shop@2', 'environment' => null],
            'message' => 'Payment log',
            'exceptions' => $exceptions,
            'notPrinted' => ['user'],
            'tags' => [['key' => 'browser', 'values' => [['value' => 'firefox', 'count' => 2]]]],
            'cut' => [],
        ];
    }
}
