<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\Grouper;
use App\Processing\IssueSummary;
use App\Processing\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextSecretFilterTest extends TestCase
{
    private const string LEAK = 'failed for url: https://user:hunter2@shop.example.com/v1?api_key=hunter2&step=2';
    private const string CLEAN = 'failed for url: https://user:[filtered]@shop.example.com/v1?api_key=[filtered]&step=2';

    /**
     * @return iterable<string, array{string}>
     */
    public static function secretKeys(): iterable
    {
        $keys = [
            'pwd', 'PWD', 'db_pwd', 'db-pwd', 'dbPwd',
            'pass', 'PASS', 'db_pass', 'db-pass', 'dbPass', 'DBPass', 'passHash', 'DB_PASS',
            'passphrase', 'key_passphrase', 'key-passphrase', 'keyPassphrase',
            'credentials', 'aws_credentials', 'aws-credentials', 'awsCredentials',
            'jwt', 'user_jwt', 'user-jwt', 'userJwt',
            'access_key', 'access-key', 'accessKey', 'ACCESS_KEY',
            'DATABASE_URL', 'database_url', 'database-url', 'databaseUrl',
            'aws_secret_access_key', 'aws-secret-access-key', 'awsSecretAccessKey',
            'private_key', 'private-key', 'privateKey',
            'tokenIssuer', 'tokenIsExpired', 'token', 'tokens', 'refresh_tokens', 'csrfmiddlewaretoken', 'APIkey', 'user[pass]',
        ];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('secretKeys')]
    public function testValueOfASecretKeyIsFilteredInDataAndInText(string $key): void
    {
        $scrubber = new Scrubber();

        self::assertSame([$key => Scrubber::FILTERED], $scrubber->scrub([$key => 'hunter2']));
        self::assertSame("at /v1?$key=[filtered]&step=2", $scrubber->scrubString("at /v1?$key=hunter2&step=2"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmlessKeys(): iterable
    {
        foreach (['passenger', 'Passenger', 'PASSENGER', 'compass', 'COMPASS', 'bypass', 'passed', 'testsPassed', 'passport', 'author', 'tokenizer', 'Tokenizer', 'tokenization', 'max_tokens', 'maxTokens', 'prompt_tokens', 'total-tokens', 'records_name'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('harmlessKeys')]
    public function testValueOfAHarmlessKeyStays(string $key): void
    {
        $scrubber = new Scrubber();

        self::assertSame([$key => 'kept'], $scrubber->scrub([$key => 'kept']));
        self::assertSame("at /v1?$key=kept&step=2", $scrubber->scrubString("at /v1?$key=kept&step=2"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsWithSecrets(): iterable
    {
        yield 'URL in an exception message' => ['Max retries exceeded for url: /v1?api_key=XYZ', 'Max retries exceeded for url: /v1?api_key=[filtered]'];
        yield 'database URL' => ['postgresql://user:PASSWORD@db/x', 'postgresql://user:[filtered]@db/x'];
        yield 'database URL without a user' => ['redis://:abc@cache:6379/0', 'redis://:[filtered]@cache:6379/0'];
        yield 'parameters around the secret' => ['https://shop.example.com/reset?q=1&token=abc&step=2#top', 'https://shop.example.com/reset?q=1&token=[filtered]&step=2#top'];
        yield 'HTML escape' => ['/a?q=1&amp;token=abc&amp;step=2', '/a?q=1&amp;token=[filtered]&amp;step=2'];
        yield 'JSON escape of an ampersand' => ['/a?q=1\u0026pass=abc\u0026step=2 next', '/a?q=1\u0026pass=[filtered] next'];
        yield 'encoded URL in a parameter' => ['next=https%3A%2F%2Fa.example%2Fcb%3Fpass%3Dabc%26step%3D2&q=1', 'next=https%3A%2F%2Fa.example%2Fcb%3Fpass%3D[filtered]%26step%3D2&q=1'];
        yield 'encoded ampersand inside a secret' => ['/a?token=ab%26cd&step=2', '/a?token=[filtered]&step=2'];
        yield 'encoded punctuation of a key' => ['/a?api%5Fkey=abc&user%5Bpass%5D=abc', '/a?api%5Fkey=[filtered]&user%5Bpass%5D=[filtered]'];
        yield 'escaped slashes' => ['postgres:\/\/user:abc@db\/x', 'postgres:\/\/user:[filtered]@db\/x'];
        yield 'unencoded characters in a password' => ['smtp://me@example.com:p/a?b#c@d@mail.example.com:25', 'smtp://me@example.com:[filtered]@mail.example.com:25'];
        yield 'quoted value with a space' => ['connect(password="a b", host="db")', 'connect(password=[filtered] host="db")'];
        yield 'quoted value with the other quote and an escape' => ['password=\'a "b\\\' c\' ok', 'password=[filtered] ok'];
        yield 'quoted value that is cut off' => ['password="a b', 'password=[filtered]'];
        yield 'connection string' => ['mysql:host=db;password=abc;dbname=x', 'mysql:host=db;password=[filtered]'];
        yield 'quoted URL' => ["GET '/a?token=abc' failed", "GET '/a?token=[filtered]' failed"];
        yield 'letters outside ASCII' => ['Błąd „/a?token=żółć&krok=ę”', 'Błąd „/a?token=[filtered]&krok=ę”'];
    }

    #[DataProvider('textsWithSecrets')]
    public function testSecretInsideATextIsFilteredAndTheRestStays(string $text, string $stored): void
    {
        $scrubber = new Scrubber();

        self::assertSame($stored, $scrubber->scrubString($text));
        self::assertSame($stored, $scrubber->scrubString($stored), 'A second run must change nothing.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsWithoutSecrets(): iterable
    {
        yield 'host with a port and @ in the path' => ['http://localhost:8080/@vite/client'];
        yield 'IPv6 host' => ['http://[::1]:8080/a@b'];
        yield 'image with a tag' => ['docker://nginx:latest'];
        yield 'e-mail address' => ['Mail to user@example.com: bounced'];
        yield 'empty value' => ['/a?token= next'];
        yield 'code' => ['if ($token === null) { return $password; }'];
        yield 'encoded URL' => ['next=https%3A%2F%2Fa.example%3A8080%2Ftoken%2F%40x%3Fpage%3D1'];
    }

    #[DataProvider('textsWithoutSecrets')]
    public function testTextWithoutSecretsStays(string $text): void
    {
        self::assertSame($text, (new Scrubber())->scrubString($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jsonBodies(): iterable
    {
        yield 'URL in a value' => ['{"url":"https://a.example/?token=abc","step":2}', '{"url":"https://a.example/?token=[filtered]","step":2}'];
        yield 'empty parameter at the end of a value' => ['{"url":"/a?token=","step":2}', '{"url":"/a?token=","step":2}'];
        yield 'escaped quotes and slashes' => ['{"log":"password=\"a b\" ok","db":"postgres:\/\/user:abc@db\/x"}', '{"log":"password=[filtered] ok","db":"postgres:\/\/user:[filtered]@db\/x"}'];
        yield 'escaped backslash at the end of a value' => ['{"log":"password=abc\\\\","step":2}', '{"log":"password=[filtered]","step":2}'];
        yield 'quoted value that is cut off' => ['{"log":"password=\"a b","step":2}', '{"log":"password=[filtered]","step":2}'];
        yield 'single quote that is not closed' => ['{"log":"password=\'a b","note":"it\'s"}', '{"log":"password=[filtered]","note":"it\'s"}'];
    }

    #[DataProvider('jsonBodies')]
    public function testSecretInsideAJsonValueIsFilteredAndTheBodyStaysCorrect(string $body, string $stored): void
    {
        $scrubber = new Scrubber();

        self::assertSame($stored, $scrubber->scrubBody($body));
        self::assertSame($stored, $scrubber->scrubBody($stored));
        self::assertTrue(json_validate($stored));
    }

    public function testQuotedSecretInATextThatOnlyLooksLikeJsonIsFiltered(): void
    {
        self::assertSame('[info] password=[filtered] ok', (new Scrubber())->scrubBody('[info] password="a b" ok'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function eventPaths(): iterable
    {
        yield 'transaction' => [['transaction' => self::LEAK]];
        yield 'message' => [['message' => self::LEAK]];
        yield 'message template' => [['logentry' => ['message' => self::LEAK, 'formatted' => self::LEAK]]];
        yield 'exception type' => [EventFactory::exception(self::LEAK, 'x', [])];
        yield 'exception value' => [EventFactory::exception('E', self::LEAK, [])];
        yield 'exception mechanism' => [['exception' => ['values' => [['type' => 'E', 'mechanism' => ['data' => ['note' => self::LEAK]]]]]]];
        yield 'frame file' => [EventFactory::exception('E', 'x', [['filename' => self::LEAK, 'abs_path' => self::LEAK]])];
        yield 'frame source' => [EventFactory::exception('E', 'x', [['pre_context' => [self::LEAK], 'context_line' => self::LEAK, 'post_context' => [self::LEAK]]])];
        yield 'frame variables' => [EventFactory::exception('E', 'x', [['vars' => ['note' => self::LEAK]]])];
        yield 'tag value' => [['tags' => ['note' => self::LEAK]]];
        yield 'tag key' => [['tags' => [self::LEAK => 'x']]];
        yield 'context' => [['contexts' => ['app' => ['note' => self::LEAK]]]];
        yield 'user' => [['user' => ['note' => self::LEAK]]];
        yield 'extra' => [['extra' => ['list' => [self::LEAK]]]];
        yield 'request URL' => [['request' => ['url' => self::LEAK]]];
        yield 'request query string' => [['request' => ['query_string' => 'next='.self::LEAK]]];
        yield 'request query map' => [['request' => ['query_string' => ['next' => self::LEAK]]]];
        yield 'request query pairs' => [['request' => ['query_string' => [['next', self::LEAK]]]]];
        yield 'Referer header' => [['request' => ['headers' => ['Referer' => self::LEAK]]]];
        yield 'request environment' => [['request' => ['env' => ['NOTE' => self::LEAK]]]];
        yield 'request data' => [['request' => ['data' => ['note' => self::LEAK]]]];
        yield 'request text body' => [['request' => ['data' => self::LEAK]]];
        yield 'request form body' => [['request' => ['data' => 'note='.self::LEAK]]];
        yield 'request JSON body' => [['request' => ['data' => '{"note":"'.self::LEAK.'"}']]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('eventPaths')]
    public function testSecretInsideATextIsFilteredOnEveryPath(array $payload): void
    {
        $event = (new Scrubber())->scrubEvent(EventFactory::normalized($payload));

        $stored = json_encode([$event, IssueSummary::of($event)], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        self::assertStringNotContainsString('hunter2', $stored);
        self::assertStringContainsString(self::CLEAN, $stored);
    }

    public function testTitleAndCulpritHoldNoSecretAndBreadcrumbsAreNotStored(): void
    {
        $payload = EventFactory::exception('E', self::LEAK, [['filename' => 'https://a.example/app.js?token=hunter2']]);
        $payload['breadcrumbs'] = [['message' => self::LEAK]];

        $event = (new Scrubber())->scrubEvent(EventFactory::normalized($payload));
        $summary = IssueSummary::of($event);

        self::assertSame('E: '.self::CLEAN, $summary->title);
        self::assertSame('https://a.example/app.js?token=[filtered]', $summary->culprit);
        self::assertStringNotContainsString('hunter2', json_encode($event, \JSON_THROW_ON_ERROR));
    }

    public function testEventsThatDifferOnlyInASecretShareAnIssueAndOthersKeepTheirs(): void
    {
        $scrubber = new Scrubber();
        $grouper = new Grouper();
        $first = EventFactory::normalized(['message' => 'failed for /v1?api_key=abc']);
        $second = EventFactory::normalized(['message' => 'failed for /v1?api_key=xyz']);
        $harmless = EventFactory::normalized(EventFactory::exception('E', 'failed for https://a.example:8080/v1?page=2', [['filename' => 'https://a.example/app.js?v=1', 'function' => 'pay']]));

        self::assertSame($grouper->fingerprint($scrubber->scrubEvent($first)), $grouper->fingerprint($scrubber->scrubEvent($second)));
        self::assertSame($grouper->fingerprint($harmless), $grouper->fingerprint($scrubber->scrubEvent($harmless)));
    }

    public function testPasswordThatTheLengthLimitWouldCutIsMaskedFirst(): void
    {
        $prefix = str_repeat('a', 170).' ';
        $event = EventFactory::normalized([
            'tags' => ['url' => $prefix.'postgres://user:hunter2hunter2hunter2@db/x', 'port' => $prefix.'http://localhost:8080/'.str_repeat('b', 50)],
            'exception' => ['values' => [['type' => 'E', 'stacktrace' => ['frames' => [['pre_context' => [str_repeat('a', 1000).' postgres://user:hunter2hunter2@db/x']]]]]]],
        ]);

        self::assertSame(['url' => $prefix.'postgres://user:[filtered]@db', 'port' => $prefix.'http://localhost:8080/bbbbbbb'], $event->tags);
        self::assertSame([str_repeat('a', 1000).' postgres://user:[filter'], $event->exceptions[0]['frames'][0]['pre_context']);
    }
}
