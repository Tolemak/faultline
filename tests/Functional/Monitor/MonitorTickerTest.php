<?php

declare(strict_types=1);

namespace App\Tests\Functional\Monitor;

use App\Message\CheckMonitors;
use App\Monitor\MonitorTicker;
use App\Repository\MonitorWatchRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

final class MonitorTickerTest extends KernelTestCase
{
    private MockClock $clock;
    private MonitorWatchRepository $watch;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-06-01 10:00:00');
        $this->watch = self::getContainer()->get(MonitorWatchRepository::class);
    }

    public function testTwoWorkersQueueOneCheckPerMinute(): void
    {
        $workers = [$this->ticker(), $this->ticker()];

        for ($second = 0; $second <= 120; ++$second) {
            foreach ($workers as $worker) {
                $this->tick($worker);
            }
            $this->clock->sleep(1);
        }

        self::assertSame(['10:00:00', '10:01:00', '10:02:00'], $this->queued());
        self::assertEquals(new \DateTimeImmutable('2026-06-01 10:00'), $this->watch->watchedSince());
    }

    public function testAShortRestartKeepsTheWatch(): void
    {
        $this->tick($this->ticker());
        $this->clock->sleep(45);
        $restarted = $this->ticker();
        for ($second = 45; $second <= 75; ++$second) {
            $this->tick($restarted);
            $this->clock->sleep(1);
        }

        self::assertSame(['10:00:00', '10:01:05'], $this->queued());
        self::assertEquals(new \DateTimeImmutable('2026-06-01 10:00'), $this->watch->watchedSince());
    }

    public function testALongStopStartsTheWatchAgain(): void
    {
        $this->tick($this->ticker());
        $this->clock->sleep(121);
        $this->tick($this->ticker());

        self::assertEquals(new \DateTimeImmutable('2026-06-01 10:02:01'), $this->watch->watchedSince());
    }

    private function ticker(): MonitorTicker
    {
        return new MonitorTicker($this->watch, self::getContainer()->get(MessageBusInterface::class), $this->clock);
    }

    private function tick(MonitorTicker $ticker): void
    {
        $ticker(new WorkerRunningEvent(new Worker([], self::getContainer()->get(MessageBusInterface::class)), true));
    }

    /**
     * @return list<string>
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $times = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(CheckMonitors::class, $message);
            $times[] = $message->at->format('H:i:s');
        }

        return $times;
    }
}
