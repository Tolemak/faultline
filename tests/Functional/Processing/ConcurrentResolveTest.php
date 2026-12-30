<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\IssueAction;
use App\Enum\IssueStatus;
use App\Processing\IssueStatusChanger;
use App\Repository\IssueRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Runs the worker and the web application on separate database connections that commit for real.
 */
final class ConcurrentResolveTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private KernelInterface $workerKernel;
    private ContainerInterface $worker;
    private ContainerInterface $web;
    private Project $project;

    protected function setUp(): void
    {
        StaticDriver::setKeepStaticConnections(false);

        $this->workerKernel = self::bootKernel();
        $this->worker = self::getContainer();
        $this->bootSecondKernel();
        $this->web = self::getContainer();

        $this->project = self::createProject($this->worker);
        $this->record('Boom', '1.0.0');
        foreach ([$this->worker, $this->web] as $application) {
            self::connection($application)->executeStatement("SET lock_timeout = '200ms'");
        }
    }

    protected function tearDown(): void
    {
        try {
            self::connection($this->worker)->close();
            self::connection($this->web)->close();
            self::connection($this->web)->delete('project', ['id' => self::projectId($this->project)]);
        } finally {
            StaticDriver::setKeepStaticConnections(true);
            $this->workerKernel->shutdown();
            parent::tearDown();
        }
    }

    public function testResolveWaitsForAReleaseThatIsBeingRegistered(): void
    {
        $issue = self::issue($this->web);
        self::connection($this->worker)->beginTransaction();
        $this->record('Elsewhere', '2.0.0');

        self::assertWaitsForALock(fn () => $this->change($issue, IssueAction::ResolveInNextRelease));
    }

    public function testANewReleaseWaitsForTheResolveAndKnownOnesDoNot(): void
    {
        self::connection($this->web)->beginTransaction();
        $this->change(self::issue($this->web), IssueAction::ResolveInNextRelease);

        $this->record('Elsewhere', '1.0.0');
        self::assertWaitsForALock(fn () => $this->record('Elsewhere', '2.0.0'));
    }

    public function testStatusChangesWaitForAnEventOfTheSameIssue(): void
    {
        $issue = self::issue($this->web);
        self::connection($this->worker)->beginTransaction();
        $this->record('Boom', '1.0.0');

        self::assertWaitsForALock(fn () => $this->change($issue, IssueAction::Ignore));
    }

    public function testEventsWaitForAStatusChangeOfTheSameIssue(): void
    {
        self::connection($this->web)->beginTransaction();
        $this->change(self::issue($this->web), IssueAction::Resolve);

        self::assertWaitsForALock(fn () => $this->record('Boom', '1.0.0'));
    }

    public function testWorkerHoldingAnOpenIssueStillReportsTheRegression(): void
    {
        $seenByWorker = self::issue($this->worker);
        $this->change(self::issue($this->web), IssueAction::ResolveInNextRelease);
        self::assertSame(IssueStatus::Unresolved, $seenByWorker->getStatus());

        $this->record('Boom', '2.0.0');

        self::assertSame(IssueStatus::Unresolved, $this->storedIssue()->getStatus());
        self::assertNotNull($this->storedIssue()->getRegressedAt());
    }

    public function testResolvingAnIssueThatRegressedMeanwhileKeepsTheRegression(): void
    {
        $seenByWeb = self::issue($this->web);
        $this->change($seenByWeb, IssueAction::Resolve);
        $this->record('Boom', '2.0.0');
        self::assertSame(IssueStatus::Resolved, $seenByWeb->getStatus());
        self::assertNull($seenByWeb->getRegressedAt());

        $this->change($seenByWeb, IssueAction::Resolve);

        self::assertSame(IssueStatus::Resolved, $this->storedIssue()->getStatus());
        self::assertNotNull($this->storedIssue()->getRegressedAt());
    }

    /**
     * Forgets the first kernel without shutting it down, because its connection has to stay open.
     */
    private function bootSecondKernel(): void
    {
        self::$kernel = null;
        self::$booted = false;
        self::bootKernel();
    }

    private function record(string $message, string $release): void
    {
        self::seedEvent($this->worker, $this->project, ['message' => $message, 'release' => $release]);
    }

    private function change(Issue $issue, IssueAction $action): void
    {
        self::assertTrue($this->web->get(IssueStatusChanger::class)->change($issue, $action));
    }

    private function storedIssue(): Issue
    {
        $this->web->get(EntityManagerInterface::class)->clear();

        return self::issue($this->web);
    }

    private static function issue(ContainerInterface $application): Issue
    {
        return $application->get(IssueRepository::class)->findOneBy(['title' => 'Boom']) ?? throw new \LogicException('Issue was not recorded.');
    }

    private static function connection(ContainerInterface $application): Connection
    {
        return $application->get(EntityManagerInterface::class)->getConnection();
    }

    /**
     * @param callable(): void $action
     */
    private static function assertWaitsForALock(callable $action): void
    {
        $sqlState = null;
        try {
            $action();
        } catch (DriverException $e) {
            $sqlState = $e->getSQLState();
        }

        self::assertSame(self::LOCK_NOT_AVAILABLE, $sqlState);
    }
}
