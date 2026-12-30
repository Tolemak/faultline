<?php

declare(strict_types=1);

namespace App\Tests\Functional\Monitor;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Monitor;
use App\Entity\MonitorRun;
use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Enum\IntervalUnit;
use App\Enum\IssueStatus;
use App\Enum\MonitorState;
use App\Message\CheckMonitors;
use App\Message\ProcessCheckIn;
use App\Monitor\CheckIn;
use App\Monitor\CheckMonitorsHandler;
use App\Monitor\CrontabSchedule;
use App\Monitor\IntervalSchedule;
use App\Monitor\MonitorConfig;
use App\Monitor\ProcessCheckInHandler;
use App\Notification\IssueChange;
use App\Notification\IssueNotifierInterface;
use App\Repository\MonitorWatchRepository;
use App\Tests\Support\MonitorFixtures;
use App\Tests\Support\NotifierSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MonitorLifecycleTest extends KernelTestCase
{
    use MonitorFixtures;
    use ProjectFixtures;

    private const string DAY = '2026-06-01 ';

    private Project $project;
    private NotifierSpy $notifier;
    private EntityManagerInterface $entityManager;
    private MonitorConfig $hourly;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->notifier = new NotifierSpy();
        self::getContainer()->set(IssueNotifierInterface::class, $this->notifier);
        $this->project = self::createProject(self::getContainer());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->hourly = new MonitorConfig(new CrontabSchedule('0 * * * *', 'UTC'), 5, 30);
        $this->watch('09:50', '09:59');
    }

    public function testALateCheckInStillReportsTheMissedOne(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->watch('10:00', '11:05');

        $this->checkIn('b', CheckInStatus::Ok, '11:05:15');

        self::assertSame('Missed check-in: nightly-backup', $this->issue()->getTitle());
        self::assertStringContainsString('Expected at 2026-06-01 11:00:00 UTC', (string) $this->events()[0]->getMessage());
        self::assertSame([IssueChange::New], $this->changes());
        self::assertSame(IssueStatus::Resolved, $this->issue()->getStatus());
        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'12:00'), $this->monitor()->getNextExpectedAt());

        $this->watch('11:06', '11:30');
        self::assertSame(1, $this->issue()->getEventCount());
    }

    public function testACheckInAtTheEndOfTheMarginIsOnTime(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->watch('10:00', '11:04');

        $this->checkIn('b', CheckInStatus::Ok, '11:05');
        $this->watch('11:05', '11:30');

        self::assertSame([], $this->issues());
    }

    public function testAStartHandledAfterItsEndStillSetsTheSchedule(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:05', withConfig: false);
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');

        self::assertEquals($this->hourly->schedule, $this->monitor()->getSchedule());
        self::assertSame(5, $this->monitor()->getMarginMinutes());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'10:05'), $this->monitor()->getLastCheckInAt());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'11:00'), $this->monitor()->getNextExpectedAt());
    }

    public function testAnOldConfigurationDoesNotReplaceANewerOne(): void
    {
        $newer = $this->hourly->schedule;
        $this->checkIn('b', CheckInStatus::Ok, '10:05');

        $this->hourly = new MonitorConfig(new IntervalSchedule(10, IntervalUnit::Minute));
        $this->checkIn('a', CheckInStatus::Ok, '10:00');

        self::assertEquals($newer, $this->monitor()->getSchedule());
        self::assertSame(5, $this->monitor()->getMarginMinutes());
    }

    public function testAnOldCheckInWithTheSameScheduleDoesNotRepeatTheAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->checkIn('c', CheckInStatus::Ok, '10:05', withConfig: false);
        $this->watch('10:05', '11:10');
        self::assertSame(1, $this->issue()->getEventCount());

        $this->checkIn('b', CheckInStatus::Ok, '10:02');
        $this->watch('11:11', '11:20');

        self::assertSame(1, $this->issue()->getEventCount());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'12:00'), $this->monitor()->getNextExpectedAt());
    }

    public function testARunOverItsTimeBeforeANewerSuccessGivesNoAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');
        $this->watch('10:00', '10:30');
        $this->checkIn('b', CheckInStatus::Ok, '10:30:20');

        $this->watch('10:31', '10:40');

        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertSame([], $this->issues());
    }

    public function testTheLateEndOfARunBeforeANewerSuccessGivesNoAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');
        $this->checkIn('b', CheckInStatus::Ok, '10:30:10');
        $this->checkIn('a', CheckInStatus::Ok, '10:30:20');

        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertSame([], $this->issues());
    }

    public function testARunOverItsTimeAfterTheLastSuccessGivesAnAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');
        $this->watch('10:00', '10:20');
        $this->checkIn('b', CheckInStatus::Ok, '10:20');

        $this->watch('10:21', '10:40');

        self::assertSame(MonitorState::Timeout, $this->monitor()->getState());
        self::assertSame('Run over its maximum time: nightly-backup', $this->issue()->getTitle());
    }

    public function testAFullProjectAcceptsOnlyKnownMonitors(): void
    {
        $monitors = $this->entityManager->getRepository(Monitor::class);
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        self::fillMonitors(self::getContainer(), $this->project, Monitor::MAX_PER_PROJECT - 1);

        $this->checkIn('b', CheckInStatus::Error, '10:01', environment: 'staging');
        self::assertSame(Monitor::MAX_PER_PROJECT, $monitors->count(['project' => $this->project]));
        self::assertSame([], $this->issues());

        $this->checkIn('c', CheckInStatus::Error, '10:02');
        self::assertCount(1, $this->issues());

        $this->project = self::createProject(self::getContainer(), 'Other');
        $this->checkIn('d', CheckInStatus::Ok, '10:03');
        self::assertSame(1, $monitors->count(['project' => $this->project]));
    }

    public function testTheFirstCheckInCreatesAMonitor(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00:05');

        $monitor = $this->monitor();
        self::assertSame('nightly-backup', $monitor->getSlug());
        self::assertSame('production', $monitor->getEnvironment());
        self::assertEquals($this->hourly->schedule, $monitor->getSchedule());
        self::assertSame(5, $monitor->getMarginMinutes());
        self::assertSame(30, $monitor->getMaxRuntimeMinutes());
        self::assertSame(MonitorState::Waiting, $monitor->getState());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'10:00:05'), $monitor->getLastCheckInAt());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'11:00'), $monitor->getNextExpectedAt());

        $this->checkIn('a', CheckInStatus::Ok, '10:04');

        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertSame(1, $this->entityManager->getRepository(MonitorRun::class)->count([]));
        self::assertSame([], $this->issues());
    }

    public function testAMissedCheckInOpensOneIssueUntilTheNextGoodOne(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');

        $this->watch('10:00', '11:05');
        self::assertSame([], $this->issues());

        $this->watch('11:06', '12:30');
        $issue = $this->issue();
        self::assertSame('Missed check-in: nightly-backup', $issue->getTitle());
        self::assertSame('nightly-backup', $issue->getCulprit());
        self::assertSame(2, $issue->getEventCount());
        self::assertSame(MonitorState::Missed, $this->monitor()->getState());
        self::assertSame([IssueChange::New], $this->changes());
        self::assertStringContainsString('Expected at 2026-06-01 11:00:00 UTC (0 * * * * UTC), margin 5 min.', (string) $this->events()[0]->getMessage());

        $this->checkIn('b', CheckInStatus::InProgress, '13:00');
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
        $this->checkIn('b', CheckInStatus::Ok, '13:01');
        self::assertSame(IssueStatus::Resolved, $this->issue()->getStatus());
        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertCount(1, $this->notifier->calls);
    }

    public function testTheSameIssueReopensAfterAnotherFailure(): void
    {
        $this->checkIn('a', CheckInStatus::Error, '10:00');
        $this->checkIn('b', CheckInStatus::Ok, '11:00');
        $this->checkIn('c', CheckInStatus::Error, '12:00');

        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
        self::assertSame([IssueChange::New, IssueChange::Regression], $this->changes());
    }

    public function testAnErrorOpensAnIssueWithTheRelease(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');
        $this->checkIn('a', CheckInStatus::Error, '10:01');

        self::assertSame('Failed run: nightly-backup', $this->issue()->getTitle());
        self::assertSame('jobs@1.0.0', $this->issue()->getLastRelease());
        self::assertSame(MonitorState::Error, $this->monitor()->getState());
        self::assertEquals(['incident' => 'error', 'monitor' => 'nightly-backup'], $this->events()[0]->getTags());
    }

    public function testARunOverItsMaximumTimeOpensAnIssue(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');

        $this->watch('10:00', '10:30');
        self::assertSame([], $this->issues());

        $this->watch('10:31', '10:50');
        self::assertSame('Run over its maximum time: nightly-backup', $this->issue()->getTitle());
        self::assertSame(1, $this->issue()->getEventCount());
        self::assertSame(MonitorState::Timeout, $this->monitor()->getState());

        $this->checkIn('a', CheckInStatus::Ok, '10:51');
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());

        $this->checkIn('b', CheckInStatus::Ok, '11:00');
        self::assertSame(IssueStatus::Resolved, $this->issue()->getStatus());
        self::assertSame([IssueChange::New], $this->changes());
    }

    public function testARunThatEndsLateIsOverTimeEvenBeforeTheNextCheck(): void
    {
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');
        $this->checkIn('a', CheckInStatus::Ok, '10:30:20');

        self::assertSame(MonitorState::Timeout, $this->monitor()->getState());
        $this->watch('10:31', '10:40');
        self::assertSame(1, $this->issue()->getEventCount());
    }

    public function testALongStopOfTheWorkerGivesNoFalseAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->watch('10:00', '10:10');

        $this->checkIn('b', CheckInStatus::InProgress, '11:00');
        $this->claim('15:20');
        $this->checkIn('b', CheckInStatus::Ok, '11:10');
        $this->checkIn('c', CheckInStatus::Ok, '12:00');
        $this->evaluate('15:20');
        $this->watch('15:21', '15:59');
        self::assertSame([], $this->issues());

        $this->watch('16:00', '16:10');
        self::assertSame('Missed check-in: nightly-backup', $this->issue()->getTitle());
        self::assertSame(1, $this->issue()->getEventCount());
    }

    public function testCheckInsLostDuringAStopOfTheWholeServerGiveNoFalseAlarm(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->checkIn('b', CheckInStatus::InProgress, '10:05');
        $this->watch('10:05', '10:10');

        $this->watch('15:20', '16:05');

        self::assertSame([], $this->issues());
        self::assertEquals(new \DateTimeImmutable(self::DAY.'16:00'), $this->monitor()->getNextExpectedAt());
    }

    public function testAShortRestartDoesNotHideAMissedCheckIn(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->watch('10:00', '11:03');
        $this->watch('11:05', '11:10');

        self::assertCount(1, $this->issues());
    }

    public function testAQueueDelayIsNotAMissedCheckIn(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:00');
        $this->watch('10:00', '10:50');
        for ($minute = 51; $minute < 80; ++$minute) {
            $this->claim(self::time($minute));
        }

        $this->checkIn('b', CheckInStatus::Ok, '11:00');
        for ($minute = 51; $minute < 80; ++$minute) {
            $this->evaluate(self::time($minute));
        }

        self::assertSame([], $this->issues());
    }

    public function testAnOldCheckInDoesNotChangeTheState(): void
    {
        $this->checkIn('b', CheckInStatus::Ok, '11:00');
        $this->checkIn('a', CheckInStatus::Error, '10:00');

        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertSame([], $this->issues());
    }

    public function testAStartHandledAfterItsEndDoesNotOpenTheRunAgain(): void
    {
        $this->checkIn('a', CheckInStatus::Ok, '10:05');
        $this->checkIn('a', CheckInStatus::InProgress, '10:00');

        $this->watch('10:05', '10:59');

        self::assertSame(MonitorState::Ok, $this->monitor()->getState());
        self::assertSame([], $this->issues());
    }

    public function testARepeatedMessageCountsOnce(): void
    {
        $this->checkIn('a', CheckInStatus::Error, '10:00');
        $this->checkIn('a', CheckInStatus::Error, '10:00');
        $this->checkIn('b', CheckInStatus::Ok, '11:00');
        $this->claim('12:06');
        $this->evaluate('12:06');
        $this->evaluate('12:06');

        self::assertSame(1, $this->issue()->getEventCount());
        self::assertCount(1, $this->notifier->calls);
    }

    public function testAnIgnoredIssueStaysIgnored(): void
    {
        $this->checkIn('a', CheckInStatus::Error, '10:00');
        $this->issue()->ignore();
        $this->entityManager->flush();

        $this->checkIn('b', CheckInStatus::Ok, '11:00');

        self::assertSame(IssueStatus::Ignored, $this->issue()->getStatus());
    }

    public function testEnvironmentsHaveSeparateMonitorsAndIssues(): void
    {
        $this->checkIn('a', CheckInStatus::Error, '10:00');
        $this->checkIn('b', CheckInStatus::Error, '10:00', environment: 'staging');
        $this->checkIn('c', CheckInStatus::Ok, '11:00', environment: 'staging');

        $statuses = array_map(static fn (Issue $issue): IssueStatus => $issue->getStatus(), $this->issues());
        self::assertSame([IssueStatus::Unresolved, IssueStatus::Resolved], $statuses);
    }

    public function testAMonitorWithoutAScheduleWatchesOnlyItsRuns(): void
    {
        $this->hourly = new MonitorConfig(new IntervalSchedule(10, IntervalUnit::Minute));
        $this->checkIn('a', CheckInStatus::InProgress, '10:00', withConfig: false);

        self::assertNull($this->monitor()->getSchedule());
        self::assertNull($this->monitor()->getNextExpectedAt());
        $this->watch('10:00', '10:32');
        self::assertSame(MonitorState::Timeout, $this->monitor()->getState());

        $this->checkIn('b', CheckInStatus::Ok, '10:33');
        self::assertEquals(new \DateTimeImmutable(self::DAY.'10:43'), $this->monitor()->getNextExpectedAt());
    }

    public function testNothingIsJudgedBeforeTheFirstTick(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM monitor_watch');
        $this->checkIn('a', CheckInStatus::Ok, '10:00');

        $this->evaluate('12:00');

        self::assertSame([], $this->issues());
    }

    public function testDropsCheckInsForMissingProjects(): void
    {
        self::getContainer()->get(ProcessCheckInHandler::class)(new ProcessCheckIn(999999, new CheckIn(str_repeat('a', 32), 'nightly-backup', 'production', CheckInStatus::Error), new \DateTimeImmutable()));

        self::assertSame(0, $this->entityManager->getRepository(Monitor::class)->count([]));
    }

    private function checkIn(string $id, CheckInStatus $status, string $time, string $environment = 'production', bool $withConfig = true): void
    {
        $checkIn = new CheckIn(str_repeat($id, 32), 'nightly-backup', $environment, $status, 'jobs@1.0.0', $withConfig ? $this->hourly : null);

        self::getContainer()->get(ProcessCheckInHandler::class)(new ProcessCheckIn(self::projectId($this->project), $checkIn, new \DateTimeImmutable(self::DAY.$time)));
    }

    private function watch(string $from, string $to): void
    {
        for ($at = new \DateTimeImmutable(self::DAY.$from); $at <= new \DateTimeImmutable(self::DAY.$to); $at = $at->modify('+1 minute')) {
            $this->claim($at->format('H:i'));
            $this->evaluate($at->format('H:i'));
        }
    }

    private function claim(string $time): void
    {
        self::getContainer()->get(MonitorWatchRepository::class)->claimTick(new \DateTimeImmutable(self::DAY.$time));
    }

    private function evaluate(string $time): void
    {
        self::getContainer()->get(CheckMonitorsHandler::class)(new CheckMonitors(new \DateTimeImmutable(self::DAY.$time)));
    }

    private static function time(int $minutesAfterTen): string
    {
        return \sprintf('%d:%02d', 10 + intdiv($minutesAfterTen, 60), $minutesAfterTen % 60);
    }

    private function monitor(): Monitor
    {
        return $this->entityManager->getRepository(Monitor::class)->findOneBy(['project' => $this->project]) ?? throw new \LogicException('Monitor was not created.');
    }

    private function issue(): Issue
    {
        $issues = $this->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    /**
     * @return list<Issue>
     */
    private function issues(): array
    {
        return $this->entityManager->getRepository(Issue::class)->findBy(['project' => $this->project], ['id' => 'ASC']);
    }

    /**
     * @return list<Event>
     */
    private function events(): array
    {
        return $this->entityManager->getRepository(Event::class)->findBy(['project' => $this->project], ['id' => 'ASC']);
    }

    /**
     * @return list<IssueChange>
     */
    private function changes(): array
    {
        return array_column($this->notifier->calls, 1);
    }
}
