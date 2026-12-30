<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\IssueAction;
use App\Enum\IssueStatus;
use App\Ingest\EventId;
use App\Notification\IssueNotifierInterface;
use App\Notification\TelegramBackoff;
use App\Notification\TelegramNotifier;
use App\Notification\ThrottledIssueNotifier;
use App\Processing\EventNormalizer;
use App\Processing\EventRecorder;
use App\Processing\IssueStatusChanger;
use App\Processing\IssueSummary;
use App\Repository\EventRepository;
use App\Repository\IssueDailyCountRepository;
use App\Repository\IssueRepository;
use App\Repository\ProjectReleaseRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\LoggerSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ResolveInNextReleaseTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EventSeeder;
    use ProjectFixtures;

    private Project $project;
    private EntityManagerInterface $entityManager;
    private ProjectReleaseRepository $releases;
    private MockHttpClient $telegram;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->telegram = new MockHttpClient();
        $this->clock = new MockClock('2026-09-27 10:00:00');
        Clock::set($this->clock);
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/1');
        $container->set(IssueNotifierInterface::class, new ThrottledIssueNotifier(
            new TelegramNotifier($this->telegram, $urls, new NullLogger(), '1:x', '-1'),
            $container->get(IssueRepository::class),
            $this->clock,
            new TelegramBackoff(new ArrayAdapter(), $this->clock),
            new NullLogger(),
        ));

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->releases = $container->get(ProjectReleaseRepository::class);
        $this->project = self::createProject($container);
    }

    public function testKnownReleasesDoNotReopenTheIssue(): void
    {
        $this->record('Boom', '2.0.0');
        $this->record('Elsewhere', '1.0.0');
        $this->resolveInNextRelease();

        $this->record('Boom', '2.0.0');
        $this->record('Boom', '1.0.0');

        self::assertTrue($this->issue()->isResolvedInNextRelease());
        self::assertSame(3, $this->issue()->getEventCount());
        self::assertSame(2, $this->telegram->getRequestsCount());
    }

    public function testNewReleaseReopensTheIssueAndNotifiesOnce(): void
    {
        $this->record('Boom', '2.0.0');
        $this->resolveInNextRelease();
        $this->clock->modify('+2 hours');

        $this->record('Boom', '1.0.0');
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
        self::assertNotNull($this->issue()->getRegressedAt());
        self::assertSame(2, $this->telegram->getRequestsCount());

        $this->clock->modify('+2 hours');
        $this->record('Boom', '1.0.0');
        self::assertSame(2, $this->telegram->getRequestsCount());
    }

    public function testReleaseFirstSeenInAnotherIssueAfterTheResolveReopens(): void
    {
        $this->record('Boom', '1.0.0');
        $this->resolveInNextRelease();

        $this->record('Elsewhere', '2.0.0');
        self::assertTrue($this->issue()->isResolvedInNextRelease());

        $this->record('Boom', '2.0.0');
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
    }

    public function testReleasesOfOtherProjectsAreNotKnown(): void
    {
        $this->record('Boom', '1.0.0');
        self::seedEvent(self::getContainer(), self::createProject(self::getContainer(), 'Other'), ['message' => 'Boom', 'release' => '2.0.0']);
        $this->resolveInNextRelease();

        $this->record('Boom', '2.0.0');

        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
    }

    public function testEventsWithoutAReleaseReopenTheIssue(): void
    {
        $this->record('Boom', '1.0.0');
        $this->resolveInNextRelease();

        $this->record('Boom', null);

        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
    }

    public function testPlainResolveReopensForKnownReleases(): void
    {
        $this->record('Boom', '1.0.0');
        $this->issue()->resolve($this->clock->now());
        $this->entityManager->flush();

        $this->record('Boom', '1.0.0');

        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
    }

    public function testRemembersReleasesAfterTheirEventsAreGone(): void
    {
        $this->record('Boom', '1.0.0');
        $this->record('Boom', '2.0.0');
        $this->entityManager->getConnection()->executeStatement("DELETE FROM event WHERE release = '1.0.0'");
        $this->resolveInNextRelease();

        $this->record('Boom', '1.0.0');

        self::assertTrue($this->issue()->isResolvedInNextRelease());
    }

    public function testWorkerHoldingAStaleIssueDoesNotNotifyAgain(): void
    {
        $this->record('Boom', '1.0.0');
        $this->resolveInNextRelease();
        $this->clock->modify('+2 hours');
        $stale = $this->issue();
        $this->reopenInAnotherWorker($stale, '2.0.0');
        self::assertTrue($stale->isResolvedInNextRelease());

        $this->record('Boom', '2.0.0');

        $this->entityManager->clear();
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
        self::assertSame(3, $this->issue()->getEventCount());
        self::assertSame(1, $this->telegram->getRequestsCount());
    }

    public function testRegistersAReleaseOnlyOnce(): void
    {
        self::assertSame(0, $this->releases->lockLatestId($this->project));

        $first = $this->releases->register($this->project, '2.0.0');
        $second = $this->releases->register($this->project, '1.0.0');

        self::assertGreaterThan($first, $second);
        self::assertSame($first, $this->releases->register($this->project, '2.0.0'));
        self::assertSame($second, $this->releases->lockLatestId($this->project));

        $stored = $this->releases->find($first) ?? throw new \LogicException('Release was not stored.');
        self::assertSame('2.0.0', $stored->getVersion());
        self::assertSame($this->project, $stored->getProject());
    }

    public function testReleasesOverTheLimitActLikeEventsWithoutARelease(): void
    {
        $this->record('Boom', '1.0.0');
        $this->fillReleases();
        $this->resolveInNextRelease();

        $this->record('Boom', '1.0.0');
        self::assertTrue($this->issue()->isResolvedInNextRelease());

        $this->record('Boom', '2.0.0');
        self::assertSame(IssueStatus::Unresolved, $this->issue()->getStatus());
        self::assertSame('2.0.0', $this->issue()->getLastRelease());
        self::assertSame(ProjectReleaseRepository::MAX_PER_PROJECT, $this->releases->count(['project' => $this->project]));
    }

    public function testWarnsAboutReleasesOverTheLimit(): void
    {
        $this->fillReleases();
        $logger = new LoggerSpy();
        $container = self::getContainer();
        $recorder = new EventRecorder(
            $this->entityManager,
            $container->get(IssueRepository::class),
            $container->get(EventRepository::class),
            $container->get(IssueDailyCountRepository::class),
            $this->releases,
            $logger,
            1000,
        );
        $at = $this->clock->now();
        $event = $container->get(EventNormalizer::class)->normalize(EventId::generate(), ['message' => 'Boom', 'release' => 'new'], $at);

        self::assertNotNull($recorder->record($this->project, $event, 'fingerprint', IssueSummary::of($event), $at));

        self::assertCount(1, $logger->records);
        self::assertSame(['project_id' => $this->project->getId(), 'limit' => ProjectReleaseRepository::MAX_PER_PROJECT], $logger->records[0][1]);
    }

    public function testStatusOfADeletedIssueCannotChange(): void
    {
        $this->record('Boom', '1.0.0');
        $issue = $this->issue();
        $this->entityManager->getConnection()->executeStatement('DELETE FROM issue');

        self::assertFalse(self::getContainer()->get(IssueStatusChanger::class)->change($issue, IssueAction::Resolve));
    }

    private function fillReleases(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO project_release (project_id, version)
             SELECT p.id, 'filler-' || n
             FROM project p
             CROSS JOIN generate_series(1, :limit - (SELECT COUNT(*) FROM project_release r WHERE r.project_id = :project)) n
             WHERE p.id = :project",
            ['limit' => ProjectReleaseRepository::MAX_PER_PROJECT, 'project' => $this->project->getId()],
            ['limit' => ParameterType::INTEGER, 'project' => ParameterType::INTEGER],
        );
    }

    private function record(string $message, ?string $release): void
    {
        self::seedEvent(self::getContainer(), $this->project, ['message' => $message, 'release' => $release], $this->clock->now());
    }

    private function resolveInNextRelease(): void
    {
        self::assertTrue(self::getContainer()->get(IssueStatusChanger::class)->change($this->issue(), IssueAction::ResolveInNextRelease));
    }

    private function reopenInAnotherWorker(Issue $issue, string $release): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->insert('project_release', ['project_id' => $this->project->getId(), 'version' => $release]);
        $connection->executeStatement(
            "UPDATE issue SET status = 'unresolved', resolved_after_release = NULL, event_count = event_count + 1, last_notified_at = :at WHERE id = :issue",
            ['at' => $this->clock->now()->format('Y-m-d H:i:s'), 'issue' => $issue->getId()],
        );
    }

    private function issue(): Issue
    {
        return self::getContainer()->get(IssueRepository::class)->findOneBy(['project' => $this->project, 'title' => 'Boom']) ?? throw new \LogicException('Issue was not recorded.');
    }
}
