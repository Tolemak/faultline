<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Issue;
use App\Repository\IssueRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The database is the queue: an issue with a pending event has an alert waiting. One waiting alert is sent as it is, more are joined into a summary.
 */
#[AsAlias(IssueNotifierInterface::class)]
final readonly class ThrottledIssueNotifier implements IssueNotifierInterface
{
    public const int INTERVAL_SECONDS = 3600;
    public const int LEASE_SECONDS = 60;
    public const int MAX_AGE_SECONDS = 259_200;
    public const int MAX_WAITING = 100;

    public function __construct(
        private TelegramNotifier $inner,
        private IssueRepository $issues,
        private ClockInterface $clock,
        private TelegramBackoff $backoff,
        private LoggerInterface $logger,
    ) {
    }

    public function notify(Issue $issue, IssueChange $change): void
    {
        $this->flush();
    }

    /**
     * Sends what is due: a new change, an alert held by the hourly limit, or one that could not be sent before.
     */
    public function flush(): void
    {
        if (!$this->inner->isEnabled() || $this->backoff->isActive()) {
            return;
        }

        $now = $this->clock->now();
        $notSince = $now->modify(\sprintf('-%d seconds', self::INTERVAL_SECONDS));
        $lease = $now->modify(\sprintf('+%d seconds', self::LEASE_SECONDS));
        $dropped = $this->issues->dropWaitingAlerts($now->modify(\sprintf('-%d seconds', self::MAX_AGE_SECONDS)), self::MAX_WAITING, $now, $notSince);
        if ($dropped > 0) {
            $this->logger->warning('Dropped {count} alerts that were too old or over the limit of waiting ones.', ['count' => $dropped]);
        }

        [$issues, $possibleRepeat] = $this->claim($now, $notSince, $lease);
        if ([] === $issues) {
            return;
        }

        $this->settle($issues, $this->inner->send($issues, $possibleRepeat), $now, $lease);
    }

    /**
     * An alert whose send left no result is repeated once. When the repeat leaves none either, it is given up.
     *
     * @return array{list<Issue>, bool} the claimed issues and whether any of their alerts may have arrived already
     */
    private function claim(\DateTimeImmutable $now, \DateTimeImmutable $notSince, \DateTimeImmutable $lease): array
    {
        $claimed = [];
        $possibleRepeat = false;

        foreach ($this->issues->findWaitingAlerts($now, $notSince) as $issue) {
            $unconfirmed = $this->issues->claimAlert($issue, $now, $notSince, $lease);
            if (null === $unconfirmed) {
                continue;
            }

            if ($unconfirmed > 1) {
                $this->logger->warning('Gave up the alert of issue {issue}: two sends left no result.', ['issue' => $issue->getId()]);
                $this->issues->confirmAlert($issue, $now, $lease);

                continue;
            }

            $claimed[] = $issue;
            $possibleRepeat = $possibleRepeat || 1 === $unconfirmed;
        }

        return [$claimed, $possibleRepeat];
    }

    /**
     * @param list<Issue> $issues
     */
    private function settle(array $issues, SendResult $result, \DateTimeImmutable $claimedAt, \DateTimeImmutable $lease): void
    {
        foreach ($issues as $issue) {
            match ($result->status) {
                SendStatus::Sent => $this->issues->confirmAlert($issue, $claimedAt, $lease),
                SendStatus::Failed => $this->issues->releaseAlert($issue, $lease, false),
                SendStatus::Unknown => $this->issues->releaseAlert($issue, $lease, true),
            };
        }

        if (SendStatus::Sent === $result->status) {
            $this->backoff->reset();
        } else {
            $this->backoff->start($result->retryAfter);
        }
    }
}
