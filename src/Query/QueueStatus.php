<?php

declare(strict_types=1);

namespace App\Query;

final readonly class QueueStatus
{
    public function __construct(
        public int $waiting,
        public ?int $oldestWaitingSeconds,
        public int $delayed,
        public int $failed,
        public ?int $newestFailedSeconds,
    ) {
    }
}
