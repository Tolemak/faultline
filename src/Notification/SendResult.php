<?php

declare(strict_types=1);

namespace App\Notification;

final readonly class SendResult
{
    /**
     * @param ?int $retryAfter seconds Telegram asked to wait
     * @param bool $refused    Telegram answered 400, so the same message will not be accepted
     */
    public function __construct(
        public SendStatus $status,
        public ?int $retryAfter = null,
        public bool $refused = false,
    ) {
    }
}
