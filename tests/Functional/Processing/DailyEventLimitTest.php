<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Issue;
use App\Entity\Project;
use App\Maintenance\Purger;
use App\Notification\IssueChange;
use App\Notification\IssueNotifierInterface;
use App\Query\DigestQuery;
use App\Query\EventQuery;
use App\Query\IssueQuery;
use App\Query\ProjectOverviewQuery;
use App\Repository\IssueRepository;
use App\Repository\ProjectRepository;
use App\Tests\Support\AdminFixtures;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\NotifierSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DailyEventLimitTest extends WebTestCase
{
    use AdminFixtures;
    use EventSeeder;
    use ProjectFixtures;

    private KernelBrowser $client;
    private Project $project;
    private NotifierSpy $notifier;

    protected function tearDown(): void
    {
        unset($_SERVER['ISSUE_DAILY_EVENT_LIMIT'], $_ENV['ISSUE_DAILY_EVENT_LIMIT']);
        parent::tearDown();
    }

    public function testOnlyRaisesCountersOverTheLimit(): void
    {
        $this->boot(2);
        foreach (['10:00', '10:10', '10:20', '11:30', '11:40'] as $time) {
            $this->seed('2026-09-27 '.$time);
        }

        $issue = $this->issue();
        self::assertSame(['2026-09-27 10:00:00', '2026-09-27 10:10:00'], $this->storedEvents());
        self::assertSame(5, $issue->getEventCount());
        self::assertSame('2026-09-27 11:40', $issue->getLastSeen()->format('Y-m-d H:i'));
        self::assertSame(['2026-09-27' => 5], $this->connection()->fetchAllKeyValue('SELECT day, count FROM issue_daily_count'));
        self::assertSame(
            [['hour' => '2026-09-27 10:00:00', 'count' => 1, 'last_received_at' => '2026-09-27 10:20:00'], ['hour' => '2026-09-27 11:00:00', 'count' => 2, 'last_received_at' => '2026-09-27 11:40:00']],
            $this->connection()->fetchAllAssociative('SELECT hour, count, last_received_at FROM issue_skipped_count ORDER BY hour'),
        );
        self::assertSame(3, self::getContainer()->get(EventQuery::class)->countSkipped($issue));
        self::assertCount(1, $this->notifier->calls);
    }

    public function testAlwaysStoresTheFirstEventAndRegressions(): void
    {
        $this->boot(1);
        $this->seed('2026-09-27 10:00');
        $this->seed('2026-09-27 10:10');
        $this->issue()->resolve(new \DateTimeImmutable('2026-09-27 11:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->seed('2026-09-27 12:00');
        $this->seed('2026-09-27 12:10');
        self::seedEvent(self::getContainer(), $this->project, ['message' => 'Other'], new \DateTimeImmutable('2026-09-27 12:20'));

        self::assertSame(['2026-09-27 10:00:00', '2026-09-27 12:00:00', '2026-09-27 12:20:00'], $this->storedEvents());
        self::assertSame(4, $this->issue()->getEventCount());
        self::assertSame([IssueChange::New, IssueChange::Regression, IssueChange::New], array_column($this->notifier->calls, 1));
        self::assertSame(
            1,
            $this->connection()->fetchOne("SELECT COUNT(*) FROM event e JOIN issue i ON i.pending_event_id = e.event_id WHERE i.title = 'Loop'"),
        );
    }

    public function testStoresEventsAgainOnANewDay(): void
    {
        $this->boot(1);
        foreach (['2026-09-27 23:58', '2026-09-27 23:59', '2026-09-28 00:00', '2026-09-28 00:01'] as $receivedAt) {
            $this->seed($receivedAt);
        }

        self::assertSame(['2026-09-27 23:58:00', '2026-09-28 00:00:00'], $this->storedEvents());
        self::assertSame(4, $this->issue()->getEventCount());
    }

    public function testZeroMeansNoLimit(): void
    {
        $this->boot(0);
        for ($i = 0; $i < 3; ++$i) {
            $this->seed('2026-09-27 10:00');
        }

        self::assertCount(3, $this->storedEvents());
        self::assertSame(0, self::getContainer()->get(EventQuery::class)->countSkipped($this->issue()));
    }

    public function testChartsAndDigestCountSkippedEvents(): void
    {
        $this->boot(1);
        foreach (['2026-09-26 08:00', '2026-09-26 08:10', '2026-09-27 10:00', '2026-09-27 10:10', '2026-09-27 11:10', '2026-09-27 11:20'] as $receivedAt) {
            $this->seed($receivedAt);
        }
        $container = self::getContainer();
        $clock = new MockClock('2026-09-27 11:30:00 UTC');
        $entityManager = $container->get(EntityManagerInterface::class);

        $overview = (new ProjectOverviewQuery($container->get(ProjectRepository::class), $this->connection(), $clock))->all()[0];
        self::assertSame([2, 2], \array_slice($overview->hourly, -2));
        self::assertSame(4, array_sum($overview->hourly));

        $digest = (new DigestQuery($entityManager, $this->connection(), $clock, $this->createStub(UrlGeneratorInterface::class)))->build();
        self::assertSame(['events' => 4, 'open_issues' => 1], $digest['totals']);
        self::assertIsArray($digest['top_issues']);
        self::assertSame([4], array_column($digest['top_issues'], 'events_in_window'));

        $issue = $this->issue();
        self::assertSame([2, 4], \array_slice((new IssueQuery($entityManager, $clock))->trends([$issue])[(int) $issue->getId()], -2));
    }

    public function testListingSeesAnIssueWhoseLatestEventsWereSkipped(): void
    {
        $this->boot(1);
        $this->seed('2026-09-27 10:00');
        $this->seed('2026-09-27 15:00');
        $issues = self::getContainer()->get(IssueRepository::class);

        self::assertCount(1, $issues->findForListing(null, new \DateTimeImmutable('2026-09-27 14:00'), false, null, 10));
        self::assertSame([], $issues->findForListing(null, new \DateTimeImmutable('2026-09-27 15:01'), false, null, 10));
    }

    public function testPurgeKeepsAnIssueUntilItsSkippedEventsExpire(): void
    {
        $this->boot(1);
        $this->seed('2026-09-01 08:00');
        $this->seed('2026-09-01 20:00');

        self::assertSame(0, $this->purge('2026-10-01 12:00:00 UTC'));
        self::assertSame([], $this->storedEvents());
        self::assertSame(1, $this->purge('2026-10-01 21:00:00 UTC'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM issue_skipped_count'));
    }

    public function testPagesSayThatStoredEventsAreASample(): void
    {
        $this->boot(1);
        $this->client->loginUser(self::createAdmin(self::getContainer()));
        $this->seed('2026-09-27 10:00');
        $url = '/projects/shop/issues/'.$this->issue()->getId();
        $this->client->request('GET', $url);
        self::assertSelectorNotExists('#issue-sampled');
        $this->client->request('GET', '/projects/shop/issues');
        self::assertSelectorNotExists('#filters-sampled');

        $project = self::getContainer()->get(ProjectRepository::class)->findOneBySlug('shop') ?? throw new \LogicException('Project not found.');
        self::seedEvent(self::getContainer(), $project, ['message' => 'Loop'], new \DateTimeImmutable('2026-09-27 10:10'));

        $this->client->request('GET', $url);
        self::assertSelectorTextContains('#issue-sampled', '1 event over the daily limit was counted but not stored.');
        self::assertSelectorTextContains('.readings', '2');
        self::assertSelectorTextContains('.event__head .pager', '1 of 1');
        $this->client->request('GET', '/projects/shop/issues');
        self::assertSelectorExists('#filters-sampled');
    }

    private function boot(int $limit): void
    {
        $_SERVER['ISSUE_DAILY_EVENT_LIMIT'] = $_ENV['ISSUE_DAILY_EVENT_LIMIT'] = (string) $limit;
        $this->client = static::createClient();
        $this->notifier = new NotifierSpy();
        self::getContainer()->set(IssueNotifierInterface::class, $this->notifier);
        $this->project = self::createProject(self::getContainer());
    }

    private function seed(string $receivedAt): void
    {
        self::seedEvent(self::getContainer(), $this->project, ['message' => 'Loop'], new \DateTimeImmutable($receivedAt));
    }

    private function purge(string $now): int
    {
        return (new Purger(self::getContainer()->get(ProjectRepository::class), $this->connection(), new MockClock($now)))->purge()->issues;
    }

    private function issue(): Issue
    {
        return self::getContainer()->get(IssueRepository::class)->findOneBy(['title' => 'Loop']) ?? throw new \LogicException('Issue not found.');
    }

    /**
     * @return list<mixed>
     */
    private function storedEvents(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT received_at FROM event ORDER BY received_at, id');
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
