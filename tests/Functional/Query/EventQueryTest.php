<?php

declare(strict_types=1);

namespace App\Tests\Functional\Query;

use App\Entity\Issue;
use App\Entity\Project;
use App\Query\EventQuery;
use App\Repository\IssueRepository;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventQueryTest extends KernelTestCase
{
    use EventSeeder;
    use ProjectFixtures;

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->project = self::createProject(self::getContainer());
    }

    public function testShowsTheFirstEightTagKeysInAlphabeticalOrder(): void
    {
        $this->seedTags('Payment failed', ['zone' => 'eu', 'locale' => 'pl', 'browser' => 'firefox', 'os' => 'linux', 'device' => 'phone']);
        $this->seedTags('Payment failed', ['zone' => 'eu', 'tenant' => 'acme', 'server' => 'web', 'region' => 'west', 'app' => 'shop', 'runtime' => 'php']);
        $this->seedTags('Payment failed', ['zone' => 'us']);

        $breakdown = $this->breakdown('Payment failed');

        self::assertSame(['app', 'browser', 'device', 'locale', 'os', 'region', 'runtime', 'server'], array_keys($breakdown));
    }

    public function testShowsTheFiveMostFrequentValuesWithSharesOfAllHitsOfTheKey(): void
    {
        foreach (['vivaldi', 'safari', 'opera', 'edge', 'chrome', 'chrome'] as $browser) {
            $this->seedTags('Payment failed', ['browser' => $browser]);
        }
        $this->seedTags('Payment failed', ['browser' => 'firefox', 'os' => 'windows']);
        $this->seedTags('Payment failed', ['browser' => 'firefox', 'os' => 'linux']);
        $this->seedTags('Payment failed', ['browser' => 'firefox', 'os' => 'linux']);
        $this->seedTags('Payment failed', []);
        $this->seedTags('Disk full', ['browser' => 'safari', 'os' => 'windows', 'app' => 'shop']);
        $this->seedTags('Disk full', ['browser' => 'safari', 'os' => 'windows', 'app' => 'shop']);

        self::assertSame([
            'browser' => [
                ['value' => 'firefox', 'count' => 3, 'share' => 3 / 9],
                ['value' => 'chrome', 'count' => 2, 'share' => 2 / 9],
                ['value' => 'edge', 'count' => 1, 'share' => 1 / 9],
                ['value' => 'opera', 'count' => 1, 'share' => 1 / 9],
                ['value' => 'safari', 'count' => 1, 'share' => 1 / 9],
            ],
            'os' => [
                ['value' => 'linux', 'count' => 2, 'share' => 2 / 3],
                ['value' => 'windows', 'count' => 1, 'share' => 1 / 3],
            ],
        ], $this->breakdown('Payment failed'));
    }

    public function testCountsTagsNamedWithConsecutiveNumbers(): void
    {
        $this->seedTags('Payment failed', ['0' => 'card', '1' => 'visa']);
        $this->seedTags('Payment failed', ['1' => 'visa', 'browser' => 'firefox']);

        self::assertSame([
            0 => [['value' => 'card', 'count' => 1, 'share' => 1.0]],
            1 => [['value' => 'visa', 'count' => 2, 'share' => 1.0]],
            'browser' => [['value' => 'firefox', 'count' => 1, 'share' => 1.0]],
        ], $this->breakdown('Payment failed'));
    }

    public function testReturnsAnEmptyBreakdownWhenNoEventOfTheIssueHasTags(): void
    {
        $this->seedTags('Payment failed', []);
        $this->seedTags('Disk full', ['browser' => 'firefox']);

        self::assertSame([], $this->breakdown('Payment failed'));
    }

    public function testCountsTagsFromTheNewestThousandEventsOnly(): void
    {
        $this->seedTags('Payment failed', ['browser' => 'firefox']);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO event (project_id, issue_id, event_id, received_at, occurred_at, level, platform, exception, tags, contexts, extra)
                SELECT project_id, issue_id, 'copy' || n, received_at + n * INTERVAL '1 second', occurred_at, level, platform, exception, '{"browser":"chrome"}'::jsonb, contexts, extra
                FROM event, generate_series(1, 1000) AS n
                SQL,
        );

        self::assertSame(['browser' => [['value' => 'chrome', 'count' => 1000, 'share' => 1.0]]], $this->breakdown('Payment failed'));
    }

    /**
     * @param array<array-key, string> $tags
     */
    private function seedTags(string $message, array $tags): void
    {
        self::seedEvent(self::getContainer(), $this->project, ['message' => $message, 'tags' => $tags]);
    }

    /**
     * @return array<string, list<array{value: string, count: int, share: float}>>
     */
    private function breakdown(string $title): array
    {
        return self::getContainer()->get(EventQuery::class)->tagBreakdown($this->issue($title));
    }

    private function issue(string $title): Issue
    {
        return self::getContainer()->get(IssueRepository::class)->findOneBy(['title' => $title]) ?? throw new \LogicException('Issue not found.');
    }
}
