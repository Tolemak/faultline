<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Processing\RecordedEvent;
use App\Repository\MonitorRepository;
use App\Repository\MonitorRunRepository;
use App\Repository\MonitorWatchRepository;
use App\Repository\ProjectReleaseRepository;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class CheckInRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProjectRepository $projects,
        private ProjectReleaseRepository $releases,
        private MonitorRepository $monitors,
        private MonitorRunRepository $runs,
        private MonitorWatchRepository $watch,
        private IncidentRecorder $incidents,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<RecordedEvent>
     */
    public function record(Project $project, CheckIn $checkIn, \DateTimeImmutable $receivedAt): array
    {
        $at = $receivedAt->setTimestamp($receivedAt->getTimestamp());

        return $this->entityManager->wrapInTransaction(function () use ($project, $checkIn, $at): array {
            $this->lockProjectForNewRelease($project, $checkIn);
            $monitor = $this->monitors->lockOrCreate($project, $checkIn->slug, $checkIn->environment, $at);
            if (null === $monitor) {
                $this->logger->warning('Dropped check-in {check_in_id}: project {project_id} already has {limit} monitors', ['check_in_id' => $checkIn->id, 'project_id' => $project->getId(), 'limit' => Monitor::MAX_PER_PROJECT]);

                return [];
            }

            $watchedSince = $this->watch->watchedSince() ?? $at;
            $missed = $this->settleMissed($monitor, $at, $watchedSince);
            $isLatest = $monitor->checkIn($at, $checkIn->config, $watchedSince);
            $this->entityManager->flush();

            return array_values(array_filter([$missed, $this->report($monitor, $checkIn, $at, $isLatest)]));
        });
    }

    /**
     * Only a failed run stores its release, and a new one needs the project lock, which comes before the lock on the monitor.
     */
    private function lockProjectForNewRelease(Project $project, CheckIn $checkIn): void
    {
        if (CheckInStatus::Error === $checkIn->status && null !== $checkIn->release && !$this->releases->isKnown($project, $checkIn->release)) {
            $this->projects->lock($project);
        }
    }

    /**
     * A check-in in the last second of the margin is still on time.
     */
    private function settleMissed(Monitor $monitor, \DateTimeImmutable $at, \DateTimeImmutable $watchedSince): ?RecordedEvent
    {
        $expectedAt = $monitor->takeMissed($at->modify('-1 second'), $watchedSince);

        return null === $expectedAt ? null : $this->incidents->missed($monitor, $expectedAt, $at);
    }

    private function report(Monitor $monitor, CheckIn $checkIn, \DateTimeImmutable $at, bool $isLatest): ?RecordedEvent
    {
        $run = $this->runs->findOneByCheckInId($monitor, $checkIn->id);
        if (null === $run) {
            $run = new MonitorRun($monitor, $checkIn->id, $at);
            $this->entityManager->persist($run);
        }
        if (!$run->isOpen()) {
            return null;
        }

        $run->report($checkIn->status, $at);
        if (CheckInStatus::Ok === $run->getStatus()) {
            $monitor->succeed($at);
        }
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
    }
}
