<?php

declare(strict_types=1);

namespace App\Query;

use App\Entity\Event;
use App\Entity\Issue;
use App\Processing\Scrubber;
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
        private Scrubber $scrubber,
    ) {
    }

    /**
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
            'title' => $this->scrubber->scrubString($issue->getTitle()),
            'culprit' => null === $issue->getCulprit() ? null : $this->scrubber->scrubUrl($issue->getCulprit()),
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
            'message' => $this->text($event?->getMessage()),
            'exceptions' => null === $event ? [] : array_map($this->exception(...), array_reverse($event->getException())),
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
    private function exception(array $exception): array
    {
        /** @var list<array<string, mixed>> $stored */
        $stored = $exception['frames'] ?? [];
        $frames = array_reverse($stored);
        $inApp = array_values(array_filter($frames, static fn (array $frame): bool => true === ($frame['in_app'] ?? null)));
        $shown = [] === $inApp ? $frames : $inApp;

        return [
            'type' => $this->text($exception['type'] ?? null),
            'message' => $this->text($exception['value'] ?? null),
            'inAppOnly' => [] !== $inApp,
            'frames' => array_map($this->frame(...), $shown),
            'framesLeftOut' => \count($frames) - \count($shown),
        ];
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return Frame
     */
    private function frame(array $frame): array
    {
        $file = $frame['filename'] ?? $frame['abs_path'] ?? $frame['module'] ?? null;
        $line = $frame['lineno'] ?? null;
        $column = $frame['colno'] ?? null;
        $code = $this->text($frame['context_line'] ?? null);

        return [
            'file' => \is_string($file) ? $this->scrubber->scrubUrl($file) : '?',
            'line' => \is_int($line) ? $line : null,
            'column' => \is_int($column) ? $column : null,
            'function' => $this->text($frame['function'] ?? null),
            'source' => null === $code ? null : [
                'before' => $this->lines($frame['pre_context'] ?? null),
                'line' => $code,
                'after' => $this->lines($frame['post_context'] ?? null),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function lines(mixed $lines): array
    {
        return \is_array($lines) ? array_map(fn (mixed $line): string => $this->text($line) ?? '', array_values($lines)) : [];
    }

    private function text(mixed $value): ?string
    {
        return \is_string($value) ? $this->scrubber->scrubString($value) : null;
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
                    fn (array $item): array => ['value' => $this->scrubber->scrubString($item['value']), 'count' => $item['count']],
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
