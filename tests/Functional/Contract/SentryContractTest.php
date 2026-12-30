<?php

declare(strict_types=1);

namespace App\Tests\Functional\Contract;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Monitor;
use App\Entity\Project;
use App\Enum\IssueStatus;
use App\Enum\Level;
use App\Enum\MonitorState;
use App\Message\ProcessCheckIn;
use App\Message\ProcessEvent;
use App\Monitor\IntervalSchedule;
use App\Monitor\ProcessCheckInHandler;
use App\Processing\ProcessEventHandler;
use App\Processing\Scrubber;
use App\Tests\Support\KernelSentryHttpClient;
use App\Tests\Support\ProjectFixtures;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\Event as SentryEvent;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\Integration\RequestIntegration;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\MonitorScheduleUnit;
use Sentry\SentrySdk;
use Sentry\Severity;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class SentryContractTest extends WebTestCase
{
    use ProjectFixtures;

    private KernelBrowser $client;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->project = self::createProject(self::getContainer(), 'Shop', ['https://shop.example.com']);
    }

    public function testPhpSdkExceptionsAreStoredAndGrouped(): void
    {
        $sentry = $this->phpSdk(compress: true);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $this->chargeCard('4111 1111 1111 1111');
            } catch (\RuntimeException $e) {
                $sentry->captureException($e);
            }
            self::assertResponseIsSuccessful();
            $this->processQueued();
        }

        $issues = $this->issues();
        self::assertCount(1, $issues);
        self::assertSame('RuntimeException: Charging card [card] failed', $issues[0]->getTitle());
        self::assertSame(2, $issues[0]->getEventCount());
        self::assertStringContainsString('chargeCard', (string) $issues[0]->getCulprit());

        $event = $this->events()[0];
        self::assertSame('php', $event->getPlatform());
        self::assertSame('contract', $event->getEnvironment());
        self::assertSame('shop@1.0.0', $event->getRelease());
        self::assertNotSame([], $event->getException()[0]['frames'] ?? []);
    }

    public function testPhpSdkMessagesWithoutCompression(): void
    {
        $this->phpSdk(compress: false)->captureMessage('Queue backlog above 500 jobs', Severity::warning());

        self::assertResponseIsSuccessful();
        $this->processQueued();

        $issue = $this->issues()[0];
        self::assertSame('Queue backlog above 500 jobs', $issue->getTitle());
        self::assertSame(Level::Warning, $issue->getLevel());
    }

    public function testPhpSdkCheckInsFeedAMonitor(): void
    {
        $sentry = $this->phpSdk(compress: true);
        $config = new MonitorConfig(MonitorSchedule::interval(10, MonitorScheduleUnit::minute()), 2, 15);

        foreach ([CheckInStatus::inProgress(), CheckInStatus::error()] as $status) {
            $event = SentryEvent::createCheckIn();
            $event->setCheckIn(new CheckIn('import-orders', $status, str_repeat('a', 32), 'jobs@2.0.0', 'contract', 3, $config));
            $sentry->captureEvent($event);
            self::assertResponseIsSuccessful();
            $this->processQueuedCheckIn();
        }

        $monitor = $this->entityManager()->getRepository(Monitor::class)->findOneBy(['project' => $this->project]);
        self::assertNotNull($monitor);
        self::assertSame('import-orders', $monitor->getSlug());
        self::assertSame('contract', $monitor->getEnvironment());
        self::assertInstanceOf(IntervalSchedule::class, $monitor->getSchedule());
        self::assertSame(2, $monitor->getMarginMinutes());
        self::assertSame(15, $monitor->getMaxRuntimeMinutes());
        self::assertSame(MonitorState::Error, $monitor->getState());

        self::assertCount(1, $this->issues());
        self::assertSame(IssueStatus::Unresolved, $this->issues()[0]->getStatus());
        self::assertSame('jobs@2.0.0', $this->issues()[0]->getLastRelease());
    }

    public function testNodeEnvelope(): void
    {
        $this->client->request('POST', $this->url('?sentry_key='.$this->project->getPublicKey().'&sentry_version=7&sentry_client=sentry.javascript.node%2F8.40.0'), content: $this->fixture('node'));

        self::assertResponseIsSuccessful();
        self::assertSame('{"id":"4c9e21d0a8f64b5a9d3c3e7f1b2a6d10"}', $this->client->getResponse()->getContent());
        $this->processQueued();

        $issue = $this->issues()[0];
        self::assertSame("TypeError: Cannot read properties of undefined (reading 'id')", $issue->getTitle());
        self::assertSame('orders in loadOrder', $issue->getCulprit());
        self::assertSame('shop-api@2.3.1', $issue->getLastRelease());

        $event = $this->events()[0];
        self::assertSame('node', $event->getPlatform());
        self::assertSame(['region' => 'eu-central'], $event->getTags());
        self::assertSame(['http'], array_column($event->getBreadcrumbs(), 'category'));
        self::assertSame([['method' => 'GET', 'url' => 'https://payments.example.com/status', 'status_code' => 200]], array_column($event->getBreadcrumbs(), 'data'));
        $request = $event->getRequest() ?? [];
        self::assertSame('https://api.example.com/orders/17?session=[filtered]', $request['url'] ?? null);
        self::assertArrayNotHasKey('cookie', \is_array($request['headers'] ?? null) ? $request['headers'] : []);
    }

    public function testBrowserEnvelopeWithCors(): void
    {
        $this->client->request('POST', $this->url('?sentry_key='.$this->project->getPublicKey().'&sentry_version=7'), server: [
            'HTTP_ORIGIN' => 'https://shop.example.com',
            'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
        ], content: $this->fixture('browser'));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', 'https://shop.example.com');
        $this->processQueued();

        $issue = $this->issues()[0];
        self::assertSame('Error: Checkout button handler failed', $issue->getTitle());
        self::assertSame('https://shop.example.com/assets/app-9c1d.js in submitCheckout', $issue->getCulprit());
        self::assertNull($this->events()[0]->getUser());
        self::assertSame(['button#checkout'], array_column($this->events()[0]->getBreadcrumbs(), 'message'));
    }

    public function testPythonEnvelopeGzipped(): void
    {
        $this->client->request('POST', $this->url(), server: [
            'HTTP_X_SENTRY_AUTH' => 'Sentry sentry_key='.$this->project->getPublicKey().', sentry_version=7, sentry_client=sentry.python.django/2.18.0',
            'HTTP_CONTENT_ENCODING' => 'gzip',
            'CONTENT_TYPE' => 'application/x-sentry-envelope',
        ], content: (string) gzencode($this->fixture('python')));

        self::assertResponseIsSuccessful();
        $this->processQueued();

        $issue = $this->issues()[0];
        self::assertSame('PaymentError: Charging card [card] failed', $issue->getTitle());
        self::assertSame('/invoices/{id}/pay', $issue->getCulprit());

        $event = $this->events()[0];
        self::assertSame('staging', $event->getEnvironment());
        self::assertSame(['id' => '42', 'email' => 'customer@example.com'], $event->getUser());
        self::assertSame(['sys.argv' => ['manage.py', 'runserver'], 'secret_setting' => Scrubber::FILTERED], $event->getExtra());
        $request = $event->getRequest() ?? [];
        self::assertSame('token=[filtered]&page=2', $request['query_string'] ?? null);
        self::assertSame(['iban' => '[iban]', 'note' => 'ok'], $request['data'] ?? null);
        self::assertSame(['Content-Type' => 'application/json'], $request['headers'] ?? null);
        $vars = $event->getException()[1]['frames'][1]['vars'] ?? [];
        self::assertSame(Scrubber::FILTERED, \is_array($vars) ? ($vars['password'] ?? null) : null);
        self::assertSame(Scrubber::FILTERED, \is_array($vars) ? ($vars['api_key'] ?? null) : null);
    }

    public function testPlainPythonEnvelopeIsAcceptedToo(): void
    {
        $this->client->request('POST', $this->url(), server: [
            'HTTP_X_SENTRY_AUTH' => 'Sentry sentry_key='.$this->project->getPublicKey().', sentry_version=7',
        ], content: $this->fixture('python'));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->transport()->getSent());
    }

    public function testPhpSdkRequestHeaderListsAreStoredWithoutSecrets(): void
    {
        $fetcher = new class implements RequestFetcherInterface {
            public function fetchRequest(): ServerRequestInterface
            {
                return new ServerRequest('GET', 'https://shop.example.com/cart', [
                    'Accept' => ['text/html', 'application/json'],
                    'Cookie' => ['sid=abc', 'x=1'],
                    'X-Forwarded-For' => ['192.0.2.9', '192.0.2.10'],
                ]);
            }
        };
        $sentry = $this->phpSdk(compress: false, options: [
            'integrations' => [new RequestIntegration($fetcher)],
            'data_collection' => ['http_headers' => ['mode' => 'denyList'], 'cookies' => ['mode' => 'off']],
        ]);
        SentrySdk::init($sentry);

        \Sentry\captureMessage('Cart failed');

        self::assertResponseIsSuccessful();
        $sent = $this->transport()->getSent()[0]->getMessage();
        self::assertInstanceOf(ProcessEvent::class, $sent);
        self::assertStringContainsString('"Accept":["text/html","application/json"]', str_replace('\/', '/', $sent->payload));
        $this->processQueued();

        $headers = $this->events()[0]->getRequest()['headers'] ?? null;
        self::assertIsArray($headers);
        self::assertEqualsCanonicalizing(['Accept' => 'text/html, application/json', 'Host' => 'shop.example.com'], $headers);
    }

    private function chargeCard(string $card): never
    {
        throw new \RuntimeException(\sprintf('Charging card %s failed', $card));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function phpSdk(bool $compress, array $options = []): \Sentry\ClientInterface
    {
        return ClientBuilder::create($options + [
            'dsn' => 'http://'.$this->project->getPublicKey().'@localhost/'.self::projectId($this->project),
            'environment' => 'contract',
            'release' => 'shop@1.0.0',
            'default_integrations' => false,
            'http_compression' => $compress,
            'in_app_include' => [\dirname(__DIR__, 2)],
        ])->setHttpClient(new KernelSentryHttpClient($this->client))->getClient();
    }

    private function url(string $query = ''): string
    {
        return '/api/'.self::projectId($this->project).'/envelope/'.$query;
    }

    private function fixture(string $name): string
    {
        return str_replace('__KEY__', $this->project->getPublicKey(), (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/sentry/'.$name.'.envelope'));
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function processQueued(): void
    {
        $handler = self::getContainer()->get(ProcessEventHandler::class);

        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(ProcessEvent::class, $message);
            $handler($message);
        }
    }

    private function processQueuedCheckIn(): void
    {
        $envelopes = $this->transport()->getSent();
        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(ProcessCheckIn::class, $message);

        self::getContainer()->get(ProcessCheckInHandler::class)($message);
    }

    /**
     * @return list<Issue>
     */
    private function issues(): array
    {
        return $this->entityManager()->getRepository(Issue::class)->findBy(['project' => $this->project]);
    }

    /**
     * @return list<Event>
     */
    private function events(): array
    {
        return $this->entityManager()->getRepository(Event::class)->findBy(['project' => $this->project], ['id' => 'ASC']);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
