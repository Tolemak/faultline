<?php

declare(strict_types=1);

namespace App\Tests\Unit\Messenger;

use App\Command\WorkerHealthCommand;
use App\Messenger\WorkerHeartbeat;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

final class WorkerHeartbeatTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/faultline-worker-heartbeat-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testHealthCheckFailsWhenTheWorkerHasNotPingedWithinNinetySeconds(): void
    {
        $clock = new MockClock('2026-01-01 00:00:00 UTC');
        $heartbeat = new WorkerHeartbeat($this->path, $clock);
        $tester = new CommandTester(new WorkerHealthCommand(new WorkerHeartbeat($this->path, $clock)));
        $worker = new Worker(['async' => new InMemoryTransport()], $this->createStub(MessageBusInterface::class));

        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('missing or stale', $tester->getDisplay());

        $heartbeat(new WorkerRunningEvent($worker, true));

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('fresh', $tester->getDisplay());

        $clock->sleep(90);
        $tester->execute([]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        $clock->sleep(1);
        $tester->execute([]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('missing or stale', $tester->getDisplay());

        $heartbeat(new WorkerRunningEvent($worker, false));
        $tester->execute([]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }
}
