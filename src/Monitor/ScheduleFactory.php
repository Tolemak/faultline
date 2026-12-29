<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Enum\IntervalUnit;

final class ScheduleFactory
{
    /**
     * @param array<mixed> $schedule
     */
    public static function create(array $schedule): Schedule
    {
        return match ($schedule['type'] ?? null) {
            CrontabSchedule::TYPE => self::crontab($schedule['value'] ?? null, $schedule['timezone'] ?? 'UTC'),
            IntervalSchedule::TYPE => self::interval($schedule['value'] ?? null, $schedule['unit'] ?? null),
            default => throw new \InvalidArgumentException('The schedule type must be crontab or interval.'),
        };
    }

    private static function crontab(mixed $expression, mixed $timezone): CrontabSchedule
    {
        if (!\is_string($expression) || !\is_string($timezone)) {
            throw new \InvalidArgumentException('A crontab schedule needs an expression and a time zone name.');
        }

        return new CrontabSchedule(trim($expression), $timezone);
    }

    private static function interval(mixed $value, mixed $unit): IntervalSchedule
    {
        $unit = \is_string($unit) ? IntervalUnit::tryFrom($unit) : null;
        if (!\is_int($value) || null === $unit) {
            throw new \InvalidArgumentException('An interval schedule needs a whole number and a unit from minute to year.');
        }

        return new IntervalSchedule($value, $unit);
    }
}
