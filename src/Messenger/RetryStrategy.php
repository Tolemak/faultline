<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Message\RetryNotification;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * Notifications wait out a Telegram outage (about 19 hours in total). Delayed messages do not block the queue.
 */
final readonly class RetryStrategy implements RetryStrategyInterface
{
    private MultiplierRetryStrategy $events;
    private MultiplierRetryStrategy $notifications;

    public function __construct()
    {
        $this->events = new MultiplierRetryStrategy(maxRetries: 3, delayMilliseconds: 1000, multiplier: 2);
        $this->notifications = new MultiplierRetryStrategy(maxRetries: 8, delayMilliseconds: 300_000, multiplier: 3, maxDelayMilliseconds: 14_400_000);
    }

    public function isRetryable(Envelope $message, ?\Throwable $throwable = null): bool
    {
        return $this->for($message)->isRetryable($message, $throwable);
    }

    public function getWaitingTime(Envelope $message, ?\Throwable $throwable = null): int
    {
        return $this->for($message)->getWaitingTime($message, $throwable);
    }

    private function for(Envelope $message): MultiplierRetryStrategy
    {
        return $message->getMessage() instanceof RetryNotification ? $this->notifications : $this->events;
    }
}
