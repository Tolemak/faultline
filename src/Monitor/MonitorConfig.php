<?php

declare(strict_types=1);

namespace App\Monitor;

final readonly class MonitorConfig
{
    public const int DEFAULT_MARGIN_MINUTES = 1;
    public const int DEFAULT_MAX_RUNTIME_MINUTES = 30;
    public const int MAX_MINUTES = 40_320;

    public function __construct(
        public Schedule $schedule,
        public int $marginMinutes = self::DEFAULT_MARGIN_MINUTES,
        public int $maxRuntimeMinutes = self::DEFAULT_MAX_RUNTIME_MINUTES,
    ) {
        if (min($marginMinutes, $maxRuntimeMinutes) < 1 || max($marginMinutes, $maxRuntimeMinutes) > self::MAX_MINUTES) {
            throw new \InvalidArgumentException(\sprintf('The margin and the maximum run time must be between 1 and %d minutes.', self::MAX_MINUTES));
        }
    }
}
