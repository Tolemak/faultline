<?php

declare(strict_types=1);

namespace App\Tests\Functional\Migration;

use App\Entity\Issue;
use App\Enum\IssueStatus;
use App\Query\DigestQuery;
use App\Query\PipelineQuery;
use App\Repository\IssueRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class FirstReceivedBackfillTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private const string MIGRATION = 'DoctrineMigrations\Version20261229150000';

    public function testUsesStoredEventsOnlyWhenNoneWasPurged(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        $project = self::createProject($container);
        $happened = (new \DateTimeImmutable('2026-09-25 10:00'))->getTimestamp();
        self::seedEvent($container, $project, ['message' => 'Late', 'timestamp' => $happened], new \DateTimeImmutable('2026-09-27 10:00'));
        self::seedEvent($container, $project, ['message' => 'Purged'], new \DateTimeImmutable('2026-08-01 10:00'));
        self::seedEvent($container, $project, ['message' => 'Purged'], new \DateTimeImmutable('2026-09-27 11:00'));
        $connection->executeStatement("DELETE FROM event WHERE received_at < '2026-09-01'");

        foreach (['--down', '--up'] as $direction) {
            $this->migrate($direction);
        }

        self::assertSame(
            ['Late' => '2026-09-27 10:00:00', 'Purged' => '2026-08-01 10:00:00'],
            $connection->fetchAllKeyValue('SELECT title, first_received_at FROM issue ORDER BY title'),
        );
    }

    public function testResolvedIssuesAreBoundedByTheirLastReceivedEvent(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $project = self::createProject($container);
        $fastClock = (new \DateTimeImmutable('2026-09-27 10:30'))->getTimestamp();
        self::seedEvent($container, $project, ['message' => 'Done'], new \DateTimeImmutable('2026-09-26 10:00'));
        self::seedEvent($container, $project, ['message' => 'Done', 'timestamp' => $fastClock], new \DateTimeImmutable('2026-09-27 10:00'));
        self::seedEvent($container, $project, ['message' => 'Open'], new \DateTimeImmutable('2026-09-27 10:00'));
        $entityManager->getConnection()->executeStatement("UPDATE issue SET status = 'resolved' WHERE title = 'Done'");
        $entityManager->clear();

        foreach (['--down', '--up'] as $direction) {
            $this->migrate($direction);
        }

        self::assertSame(
            ['Done' => '2026-09-27 10:00:00', 'Open' => null],
            $entityManager->getConnection()->fetchAllKeyValue('SELECT title, resolved_at FROM issue ORDER BY title'),
        );

        $statuses = [];
        foreach (['2026-09-25 10:00', '2026-09-28 09:59'] as $happened) {
            self::seedEvent($container, $project, ['message' => 'Done', 'timestamp' => (new \DateTimeImmutable($happened))->getTimestamp()], new \DateTimeImmutable('2026-09-28 10:00'));
            $statuses[] = $container->get(IssueRepository::class)->findOneBy(['title' => 'Done'])?->getStatus();
        }
        self::assertSame([IssueStatus::Resolved, IssueStatus::Unresolved], $statuses);
    }

    public function testIssuesFromAWorkerWithTheOldCodeAreReportedAsNew(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO issue (project_id, fingerprint, title, level, status, first_seen, last_seen, event_count)
                VALUES (:project, 'old', 'From the old worker', 'error', 'unresolved', :seen, :seen, 1)
            SQL,
            ['project' => self::projectId(self::createProject($container)), 'seen' => (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s')],
        );

        $listed = $container->get(IssueRepository::class)->findForListing(null, new \DateTimeImmutable('-1 hour'), true, null, 10);
        self::assertSame(['From the old worker'], array_map(static fn (Issue $issue): string => $issue->getTitle(), $listed));

        $digest = (new DigestQuery($entityManager, $entityManager->getConnection(), new MockClock('+1 minute'), $this->createStub(UrlGeneratorInterface::class), new PipelineQuery($entityManager->getConnection())))->build();
        self::assertIsArray($digest['new_issues']);
        self::assertSame(['From the old worker'], array_column($digest['new_issues'], 'title'));
    }

    /**
     * Every run needs its own kernel, because Doctrine freezes a migration object after its first use.
     */
    private function migrate(string $direction): void
    {
        $tester = new CommandTester((new Application(self::createKernel()))->find('doctrine:migrations:execute'));
        $tester->execute(['versions' => [self::MIGRATION], $direction => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
    }
}
