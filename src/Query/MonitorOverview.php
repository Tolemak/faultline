<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Issue;
use App\Entity\Monitor;

final readonly class MonitorOverview
{
    public function __construct(
        public Monitor $monitor,
        public ?Issue $issue,
    ) {
    }
}
