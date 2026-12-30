<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Enum\CheckInStatus;

final readonly class CheckIn
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $environment,
        public CheckInStatus $status,
        public ?string $release = null,
        public ?MonitorConfig $config = null,
    ) {
    }
}
