<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Two real connections: the drop runs in another process while this one holds the row, so the data is committed and removed afterwards.
 */
#[SkipDatabaseRollback]
final class DropRaceTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    public function testARegressionCommittedWhileTheDropWaitsForTheRowSurvives(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        $project = self::createProject($container, 'Race');

        try {
            self::seedEvent($container, $project, ['message' => 'Boom'], new \DateTimeImmutable('-1 hour'));
            $connection->beginTransaction();
            $connection->executeStatement("UPDATE issue SET pending_event_id = 'fresh', regressed_at = CURRENT_TIMESTAMP + INTERVAL '1 hour' WHERE project_id = ?", [self::projectId($project)]);
            $drop = new Process([\PHP_BINARY, __DIR__.'/../../Support/drop_waiting_alerts.php']);
            $drop->start();
            $this->waitForABlockedQuery($connection, $drop);
            $connection->commit();
            $drop->wait();

            self::assertSame('0', $drop->getOutput(), $drop->getErrorOutput());
            self::assertSame('fresh', $connection->fetchOne('SELECT pending_event_id FROM issue WHERE project_id = ?', [self::projectId($project)]));
        } finally {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->executeStatement('DELETE FROM project WHERE id = ?', [self::projectId($project)]);
        }
    }

    private function waitForABlockedQuery(Connection $connection, Process $process): void
    {
        for ($attempt = 0; $attempt < 500; ++$attempt) {
            // The statistics are otherwise a snapshot kept until the transaction ends.
            $connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            if ($connection->fetchOne("SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'") > 0) {
                return;
            }
            self::assertTrue($process->isRunning(), $process->getOutput().$process->getErrorOutput());
            usleep(20_000);
        }

        self::fail('The drop did not wait for the row.');
    }
}
