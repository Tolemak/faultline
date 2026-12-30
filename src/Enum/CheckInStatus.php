<?php

declare(strict_types=1);

namespace App\Enum;

enum CheckInStatus: string
{
    case InProgress = 'in_progress';
    case Ok = 'ok';
    case Error = 'error';
    case Timeout = 'timeout';
}
