<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\IssueDailyCount;
use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Enum\CheckInStatus;
use App\Enum\IntervalUnit;
use App\Enum\IssueStatus;
use App\Enum\MonitorState;
use App\Monitor\CheckIn;
use App\Monitor\CheckInRecorder;
use App\Monitor\IntervalSchedule;
use App\Monitor\MonitorConfig;
use App\Notification\IssueNotifierInterface;
use App\Repository\MonitorWatchRepository;
use App\Repository\ProjectRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\NotifierSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MaintenanceCommandsTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    public function testPurgesEventsPastRetentionAndEmptyIssues(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $short = self::createProject($container, 'Short');
        $short->setRetentionDays(7);
        $long = self::createProject($container, 'Long');
        $container->get(ProjectRepository::class)->save($short);

        self::seedEvent($container, $short, ['message' => 'Old only'], new \DateTimeImmutable('-10 days'));
        self::seedEvent($container, $short, ['message' => 'Mixed'], new \DateTimeImmutable('-10 days'));
        self::seedEvent($container, $short, ['message' => 'Mixed'], new \DateTimeImmutable('-1 day'));
        self::seedEvent($container, $long, ['message' => 'Kept'], new \DateTimeImmutable('-10 days'));

        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        foreach ([['failed', '-31 days'], ['failed', '-1 day'], ['default', '-31 days']] as [$queue, $age]) {
            $at = (new \DateTimeImmutable($age, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $connection->insert('messenger_messages', ['body' => '', 'headers' => '', 'queue_name' => $queue, 'created_at' => $at, 'available_at' => $at]);
        }

        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Deleted 2 events, 1 issues, 0 monitors and 1 failed messages.', $tester->getDisplay());
        self::assertSame(['default', 'failed'], $connection->fetchFirstColumn('SELECT queue_name FROM messenger_messages ORDER BY queue_name'));

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $titles = array_map(static fn (Issue $issue): string => $issue->getTitle(), $entityManager->getRepository(Issue::class)->findBy([], ['title' => 'ASC']));
        self::assertSame(['Kept', 'Mixed'], $titles);
        self::assertSame(2, $entityManager->getRepository(Event::class)->count([]));
        self::assertSame(2, $entityManager->getRepository(IssueDailyCount::class)->count([]));
    }

    public function testKeepsIgnoredIssuesWithoutTheirEvents(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $notifier = new NotifierSpy();
        $container->set(IssueNotifierInterface::class, $notifier);
        $project = self::createProject($container);
        self::seedEvent($container, $project, ['message' => 'Noise'], new \DateTimeImmutable('-40 days'));
        $entityManager = $container->get(EntityManagerInterface::class);
        $issue = $entityManager->getRepository(Issue::class)->findOneBy(['title' => 'Noise']) ?? throw new \LogicException();
        $issue->ignore();
        $entityManager->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:purge'));
        $tester->execute([]);

        self::assertStringContainsString('Deleted 1 events, 0 issues', $tester->getDisplay());
        self::assertSame(0, $entityManager->getRepository(Event::class)->count([]));
        self::assertSame(0, $entityManager->getRepository(IssueDailyCount::class)->count([]));

        self::seedEvent($container, $project, ['message' => 'Noise']);

        $entityManager->refresh($issue);
        self::assertSame(IssueStatus::Ignored, $issue->getStatus());
        self::assertSame(1, $entityManager->getRepository(Issue::class)->count([]));
        self::assertCount(1, $notifier->calls);
    }

    public function testPurgesOldRunsAndMonitorsOfAbandonedJobs(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $project = self::createProject($container);
        $recorder = $container->get(CheckInRecorder::class);
        $monthly = new MonitorConfig(new IntervalSchedule(2, IntervalUnit::Month));
        $daily = new MonitorConfig(new IntervalSchedule(1, IntervalUnit::Day));

        $recorder->record($project, new CheckIn(str_repeat('1', 32), 'monthly', 'production', CheckInStatus::Ok, config: $monthly), new \DateTimeImmutable('-35 days'));
        $recorder->record($project, new CheckIn(str_repeat('2', 32), 'no-schedule', 'production', CheckInStatus::Ok), new \DateTimeImmutable('-35 days'));
        $recorder->record($project, new CheckIn(str_repeat('3', 32), 'abandoned', 'production', CheckInStatus::Ok, config: $daily), new \DateTimeImmutable('-35 days'));
        $recorder->record($project, new CheckIn(str_repeat('4', 32), 'lately-missed', 'production', CheckInStatus::Ok, config: $daily), new \DateTimeImmutable('-35 days'));
        $recorder->record($project, new CheckIn(str_repeat('5', 32), 'active', 'production', CheckInStatus::Ok, config: $daily), new \DateTimeImmutable('-1 hour'));

        $entityManager = $container->get(EntityManagerInterface::class);
        $monitors = $entityManager->getRepository(Monitor::class);
        $monitors->findOneBy(['slug' => 'abandoned'])?->changeState(MonitorState::Missed, new \DateTimeImmutable('-34 days'));
        $monitors->findOneBy(['slug' => 'lately-missed'])?->changeState(MonitorState::Missed, new \DateTimeImmutable('-2 days'));
        $entityManager->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:purge'));
        $tester->execute([]);

        self::assertStringContainsString('2 monitors', $tester->getDisplay());
        $entityManager->clear();
        self::assertSame(['active', 'lately-missed', 'monthly'], array_map(static fn (Monitor $monitor): string => $monitor->getSlug(), $monitors->findBy([], ['slug' => 'ASC'])));
        self::assertSame(1, $entityManager->getRepository(MonitorRun::class)->count([]));
    }

    public function testKeepsAnOpenRunUntilItsTimeoutIsSettled(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $project = self::createProject($container);
        $project->setRetentionDays(1);
        $container->get(ProjectRepository::class)->save($project);
        $container->get(MonitorWatchRepository::class)->claimTick(new \DateTimeImmutable('-3 days'));
        $recorder = $container->get(CheckInRecorder::class);
        $twoDays = new MonitorConfig(new IntervalSchedule(1, IntervalUnit::Hour), 1, 2 * 24 * 60);

        $recorder->record($project, new CheckIn(str_repeat('1', 32), 'before-the-watch', 'production', CheckInStatus::InProgress), new \DateTimeImmutable('-4 days'));
        $recorder->record($project, new CheckIn(str_repeat('2', 32), 'finished', 'production', CheckInStatus::Ok), new \DateTimeImmutable('-36 hours'));
        $recorder->record($project, new CheckIn(str_repeat('3', 32), 'long-job', 'production', CheckInStatus::InProgress, config: $twoDays), new \DateTimeImmutable('-36 hours'));
        $recorder->record($project, new CheckIn(str_repeat('4', 32), 'not-settled-yet', 'production', CheckInStatus::InProgress), new \DateTimeImmutable('-36 hours'));

        $entityManager = $container->get(EntityManagerInterface::class);
        $monitors = $entityManager->getRepository(Monitor::class);
        $monitors->findOneBy(['slug' => 'long-job'])?->changeState(MonitorState::Missed, new \DateTimeImmutable('-34 hours'));
        $entityManager->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $entityManager->clear();
        self::assertSame(['long-job', 'not-settled-yet'], array_map(static fn (Monitor $monitor): string => $monitor->getSlug(), $monitors->findBy([], ['slug' => 'ASC'])));
        self::assertSame(2, $entityManager->getRepository(MonitorRun::class)->count([]));
    }

    public function testKeepsTheEventAndIssueOfAnAlertThatIsStillRetried(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->set(IssueNotifierInterface::class, new NotifierSpy());
        $project = self::createProject($container);
        $project->setRetentionDays(1);
        $container->get(ProjectRepository::class)->save($project);
        self::seedEvent($container, $project, ['message' => 'Waiting'], new \DateTimeImmutable('-2 days'));
        self::seedEvent($container, $project, ['message' => 'Expired'], new \DateTimeImmutable('-4 days'));

        (new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:purge')))->execute([]);

        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(['Waiting'], $connection->fetchFirstColumn('SELECT title FROM issue'));
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM event'));
    }

    public function testRotatesProjectKeys(): void
    {
        self::bootKernel();
        $project = self::createProject(self::getContainer(), 'Shop');
        $oldKey = $project->getPublicKey();
        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('faultline:project:rotate-key'));

        $tester->execute(['slug' => 'shop']);

        $tester->assertCommandIsSuccessful();
        self::assertNotSame($oldKey, $project->getPublicKey());
        self::assertStringContainsString($project->getPublicKey().'@localhost/'.$project->getId(), $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['slug' => 'missing']));
    }
}
