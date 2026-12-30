<?php

declare(strict_types=1);

namespace App\Command;

use App\Messenger\WorkerHeartbeat;
use App\Notification\TelegramNotifier;
use App\Query\PipelineQuery;
use App\Repository\ProjectRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @phpstan-type ProjectRow array{slug: string, lastEvent: ?string, silentSeconds: ?int}
 * @phpstan-type Status array{
 *     ok: bool,
 *     reasons: list<string>,
 *     checkedAt: string,
 *     queue: array{waiting: int, oldestWaitingSeconds: ?int, delayed: int},
 *     failed: array{count: int, newestSeconds: ?int},
 *     worker: array{pinged: bool, lastPing: ?string},
 *     telegram: bool,
 *     lastPurge: null,
 *     databaseBytes: int,
 *     projects: list<ProjectRow>
 * }
 */
#[AsCommand(name: 'faultline:pipeline:status', description: 'Show queue, worker and storage state (numbers and times only) and fail when something needs a look')]
final class PipelineStatusCommand extends Command
{
    public function __construct(
        private readonly PipelineQuery $pipeline,
        private readonly ProjectRepository $projects,
        private readonly WorkerHeartbeat $heartbeat,
        private readonly TelegramNotifier $telegram,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('max-wait', null, InputOption::VALUE_REQUIRED, 'Minutes the oldest message may wait', '10')
            ->addOption('expect', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Fail when a project was silent for longer, as <slug>:<hours>')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = $input->getOption('format');
        if ('text' !== $format && 'json' !== $format) {
            return self::invalid($io, 'Format must be text or json.');
        }

        $maxWait = filter_var($input->getOption('max-wait'), \FILTER_VALIDATE_INT);
        if (false === $maxWait || $maxWait < 1 || $maxWait > 99999) {
            return self::invalid($io, 'Max wait must be between 1 and 99999 minutes.');
        }

        $expectations = self::parseExpectations($input->getOption('expect'));
        if (null === $expectations) {
            return self::invalid($io, 'Invalid --expect, use <slug>:<hours> with at least 1 hour.');
        }

        $now = $this->clock->now();
        $projects = $this->projectRows($now);
        if ([] !== array_diff(array_column($expectations, 'slug'), array_column($projects, 'slug'))) {
            return self::invalid($io, 'Unknown project in --expect.');
        }

        $status = $this->status($now, $projects, $maxWait, $expectations);

        if ('json' === $format) {
            $output->writeln(json_encode($status, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            self::printText($io, $status);
        }

        return $status['ok'] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param list<ProjectRow>                      $projects
     * @param list<array{slug: string, hours: int}> $expectations
     *
     * @return Status
     */
    private function status(\DateTimeImmutable $now, array $projects, int $maxWait, array $expectations): array
    {
        $queue = $this->pipeline->queue($now);
        $lastPing = $this->heartbeat->lastPingAt();
        $pinged = $this->heartbeat->isFreshPing($lastPing);

        $reasons = [];
        if (null !== $queue->oldestWaitingSeconds && $queue->oldestWaitingSeconds > $maxWait * 60) {
            $reasons[] = \sprintf('The oldest waiting message is %s old, the limit is %d min.', self::duration($queue->oldestWaitingSeconds), $maxWait);
        }
        if ($queue->failed > 0) {
            $reasons[] = \sprintf('Messages in the failed queue: %d.', $queue->failed);
        }
        if (!$pinged) {
            $reasons[] = 'The worker heartbeat is missing or stale.';
        }

        $silences = array_column($projects, 'silentSeconds', 'slug');
        foreach ($expectations as ['slug' => $slug, 'hours' => $hours]) {
            $silence = $silences[$slug] ?? null;
            if (null === $silence) {
                $reasons[] = \sprintf('Project %s has no stored events, expected one within %d h.', $slug, $hours);
            } elseif ($silence > $hours * 3600) {
                $reasons[] = \sprintf('Project %s has been silent for %s, expected an event within %d h.', $slug, self::duration($silence), $hours);
            }
        }

        return [
            'ok' => [] === $reasons,
            'reasons' => $reasons,
            'checkedAt' => $now->format(\DATE_ATOM),
            'queue' => ['waiting' => $queue->waiting, 'oldestWaitingSeconds' => $queue->oldestWaitingSeconds, 'delayed' => $queue->delayed],
            'failed' => ['count' => $queue->failed, 'newestSeconds' => $queue->newestFailedSeconds],
            'worker' => ['pinged' => $pinged, 'lastPing' => $lastPing?->format(\DATE_ATOM)],
            'telegram' => $this->telegram->isEnabled(),
            'lastPurge' => null,
            'databaseBytes' => $this->pipeline->databaseBytes(),
            'projects' => $projects,
        ];
    }

    /**
     * @return list<ProjectRow>
     */
    private function projectRows(\DateTimeImmutable $now): array
    {
        $lastEvents = $this->pipeline->lastEvents($now->getTimezone());

        $rows = [];
        foreach ($this->projects->findAllOrdered() as $project) {
            $lastEvent = $lastEvents[$project->getId() ?? 0] ?? null;
            $rows[] = [
                'slug' => $project->getSlug(),
                'lastEvent' => $lastEvent?->format(\DATE_ATOM),
                'silentSeconds' => null === $lastEvent ? null : max(0, $now->getTimestamp() - $lastEvent->getTimestamp()),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{slug: string, hours: int}>|null
     */
    private static function parseExpectations(mixed $values): ?array
    {
        $expectations = [];
        foreach (\is_array($values) ? $values : [] as $value) {
            if (!\is_string($value) || 1 !== preg_match('/^([^:]+):(\d{1,5})$/D', $value, $matches) || (int) $matches[2] < 1) {
                return null;
            }

            $expectations[] = ['slug' => $matches[1], 'hours' => (int) $matches[2]];
        }

        return $expectations;
    }

    /**
     * @param Status $status
     */
    private static function printText(SymfonyStyle $io, array $status): void
    {
        $io->table(['Check', 'State'], [
            ['Waiting messages', (string) $status['queue']['waiting']],
            ['Oldest waiting', self::age($status['queue']['oldestWaitingSeconds'])],
            ['Planned for later', (string) $status['queue']['delayed']],
            ['Failed messages', (string) $status['failed']['count']],
            ['Newest failed', self::age($status['failed']['newestSeconds'])],
            ['Worker', $status['worker']['pinged'] ? 'pinged' : 'not pinging'],
            ['Last worker ping', $status['worker']['lastPing'] ?? '-'],
            ['Telegram', $status['telegram'] ? 'set up' : 'not set up'],
            ['Last purge', 'not recorded'],
            ['Database size', Helper::formatMemory($status['databaseBytes'])],
        ]);

        $io->table(['Project', 'Last event received', 'Silent for'], array_map(static fn (array $row): array => [
            $row['slug'],
            $row['lastEvent'] ?? '-',
            self::age($row['silentSeconds']),
        ], $status['projects']));

        foreach ($status['ok'] ? ['All is well.'] : $status['reasons'] as $line) {
            $io->writeln($line);
        }
    }

    private static function invalid(SymfonyStyle $io, string $message): int
    {
        $io->getErrorStyle()->error($message);

        return Command::INVALID;
    }

    private static function age(?int $seconds): string
    {
        return null === $seconds ? '-' : self::duration($seconds);
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds >= 86400 => \sprintf('%d d %d h', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600)),
            $seconds >= 3600 => \sprintf('%d h %d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
            $seconds >= 60 => \sprintf('%d min %d s', intdiv($seconds, 60), $seconds % 60),
            default => \sprintf('%d s', $seconds),
        };
    }
}
