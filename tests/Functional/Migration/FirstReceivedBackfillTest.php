<?php

declare(strict_types=1);

namespace App\Tests\Functional\Migration;

use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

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
