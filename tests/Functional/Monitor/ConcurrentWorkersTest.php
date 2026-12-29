<?php

declare(strict_types=1);

namespace App\Tests\Functional\Monitor;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Message\CheckMonitors;
use App\Message\ProcessCheckIn;
use App\Monitor\CheckIn;
use App\Monitor\CheckInRecorder;
use App\Monitor\CrontabSchedule;
use App\Monitor\MonitorConfig;
use App\Repository\MonitorWatchRepository;
use App\Tests\Support\MonitorFixtures;
use App\Tests\Support\ProjectFixtures;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Both workers are separate processes that wait for the same row before either of them may go on.
 */
#[SkipDatabaseRollback]
final class ConcurrentWorkersTest extends KernelTestCase
{
    use MonitorFixtures;
    use ProjectFixtures;

    private const int WORKERS = 2;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->project = self::createProject(self::getContainer(), 'Concurrent workers');
        self::getContainer()->get(MonitorWatchRepository::class)->claimTick(new \DateTimeImmutable('2026-06-01 02:00'));
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM project WHERE id = ?', [$this->project->getId()]);
        $this->connection->executeStatement('DELETE FROM monitor_watch');
        parent::tearDown();
    }

    public function testTwoWorkersOpenOneIssueForAMissedCheckIn(): void
    {
        $this->checkIn(CheckInStatus::Ok, '2026-06-01 02:30');

        $notifications = $this->runWorkers('monitor', array_fill(0, self::WORKERS, new CheckMonitors(new \DateTimeImmutable('2026-06-01 03:02'))));

        self::assertSame(1, $notifications);
        self::assertSame(1, $this->stored(Issue::class));
        self::assertSame(1, $this->stored(Event::class));
    }

    public function testTwoWorkersOpenOneIssueForARunOverItsTime(): void
    {
        $this->checkIn(CheckInStatus::InProgress, '2026-06-01 03:00');

        $notifications = $this->runWorkers('monitor', array_fill(0, self::WORKERS, new CheckMonitors(new \DateTimeImmutable('2026-06-01 03:31'))));

        self::assertSame(1, $notifications);
        self::assertSame(1, $this->stored(Issue::class));
        self::assertSame(1, $this->stored(Event::class));
    }

    public function testTwoWorkersCreateOneMonitorAndOneIssue(): void
    {
        $at = new \DateTimeImmutable('2026-06-01 03:00');
        $projectId = self::projectId($this->project);

        $notifications = $this->runWorkers('project', [
            new ProcessCheckIn($projectId, self::report(str_repeat('a', 32), CheckInStatus::Error), $at),
            new ProcessCheckIn($projectId, self::report(str_repeat('b', 32), CheckInStatus::Error), $at),
        ]);

        self::assertSame(1, $notifications);
        self::assertSame(1, $this->stored(Monitor::class));
        self::assertSame(2, $this->entityManager->getRepository(MonitorRun::class)->count([]));
        self::assertSame(1, $this->stored(Issue::class));
        self::assertSame(2, $this->stored(Event::class));
    }

    public function testTwoWorkersDoNotExceedTheLimitOfMonitors(): void
    {
        self::fillMonitors(self::getContainer(), $this->project, Monitor::MAX_PER_PROJECT - 1);
        $at = new \DateTimeImmutable('2026-06-01 03:00');
        $projectId = self::projectId($this->project);

        $notifications = $this->runWorkers('project', [
            new ProcessCheckIn($projectId, new CheckIn(str_repeat('a', 32), 'first', 'production', CheckInStatus::Error), $at),
            new ProcessCheckIn($projectId, new CheckIn(str_repeat('b', 32), 'second', 'production', CheckInStatus::Error), $at),
        ]);

        self::assertSame(1, $notifications);
        self::assertSame(Monitor::MAX_PER_PROJECT, $this->stored(Monitor::class));
        self::assertSame(1, $this->stored(Issue::class));
    }

    /**
     * @param 'monitor'|'project'                $lockedTable
     * @param list<CheckMonitors|ProcessCheckIn> $messages
     */
    private function runWorkers(string $lockedTable, array $messages): int
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement(\sprintf('SELECT id FROM %s FOR UPDATE', $lockedTable));

        $workers = [];
        foreach ($messages as $message) {
            $worker = new Process([\PHP_BINARY, \dirname(__DIR__, 2).'/Support/handle-message.php'], input: serialize($message), timeout: 60);
            $worker->start();
            $workers[] = $worker;
        }

        try {
            $this->waitUntilBlocked(\count($workers));
        } finally {
            $this->connection->commit();
        }

        $notifications = 0;
        foreach ($workers as $worker) {
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            $notifications += (int) $worker->getOutput();
        }

        return $notifications;
    }

    private function waitUntilBlocked(int $workers): void
    {
        $deadline = microtime(true) + 30;
        do {
            $blocked = (int) $this->connection->fetchOne('SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted');
            if ($blocked >= $workers) {
                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        self::fail('The workers did not wait for the lock.');
    }

    private function checkIn(CheckInStatus $status, string $at): void
    {
        self::getContainer()->get(CheckInRecorder::class)->record($this->project, self::report(str_repeat('a', 32), $status), new \DateTimeImmutable($at));
    }

    private static function report(string $id, CheckInStatus $status): CheckIn
    {
        return new CheckIn($id, 'nightly-backup', 'production', $status, config: new MonitorConfig(new CrontabSchedule('0 3 * * *', 'UTC')));
    }

    /**
     * @param class-string $entity
     */
    private function stored(string $entity): int
    {
        return $this->entityManager->getRepository($entity)->count(['project' => $this->project]);
    }
}
