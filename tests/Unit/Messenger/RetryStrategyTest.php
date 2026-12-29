<?php

declare(strict_types=1);

namespace App\Tests\Unit\Messenger;

use App\Message\ProcessEvent;
use App\Message\RetryNotification;
use App\Messenger\RetryStrategy;
use App\Notification\IssueChange;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class RetryStrategyTest extends TestCase
{
    public function testRetriesNotificationsForHours(): void
    {
        $strategy = new RetryStrategy();
        $total = 0;
        $previous = 0;

        for ($retry = 0; $strategy->isRetryable($envelope = $this->retried(new RetryNotification(1, IssueChange::New), $retry)); ++$retry) {
            $delay = $strategy->getWaitingTime($envelope);
            self::assertGreaterThanOrEqual($previous * 0.8, $delay);
            $previous = $delay;
            $total += $delay;
            self::assertLessThan(20, $retry);
        }

        self::assertGreaterThan(12 * 3_600_000, $total);
    }

    public function testKeepsShortRetriesForEvents(): void
    {
        $strategy = new RetryStrategy();
        $message = new ProcessEvent(1, 'a', '{}', new \DateTimeImmutable());

        self::assertTrue($strategy->isRetryable($this->retried($message, 2)));
        self::assertFalse($strategy->isRetryable($this->retried($message, 3)));
        self::assertLessThan(5_000, $strategy->getWaitingTime($this->retried($message, 2)));
    }

    private function retried(object $message, int $count): Envelope
    {
        return new Envelope($message, [new RedeliveryStamp($count)]);
    }
}
