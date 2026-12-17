<?php

declare(strict_types=1);

namespace App\Message;

use App\Notification\IssueChange;

final readonly class RetryNotification
{
    public function __construct(
        public int $issueId,
        public IssueChange $change,
    ) {
    }
}
