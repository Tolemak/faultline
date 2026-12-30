<?php

declare(strict_types=1);

namespace App\Tests\Functional\Migration;

use App\Entity\Project;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ReleaseBackfillTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private const string MIGRATION = 'DoctrineMigrations\Version20261229130100';

    private Connection $connection;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->project = self::createProject(self::getContainer());
    }

    public function testRestoresReleasesInTheOrderTheyWereSeen(): void
    {
        $this->record('2.0.0', '2026-09-27 10:00:00');
        $this->record('1.0.0', '2026-09-27 11:00:00');
        $this->connection->executeStatement('DELETE FROM project_release');

        $this->runBackfill();

        self::assertSame(['2.0.0', '1.0.0'], array_values($this->releases()));
    }

    public function testAnotherRunAddsOnlyMissingReleases(): void
    {
        $this->record('1.0.0', '2026-09-27 10:00:00');
        $this->record('2.0.0', '2026-09-27 11:00:00');
        $this->connection->executeStatement("DELETE FROM project_release WHERE version = '2.0.0'");
        $known = $this->releases();

        $this->runBackfill();
        $filled = $this->releases();
        $this->runBackfill();

        self::assertSame(['1.0.0', '2.0.0'], array_values($filled));
        self::assertSame($known, array_intersect_key($filled, $known));
        self::assertSame($filled, $this->releases());
    }

    public function testSkipsReleasesThatAreNotPlainVersionNames(): void
    {
        $this->record('app@1.0.0+5', '2026-09-27 10:00:00');
        $this->record('token=abc', '2026-09-27 11:00:00');
        $this->record('user:hunter2@example.org', '2026-09-27 12:00:00');
        self::assertSame(['app@1.0.0+5'], array_values($this->releases()));
        $this->connection->executeStatement('DELETE FROM project_release');

        $this->runBackfill();

        self::assertSame(['app@1.0.0+5'], array_values($this->releases()));
    }

    private function record(string $release, string $at): void
    {
        self::seedEvent(self::getContainer(), $this->project, ['message' => 'Boom', 'release' => $release], new \DateTimeImmutable($at));
    }

    /**
     * Every run needs its own kernel, because Doctrine freezes a migration object after its first use.
     */
    private function runBackfill(): void
    {
        foreach (['--down', '--up'] as $direction) {
            $tester = new CommandTester((new Application(self::createKernel()))->find('doctrine:migrations:execute'));
            $tester->execute(['versions' => [self::MIGRATION], $direction => true], ['interactive' => false]);
            $tester->assertCommandIsSuccessful();
        }
    }

    /**
     * @return array<mixed>
     */
    private function releases(): array
    {
        return $this->connection->fetchAllKeyValue('SELECT id, version FROM project_release ORDER BY id');
    }
}
