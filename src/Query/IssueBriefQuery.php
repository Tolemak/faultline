<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Event;
use App\Entity\Issue;
use App\Repository\IssueRepository;
use Doctrine\DBAL\Connection;

/**
 * @phpstan-type Source array{before: list<string>, line: string, after: list<string>}
 * @phpstan-type Frame array{file: string, line: ?int, column: ?int, function: ?string, source: ?Source}
 * @phpstan-type ExceptionBrief array{type: ?string, message: ?string, inAppOnly: bool, frames: list<Frame>, framesLeftOut: int}
 * @phpstan-type EventBrief array{id: string, occurredAt: string, platform: string, release: ?string, environment: ?string}
 * @phpstan-type Tag array{key: string, values: list<array{value: string, count: int}>}
 * @phpstan-type Brief array{id: int, project: string, title: string, culprit: ?string, level: string, status: string, events: int, storedEvents: int, firstSeen: string, lastSeen: string, releases: list<string>, environments: list<string>, event: ?EventBrief, message: ?string, exceptions: list<ExceptionBrief>, notPrinted: list<string>, tags: list<Tag>, cut: array<string, int>}
 */
final readonly class IssueBriefQuery
{
    private const int SEEN_VALUES = 10;
    private const int TAG_VALUES = 3;

    public function __construct(
        private IssueRepository $issues,
        private EventQuery $events,
        private Connection $connection,
    ) {
    }

    /**
     * Returns the texts as stored; IssueBriefFormatter masks all of them before they are printed.
     *
     * @return Brief|null
     */
    public function find(int $id): ?array
    {
        $issue = $this->issues->find($id);
        if (null === $issue) {
            return null;
        }

        $event = $this->events->nth($issue, 0);
        [$releases, $olderReleases] = $this->seenValues($issue, 'release');
        [$environments, $olderEnvironments] = $this->seenValues($issue, 'environment');
        $lastRelease = $issue->getLastRelease();
        if ([] === $releases && null !== $lastRelease) {
            $releases = [$lastRelease];
        }

        return [
            'id' => $id,
            'project' => $issue->getProject()->getSlug(),
            'title' => $issue->getTitle(),
            'culprit' => $issue->getCulprit(),
            'level' => $issue->getLevel()->value,
            'status' => $issue->getStatus()->value,
            'events' => $issue->getEventCount(),
            'storedEvents' => $this->events->count($issue),
            'firstSeen' => $issue->getFirstSeen()->format(\DATE_ATOM),
            'lastSeen' => $issue->getLastSeen()->format(\DATE_ATOM),
            'releases' => $releases,
            'environments' => $environments,
            'event' => null === $event ? null : [
                'id' => $event->getEventId(),
                'occurredAt' => $event->getOccurredAt()->format(\DATE_ATOM),
                'platform' => $event->getPlatform(),
                'release' => $event->getRelease(),
                'environment' => $event->getEnvironment(),
            ],
            'message' => $event?->getMessage(),
            'exceptions' => null === $event ? [] : array_map(self::exception(...), array_reverse($event->getException())),
            'notPrinted' => null === $event ? [] : self::notPrinted($event),
            'tags' => $this->tags($issue),
            'cut' => ['older releases' => $olderReleases, 'older environments' => $olderEnvironments],
        ];
    }

    /**
     * @param 'environment'|'release' $column
     *
     * @return array{list<string>, int}
     */
    private function seenValues(Issue $issue, string $column): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT e.%1$s AS seen, COUNT(*) OVER () AS total FROM event e WHERE e.issue_id = :issue AND e.%1$s IS NOT NULL GROUP BY e.%1$s ORDER BY MAX(e.received_at) DESC, e.%1$s LIMIT %2$d', $column, self::SEEN_VALUES),
            ['issue' => $issue->getId()],
        );

        return [
            array_map(static fn (array $row): string => (string) $row['seen'], $rows),
            (int) ($rows[0]['total'] ?? 0) - \count($rows),
        ];
    }

    /**
     * Shows every frame when the SDK marked none as in-app, like the issue page does.
     *
     * @param array<string, mixed> $exception
     *
     * @return ExceptionBrief
     */
    private static function exception(array $exception): array
    {
        /** @var list<array<string, mixed>> $stored */
        $stored = $exception['frames'] ?? [];
        $frames = array_reverse($stored);
        $inApp = array_values(array_filter($frames, static fn (array $frame): bool => true === ($frame['in_app'] ?? null)));
        $shown = [] === $inApp ? $frames : $inApp;

        return [
            'type' => self::text($exception['type'] ?? null),
            'message' => self::text($exception['value'] ?? null),
            'inAppOnly' => [] !== $inApp,
            'frames' => array_map(self::frame(...), $shown),
            'framesLeftOut' => \count($frames) - \count($shown),
        ];
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return Frame
     */
    private static function frame(array $frame): array
    {
        $line = $frame['lineno'] ?? null;
        $column = $frame['colno'] ?? null;
        $code = self::text($frame['context_line'] ?? null);

        return [
            'file' => self::text($frame['filename'] ?? $frame['abs_path'] ?? $frame['module'] ?? null) ?? '?',
            'line' => \is_int($line) ? $line : null,
            'column' => \is_int($column) ? $column : null,
            'function' => self::text($frame['function'] ?? null),
            'source' => null === $code ? null : [
                'before' => self::lines($frame['pre_context'] ?? null),
                'line' => $code,
                'after' => self::lines($frame['post_context'] ?? null),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function lines(mixed $lines): array
    {
        return \is_array($lines) ? array_map(static fn (mixed $line): string => self::text($line) ?? '', array_values($lines)) : [];
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    /**
     * @return list<Tag>
     */
    private function tags(Issue $issue): array
    {
        $tags = [];
        foreach ($this->events->tagBreakdown($issue) as $key => $values) {
            $tags[] = [
                'key' => (string) $key,
                'values' => array_map(
                    static fn (array $item): array => ['value' => $item['value'], 'count' => $item['count']],
                    \array_slice($values, 0, self::TAG_VALUES),
                ),
            ];
        }

        return $tags;
    }

    /**
     * @return list<string>
     */
    private static function notPrinted(Event $event): array
    {
        $request = $event->getRequest() ?? [];
        $headers = $request['headers'] ?? [];
        unset($request['headers']);

        return array_keys(array_filter([
            'local variables' => self::hasVariables($event),
            'request' => [] !== $request,
            'headers' => [] !== $headers,
            'user' => [] !== ($event->getUser() ?? []),
            'extra' => [] !== $event->getExtra(),
            'contexts' => [] !== $event->getContexts(),
            'breadcrumbs' => [] !== $event->getBreadcrumbs(),
        ]));
    }

    private static function hasVariables(Event $event): bool
    {
        foreach ($event->getException() as $exception) {
            /** @var list<array<string, mixed>> $frames */
            $frames = $exception['frames'] ?? [];
            foreach ($frames as $frame) {
                if ([] !== ($frame['vars'] ?? [])) {
                    return true;
                }
            }
        }

        return false;
    }
}
