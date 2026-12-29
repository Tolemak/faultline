<?php

declare(strict_types=1);

namespace App\Enum;

enum IssueAction: string
{
    case Resolve = 'resolve';
    case ResolveInNextRelease = 'resolve_next_release';
    case Ignore = 'ignore';
    case Reopen = 'reopen';
}
