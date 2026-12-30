<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Command\PipelineStatusCommand;
use App\Messenger\WorkerHeartbeat;
use App\Notification\TelegramNotifier;
use App\Query\PipelineQuery;
use App\Repository\ProjectRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PipelineStatusCommandTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private MockClock $clock;
    private Connection $connection;
    private string $heartbeatPath;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-10-06 12:00:00 UTC');
        $this->connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->heartbeatPath = sys_get_temp_dir().'/faultline-pipeline-status-'.bin2hex(random_bytes(4));
        touch($this->heartbeatPath, $this->clock->now()->getTimestamp() - 30);
    }

    protected function tearDown(): void
    {
        if (is_file($this->heartbeatPath)) {
            unlink($this->heartbeatPath);
        }

        parent::tearDown();
    }

    public function testPrintsTheWholeStateAsJsonWithoutEventData(): void
    {
        $container = self::getContainer();
        $shop = self::createProject($container, 'Shop');
        self::createProject($container, 'Blog');
        self::seedEvent($container, $shop, ['message' => 'secret one'], $this->clock->now()->modify('-3 hours'));
        self::seedEvent($container, $shop, ['message' => 'secret two'], $this->clock->now()->modify('-2 hours'));
        self::seedEvent($container, $shop, ['message' => 'secret one'], $this->clock->now()->modify('-5 hours'));
        $this->queueMessage('default', '-5 minutes');
        $this->queueMessage('default', '-1 minute');
        $this->queueMessage('default', '-1 hour', '+4 hours');
        $this->queueMessage('failed', '-2 days');
        $this->queueMessage('failed', '-1 hour');

        $tester = $this->tester('123:abc', '42');

        self::assertSame(Command::FAILURE, $tester->execute(['--format' => 'json']));
        $status = self::decode($tester);
        self::assertIsInt($status['databaseBytes'] ?? null);
        self::assertGreaterThan(0, $status['databaseBytes']);
        unset($status['databaseBytes']);
        self::assertSame([
            'ok' => false,
            'reasons' => ['Messages in the failed queue: 2.'],
            'checkedAt' => '2026-10-06T12:00:00+00:00',
            'queue' => ['waiting' => 2, 'oldestWaitingSeconds' => 300, 'delayed' => 1],
            'failed' => ['count' => 2, 'newestSeconds' => 3600],
            'worker' => ['pinged' => true, 'lastPing' => '2026-10-06T11:59:30+00:00'],
            'telegram' => true,
            'lastPurge' => null,
            'projects' => [
                ['slug' => 'blog', 'lastEvent' => null, 'silentSeconds' => null],
                ['slug' => 'shop', 'lastEvent' => '2026-10-06T10:00:00+00:00', 'silentSeconds' => 7200],
            ],
        ], $status);
        self::assertStringNotContainsString('secret', $tester->getDisplay());
    }

    public function testAnIdlePipelineIsWell(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--format' => 'json']));
        $status = self::decode($tester);
        self::assertTrue($status['ok'] ?? null);
        self::assertSame([], $status['reasons'] ?? null);
        self::assertSame(['waiting' => 0, 'oldestWaitingSeconds' => null, 'delayed' => 0], $status['queue'] ?? null);
        self::assertSame(['count' => 0, 'newestSeconds' => null], $status['failed'] ?? null);
        self::assertFalse($status['telegram'] ?? null);
        self::assertSame([], $status['projects'] ?? null);
    }

    public function testFailsWhenTheOldestWaitingMessageIsOverTheLimit(): void
    {
        $this->queueMessage('default', '-10 minutes');
        self::assertSame([], $this->reasons());

        $this->clock->sleep(1);
        self::assertSame(['The oldest waiting message is 10 min 1 s old, the limit is 10 min.'], $this->reasons());
        self::assertSame([], $this->reasons(['--max-wait' => '11']));
    }

    public function testAMessageHeldByACrashedWorkerStillCounts(): void
    {
        $this->queueMessage('default', '-20 minutes', delivered: '-19 minutes');

        self::assertSame(['The oldest waiting message is 20 min 0 s old, the limit is 10 min.'], $this->reasons());
    }

    public function testCountsWaitingMessagesOfEveryQueueButTheFailedOne(): void
    {
        $this->queueMessage('async', '-20 minutes');
        $this->queueMessage('default', '-1 minute');
        $this->queueMessage('async', '-1 minute', '+1 hour');
        $this->queueMessage('failed', '-3 hours');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--format' => 'json']));
        $status = self::decode($tester);
        self::assertSame(['waiting' => 2, 'oldestWaitingSeconds' => 1200, 'delayed' => 1], $status['queue'] ?? null);
        self::assertSame(['count' => 1, 'newestSeconds' => 10800], $status['failed'] ?? null);
        self::assertSame([
            'The oldest waiting message is 20 min 0 s old, the limit is 10 min.',
            'Messages in the failed queue: 1.',
        ], $status['reasons'] ?? null);
    }

    public function testDelayedMessagesAreOverdueOnlyAfterTheirPlannedTime(): void
    {
        $this->queueMessage('default', '-5 hours', '+1 minute');
        self::assertSame([], $this->reasons());

        $this->clock->sleep(120);
        touch($this->heartbeatPath, $this->clock->now()->getTimestamp());
        self::assertSame([], $this->reasons());

        $this->clock->sleep(600);
        touch($this->heartbeatPath, $this->clock->now()->getTimestamp());
        self::assertSame(['The oldest waiting message is 11 min 0 s old, the limit is 10 min.'], $this->reasons());
    }

    public function testFailsWhenMessagesFailed(): void
    {
        $this->queueMessage('failed', '-1 day');

        self::assertSame(['Messages in the failed queue: 1.'], $this->reasons());
    }

    public function testFailsWhenTheWorkerHasNotPinged(): void
    {
        $this->clock->sleep(60);
        self::assertSame([], $this->reasons());

        $this->clock->sleep(1);
        self::assertSame(['The worker heartbeat is missing or stale.'], $this->reasons());

        unlink($this->heartbeatPath);
        self::assertSame(['The worker heartbeat is missing or stale.'], $this->reasons());
    }

    /**
     * The clock of the heartbeat makes the worker ping right after the first reading of the file.
     */
    public function testAPingDuringTheCheckDoesNotSplitTheReport(): void
    {
        touch($this->heartbeatPath, $this->clock->now()->getTimestamp() - 120);
        $pingingClock = new class($this->clock, $this->heartbeatPath) implements ClockInterface {
            public function __construct(private readonly ClockInterface $clock, private readonly string $path)
            {
            }

            public function now(): \DateTimeImmutable
            {
                $now = $this->clock->now();
                touch($this->path, $now->getTimestamp());

                return $now;
            }
        };
        $tester = $this->tester(heartbeatClock: $pingingClock);

        self::assertSame(Command::FAILURE, $tester->execute(['--format' => 'json']));
        $status = self::decode($tester);
        self::assertSame(['pinged' => false, 'lastPing' => '2026-10-06T11:58:00+00:00'], $status['worker'] ?? null);
        self::assertSame(['The worker heartbeat is missing or stale.'], $status['reasons'] ?? null);
    }

    public function testASilentProjectFailsOnlyWhenEventsAreExpected(): void
    {
        $container = self::getContainer();
        $shop = self::createProject($container, 'Shop');
        self::createProject($container, 'Blog');
        self::seedEvent($container, $shop, ['message' => 'Old'], $this->clock->now()->modify('-50 hours'));

        self::assertSame([], $this->reasons());
        self::assertSame([], $this->reasons(['--expect' => ['shop:50']]));
        self::assertSame([
            'Project shop has been silent for 2 d 2 h, expected an event within 49 h.',
            'Project blog has no stored events, expected one within 24 h.',
        ], $this->reasons(['--expect' => ['shop:49', 'blog:24']]));
    }

    public function testEventsOverTheDailyLimitCountAsReceived(): void
    {
        $shop = self::createProject(self::getContainer(), 'Shop');
        self::seedEvent(self::getContainer(), $shop, ['message' => 'Loop'], $this->clock->now()->modify('-5 hours'));
        $this->connection->executeStatement(
            'INSERT INTO issue_skipped_count (issue_id, hour, count, last_received_at) SELECT id, :hour, 1, :received FROM issue',
            ['hour' => '2026-10-06 11:00:00', 'received' => '2026-10-06 11:30:00'],
        );

        self::assertSame([], $this->reasons(['--expect' => ['shop:1']]));
    }

    public function testCheckInsCountAsReceivedAndMonitorIncidentsDoNot(): void
    {
        $shop = self::createProject(self::getContainer(), 'Shop');
        self::seedEvent(self::getContainer(), $shop, ['message' => 'Missed check-in', 'platform' => 'cron'], $this->clock->now()->modify('-1 minute'));
        self::assertNotSame([], $this->reasons(['--expect' => ['shop:1']]));

        $this->connection->insert('monitor', [
            'project_id' => $shop->getId(),
            'slug' => 'backup',
            'environment' => 'production',
            'state' => 'ok',
            'state_since' => '2026-10-06 11:30:00',
            'last_check_in_at' => '2026-10-06 11:30:00',
            'margin_minutes' => 1,
            'max_runtime_minutes' => 30,
        ]);

        self::assertSame([], $this->reasons(['--expect' => ['shop:1']]));
    }

    public function testPrintsText(): void
    {
        $container = self::getContainer();
        $shop = self::createProject($container, 'Shop');
        self::seedEvent($container, $shop, ['message' => 'secret'], $this->clock->now()->modify('-90 minutes'));
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 h 30 min', $tester->getDisplay());
        self::assertStringContainsString('not recorded', $tester->getDisplay());
        self::assertStringContainsString('All is well.', $tester->getDisplay());
        self::assertStringNotContainsString('secret', $tester->getDisplay());

        $this->queueMessage('failed', '-5 seconds');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Messages in the failed queue: 1.', $tester->getDisplay());
        self::assertStringNotContainsString('All is well.', $tester->getDisplay());
    }

    public function testRejectsInvalidOptions(): void
    {
        self::createProject(self::getContainer(), 'Shop');
        $tester = $this->tester();

        foreach ([
            ['--format' => 'xml'],
            ['--max-wait' => '0'],
            ['--max-wait' => 'soon'],
            ['--expect' => ['shop']],
            ['--expect' => ['shop:0']],
            ['--expect' => ['shop:24', 'missing:24']],
        ] as $options) {
            self::assertSame(Command::INVALID, $tester->execute($options));
        }
    }

    public function testIsRegisteredInTheApplication(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:pipeline:status'));

        $tester->execute(['--format' => 'json']);

        self::assertArrayHasKey('reasons', self::decode($tester));
    }

    private function queueMessage(string $queue, string $created, ?string $available = null, ?string $delivered = null): void
    {
        $at = fn (string $age): string => $this->clock->now()->modify($age)->format('Y-m-d H:i:s');

        $this->connection->insert('messenger_messages', [
            'body' => 'secret',
            'headers' => '',
            'queue_name' => $queue,
            'created_at' => $at($created),
            'available_at' => $at($available ?? $created),
            'delivered_at' => null === $delivered ? null : $at($delivered),
        ]);
    }

    private function tester(string $telegramToken = '', string $telegramChat = '', ?ClockInterface $heartbeatClock = null): CommandTester
    {
        return new CommandTester(new PipelineStatusCommand(
            new PipelineQuery($this->connection),
            self::getContainer()->get(ProjectRepository::class),
            new WorkerHeartbeat($this->heartbeatPath, $heartbeatClock ?? $this->clock),
            new TelegramNotifier(new MockHttpClient(), $this->createStub(UrlGeneratorInterface::class), new NullLogger(), $telegramToken, $telegramChat),
            $this->clock,
        ));
    }

    /**
     * Runs the command, checks that the exit code agrees with the reasons and returns them.
     *
     * @param array<string, mixed> $options
     *
     * @return list<string>
     *
     * @phpstan-impure
     */
    private function reasons(array $options = []): array
    {
        $tester = $this->tester();
        $exitCode = $tester->execute($options + ['--format' => 'json']);
        $reasons = self::decode($tester)['reasons'] ?? null;
        self::assertIsArray($reasons);
        self::assertSame([] === $reasons ? Command::SUCCESS : Command::FAILURE, $exitCode);

        $lines = [];
        foreach ($reasons as $reason) {
            self::assertIsString($reason);
            $lines[] = $reason;
        }

        return $lines;
    }

    /**
     * @return array<mixed>
     */
    private static function decode(CommandTester $tester): array
    {
        $status = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($status);

        return $status;
    }
}
