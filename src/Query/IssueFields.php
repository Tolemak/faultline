<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Issue;

/**
 * The fields of an issue that the digest and the brief print under the same names.
 */
final class IssueFields
{
    /**
     * @return array{title: string, culprit: ?string, level: string, status: string, events: int}
     */
    public static function of(Issue $issue): array
    {
        return [
            'title' => $issue->getTitle(),
            'culprit' => $issue->getCulprit(),
            'level' => $issue->getLevel()->value,
            'status' => $issue->getStatus()->value,
            'events' => $issue->getEventCount(),
        ];
    }
}
