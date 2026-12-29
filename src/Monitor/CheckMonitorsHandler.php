<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Message\CheckMonitors;
use App\Notification\IssueNotifierInterface;
use App\Processing\RecordedEvent;
use App\Repository\MonitorRepository;
use App\Repository\MonitorRunRepository;
use App\Repository\MonitorWatchRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Judges the monitors as of the moment the message was queued: check-ins received earlier stand before it in the queue.
 * The delay leaves time for check-ins that another worker still handles or repeats after an error.
 */
#[AsMessageHandler]
final readonly class CheckMonitorsHandler
{
    public const int DELAY_SECONDS = 30;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MonitorRepository $monitors,
        private MonitorRunRepository $runs,
        private MonitorWatchRepository $watch,
        private IncidentRecorder $incidents,
        private IssueNotifierInterface $notifier,
    ) {
    }

    public function __invoke(CheckMonitors $message): void
    {
        $watchedSince = $this->watch->watchedSince();
        if (null === $watchedSince) {
            return;
        }

        $at = $message->at->modify(\sprintf('-%d seconds', self::DELAY_SECONDS));

        foreach ($this->monitors->findDueIds($at, $watchedSince) as $id) {
            foreach ($this->check($id, $at, $watchedSince) as $recorded) {
                if (null !== $recorded->change) {
                    $this->notifier->notify($recorded->issue, $recorded->change);
                }
            }
        }
    }

    /**
     * @return list<RecordedEvent>
     */
    private function check(int $id, \DateTimeImmutable $at, \DateTimeImmutable $watchedSince): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($id, $at, $watchedSince): array {
            $monitor = $this->monitors->lock($id);
            if (null === $monitor) {
                return [];
            }

            $recorded = [];
            foreach ($this->runs->findOverdue($monitor, $at, $watchedSince) as $run) {
                $run->timeOut();
                $recorded[] = $this->incidents->timedOut($run, $at);
            }

            $monitor->skipUnwatched($watchedSince);
            $expectedAt = $monitor->takeMissed($at);
            if (null !== $expectedAt) {
                $recorded[] = $this->incidents->missed($monitor, $expectedAt, $at);
            }

            return array_values(array_filter($recorded));
        });
    }
}
