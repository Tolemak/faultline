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
use App\Processing\ProcessEventHandler;
use App\Processing\Scrubber;
use App\Repository\IssueRepository;
use App\Tests\Support\NotifierSpy;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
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

    public function testStoresScrubbedBreadcrumbs(): void
    {
        $this->process('a0000000000000000000000000000001', [
            'message' => 'Boom',
            'timestamp' => 1790496000.123,
            'breadcrumbs' => ['values' => [
                ['timestamp' => 1790495999.5, 'type' => 'http', 'category' => 'fetch', 'data' => ['url' => 'https://shop.example.com/pay?token=abc', 'secret' => 'x']],
                ['message' => 'Card 4111 1111 1111 1111 declined', 'level' => 'error'],
            ]],
        ]);
        $this->process('a0000000000000000000000000000002', ['message' => 'Boom']);
        $this->entityManager->clear();

        $events = $this->entityManager->getRepository(Event::class)->findBy([], ['id' => 'ASC']);
        self::assertEquals([
            ['timestamp' => '2026-09-27T07:59:59.500+00:00', 'offset' => -0.623, 'type' => 'http', 'category' => 'fetch', 'level' => 'info', 'message' => null, 'data' => ['url' => 'https://shop.example.com/pay?token=[filtered]', 'secret' => Scrubber::FILTERED]],
            ['timestamp' => null, 'offset' => null, 'type' => null, 'category' => null, 'level' => 'error', 'message' => 'Card [card] declined', 'data' => []],
        ], $events[0]->getBreadcrumbs());
        self::assertSame([], $events[1]->getBreadcrumbs());
    }

    public function testBreadcrumbsColumnIsEmptyForRowsWrittenWithoutIt(): void
    {
        $this->process('a0000000000000000000000000000001', ['message' => 'Boom', 'breadcrumbs' => [['message' => 'step']]]);
        $this->entityManager->getConnection()->executeStatement('UPDATE event SET breadcrumbs = DEFAULT');
        $this->entityManager->clear();

        $events = $this->entityManager->getRepository(Event::class)->findAll();
        self::assertCount(1, $events);
        self::assertSame([], $events[0]->getBreadcrumbs());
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
        $issue->resolve(new \DateTimeImmutable('2026-09-27 09:59'));
        $this->entityManager->flush();

        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());

        $this->entityManager->refresh($issue);
        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertSame(IssueChange::Regression, $this->notifier->calls[1][1] ?? null);
    }

    public function testEventsFromBeforeResolvingDoNotReopenIssues(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $issue = $this->issues()[0];
        $issue->resolve(new \DateTimeImmutable('2026-09-27 11:00'));
        $this->entityManager->flush();

        $late = (new \DateTimeImmutable('2026-09-27 10:30'))->getTimestamp();
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload() + ['timestamp' => $late], '2026-09-27 11:05');

        self::assertSame(IssueStatus::Resolved, $issue->getStatus());
        self::assertSame(2, $issue->getEventCount());
        self::assertCount(1, $this->notifier->calls);

        $this->process('a0000000000000000000000000000003', $this->exceptionPayload(), '2026-09-27 11:10');

        self::assertSame(IssueStatus::Unresolved, $issue->getStatus());
        self::assertSame(IssueChange::Regression, $this->notifier->calls[1][1] ?? null);
    }

    public function testRedeliveryNotifiesAgainWhenTheEventChangedTheIssue(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $this->entityManager->clear();
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());

        $issue = $this->issues()[0];
        $issue->resolve(new \DateTimeImmutable('2026-09-27 11:00'));
        $this->entityManager->flush();
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload(), '2026-09-27 12:00');
        $this->entityManager->clear();
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload(), '2026-09-27 12:00');

        self::assertSame(
            [IssueChange::New, IssueChange::New, IssueChange::Regression, IssueChange::Regression],
            array_column($this->notifier->calls, 1),
        );
        self::assertSame(2, $this->issues()[0]->getEventCount());
    }

    public function testDuplicatesOfOtherEventsFromTheSameSecondStaySilent(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());

        self::assertSame([IssueChange::New], array_column($this->notifier->calls, 1));

        $this->issues()[0]->resolve(new \DateTimeImmutable('2026-09-27 11:00'));
        $this->entityManager->flush();
        $this->process('a0000000000000000000000000000003', $this->exceptionPayload(), '2026-09-27 12:00');
        $this->process('a0000000000000000000000000000004', $this->exceptionPayload(), '2026-09-27 12:00');
        $this->process('a0000000000000000000000000000004', $this->exceptionPayload(), '2026-09-27 12:00');

        self::assertSame([IssueChange::New, IssueChange::Regression], array_column($this->notifier->calls, 1));
        self::assertSame(4, $this->issues()[0]->getEventCount());
    }

    public function testRedeliveryStaysSilentOnceTheAlertWasSent(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $issues = self::getContainer()->get(IssueRepository::class);
        $issue = $this->issues()[0];
        $now = new \DateTimeImmutable('2026-09-27 10:00');
        self::assertSame(0, $issues->claimAlert($issue, $now, $now, $now));
        $issues->confirmAlert($issue, $now, $now);
        $this->entityManager->clear();

        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());

        self::assertCount(1, $this->notifier->calls);
        self::assertSame(1, $this->issues()[0]->getEventCount());
    }

    public function testRedeliveryAlertsAboutAnIssueStoredByAWorkerWithTheOldCode(): void
    {
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());
        $this->entityManager->getConnection()->executeStatement('UPDATE issue SET pending_event_id = NULL');
        $this->entityManager->clear();

        $this->process('a0000000000000000000000000000002', $this->exceptionPayload());
        self::assertCount(1, $this->notifier->calls);

        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());
        self::assertSame([IssueChange::New, IssueChange::New], array_column($this->notifier->calls, 1));

        $this->entityManager->getConnection()->executeStatement("UPDATE issue SET last_notified_at = '2026-09-27 10:00:00', pending_event_id = NULL");
        $this->entityManager->clear();
        $this->process('a0000000000000000000000000000001', $this->exceptionPayload());

        self::assertCount(2, $this->notifier->calls);
        self::assertSame(2, $this->issues()[0]->getEventCount());
    }

    public function testSeparatesDifferentProblems(): void
    {
        $this->process('a0000000000000000000000000000001', ['message' => 'Queue full']);
        $this->process('a0000000000000000000000000000002', ['message' => 'Disk full']);

        self::assertCount(2, $this->issues());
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
    private function process(string $eventId, array $payload, string $receivedAt = '2026-09-27 10:00'): void
    {
        $this->handler()(new ProcessEvent(self::projectId($this->project), $eventId, json_encode($payload, \JSON_THROW_ON_ERROR), new \DateTimeImmutable($receivedAt)));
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
