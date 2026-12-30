<?php

declare(strict_types=1);

namespace App\Messenger;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

#[AsEventListener(event: WorkerRunningEvent::class)]
final class WorkerHeartbeat
{
    private const int MAX_AGE_SECONDS = 90;

    private ?int $lastPing = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/worker-heartbeat')]
        private readonly string $path,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(WorkerRunningEvent $event): void
    {
        $now = $this->clock->now()->getTimestamp();
        if ($now === $this->lastPing) {
            return;
        }

        if (!touch($this->path, $now)) {
            throw new \RuntimeException(\sprintf('Cannot write the worker heartbeat to "%s".', $this->path));
        }

        $this->lastPing = $now;
    }

    public function isFresh(): bool
    {
        return $this->isFreshPing($this->lastPingAt());
    }

    /**
     * Judges a ping already read with lastPingAt(), so a report can show the same ping it judged.
     */
    public function isFreshPing(?\DateTimeImmutable $lastPing): bool
    {
        if (null === $lastPing) {
            return false;
        }

        $age = $this->clock->now()->getTimestamp() - $lastPing->getTimestamp();

        return $age >= 0 && $age <= self::MAX_AGE_SECONDS;
    }

    public function lastPingAt(): ?\DateTimeImmutable
    {
        clearstatcache(true, $this->path);
        $timestamp = is_file($this->path) ? filemtime($this->path) : false;

        return false === $timestamp ? null : $this->clock->now()->setTimestamp($timestamp);
    }
}
