<?php

declare(strict_types=1);

namespace App\Monitor;

use Cron\CronExpression;

/**
 * Follows cron daemons at a clock change. A job with a fixed time is not expected at a time that the change skips
 * and is expected once at a time that repeats. A job with `*` in the minute or hour field follows real time.
 */
final readonly class CrontabSchedule implements Schedule
{
    public const string TYPE = 'crontab';
    public const int EARLY_SECONDS = 10;

    private const int MAX_LENGTH = 100;

    public function __construct(
        public string $expression,
        public string $timezone,
    ) {
        if (\strlen($expression) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('The crontab expression is too long.');
        }

        try {
            $this->nextAfter(new \DateTimeImmutable('2024-01-01'));
        } catch (\DateInvalidTimeZoneException|\ValueError $e) {
            throw new \InvalidArgumentException('The time zone is unknown.', previous: $e);
        } catch (\RuntimeException $e) {
            throw new \InvalidArgumentException('The crontab expression never matches.', previous: $e);
        }
    }

    public function nextAfter(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        $timezone = new \DateTimeZone($this->timezone);
        $cron = new CronExpression($this->expression);
        $next = $moment->setTimestamp($moment->getTimestamp() + self::EARLY_SECONDS)->setTimezone($timezone);

        do {
            $next = \DateTimeImmutable::createFromInterface($cron->getNextRunDate($next, timeZone: $this->timezone));
        } while (self::isShifted($cron, $next) || (self::hasFixedTime($cron) && self::isRepeated($next, $timezone)));

        return $next->setTimezone($moment->getTimezone());
    }

    public function describe(): string
    {
        return $this->expression.' '.$this->timezone;
    }

    public function toArray(): array
    {
        return ['type' => self::TYPE, 'value' => $this->expression, 'timezone' => $this->timezone];
    }

    private static function hasFixedTime(CronExpression $cron): bool
    {
        return !str_starts_with((string) $cron->getExpression(CronExpression::MINUTE), '*')
            && !str_starts_with((string) $cron->getExpression(CronExpression::HOUR), '*');
    }

    private static function isShifted(CronExpression $cron, \DateTimeImmutable $moment): bool
    {
        return !$cron->isDue(new \DateTimeImmutable($moment->format('Y-m-d H:i'), new \DateTimeZone('UTC')), 'UTC');
    }

    private static function isRepeated(\DateTimeImmutable $moment, \DateTimeZone $timezone): bool
    {
        $timestamp = $moment->getTimestamp();
        $offset = null;
        foreach ($timezone->getTransitions($timestamp - 86_400, $timestamp) ?: [] as $transition) {
            if (null !== $offset && $timestamp - $transition['ts'] < $offset - $transition['offset']) {
                return true;
            }
            $offset = $transition['offset'];
        }

        return false;
    }
}
