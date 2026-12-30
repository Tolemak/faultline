<?php

declare(strict_types=1);

namespace App\Notification;

use App\Message\RetryNotification;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Empties the queue of retry messages from before the alerts waited in the database.
 */
#[AsMessageHandler]
final readonly class RetryNotificationHandler
{
    public function __invoke(RetryNotification $message): void
    {
    }
}
