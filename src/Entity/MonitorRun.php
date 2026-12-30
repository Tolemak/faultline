<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\CheckInStatus;
use App\Repository\MonitorRunRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MonitorRunRepository::class)]
#[ORM\Table(name: 'monitor_run')]
#[ORM\UniqueConstraint(name: 'monitor_run_monitor_check_in', columns: ['monitor_id', 'check_in_id'])]
#[ORM\Index(name: 'monitor_run_status_times_out_at', columns: ['status', 'times_out_at'])]
class MonitorRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Monitor $monitor;

    #[ORM\Column(length: 32)]
    private string $checkInId;

    #[ORM\Column(length: 16, enumType: CheckInStatus::class)]
    private CheckInStatus $status = CheckInStatus::InProgress;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column]
    private \DateTimeImmutable $timesOutAt;

    public function __construct(Monitor $monitor, string $checkInId, \DateTimeImmutable $startedAt)
    {
        $this->monitor = $monitor;
        $this->checkInId = $checkInId;
        $this->startedAt = $startedAt;
        $this->timesOutAt = $startedAt->modify(\sprintf('+%d minutes', $monitor->getMaxRuntimeMinutes()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMonitor(): Monitor
    {
        return $this->monitor;
    }

    public function getCheckInId(): string
    {
        return $this->checkInId;
    }

    public function getStatus(): CheckInStatus
    {
        return $this->status;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function isOpen(): bool
    {
        return CheckInStatus::InProgress === $this->status;
    }

    /**
     * A run that went over its time before a newer success says nothing about the current state.
     */
    public function isTimeoutOutdated(): bool
    {
        $lastSuccessAt = $this->monitor->getLastSuccessAt();

        return null !== $lastSuccessAt && $this->timesOutAt < $lastSuccessAt;
    }

    public function report(CheckInStatus $status, \DateTimeImmutable $at): void
    {
        $this->status = CheckInStatus::Ok === $status && $at > $this->timesOutAt ? CheckInStatus::Timeout : $status;
    }

    public function timeOut(): void
    {
        $this->status = CheckInStatus::Timeout;
    }
}
