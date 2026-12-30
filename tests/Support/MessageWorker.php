<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Message\CheckMonitors;
use App\Message\ProcessCheckIn;
use App\Monitor\CheckMonitorsHandler;
use App\Monitor\ProcessCheckInHandler;
use App\Notification\IssueNotifierInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Handles one message in a separate process and returns the number of notifications.
 */
abstract class MessageWorker extends KernelTestCase
{
    public static function handle(CheckMonitors|ProcessCheckIn $message): int
    {
        self::bootKernel();
        $notifier = new NotifierSpy();
        self::getContainer()->set(IssueNotifierInterface::class, $notifier);

        if ($message instanceof ProcessCheckIn) {
            self::getContainer()->get(ProcessCheckInHandler::class)($message);
        } else {
            self::getContainer()->get(CheckMonitorsHandler::class)($message);
        }

        return \count($notifier->calls);
    }
}
