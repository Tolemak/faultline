<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Issue;
use App\Message\RetryNotification;
use App\Repository\IssueRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsAlias(IssueNotifierInterface::class)]
final readonly class ThrottledIssueNotifier implements IssueNotifierInterface
{
    public const int INTERVAL_SECONDS = 3600;
    public const int RETRY_DELAY_MS = 60_000;

    public function __construct(
        private TelegramNotifier $inner,
        private IssueRepository $issues,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    public function notify(Issue $issue, IssueChange $change): void
    {
        if (!$this->deliver($issue, $change)) {
            $this->bus->dispatch(new RetryNotification((int) $issue->getId(), $change), [new DelayStamp(self::RETRY_DELAY_MS)]);
        }
    }

    /**
     * The claim lets a message redelivered after a crash try again once INTERVAL_SECONDS pass, so redeliver_timeout must be longer.
     * The confirmation makes the same message silent for good when the alert was already sent.
     */
    public function deliver(Issue $issue, IssueChange $change): bool
    {
        if (!$this->inner->isEnabled()) {
            return true;
        }

        $now = $this->clock->now();

        if (!$this->issues->claimNotification($issue, $now, $now->modify(\sprintf('-%d seconds', self::INTERVAL_SECONDS)))) {
            return true;
        }

        $sent = false;

        try {
            $sent = $this->inner->send($issue, $change);
        } finally {
            if ($sent) {
                $this->issues->confirmNotification($issue);
                $issue->markNotified($now);
            } else {
                $this->issues->releaseNotification($issue, $now);
            }
        }

        return $sent;
    }
}
