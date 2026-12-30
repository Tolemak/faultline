<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Message\CheckMonitors;
use App\Repository\MonitorWatchRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener(event: WorkerRunningEvent::class)]
final class MonitorTicker
{
    public const int ATTEMPT_SECONDS = 10;

    private ?int $lastAttempt = null;

    public function __construct(
        private readonly MonitorWatchRepository $watch,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(WorkerRunningEvent $event): void
    {
        $now = $this->clock->now();
        if (null !== $this->lastAttempt && $now->getTimestamp() - $this->lastAttempt < self::ATTEMPT_SECONDS) {
            return;
        }
        $this->lastAttempt = $now->getTimestamp();

        if ($this->watch->claimTick($now)) {
            $this->bus->dispatch(new CheckMonitors($now));
        }
    }
}
