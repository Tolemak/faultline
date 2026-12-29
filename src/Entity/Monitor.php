<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MonitorState;
use App\Monitor\MonitorConfig;
use App\Monitor\Schedule;
use App\Monitor\ScheduleFactory;
use App\Repository\MonitorRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MonitorRepository::class)]
#[ORM\Table(name: 'monitor')]
#[ORM\UniqueConstraint(name: 'monitor_project_environment_slug', columns: ['project_id', 'environment', 'slug'])]
class Monitor
{
    public const int SLUG_LENGTH = 100;
    public const int ENVIRONMENT_LENGTH = 64;
    public const string DEFAULT_ENVIRONMENT = 'production';
    public const int MAX_PER_PROJECT = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Project $project;

    #[ORM\Column(length: self::SLUG_LENGTH)]
    private string $slug;

    #[ORM\Column(length: self::ENVIRONMENT_LENGTH)]
    private string $environment;

    /**
     * @var array<string, string|int>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $schedule = null;

    #[ORM\Column]
    private int $marginMinutes = MonitorConfig::DEFAULT_MARGIN_MINUTES;

    #[ORM\Column]
    private int $maxRuntimeMinutes = MonitorConfig::DEFAULT_MAX_RUNTIME_MINUTES;

    #[ORM\Column(length: 16, enumType: MonitorState::class)]
    private MonitorState $state = MonitorState::Waiting;

    #[ORM\Column]
    private \DateTimeImmutable $stateSince;

    #[ORM\Column]
    private \DateTimeImmutable $lastCheckInAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextExpectedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $configuredAt = null;

    public function __construct(Project $project, string $slug, string $environment, \DateTimeImmutable $createdAt)
    {
        $this->project = $project;
        $this->slug = $slug;
        $this->environment = $environment;
        $this->stateSince = $createdAt;
        $this->lastCheckInAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function getSchedule(): ?Schedule
    {
        return null === $this->schedule ? null : ScheduleFactory::create($this->schedule);
    }

    public function getMarginMinutes(): int
    {
        return $this->marginMinutes;
    }

    public function getMaxRuntimeMinutes(): int
    {
        return $this->maxRuntimeMinutes;
    }

    public function getState(): MonitorState
    {
        return $this->state;
    }

    public function getStateSince(): \DateTimeImmutable
    {
        return $this->stateSince;
    }

    public function getLastCheckInAt(): \DateTimeImmutable
    {
        return $this->lastCheckInAt;
    }

    public function getNextExpectedAt(): ?\DateTimeImmutable
    {
        return $this->nextExpectedAt;
    }

    public function getFingerprint(): string
    {
        return hash('sha256', \sprintf('monitor:%s:%s', $this->environment, $this->slug));
    }

    public function getLastSuccessAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessAt;
    }

    /**
     * Returns false for a check-in older than the last one, which says nothing about the current state.
     */
    public function checkIn(\DateTimeImmutable $at, ?MonitorConfig $config, \DateTimeImmutable $watchedSince): bool
    {
        $isLatest = $at >= $this->lastCheckInAt;
        $isRescheduled = null !== $config && $this->configure($config, $at);

        if ($isLatest) {
            $this->lastCheckInAt = $at;
        }
        if ($isLatest || $isRescheduled) {
            $this->nextExpectedAt = $this->getSchedule()?->nextAfter(max($this->lastCheckInAt, $watchedSince));
        }

        return $isLatest;
    }

    public function succeed(\DateTimeImmutable $at): void
    {
        $this->lastSuccessAt = max($this->lastSuccessAt ?? $at, $at);
    }

    /**
     * Returns the time of a check-in that has not come within the margin and starts to expect the next one.
     * Check-ins expected while nobody was watching are skipped, because they may have been lost.
     */
    public function takeMissed(\DateTimeImmutable $at, \DateTimeImmutable $watchedSince): ?\DateTimeImmutable
    {
        $this->skipUnwatched($watchedSince);

        $expectedAt = $this->nextExpectedAt;
        $latest = $at->modify(\sprintf('-%d minutes', $this->marginMinutes));
        if (null === $expectedAt || $expectedAt > $latest) {
            return null;
        }

        $this->nextExpectedAt = $this->getSchedule()?->nextAfter($latest);

        return $expectedAt;
    }

    public function changeState(MonitorState $state, \DateTimeImmutable $at): void
    {
        if ($state !== $this->state) {
            $this->state = $state;
            $this->stateSince = $at;
        }
    }

    /**
     * Keeps the newest configuration whatever the order of check-ins. Returns whether the schedule has changed.
     */
    private function configure(MonitorConfig $config, \DateTimeImmutable $at): bool
    {
        if (null !== $this->configuredAt && $at < $this->configuredAt) {
            return false;
        }

        $previous = $this->getSchedule()?->describe();
        $this->schedule = $config->schedule->toArray();
        $this->marginMinutes = $config->marginMinutes;
        $this->maxRuntimeMinutes = $config->maxRuntimeMinutes;
        $this->configuredAt = $at;

        return $config->schedule->describe() !== $previous;
    }

    private function skipUnwatched(\DateTimeImmutable $watchedSince): void
    {
        if (null !== $this->nextExpectedAt && $this->nextExpectedAt < $watchedSince) {
            $this->nextExpectedAt = $this->getSchedule()?->nextAfter($watchedSince);
        }
    }
}
