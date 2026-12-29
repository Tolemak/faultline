<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ui;

use App\Entity\Project;
use App\Enum\CheckInStatus;
use App\Enum\IntervalUnit;
use App\Monitor\CheckIn;
use App\Monitor\CheckInRecorder;
use App\Monitor\CrontabSchedule;
use App\Monitor\IntervalSchedule;
use App\Monitor\MonitorConfig;
use App\Tests\Support\AdminFixtures;
use App\Tests\Support\ProjectFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class MonitorPageTest extends WebTestCase
{
    use AdminFixtures;
    use ProjectFixtures;

    private KernelBrowser $client;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->loginUser(self::createAdmin(self::getContainer()));
        $this->project = self::createProject(self::getContainer());
    }

    public function testShowsAnEmptyState(): void
    {
        $this->client->request('GET', '/projects/shop/issues');
        $this->client->clickLink('Monitors');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.empty', 'No monitors yet');
        self::assertSelectorTextContains('.crumbs a[aria-current="page"]', 'Monitors');
    }

    public function testListsFailingMonitorsFirstWithTheirIssue(): void
    {
        $this->record('cleanup', CheckInStatus::Ok, new MonitorConfig(new CrontabSchedule('0 3 * * *', 'Europe/Warsaw'), 5, 60));
        $this->record('manual', CheckInStatus::InProgress);
        $this->record('reports', CheckInStatus::Error, new MonitorConfig(new IntervalSchedule(2, IntervalUnit::Hour)));

        $crawler = $this->client->request('GET', '/projects/shop/monitors');

        self::assertResponseIsSuccessful();
        self::assertSame(['reports', 'cleanup', 'manual'], $crawler->filter('.monitor__slug')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSelectorTextContains('.monitor--error .monitor__state', 'Error · just now');
        self::assertSelectorTextContains('.monitor--error .facts', 'Every 2 hours');
        self::assertSelectorTextContains('.monitor--ok .facts', '0 3 * * * Europe/Warsaw');
        self::assertSelectorTextContains('.monitor--ok .facts', '60 min');
        self::assertSelectorTextContains('.monitor--waiting .facts', 'Not set');
        self::assertCount(1, $crawler->filter('.monitor__issue'));

        $this->client->click($crawler->filter('.monitor__issue')->link());
        self::assertSelectorTextContains('h1', 'Failed run: reports');
    }

    public function testIsTranslated(): void
    {
        $this->record('reports', CheckInStatus::Error, new MonitorConfig(new IntervalSchedule(5, IntervalUnit::Minute)));

        $this->client->request('GET', '/projects/shop/monitors', server: ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        self::assertSelectorTextContains('h1', 'Monitory');
        self::assertSelectorTextContains('.facts', 'Co 5 minut');
    }

    private function record(string $slug, CheckInStatus $status, ?MonitorConfig $config = null): void
    {
        self::getContainer()->get(CheckInRecorder::class)->record($this->project, new CheckIn(md5($slug), $slug, 'production', $status, config: $config), new \DateTimeImmutable());
    }
}
