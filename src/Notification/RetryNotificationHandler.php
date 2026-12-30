<?php

declare(strict_types=1);

namespace App\Notification;

use App\Message\RetryNotification;
use App\Repository\IssueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RetryNotificationHandler
{
    public function __construct(
        private ThrottledIssueNotifier $notifier,
        private IssueRepository $issues,
    ) {
    }

    /**
     * Another pending event has its own message. The claim checks the event again, in case it changes after this check.
     */
    public function __invoke(RetryNotification $message): void
    {
        $issue = $this->issues->find($message->issueId);

        if (null === $issue || ($message->eventId ?? null) !== $issue->getPendingEventId()) {
            return;
        }

        if (!$this->notifier->deliver($issue, $message->change)) {
            throw new \RuntimeException(\sprintf('Notification for issue %d was not delivered.', $message->issueId));
        }
    }
}
