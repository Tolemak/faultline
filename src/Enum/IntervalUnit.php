<?php

declare(strict_types=1);

namespace App\Enum;

enum IntervalUnit: string
{
    case Minute = 'minute';
    case Hour = 'hour';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    public function perYear(): int
    {
        return match ($this) {
            self::Minute => 525_600,
            self::Hour => 8_760,
            self::Day => 365,
            self::Week => 52,
            self::Month => 12,
            self::Year => 1,
        };
    }
}
