<?php

declare(strict_types=1);

namespace App\Notification;

final readonly class SendResult
{
    /**
     * @param ?int $retryAfter seconds Telegram asked to wait
     */
    public function __construct(
        public SendStatus $status,
        public ?int $retryAfter = null,
    ) {
    }
}
