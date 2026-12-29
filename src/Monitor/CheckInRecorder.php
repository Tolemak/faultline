<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Entity\MonitorRun;
use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Processing\RecordedEvent;
use App\Repository\MonitorRepository;
use App\Repository\MonitorRunRepository;
use App\Repository\MonitorWatchRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CheckInRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MonitorRepository $monitors,
        private MonitorRunRepository $runs,
        private MonitorWatchRepository $watch,
        private IncidentRecorder $incidents,
    ) {
    }

    public function record(Project $project, CheckIn $checkIn, \DateTimeImmutable $receivedAt): ?RecordedEvent
    {
        $at = $receivedAt->setTimestamp($receivedAt->getTimestamp());

        return $this->entityManager->wrapInTransaction(function () use ($project, $checkIn, $at): ?RecordedEvent {
            $monitor = $this->monitors->lockOrCreate($project, $checkIn->slug, $checkIn->environment, $at);
            $isLatest = $monitor->checkIn($at, $checkIn->config, $this->watch->watchedSince() ?? $at);
            $this->entityManager->flush();

            $run = $this->runs->findOneByCheckInId($monitor, $checkIn->id);
            if (null === $run) {
                $run = new MonitorRun($monitor, $checkIn->id, $at);
                $this->entityManager->persist($run);
            }
            if (!$run->isOpen()) {
                return null;
            }

            $run->report($checkIn->status, $at);
            if (!$isLatest) {
                return null;
            }

            if (CheckInStatus::Ok === $run->getStatus()) {
                $this->incidents->recovered($monitor, $at);
            }

            return match ($run->getStatus()) {
                CheckInStatus::InProgress, CheckInStatus::Ok => null,
                CheckInStatus::Error => $this->incidents->failed($monitor, $checkIn->release, $at),
                CheckInStatus::Timeout => $this->incidents->timedOut($run, $at),
            };
        });
    }
}
