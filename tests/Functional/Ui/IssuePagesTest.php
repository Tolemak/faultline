<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ui;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\IssueStatus;
use App\Query\IssueQuery;
use App\Repository\IssueRepository;
use App\Repository\ProjectRepository;
use App\Tests\Support\AdminFixtures;
use App\Tests\Support\EventSeeder;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

final class IssuePagesTest extends WebTestCase
{
    use AdminFixtures;
    use EventSeeder;
    use ProjectFixtures;

    private KernelBrowser $client;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->loginUser(self::createAdmin(self::getContainer()));
        $this->project = self::createProject(self::getContainer(), 'Shop');
    }

    public function testListsUnresolvedIssuesByDefault(): void
    {
        $this->seedIssues();
        $this->issue('Disk full')->resolve(new \DateTimeImmutable());
        $this->flush();

        $crawler = $this->client->request('GET', '/projects/shop/issues');

        self::assertResponseIsSuccessful();
        self::assertSame(['Queue full', 'TimeoutError: Gateway timeout', 'PaymentError: Card declined'], $this->titles($crawler));
        self::assertSelectorTextContains('.page-head .muted', '3 issues');
        self::assertCount(3, $crawler->filter('.issue .trace polyline'));
    }

    public function testFiltersByStatusLevelEnvironmentAndRelease(): void
    {
        $this->seedIssues();
        $this->issue('Disk full')->ignore();
        $this->flush();

        self::assertSame(['Disk full'], $this->titles($this->client->request('GET', '/projects/shop/issues?status=ignored')));
        self::assertCount(4, $this->titles($this->client->request('GET', '/projects/shop/issues?status=all')));
        self::assertSame(['Queue full'], $this->titles($this->client->request('GET', '/projects/shop/issues?level=warning')));
        self::assertSame(['TimeoutError: Gateway timeout'], $this->titles($this->client->request('GET', '/projects/shop/issues?environment=staging')));
        self::assertSame(['PaymentError: Card declined'], $this->titles($this->client->request('GET', '/projects/shop/issues?release=shop%402.0.0')));

        $crawler = $this->client->request('GET', '/projects/shop/issues?environment=staging');
        self::assertSame(['', 'production', 'staging'], $crawler->filter('select[name=environment] option')->extract(['value']));
        self::assertSame('staging', $crawler->filter('select[name=environment] option[selected]')->attr('value'));
    }

    public function testOffersTheNewestReleasesFirst(): void
    {
        $container = self::getContainer();
        $project = self::createProject($container, 'Releases');
        for ($i = 0; $i < 50; ++$i) {
            self::seedEvent($container, $project, ['message' => 'Boom', 'release' => \sprintf('a%02d', $i)], new \DateTimeImmutable('-2 days'));
        }
        self::seedEvent($container, $project, ['message' => 'Boom', 'release' => 'f00'], new \DateTimeImmutable('-1 hour'));
        self::seedEvent($container, $project, ['message' => 'Boom', 'release' => 'a00'], new \DateTimeImmutable('-1 minute'));

        $releases = $container->get(IssueQuery::class)->filterOptions($project)['releases'];

        self::assertCount(50, $releases);
        self::assertSame(['a00', 'f00'], \array_slice($releases, 0, 2));
    }

    public function testSearchesTitlesAndCulprits(): void
    {
        $this->seedIssues();

        self::assertSame(['PaymentError: Card declined'], $this->titles($this->client->request('GET', '/projects/shop/issues?q=CARD')));
        self::assertSame(['TimeoutError: Gateway timeout'], $this->titles($this->client->request('GET', '/projects/shop/issues?q=callGateway')));
        self::assertSame([], $this->titles($this->client->request('GET', '/projects/shop/issues?q=100%25')));
        self::assertSelectorTextContains('.empty', 'No issues match');
    }

    public function testSortsByEventsAndFirstSeen(): void
    {
        $this->seedIssues();
        self::seedEvent(self::getContainer(), $this->project, self::exceptionEvent('PaymentError', 'Card declined', 'pay'));

        self::assertSame('PaymentError: Card declined', $this->titles($this->client->request('GET', '/projects/shop/issues?sort=events'))[0]);
        self::assertSame('Queue full', $this->titles($this->client->request('GET', '/projects/shop/issues?sort=first_seen'))[0]);
        self::assertSame('PaymentError: Card declined', $this->titles($this->client->request('GET', '/projects/shop/issues?sort=bogus&status=bogus'))[0]);
    }

    public function testPaginates(): void
    {
        for ($i = 1; $i <= 27; ++$i) {
            self::seedEvent(self::getContainer(), $this->project, ['message' => 'Failure in job number-'.str_repeat('x', $i)]);
        }

        $crawler = $this->client->request('GET', '/projects/shop/issues');
        self::assertCount(25, $this->titles($crawler));
        self::assertSelectorTextContains('.pager', 'Page 1 of 2');

        $crawler = $this->client->click($crawler->selectLink('Older')->link());
        self::assertCount(2, $this->titles($crawler));
        self::assertSelectorExists('.pager a[rel=prev]');

        self::assertCount(2, $this->titles($this->client->request('GET', '/projects/shop/issues?page=99')));
    }

    public function testShowsIssueDetails(): void
    {
        $this->seedIssues();
        $issue = $this->issue('PaymentError: Card declined');
        self::seedEvent(self::getContainer(), $this->project, self::exceptionEvent('PaymentError', 'Card declined', 'pay', [
            'tags' => ['browser' => 'Firefox'],
            'request' => ['url' => 'https://shop.example.com/pay', 'method' => 'POST', 'headers' => ['Accept' => 'text/html'], 'data' => ['amount' => 5]],
            'user' => ['id' => '9'],
            'contexts' => ['runtime' => ['name' => 'php']],
            'extra' => ['attempt' => 2],
            'release' => 'shop@2.0.0',
        ]), new \DateTimeImmutable('+1 second'));

        $crawler = $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'PaymentError: Card declined');
        self::assertSelectorTextContains('.status__label', 'Unresolved');
        self::assertSelectorTextContains('.event__head .pager', '1 of 2');
        self::assertSelectorTextContains('.frame--app .frame__fn', 'pay');
        self::assertSelectorTextContains('.code__current', '$order->pay();');
        self::assertSelectorTextContains('.frames-hidden summary', '2 library frames');
        self::assertSelectorTextContains('.frame__vars', '[filtered]');
        self::assertSelectorTextContains('.request-line', 'POST https://shop.example.com/pay');
        self::assertSelectorTextContains('.kv', 'Accept');
        self::assertStringContainsString('"attempt": 2', $crawler->filter('.event')->text(normalizeWhitespace: false));
        self::assertSelectorTextContains('.tags', 'Firefox');
        self::assertSelectorTextContains('.tags', '100%');

        $this->client->click($crawler->selectLink('Older')->link());
        self::assertSelectorTextContains('.event__head .pager', '2 of 2');
        self::assertSelectorExists('.event__head .pager a[rel=prev]');
    }

    public function testShowsMessageOnlyEvents(): void
    {
        self::seedEvent(self::getContainer(), $this->project, ['message' => 'Plain log line']);

        $this->client->request('GET', '/projects/shop/issues/'.$this->issue('Plain log line')->getId());

        self::assertSelectorTextContains('.message', 'Plain log line');
        self::assertSelectorNotExists('.exception');
        self::assertSelectorNotExists('.trail');
    }

    public function testShowsBreadcrumbsAfterTheStackTrace(): void
    {
        $crawler = $this->openIssueWithBreadcrumbs([
            ['timestamp' => 1790499998.75, 'category' => 'fetch', 'level' => 'warning', 'message' => 'Slow answer', 'data' => ['url' => 'https://shop.example.com/pay?token=abc']],
            ['type' => 'navigation'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.exception + details.trail[open]');
        self::assertSelectorTextContains('.trail summary h3', 'Breadcrumbs');
        self::assertCount(2, $crawler->filter('.trail__item'));
        $first = $crawler->filter('.trail__item')->first();
        self::assertSame('-1.500 s', $first->filter('time')->text());
        self::assertSame('2026-09-27T09:06:38.750+00:00', $first->filter('time')->attr('datetime'));
        self::assertSame('Warning', $first->filter('.trail__level')->text());
        self::assertSame('fetch', $first->filter('.trail__category')->text());
        self::assertSame('Slow answer', $first->filter('.trail__message')->text());
        self::assertSame('{"url":"https://shop.example.com/pay?token=[filtered]"}', $first->filter('.trail__data')->text());
        $last = $crawler->filter('.trail__item')->last();
        self::assertSame('—', $last->filter('.trail__time')->text());
        self::assertSame('navigation', $last->filter('.trail__category')->text());
        self::assertCount(0, $last->filter('time, .trail__message, .trail__data'));
    }

    public function testCollapsesMoreThanTenBreadcrumbs(): void
    {
        $this->openIssueWithBreadcrumbs(array_fill(0, 10, ['message' => 'step']));
        self::assertSelectorExists('details.trail[open]');

        $this->openIssueWithBreadcrumbs(array_fill(0, 11, ['message' => 'step']));
        self::assertSelectorExists('details.trail');
        self::assertSelectorNotExists('details.trail[open]');
        self::assertSelectorTextContains('.trail summary', '11');
    }

    public function testEscapesHtmlInBreadcrumbs(): void
    {
        $html = '<b onclick="alert(1)">x</b>';

        $crawler = $this->openIssueWithBreadcrumbs([['category' => $html, 'message' => $html, 'data' => [$html => $html]]]);

        self::assertSelectorNotExists('.trail b');
        self::assertSame($html, $crawler->filter('.trail__category')->text());
        self::assertSame($html, $crawler->filter('.trail__message')->text());
        self::assertStringContainsString('<b onclick=', $crawler->filter('.trail__data')->text());
    }

    public function testShowsBreadcrumbsInPolish(): void
    {
        $this->client->getCookieJar()->set(new Cookie('faultline_lang', 'pl'));

        $this->openIssueWithBreadcrumbs([['timestamp' => 1790499998.75, 'level' => 'warning', 'message' => 'Slow answer']]);

        self::assertSelectorTextContains('.trail summary h3', 'Okruszki');
        self::assertSelectorTextSame('.trail time', '-1,500 s');
        self::assertSelectorTextSame('.trail__level', 'Ostrzeżenie');
    }

    public function testChangesStatusThroughTurboStreams(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');
        $crawler = $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());
        $form = $crawler->selectButton('Resolve')->form();

        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertStringContainsString('<turbo-stream action="replace" target="issue-status">', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('.status__label', 'Resolved');
        self::assertSame(IssueStatus::Resolved, $this->reload($issue)->getStatus());
    }

    public function testResolvedIssueStaysClosedForEarlierEvents(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');
        $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());
        $this->client->submitForm('Resolve');

        $project = self::getContainer()->get(ProjectRepository::class)->findOneBySlug('shop') ?? throw new \LogicException('Project not found.');
        self::seedEvent(self::getContainer(), $project, ['message' => 'Queue full', 'timestamp' => time() - 600]);
        self::assertSame(IssueStatus::Resolved, $this->reload($issue)->getStatus());
    }

    public function testChangesStatusWithoutJavascript(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');

        $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());
        $this->client->submitForm('Ignore');
        self::assertResponseRedirects('/projects/shop/issues/'.$issue->getId());
        self::assertSame(IssueStatus::Ignored, $this->reload($issue)->getStatus());

        $this->client->followRedirect();
        $this->client->submitForm('Reopen');
        self::assertSame(IssueStatus::Unresolved, $this->reload($issue)->getStatus());
    }

    public function testResolvesInTheNextRelease(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');
        $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());

        $this->client->submitForm('Resolve in the next release');

        self::assertResponseRedirects('/projects/shop/issues/'.$issue->getId());
        $this->client->followRedirect();
        self::assertSelectorTextSame('.status__label', 'Resolved in the next release');
        self::assertSelectorExists('#issue-status button[value=reopen]');
        self::assertTrue($this->reload($issue)->isResolvedInNextRelease());

        $crawler = $this->client->request('GET', '/projects/shop/issues?status=resolved');
        self::assertSame(['Queue full'], $this->titles($crawler));
        self::assertSelectorTextSame('.issue__state', 'Resolved in the next release');
    }

    public function testListsPlainlyResolvedIssuesWithoutTheReleaseState(): void
    {
        $this->seedIssues();
        $this->issue('Queue full')->resolve(new \DateTimeImmutable());
        $this->flush();

        $crawler = $this->client->request('GET', '/projects/shop/issues?status=resolved');

        self::assertSame(['Queue full'], $this->titles($crawler));
        self::assertSelectorNotExists('.issue__state');
    }

    public function testRejectsForgedNextReleaseResolves(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');

        $this->client->request('POST', '/projects/shop/issues/'.$issue->getId().'/status', ['action' => 'resolve_next_release', '_token' => 'forged']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(IssueStatus::Unresolved, $this->reload($issue)->getStatus());
    }

    public function testCannotResolveIssuesThroughAnotherProject(): void
    {
        $other = self::createProject(self::getContainer(), 'Other');
        self::seedEvent(self::getContainer(), $other, ['message' => 'Elsewhere']);
        $issue = $this->issue('Elsewhere');

        $this->client->request('POST', '/projects/shop/issues/'.$issue->getId().'/status', ['action' => 'resolve_next_release']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(IssueStatus::Unresolved, $this->reload($issue)->getStatus());
    }

    public function testRejectsForgedStatusChanges(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');

        $this->client->request('POST', '/projects/shop/issues/'.$issue->getId().'/status', ['action' => 'resolve', '_token' => 'forged']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(IssueStatus::Unresolved, $this->reload($issue)->getStatus());
    }

    public function testRejectsUnknownActions(): void
    {
        $this->seedIssues();
        $issue = $this->issue('Queue full');
        $crawler = $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());
        $token = $crawler->filter('#issue-status input[name=_token]')->attr('value');

        foreach (['delete', ['resolve']] as $action) {
            $this->client->request('POST', '/projects/shop/issues/'.$issue->getId().'/status', ['action' => $action, '_token' => $token]);

            self::assertResponseStatusCodeSame(400);
        }
        self::assertSame(IssueStatus::Unresolved, $this->reload($issue)->getStatus());
    }

    public function testHidesIssuesOfOtherProjects(): void
    {
        $other = self::createProject(self::getContainer(), 'Other');
        self::seedEvent(self::getContainer(), $other, ['message' => 'Elsewhere']);
        $issue = $this->issue('Elsewhere');

        $this->client->request('GET', '/projects/shop/issues/'.$issue->getId());
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/projects/shop/issues/999999');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param list<array<string, mixed>> $breadcrumbs
     */
    private function openIssueWithBreadcrumbs(array $breadcrumbs): Crawler
    {
        $title = 'With '.str_repeat('x', \count($breadcrumbs));
        self::seedEvent(
            self::getContainer(),
            $this->project,
            self::exceptionEvent('Error', $title, 'pay'.\count($breadcrumbs), ['timestamp' => 1790500000.25, 'breadcrumbs' => ['values' => $breadcrumbs]]),
            new \DateTimeImmutable('2026-09-27 12:00:00'),
        );

        return $this->client->request('GET', '/projects/shop/issues/'.$this->issue('Error: '.$title)->getId());
    }

    private function seedIssues(): void
    {
        $container = self::getContainer();
        self::seedEvent($container, $this->project, self::exceptionEvent('PaymentError', 'Card declined', 'pay', ['environment' => 'production', 'release' => 'shop@2.0.0']), new \DateTimeImmutable('-4 hours'));
        self::seedEvent($container, $this->project, ['message' => 'Disk full', 'level' => 'fatal', 'environment' => 'production'], new \DateTimeImmutable('-3 hours'));
        self::seedEvent($container, $this->project, self::exceptionEvent('TimeoutError', 'Gateway timeout', 'callGateway', ['environment' => 'staging', 'release' => 'shop@1.9.0']), new \DateTimeImmutable('-2 hours'));
        self::seedEvent($container, $this->project, ['message' => 'Queue full', 'level' => 'warning'], new \DateTimeImmutable('-1 hour'));
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $crawler): array
    {
        return $crawler->filter('.issue__title')->each(static fn ($node): string => $node->text());
    }

    private function issue(string $title): Issue
    {
        return self::getContainer()->get(IssueRepository::class)->findOneBy(['title' => $title]) ?? throw new \LogicException('Issue not found.');
    }

    private function reload(Issue $issue): Issue
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(IssueRepository::class)->find($issue->getId()) ?? throw new \LogicException('Issue not found.');
    }

    private function flush(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
