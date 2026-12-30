<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\IssueDailyCount;
use App\Enum\IssueStatus;
use App\Notification\IssueNotifierInterface;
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
        self::assertStringContainsString('Deleted 2 events, 1 issues and 1 failed messages.', $tester->getDisplay());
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
