<?php

declare(strict_types=1);

namespace App\Message;

final readonly class CheckMonitors
{
    public function __construct(public \DateTimeImmutable $at)
    {
    }
}
