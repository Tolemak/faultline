<?php

declare(strict_types=1);

namespace App\Tests\Unit\Monitor;

use App\Monitor\CrontabSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CrontabScheduleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function occurrences(): iterable
    {
        yield 'UTC' => ['0 3 * * *', 'UTC', '2026-03-10 12:00', ['2026-03-11 03:00', '2026-03-12 03:00']];
        yield 'local time zone' => ['0 3 * * *', 'Europe/Warsaw', '2026-01-10 12:00', ['2026-01-11 02:00', '2026-01-12 02:00']];
        yield 'local hour stays the same when the clock changes' => ['0 6 * * *', 'Europe/Warsaw', '2026-03-28 00:00', ['2026-03-28 05:00', '2026-03-29 04:00', '2026-03-30 04:00']];
        yield 'fixed time skipped in spring' => ['30 2 * * *', 'Europe/Warsaw', '2026-03-28 00:00', ['2026-03-28 01:30', '2026-03-30 00:30']];
        yield 'midnight skipped in spring' => ['0 0 * * *', 'America/Sao_Paulo', '2018-11-03 00:00', ['2018-11-03 03:00', '2018-11-05 02:00']];
        yield 'every hour in spring' => ['0 * * * *', 'Europe/Warsaw', '2026-03-28 23:30', ['2026-03-29 00:00', '2026-03-29 01:00', '2026-03-29 02:00']];
        yield 'fixed time repeated in autumn' => ['30 2 * * *', 'Europe/Warsaw', '2026-10-24 12:00', ['2026-10-25 00:30', '2026-10-26 01:30']];
        yield 'fixed time repeated in New York' => ['30 1 * * *', 'America/New_York', '2026-11-01 00:00', ['2026-11-01 05:30', '2026-11-02 06:30']];
        yield 'every hour in autumn' => ['0 * * * *', 'Europe/Warsaw', '2026-10-24 23:30', ['2026-10-25 00:00', '2026-10-25 01:00', '2026-10-25 02:00']];
        yield 'every half an hour in autumn' => ['*/30 * * * *', 'Europe/Warsaw', '2026-10-25 00:10', ['2026-10-25 00:30', '2026-10-25 01:00', '2026-10-25 01:30', '2026-10-25 02:00']];
        yield 'a few seconds before the repeated hour' => ['*/30 * * * *', 'Europe/Warsaw', '2026-10-25 00:59:55', ['2026-10-25 01:30', '2026-10-25 02:00']];
        yield 'nickname' => ['@daily', 'UTC', '2026-03-10 12:00', ['2026-03-11 00:00']];
        yield 'leap day' => ['0 0 29 2 *', 'UTC', '2026-03-10 12:00', ['2028-02-29 00:00']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('occurrences')]
    public function testFollowsLocalTime(string $expression, string $timezone, string $from, array $expected): void
    {
        $schedule = new CrontabSchedule($expression, $timezone);
        $moment = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));

        $occurrences = [];
        foreach ($expected as $ignored) {
            $moment = $schedule->nextAfter($moment);
            $occurrences[] = $moment->format('Y-m-d H:i');
        }

        self::assertSame($expected, $occurrences);
        self::assertSame('UTC', $moment->getTimezone()->getName());
    }

    #[TestWith(['2026-03-10 02:59:49', '2026-03-10 03:00:00'])]
    #[TestWith(['2026-03-10 02:59:50', '2026-03-11 03:00:00'])]
    #[TestWith(['2026-03-10 03:00:00', '2026-03-11 03:00:00'])]
    public function testAClockSlightlyAheadStillCountsAsTheComingRun(string $from, string $expected): void
    {
        $schedule = new CrontabSchedule('0 3 * * *', 'UTC');

        self::assertEquals(new \DateTimeImmutable($expected), $schedule->nextAfter(new \DateTimeImmutable($from)));
    }

    #[TestWith(['* * * * * *', 'UTC'])]
    #[TestWith(['61 * * * *', 'UTC'])]
    #[TestWith(['every day', 'UTC'])]
    #[TestWith(['@reboot', 'UTC'])]
    #[TestWith(['', 'UTC'])]
    #[TestWith(['0 0 30 2 *', 'UTC'])]
    #[TestWith(['0 3 * * *', 'Europe/Atlantis'])]
    #[TestWith(['0 3 * * *', ''])]
    #[TestWith(['0 3 * * *', "UTC\0"])]
    public function testRefusesInvalidSchedules(string $expression, string $timezone): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CrontabSchedule($expression, $timezone);
    }

    public function testRefusesALongExpression(): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('The crontab expression is too long.'));

        new CrontabSchedule(implode(',', range(0, 59)).' * * * *', 'UTC');
    }
}
