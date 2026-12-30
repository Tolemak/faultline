<?php

declare(strict_types=1);

namespace App\Tests\Functional\Monitor;

use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Monitor\CheckIn;
use App\Monitor\CheckInRecorder;
use App\Tests\Support\ProjectFixtures;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Holds locks on one connection and records check-ins on another one, both committing for real.
 */
final class LockOrderTest extends KernelTestCase
{
    use ProjectFixtures;

    private KernelInterface $workerKernel;
    private ContainerInterface $worker;
    private Connection $other;
    private Project $project;

    protected function setUp(): void
    {
        StaticDriver::setKeepStaticConnections(false);

        $this->workerKernel = self::bootKernel();
        $this->worker = self::getContainer();
        self::$kernel = null;
        self::$booted = false;
        self::bootKernel();
        $this->other = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $this->project = self::createProject($this->worker);
        $this->record('1.0.0');
        $this->connection()->executeStatement("SET lock_timeout = '200ms'");
    }

    protected function tearDown(): void
    {
        try {
            if ($this->other->isTransactionActive()) {
                $this->other->rollBack();
            }
            $this->connection()->close();
            $this->other->delete('project', ['id' => self::projectId($this->project)]);
            $this->other->close();
        } finally {
            StaticDriver::setKeepStaticConnections(true);
            $this->workerKernel->shutdown();
            parent::tearDown();
        }
    }

    public function testANewReleaseTakesTheProjectBeforeTheMonitor(): void
    {
        $this->other->beginTransaction();
        $this->other->executeQuery('SELECT id FROM project FOR NO KEY UPDATE');
        $this->other->executeQuery('SELECT id FROM monitor FOR UPDATE');

        try {
            $this->record('2.0.0');
            self::fail('The check-in should wait for a lock.');
        } catch (DriverException $e) {
            self::assertStringContainsString('FROM project', $e->getQuery()?->getSQL() ?? '');
        }
    }

    public function testAKnownReleaseDoesNotTakeTheProject(): void
    {
        $this->other->beginTransaction();
        $this->other->executeQuery('SELECT id FROM project FOR NO KEY UPDATE');

        $this->record('1.0.0');

        self::assertSame(2, $this->connection()->fetchOne('SELECT COUNT(*) FROM monitor_run'));
    }

    private function record(string $release): void
    {
        $checkIn = new CheckIn(bin2hex(random_bytes(16)), 'backup', 'production', CheckInStatus::Error, $release);
        $this->worker->get(CheckInRecorder::class)->record($this->project, $checkIn, new \DateTimeImmutable());
    }

    private function connection(): Connection
    {
        return $this->worker->get(EntityManagerInterface::class)->getConnection();
    }
}
