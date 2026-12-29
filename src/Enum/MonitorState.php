<?php

declare(strict_types=1);

namespace App\Enum;

enum MonitorState: string
{
    case Waiting = 'waiting';
    case Ok = 'ok';
    case Error = 'error';
    case Missed = 'missed';
    case Timeout = 'timeout';
}
