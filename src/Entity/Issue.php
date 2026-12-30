<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\IssueStatus;
use App\Enum\Level;
use App\Repository\IssueRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: IssueRepository::class)]
#[ORM\Table(name: 'issue')]
#[ORM\UniqueConstraint(name: 'issue_project_fingerprint', columns: ['project_id', 'fingerprint'])]
#[ORM\Index(name: 'issue_project_status_last_seen', columns: ['project_id', 'status', 'last_seen'])]
#[ORM\Index(name: 'issue_waiting_alert', columns: ['id'], options: ['where' => "((pending_event_id IS NOT NULL) AND ((status)::text = 'unresolved'::text))"])]
class Issue
{
    public const int TITLE_LENGTH = 255;
    public const int CULPRIT_LENGTH = 255;
    public const int CLOCK_TOLERANCE_SECONDS = 300;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Project $project;

    #[ORM\Column(length: 64)]
    private string $fingerprint;

    #[ORM\Column(length: self::TITLE_LENGTH)]
    private string $title;

    #[ORM\Column(length: self::CULPRIT_LENGTH, nullable: true)]
    private ?string $culprit;

    #[ORM\Column(length: 16, enumType: Level::class)]
    private Level $level;

    #[ORM\Column(length: 16, enumType: IssueStatus::class)]
    private IssueStatus $status = IssueStatus::Unresolved;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeen;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeen;

    #[ORM\Column]
    private int $eventCount = 0;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $lastRelease = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastNotifiedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $regressedAt = null;

    #[ORM\Column(options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $firstReceivedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    /**
     * The event that opened or reopened the issue, until its alert is sent.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $pendingEventId;

    /**
     * The lease of the send in progress. A send that stores its result clears it, a new change leaves it running.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $alertClaimedUntil = null;

    /**
     * The event the lease was taken for.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $alertClaimedEvent = null;

    /**
     * Sends of the pending alert that may have reached Telegram without a result.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $alertUnconfirmed = 0;

    /**
     * Set only while the issue is resolved in the next release: the id of the newest ProjectRelease known at that moment, 0 when there was none.
     */
    #[ORM\Column(nullable: true)]
    private ?int $resolvedAfterRelease = null;

    public function __construct(Project $project, string $fingerprint, string $title, ?string $culprit, Level $level, \DateTimeImmutable $seenAt, ?\DateTimeImmutable $receivedAt = null, ?string $eventId = null)
    {
        $this->project = $project;
        $this->fingerprint = $fingerprint;
        $this->title = $title;
        $this->culprit = $culprit;
        $this->level = $level;
        $this->firstSeen = $seenAt;
        $this->lastSeen = $seenAt;
        $this->firstReceivedAt = $receivedAt ?? $seenAt;
        $this->pendingEventId = $eventId;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getCulprit(): ?string
    {
        return $this->culprit;
    }

    public function getLevel(): Level
    {
        return $this->level;
    }

    public function getStatus(): IssueStatus
    {
        return $this->status;
    }

    public function getFirstSeen(): \DateTimeImmutable
    {
        return $this->firstSeen;
    }

    public function getLastSeen(): \DateTimeImmutable
    {
        return $this->lastSeen;
    }

    public function getEventCount(): int
    {
        return $this->eventCount;
    }

    public function getLastRelease(): ?string
    {
        return $this->lastRelease;
    }

    public function getLastNotifiedAt(): ?\DateTimeImmutable
    {
        return $this->lastNotifiedAt;
    }

    public function getRegressedAt(): ?\DateTimeImmutable
    {
        return $this->regressedAt;
    }

    public function isResolvedInNextRelease(): bool
    {
        return IssueStatus::Resolved === $this->status && null !== $this->resolvedAfterRelease;
    }

    public function getFirstReceivedAt(): \DateTimeImmutable
    {
        return $this->firstReceivedAt;
    }

    public function getPendingEventId(): ?string
    {
        return $this->pendingEventId;
    }

    public function awaitAlert(string $eventId): void
    {
        $this->pendingEventId = $eventId;
        $this->alertUnconfirmed = 0;
    }

    public function recordEvent(string $title, ?string $culprit, Level $level, ?string $release, \DateTimeImmutable $seenAt, ?\DateTimeImmutable $receivedAt = null, ?string $eventId = null, ?int $releaseId = null): bool
    {
        $receivedAt ??= $seenAt;
        $this->title = $title;
        $this->culprit = $culprit;
        $this->level = $level;

        if ($seenAt > $this->lastSeen) {
            $this->lastSeen = $seenAt;
        }
        if ($seenAt < $this->firstSeen) {
            $this->firstSeen = $seenAt;
        }
        if (null !== $release) {
            $this->lastRelease = $release;
        }

        if (IssueStatus::Resolved !== $this->status || !$this->isRegression($seenAt, $receivedAt, $releaseId)) {
            return false;
        }

        $this->reopen();
        $this->regressedAt = $receivedAt;
        $this->pendingEventId = $eventId;
        $this->alertUnconfirmed = 0;

        return true;
    }

    public function resolve(\DateTimeImmutable $at): void
    {
        $this->status = IssueStatus::Resolved;
        $this->resolvedAt = $at;
        $this->resolvedAfterRelease = null;
    }

    public function resolveInNextRelease(int $latestReleaseId, \DateTimeImmutable $at): void
    {
        $this->status = IssueStatus::Resolved;
        $this->resolvedAt = $at;
        $this->resolvedAfterRelease = $latestReleaseId;
    }

    public function ignore(): void
    {
        $this->status = IssueStatus::Ignored;
        $this->resolvedAfterRelease = null;
    }

    public function reopen(): void
    {
        $this->status = IssueStatus::Unresolved;
        $this->resolvedAfterRelease = null;
    }

    /**
     * Resolved in the next release, an event with a release is judged by the release alone. Everything else is judged by time.
     */
    private function isRegression(\DateTimeImmutable $seenAt, \DateTimeImmutable $receivedAt, ?int $releaseId): bool
    {
        if (null !== $releaseId && null !== $this->resolvedAfterRelease) {
            return $releaseId > $this->resolvedAfterRelease;
        }

        return !$this->isFromBeforeResolving($seenAt, $receivedAt);
    }

    /**
     * The time of receipt comes from the same clock as Resolve, so it is exact. The event's time comes from the client, whose clock may be off,
     * so it counts only beyond the tolerance: a false alert is better than a lost one.
     */
    private function isFromBeforeResolving(\DateTimeImmutable $seenAt, \DateTimeImmutable $receivedAt): bool
    {
        if (null === $this->resolvedAt) {
            return false;
        }

        return $receivedAt < $this->resolvedAt
            || $seenAt < $this->resolvedAt->modify(\sprintf('-%d seconds', self::CLOCK_TOLERANCE_SECONDS));
    }
}
