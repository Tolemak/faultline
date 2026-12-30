<?php

declare(strict_types=1);

namespace App\Tests\Unit\Monitor;

use App\Enum\IntervalUnit;
use App\Monitor\IntervalSchedule;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IntervalScheduleTest extends TestCase
{
    #[TestWith([10, IntervalUnit::Minute, '2026-03-28 12:10', 'every 10 minutes'])]
    #[TestWith([2, IntervalUnit::Hour, '2026-03-28 14:00', 'every 2 hours'])]
    #[TestWith([1, IntervalUnit::Day, '2026-03-29 12:00', 'every 1 day'])]
    #[TestWith([1, IntervalUnit::Week, '2026-04-04 12:00', 'every 1 week'])]
    #[TestWith([1, IntervalUnit::Month, '2026-04-28 12:00', 'every 1 month'])]
    #[TestWith([1, IntervalUnit::Year, '2027-03-28 12:00', 'every 1 year'])]
    public function testCountsFromTheLastCheckIn(int $value, IntervalUnit $unit, string $expected, string $description): void
    {
        $schedule = new IntervalSchedule($value, $unit);

        self::assertSame($expected, $schedule->nextAfter(new \DateTimeImmutable('2026-03-28 12:00'))->format('Y-m-d H:i'));
        self::assertSame($description, $schedule->describe());
    }

    public function testADayHas24HoursWhenTheClockChanges(): void
    {
        $from = new \DateTimeImmutable('2026-03-28 12:00', new \DateTimeZone('Europe/Warsaw'));

        $next = (new IntervalSchedule(1, IntervalUnit::Day))->nextAfter($from);

        self::assertSame(86_400, $next->getTimestamp() - $from->getTimestamp());
        self::assertSame('Europe/Warsaw', $next->getTimezone()->getName());
    }

    #[TestWith([0, IntervalUnit::Minute])]
    #[TestWith([-5, IntervalUnit::Hour])]
    #[TestWith([525_601, IntervalUnit::Minute])]
    #[TestWith([2, IntervalUnit::Year])]
    public function testRefusesIntervalsOutOfRange(int $value, IntervalUnit $unit): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new IntervalSchedule($value, $unit);
    }
}
