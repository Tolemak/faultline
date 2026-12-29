<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Message\ProcessCheckIn;
use App\Notification\IssueNotifierInterface;
use App\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessCheckInHandler
{
    public function __construct(
        private ProjectRepository $projects,
        private CheckInRecorder $recorder,
        private IssueNotifierInterface $notifier,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessCheckIn $message): void
    {
        $project = $this->projects->find($message->projectId);
        if (null === $project) {
            $this->logger->error('Dropped check-in {check_in_id}: project {project_id} does not exist', ['check_in_id' => $message->checkIn->id, 'project_id' => $message->projectId]);

            return;
        }

        foreach ($this->recorder->record($project, $message->checkIn, $message->receivedAt) as $recorded) {
            if (null !== $recorded->change) {
                $this->notifier->notify($recorded->issue, $recorded->change);
            }
        }
    }
}
