<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Monitor;

final readonly class MonitorPage
{
    public const int PER_PAGE = 25;

    /**
     * @param list<MonitorOverview> $overviews
     */
    public function __construct(
        public array $overviews,
        public int $total,
        public int $page,
        public int $pages,
    ) {
    }

    public function isFull(): bool
    {
        return $this->total >= Monitor::MAX_PER_PROJECT;
    }
}
