<?php

declare(strict_types=1);

namespace App\Command;

use App\Messenger\WorkerHeartbeat;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'faultline:worker:health', description: 'Fail when the Messenger worker has not pinged within 90 seconds')]
final class WorkerHealthCommand extends Command
{
    public function __construct(private readonly WorkerHeartbeat $heartbeat)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->heartbeat->isFresh()) {
            $output->writeln('Worker heartbeat is missing or stale.');

            return Command::FAILURE;
        }

        $output->writeln('Worker heartbeat is fresh.');

        return Command::SUCCESS;
    }
}
