<?php

declare(strict_types=1);

namespace App\Notification;

enum SendStatus
{
    case Sent;
    case Failed;
    /** The request reached Telegram and no answer came back. */
    case Unknown;
}
