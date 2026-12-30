<?php

declare(strict_types=1);

namespace App\Tests\Functional\Processing;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\IssueDailyCount;
use App\Entity\Project;
use App\Enum\IssueStatus;
use App\Enum\Level;
use App\Message\ProcessEvent;
use App\Notification\IssueChange;
use App\Notification\IssueNotifierInterface;
use App\Processing\EventRecorder;
use App\Processing\Grouper;
use App\Processing\IssueSummary;
use App\Processing\ProcessEventHandler;
use App\Processing\Scrubber;
use App\Repository\EventRepository;
use App\Repository\IssueDailyCountRepository;
use App\Repository\IssueRepository;
use App\Tests\Support\NotifierSpy;
use App\Tests\Support\ProjectFixtures;
use App\Tests\Unit\Processing\EventFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProcessEventHandlerTest extends KernelTestCase
{
    use ProjectFixtures;

    private Project $project;
    private NotifierSpy $notifier;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->notifier = new NotifierSpy();
        self::getContainer()->set(IssueNotifierInterface::class, $this->notifier);
        $this->project = self::createProject(self::getContainer());

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testCreatesAnIssueEventAndDailyCount(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload() + [
            'level' => 'fatal',
            'release' => 'shop@1.0.0',
            'environment' => 'production',
            'request' => ['url' => 'https://shop.example.com/pay?token=abc', 'headers' => ['Authorization' => 'Bearer x', 'Accept' => 'json']],
            'user' => ['id' => '1', 'ip_address' => '192.0.2.4'],
            'extra' => ['password' => 'hunter2'],
        ]);

        $issues = $this->issues();
        self::assertCount(1, $issues);
        $issue = $issues[0];
        self::assertSame('TypeError: Cannot read id', $issue->getTitle());
        self::assertSame('app/orders in load', $issue->getCulprit());
        self::assertSame(Level::Fatal, $issue->getLevel());
        self::assertSame('shop@1.0.0', $issue->getLastRelease());
        self::assertSame(1, $issue->getEventCount());
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());

        $event = $this->events()[0];
        self::assertSame('a0000000000000000000000000000001', $event->getEventId());
        self::assertSame('production', $event->getEnvironment());
        self::assertSame(['id' => '1'], $event->getUser());
        self::assertSame(['password' => Scrubber::FILTERED], $event->getExtra());
        self::assertSame(['Accept' => 'json'], ($event->getRequest() ?? [])['headers'] ?? null);
        self::assertSame('https://shop.example.com/pay?token=[filtered]', ($event->getRequest() ?? [])['url'] ?? null);

        $counts = $this->entityManager->getRepository(IssueDailyCount::class)->findAll();
        self::assertCount(1, $counts);
        self::assertSame(1, $counts[0]->getCount());
        self::assertSame('2026-09-27', $counts[0]->getDay()->format('Y-m-d'));

        self::assertCount(1, $this->notifier->calls);
        self::assertSame(IssueChange::New, $this->notifier->calls[0][1]);
    }

    public function testStoresAnEventWithANumberTooBigForAFloat(): void
    {
        $handler = self::getContainer()->get(ProcessEventHandler::class);
        $handler(new ProcessEvent((int) $this->project->getId(), 'a0000000000000000000000000000009', '{"message":"Big","extra":{"x":1e999},"contexts":{"c":{"y":-1e999}}}', new \DateTimeImmutable()));

        self::assertSame(['x' => 'INF'], $this->events()[0]->getExtra());
    }

    public function testStripsNulBytesThatPostgresCannotStore(): void
    {
        $this->process('a0000000000000000000000000000009', [
            'message' => "Broken\0 input",
            'tags' => ["k\0ey" => "va\0lue"],
            'extra' => ["no\0te" => ['nested' => "x\0y"]],
        ]);

        self::assertSame('Broken input', $this->issues()[0]->getTitle());
        $event = $this->events()[0];
        self::assertSame('Broken input', $event->getMessage());
        self::assertSame(['key' => 'value'], $event->getTags());
        self::assertSame(['note' => ['nested' => 'xy']], $event->getExtra());
    }

    public function testGroupsSimilarEventsIntoOneIssue(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload(10));
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload(99));

        $issues = $this->issues();
        self::assertCount(1, $issues);
        self::assertSame(2, $issues[0]->getEventCount());
        self::assertCount(2, $this->events());
        self::assertSame(2, $this->entityManager->getRepository(IssueDailyCount::class)->findAll()[0]->getCount());
        self::assertCount(1, $this->notifier->calls);
    }

    public function testIgnoresDuplicateEventIds(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());

        self::assertCount(1, $this->events());
        self::assertSame(1, $this->issues()[0]->getEventCount());
    }

    public function testIncrementsTheStoredEventCountWhenTheManagedIssueIsStale(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $issue = $this->issues()[0];
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE issue SET event_count = 2 WHERE id = :issue',
            ['issue' => $issue->getId()],
        );
        self::assertSame(1, $issue->getEventCount());

        $this->process('a0000000000000000000000000000002', $this->exceptionPayload() + ['level' => 'fatal']);

        self::assertSame(3, $issue->getEventCount());
        $this->entityManager->refresh($issue);
        self::assertSame(3, $issue->getEventCount());
        self::assertSame(Level::Fatal, $issue->getLevel());
    }

    public function testReopensResolvedIssuesAsRegressions(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $issue = $this->issues()[0];
        $issue->resolve();
        $this->entityManager->flush();

        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());

        $this->entityManager->refresh($issue);
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertSame(IssueChange::Regression, $this->notifier->calls[1][1] ?? null);
    }

    public function testSeparatesDifferentProblems(): void
    {
        $this->process('a0000000000000000000000000000001', ['message' => 'Queue full']);
        $this->process('a0000000000000000000000000000002', ['message' => 'Disk full']);

        self::assertCount(2, $this->issues());
    }

    public function testMovesAnOldIssueToTheNewFingerprintWithoutAnAlert(): void
    {
        $old = $this->oldIssue('3f9a1c2b');

        $this->process('a0000000000000000000000000000001', $this->builtPayload('3f9a1c2b'));
        $this->process('a0000000000000000000000000000002', $this->builtPayload('9c1d4e5f'));

        $issues = $this->issues();
        self::assertCount(1, $issues);
        self::assertSame($old->getId(), $issues[0]->getId());
        self::assertSame($this->fingerprint('3f9a1c2b'), $issues[0]->getFingerprint());
        self::assertSame(2, $issues[0]->getEventCount());
        self::assertSame([], $this->notifier->calls);
        self::assertSame('https://shop.example.com/assets/app-3f9a1c2b.js', $this->events()[0]->getException()[0]['frames'][0]['filename'] ?? null);
    }

    public function testMovedResolvedIssuesStillRegress(): void
    {
        $this->oldIssue('3f9a1c2b')->resolve();
        $this->entityManager->flush();

        $this->process('a0000000000000000000000000000001', $this->builtPayload('3f9a1c2b'));

        self::assertCount(1, $this->notifier->calls);
        self::assertSame(IssueChange::Regression, $this->notifier->calls[0][1]);
    }

    #[DataProvider('buildOrders')]
    public function testTheFirstOfTwoOldIssuesWithAnEventMoves(string $first, string $second): void
    {
        $issues = ['3f9a1c2b' => $this->oldIssue('3f9a1c2b'), '9c1d4e5f' => $this->oldIssue('9c1d4e5f')];
        $secondFingerprint = $issues[$second]->getFingerprint();

        foreach ([$first, $second, $first, '5e6f7a8b'] as $index => $build) {
            $this->process(\sprintf('a%031d', $index), $this->builtPayload($build));
        }

        self::assertCount(2, $this->issues());
        self::assertSame($this->fingerprint($first), $issues[$first]->getFingerprint());
        self::assertSame($secondFingerprint, $issues[$second]->getFingerprint());
        self::assertSame(3, $issues[$first]->getEventCount());
        self::assertSame(1, $issues[$second]->getEventCount());
        self::assertSame([], $this->notifier->calls);
    }

    #[DataProvider('buildOrders')]
    public function testAResolvedOldIssueRegressesAfterAnotherOneHasMoved(string $moved, string $resolved): void
    {
        $issues = ['3f9a1c2b' => $this->oldIssue('3f9a1c2b'), '9c1d4e5f' => $this->oldIssue('9c1d4e5f')];
        $issues[$resolved]->resolve();
        $this->entityManager->flush();

        $this->process('a0000000000000000000000000000001', $this->builtPayload($moved));
        $this->process('a0000000000000000000000000000002', $this->builtPayload($resolved));

        self::assertSame(IssueStatus::Unresolved, $issues[$resolved]->getStatus());
        self::assertSame([[$issues[$resolved], IssueChange::Regression]], $this->notifier->calls);
    }

    #[DataProvider('buildOrders')]
    public function testAMovedIssueRegressesAfterAnEventOfAnotherOldIssue(string $moved, string $other): void
    {
        $issues = ['3f9a1c2b' => $this->oldIssue('3f9a1c2b'), '9c1d4e5f' => $this->oldIssue('9c1d4e5f')];
        $this->process('a0000000000000000000000000000001', $this->builtPayload($moved));
        $issues[$moved]->resolve();
        $this->entityManager->flush();

        $this->process('a0000000000000000000000000000002', $this->builtPayload($other));
        $this->process('a0000000000000000000000000000003', $this->builtPayload($moved));

        self::assertSame(IssueStatus::Unresolved, $issues[$moved]->getStatus());
        self::assertSame([[$issues[$moved], IssueChange::Regression]], $this->notifier->calls);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function buildOrders(): iterable
    {
        yield 'newer build first' => ['9c1d4e5f', '3f9a1c2b'];
        yield 'older build first' => ['3f9a1c2b', '9c1d4e5f'];
    }

    public function testAnOldIssueIsNotFoundFromAnotherAddress(): void
    {
        $old = $this->oldIssue('3f9a1c2b');

        $this->process('a0000000000000000000000000000001', $this->builtPayload('3f9a1c2b', 'https://cdn.example.com'));

        self::assertCount(2, $this->issues());
        self::assertSame(0, $old->getEventCount());
        self::assertSame(IssueChange::New, $this->notifier->calls[0][1] ?? null);
    }

    public function testKeepsTheMoveOfAFasterWorker(): void
    {
        $grouper = new Grouper();
        $frames = [['filename' => '/assets/app-3f9a1c2b.js', 'function' => 't', 'in_app' => true]];
        $winner = EventFactory::normalized(EventFactory::exception('TypeError', 'Cannot read id', $frames));
        $loser = EventFactory::normalized(EventFactory::exception('TypeError', 'Cannot read name', $frames));
        $oldFingerprint = $grouper->previousFingerprint($winner);
        self::assertSame($oldFingerprint, $grouper->previousFingerprint($loser));
        self::assertNotSame($grouper->fingerprint($winner), $grouper->fingerprint($loser));

        $old = new Issue($this->project, $oldFingerprint, 'TypeError: Cannot read id', null, Level::Error, new \DateTimeImmutable('2026-09-20 10:00'));
        $this->entityManager->persist($old);
        $this->entityManager->flush();

        $registry = self::getContainer()->get(ManagerRegistry::class);
        $issues = new class($registry, $oldFingerprint, $grouper->fingerprint($winner)) extends IssueRepository {
            public function __construct(ManagerRegistry $registry, private readonly string $from, private readonly string $to)
            {
                parent::__construct($registry);
            }

            public function findOneByFingerprint(Project $project, string $fingerprint): ?Issue
            {
                $issue = parent::findOneByFingerprint($project, $fingerprint);
                if ($fingerprint === $this->from) {
                    $this->getEntityManager()->getConnection()->executeStatement(
                        'UPDATE issue SET fingerprint = :to WHERE fingerprint = :from',
                        ['to' => $this->to, 'from' => $this->from],
                    );
                }

                return $issue;
            }
        };
        $recorder = new EventRecorder($this->entityManager, $issues, new EventRepository($registry), new IssueDailyCountRepository($registry));

        $recorded = $recorder->record($this->project, $loser, $grouper->fingerprint($loser), IssueSummary::of($loser), new \DateTimeImmutable('2026-09-27 10:00'), $oldFingerprint);

        self::assertNotNull($recorded);
        self::assertSame(IssueChange::New, $recorded->change);
        self::assertSame($grouper->fingerprint($loser), $recorded->issue->getFingerprint());
        $this->entityManager->refresh($old);
        self::assertSame($grouper->fingerprint($winner), $old->getFingerprint());
        self::assertSame(0, $old->getEventCount());
    }

    public function testUsesAnIssueThatAnotherWorkerHasMoved(): void
    {
        $old = $this->oldIssue('3f9a1c2b');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE issue SET fingerprint = :fingerprint WHERE id = :issue',
            ['fingerprint' => $this->fingerprint('3f9a1c2b'), 'issue' => $old->getId()],
        );
        $this->entityManager->refresh($old);

        $this->process('a0000000000000000000000000000001', $this->builtPayload('3f9a1c2b'));

        self::assertCount(1, $this->issues());
        self::assertSame(1, $old->getEventCount());
        self::assertSame([], $this->notifier->calls);
    }

    public function testDropsEventsForMissingProjects(): void
    {
        $this->handler()(new ProcessEvent(999999, 'a0000000000000000000000000000001', '{"message":"x"}', new \DateTimeImmutable('2026-09-27 10:00')));

        self::assertSame([], $this->issues());
    }

    public function testDropsUndecodablePayloads(): void
    {
        $this->handler()(new ProcessEvent(self::projectId($this->project), 'a0000000000000000000000000000001', '[1,2]', new \DateTimeImmutable('2026-09-27 10:00')));

        self::assertSame([], $this->issues());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function process(string $eventId, array $payload): void
    {
        $this->handler()(new ProcessEvent(self::projectId($this->project), $eventId, json_encode($payload, \JSON_THROW_ON_ERROR), new \DateTimeImmutable('2026-09-27 10:00')));
    }

    private function handler(): ProcessEventHandler
    {
        return self::getContainer()->get(ProcessEventHandler::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function exceptionPayload(int $line = 10): array
    {
        return ['exception' => ['values' => [[
            'type' => 'TypeError',
            'value' => 'Cannot read id',
            'stacktrace' => ['frames' => [
                ['module' => 'vendor/http', 'function' => 'handle', 'lineno' => 5, 'in_app' => false],
                ['module' => 'app/orders', 'function' => 'load', 'lineno' => $line, 'in_app' => true],
            ]],
        ]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function builtPayload(string $hash, string $host = 'https://shop.example.com'): array
    {
        return EventFactory::exception('TypeError', 'Cannot read id', [
            ['filename' => $host.'/assets/app-'.$hash.'.js', 'function' => 'submitCheckout', 'in_app' => true],
        ]);
    }

    private function fingerprint(string $hash): string
    {
        return (new Grouper())->fingerprint(EventFactory::normalized($this->builtPayload($hash)));
    }

    private function oldIssue(string $hash): Issue
    {
        $fingerprint = (new Grouper())->previousFingerprint(EventFactory::normalized($this->builtPayload($hash)));
        $issue = new Issue($this->project, $fingerprint, 'TypeError: Cannot read id', null, Level::Error, new \DateTimeImmutable('2026-09-20 10:00'));
        $this->entityManager->persist($issue);
        $this->entityManager->flush();

        return $issue;
    }

    /**
     * @return list<Issue>
     */
    private function issues(): array
    {
        return $this->entityManager->getRepository(Issue::class)->findBy(['project' => $this->project]);
    }

    /**
     * @return list<Event>
     */
    private function events(): array
    {
        return $this->entityManager->getRepository(Event::class)->findBy(['project' => $this->project]);
    }
}
