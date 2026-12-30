<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification;

use App\Entity\Issue;
use App\Entity\Project;
use App\Enum\Level;
use App\Notification\SendStatus;
use App\Notification\TelegramNotifier;
use App\Tests\Support\LoggerSpy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TelegramNotifierTest extends TestCase
{
    public function testSendsAnEscapedMessage(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body'] ?? ''];

            return new MockResponse('{"ok":true}');
        });

        self::assertSame(SendStatus::Sent, $this->notifier($client, '123456:ABC-def_ghi', '-1001234')->send([$this->issue()])->status);

        self::assertCount(1, $requests);
        [$method, $url, $body] = $requests[0];
        self::assertSame('POST', $method);
        self::assertSame('https://api.telegram.org/bot123456:ABC-def_ghi/sendMessage', $url);
        $payload = json_decode((string) $body, true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('-1001234', $payload['chat_id']);
        self::assertSame('HTML', $payload['parse_mode']);
        self::assertSame(
            "<b>New issue</b> · Shop &lt;EU&gt; · M4\nTypeError: a &lt; b\n<code>app.js in pay</code>\nhttps://errors.example.com/projects/shop/issues/0",
            $payload['text'],
        );
    }

    public function testDescribesRegressions(): void
    {
        $body = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): MockResponse {
            $body = (string) ($options['body'] ?? '');

            return new MockResponse('{"ok":true}');
        });

        $issue = new Issue(new Project('Shop', 'shop', str_repeat('a', 32), new \DateTimeImmutable()), 'f', 'Boom', null, Level::Warning, new \DateTimeImmutable());
        $issue->resolve(new \DateTimeImmutable('-1 hour'));
        $issue->recordEvent('Boom', null, Level::Warning, null, new \DateTimeImmutable());
        self::assertSame(SendStatus::Sent, $this->notifier($client, '1:x', '@alerts')->send([$issue])->status);

        self::assertStringContainsString('<b>Regression</b> · Shop · M3\nBoom\nhttps://', str_replace("\n", '\n', (string) json_decode($body, true, 8, \JSON_THROW_ON_ERROR)['text']));
    }

    public function testStaysSilentWithoutConfiguration(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => throw new \LogicException('No request expected.'));

        foreach ([['', ''], ['123:abc', ''], ['', '-100'], ['not a token', '-100'], ['123:abc', 'chat']] as [$token, $chat]) {
            $notifier = $this->notifier($client, $token, $chat);
            self::assertFalse($notifier->isEnabled());
            self::assertSame(SendStatus::Failed, $notifier->send([$this->issue()])->status);
        }

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testLogsTransportFailuresWithoutTheToken(): void
    {
        $logger = new LoggerSpy();
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => throw new TransportException(\sprintf('Idle timeout reached for "%s".', $url)));

        self::assertSame(SendStatus::Failed, $this->notifier($client, '123456:SECRET-token', '-1', $logger)->send([$this->issue()])->status);

        self::assertSame([['Telegram notification failed: {reason}', ['reason' => 'Idle timeout reached for "https://api.telegram.org/bot[token]/sendMessage".']]], $logger->records);
    }

    public function testLogsRejectedRequests(): void
    {
        $logger = new LoggerSpy();
        $client = new MockHttpClient(new MockResponse('{"ok":false}', ['http_code' => 403]));

        self::assertSame(SendStatus::Failed, $this->notifier($client, '1:x', '-1', $logger)->send([$this->issue()])->status);

        self::assertSame([['Telegram notification failed: {reason}', ['reason' => 'HTTP 403']]], $logger->records);
    }

    public function testASummaryOfLongNamesFitsInATelegramMessage(): void
    {
        $text = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$text): MockResponse {
            $text = (string) json_decode((string) $options['body'], true, 8, \JSON_THROW_ON_ERROR)['text'];

            return new MockResponse('{"ok":true}');
        });
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/'.str_repeat('s', 100).'/issues/999999999');
        $project = new Project(str_repeat('<', 100), str_repeat('s', 100), str_repeat('a', 32), new \DateTimeImmutable());
        $issues = array_fill(0, 40, new Issue($project, 'f', str_repeat('😀', 100), null, Level::Error, new \DateTimeImmutable()));

        (new TelegramNotifier($client, $urls, new NullLogger(), '1:x', '-1'))->send($issues, true);

        $visible = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5);
        $length = \strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')) / 2;
        $listed = substr_count($text, '<b>New issue</b>');
        self::assertLessThanOrEqual(4096, $length);
        self::assertGreaterThan(3500, $length);
        self::assertStringStartsWith("<i>Possible repeat</i>\n<b>40 alerts</b>\n", $text);
        self::assertStringEndsWith(\sprintf("\n…and %d more", 40 - $listed), $text);
    }

    #[TestWith([200, SendStatus::Sent])]
    #[TestWith([400, SendStatus::Failed])]
    public function testARefusedMessageIsReplacedByAShortNotice(int $second, SendStatus $expected): void
    {
        $bodies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, $second): MockResponse {
            $bodies[] = json_decode((string) $options['body'], true, 8, \JSON_THROW_ON_ERROR);

            return new MockResponse('{}', ['http_code' => 1 === \count($bodies) ? 400 : $second]);
        });

        self::assertSame($expected, $this->notifier($client, '1:x', '-1')->send([$this->issue(), $this->issue()])->status);

        self::assertCount(2, $bodies);
        self::assertArrayNotHasKey('parse_mode', $bodies[1]);
        self::assertStringStartsWith('Telegram refused the text of 2 alert(s).', $bodies[1]['text']);
        self::assertStringNotContainsString('TypeError', $bodies[1]['text']);
    }

    private function notifier(MockHttpClient $client, string $token, string $chat, ?LoggerInterface $logger = null): TelegramNotifier
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://errors.example.com/projects/shop/issues/0');

        return new TelegramNotifier($client, $urls, $logger ?? new NullLogger(), $token, $chat);
    }

    private function issue(): Issue
    {
        $project = new Project('Shop <EU>', 'shop', str_repeat('a', 32), new \DateTimeImmutable());

        return new Issue($project, 'f', 'TypeError: a < b', 'app.js in pay', Level::Error, new \DateTimeImmutable());
    }
}
