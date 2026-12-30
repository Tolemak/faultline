<?php

declare(strict_types=1);

namespace App\Monitor;

interface Schedule
{
    public function nextAfter(\DateTimeImmutable $moment): \DateTimeImmutable;

    public function describe(): string;

    /**
     * @return array<string, string|int>
     */
    public function toArray(): array;
}
