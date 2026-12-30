<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Notification\ThrottledIssueNotifier;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Sends the alerts that wait in the database. A failure is only logged, so that it does not stop the processing of events.
 */
#[AsEventListener(event: WorkerRunningEvent::class)]
final class WaitingAlerts
{
    private const int INTERVAL_SECONDS = 10;

    private int $checkedAt = 0;

    public function __construct(
        private readonly ThrottledIssueNotifier $notifier,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerRunningEvent $event): void
    {
        $now = $this->clock->now()->getTimestamp();
        $elapsed = $now - $this->checkedAt;
        if ($elapsed >= 0 && $elapsed < self::INTERVAL_SECONDS) {
            return;
        }
        $this->checkedAt = $now;

        try {
            $this->notifier->flush();
        } catch (\Throwable $e) {
            $this->logger->error('Sending the waiting alerts failed: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
