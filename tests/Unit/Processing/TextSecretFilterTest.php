<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\Grouper;
use App\Processing\IssueSummary;
use App\Processing\Scrubber;
use App\Processing\Text;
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
        yield 'escaped quote inside a quoted value' => ['{"log":"password=\"foo bar\\\\\" xyz\""}', '{"log":"password=[filtered]"}'];
        yield 'escaped quote inside a quoted value with text around it' => ['{"log":"a\n\"b\" password=\"foo bar\\\\\" xyz\" ok","step":2}', '{"log":"a\n\"b\" password=[filtered] ok","step":2}'];
        yield 'escaped letters stay escaped' => ['{"log":"za\u017c\u00f3\u0142\u0107 token=abc \/x"}', '{"log":"za\u017c\u00f3\u0142\u0107 token=[filtered] \/x"}'];
        yield 'plain letters stay plain' => ['{"log":"zażółć token=abc /x"}', '{"log":"zażółć token=[filtered] /x"}'];
        yield 'escaped equals sign and line break' => ['{"log":"a\npass\u003Dabc"}', '{"log":"a\npass=[filtered]"}'];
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

    public function testJsonBodyWithoutSecretsStaysByteForByte(): void
    {
        $body = "{ \"a\" : \"\\u0061\\/b/\\u00f3ó \\\"x\\\" \\\\ \xEB\",\n \"b\":[1.0, {}] }";

        self::assertSame($body, (new Scrubber())->scrubBody($body));
    }

    public function testEscapedQuoteInACutOffJsonBodyLeavesNoPartOfTheSecret(): void
    {
        $stored = (new Scrubber())->scrubBody('{"log":"password=\"foo bar\\\\\" xyz\"","note":"cu');

        self::assertSame('{"log":"password=[filtered]"note":"cu', $stored);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urlsWithPasswords(): iterable
    {
        yield 'question mark and a secret parameter' => ['https://u:abc?token=xyz@host', 'https://u:[filtered]@host'];
        yield 'number sign and a question mark' => ['https://u:ab#cd?ef=1@host/x?token=abc', 'https://u:[filtered]@host/x?token=[filtered]'];
        yield 'port in front of a parameter' => ['https://host:8080/?token=ab@cd', 'https://host:8080/?token=[filtered]'];
    }

    public function testPasswordIsMaskedWhenTheTextWasCutBeforeTheHost(): void
    {
        $scrubber = new Scrubber();

        foreach (['...', '…'] as $ending) {
            self::assertSame('GET https://user:[filtered]'.$ending, $scrubber->scrubString('GET https://user:hunter2'.$ending));
        }
        foreach (['https://example.org:8080...', 'docker://nginx:latest', 'https://user:[filtered]...'] as $harmless) {
            self::assertSame($harmless, $scrubber->scrubString($harmless));
        }
        self::assertStringNotContainsString('hunt', Text::cut('GET https://user:hunter2@example.org/a', 24));
    }

    #[DataProvider('urlsWithPasswords')]
    public function testPasswordInAUrlIsMaskedBeforeItsParameters(string $url, string $stored): void
    {
        $scrubber = new Scrubber();

        self::assertSame($stored, $scrubber->scrubUrl($url));
        self::assertSame('next='.$stored, $scrubber->scrubQueryString('next='.$url));
    }

    public function testParameterBehindAUrlInAQueryKeepsNoPartOfItsSecret(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('next=https://host:8080&token=[filtered]', $scrubber->scrubQueryString('next=https://host:8080&token=ab@cd'));
        self::assertSame('next=redis://u:[filtered]@host&token=[filtered]', $scrubber->scrubQueryString('next=redis://u:abc@host&token=ab@cd'));
        self::assertSame('redis://u:[filtered]@host/0', $scrubber->scrubString('redis://u:a@b&c@host/0'));
    }

    public function testSecretUnderANameLongerThanTheLimitIsMasked(): void
    {
        $prefix = str_repeat('a', 200);
        $event = (new Scrubber())->scrubEvent(EventFactory::normalized([
            'tags' => [$prefix.'_password' => 'hunter2'],
            'request' => ['headers' => [$prefix.'_password' => 'hunter2']],
        ]));
        $harmless = EventFactory::normalized(['tags' => [[$prefix.'_name', 'kept']]]);

        self::assertSame([$prefix => Scrubber::FILTERED], $event->tags);
        self::assertSame(['headers' => [$prefix => Scrubber::FILTERED]], $event->request);
        self::assertSame([$prefix => 'kept'], $harmless->tags);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function workingDirectories(): iterable
    {
        yield 'path' => ['PWD', '/srv/app'];
        yield 'other path' => ['PWD', '/tmp'];
        yield 'previous directory' => ['OLDPWD', '/srv/app'];
        yield 'small letters' => ['pwd', '~/app'];
        yield 'drive letter' => ['Pwd', 'C:\app'];
    }

    #[DataProvider('workingDirectories')]
    public function testWorkingDirectoryStays(string $key, string $path): void
    {
        $scrubber = new Scrubber();
        $json = json_encode([$key => $path], \JSON_THROW_ON_ERROR);

        self::assertSame([$key => $path], $scrubber->scrub([$key => $path]));
        self::assertSame("env $key=$path failed", $scrubber->scrubString("env $key=$path failed"));
        self::assertSame("env $key=\"$path\" failed", $scrubber->scrubString("env $key=\"$path\" failed"));
        self::assertSame("$key=$path", $scrubber->scrubQueryString("$key=$path"));
        self::assertSame($json, $scrubber->scrubBody($json));
        self::assertSame([$key => $path], $scrubber->scrubEvent(EventFactory::normalized(['tags' => [$key => $path]]))->tags);
    }

    public function testOtherValuesAndNamesWithPwdAreMasked(): void
    {
        $scrubber = new Scrubber();

        self::assertSame(['pwd' => Scrubber::FILTERED, 'db_pwd' => Scrubber::FILTERED], $scrubber->scrub(['pwd' => 'hunter2', 'db_pwd' => '/srv/app']));
        self::assertSame('PWD=[filtered] db_pwd=[filtered]', $scrubber->scrubString('PWD=hunter2 db_pwd=/srv/app'));
        self::assertSame('{"pwd":"[filtered]","db_pwd":"[filtered]"}', $scrubber->scrubBody('{"pwd":"\"/x","db_pwd":"/srv/app"}'));
        self::assertSame('PWD=/srv?token=[filtered]', $scrubber->scrubString('PWD=/srv?token=abc'));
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
