<?php

declare(strict_types=1);

namespace App\Message;

use App\Monitor\CheckIn;

final readonly class ProcessCheckIn
{
    public function __construct(
        public int $projectId,
        public CheckIn $checkIn,
        public \DateTimeImmutable $receivedAt,
    ) {
    }
}
