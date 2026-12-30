<?php

declare(strict_types=1);

namespace App\Message;

use App\Notification\IssueChange;

/**
 * Messages queued before the event id was added are read with $eventId uninitialized, so read it with "?? null".
 */
final readonly class RetryNotification
{
    public function __construct(
        public int $issueId,
        public IssueChange $change,
        public ?string $eventId = null,
    ) {
    }
}
