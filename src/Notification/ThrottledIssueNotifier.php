<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Issue;
use App\Repository\IssueRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(IssueNotifierInterface::class)]
final readonly class ThrottledIssueNotifier implements IssueNotifierInterface
{
    public const int INTERVAL_SECONDS = 3600;

    public function __construct(
        private TelegramNotifier $inner,
        private IssueRepository $issues,
        private ClockInterface $clock,
    ) {
    }

    public function notify(Issue $issue, IssueChange $change): void
    {
        $now = $this->clock->now();
        $last = $issue->getLastNotifiedAt();

        if (null !== $last && $now->getTimestamp() - $last->getTimestamp() < self::INTERVAL_SECONDS) {
            return;
        }

        if ($this->inner->send($issue, $change)) {
            $this->issues->markNotified($issue, $now);
        }
    }
}
