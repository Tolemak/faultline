<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\Checksum;
use App\Processing\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpProcess;

final class ScrubberTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function sensitiveKeys(): iterable
    {
        foreach (['password', 'db_passwd', 'client_secret', 'accessToken', 'api_key', 'apikey', 'Authorization', 'set_cookie', 'session_id', 'csrf', 'SENTRY_DSN', 'private_key'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('sensitiveKeys')]
    public function testFiltersSensitiveKeysAtAnyDepth(string $key): void
    {
        $scrubbed = (new Scrubber())->scrub(['outer' => [['inner' => [$key => 'value', 'safe' => 'kept']]]]);

        self::assertSame(['outer' => [['inner' => [$key => Scrubber::FILTERED, 'safe' => 'kept']]]], $scrubbed);
    }

    public function testMasksCardNumbersPassingLuhn(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('paid with [card] today', $scrubber->scrubString('paid with 4111 1111 1111 1111 today'));
        self::assertSame('card [card]', $scrubber->scrubString('card 5500-0000-0000-0004'));
        self::assertSame('order 4111111111111112', $scrubber->scrubString('order 4111111111111112'));
        self::assertSame('id 1234567890', $scrubber->scrubString('id 1234567890'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsWithCardsNextToDigits(): iterable
    {
        yield 'expiry date after the card' => ['4111 1111 1111 1111 12/27', '[card] 12/27'];
        yield 'expiry date and security code after the card' => ['4111-1111-1111-1111-12-2027-123', '[card]-12-2027-123'];
        yield 'number before the card' => ['12 4111 1111 1111 1111', '12 [card]'];
        yield 'numbers on both sides of an unseparated card' => ['12 5500000000000004 34', '12 [card] 34'];
        yield 'Amex grouping' => ['3782 822463 10005 12/27', '[card] 12/27'];
        yield 'two cards' => ['4111 1111 1111 1111 5500 0000 0000 0004', '[card] [card]'];
        yield 'card in uneven groups' => ['41 11 11 11 11 11 11 11', '[card]'];
        yield 'card in uneven groups inside a sentence' => ['paid 41 11 11 11 11 11 11 11 - 2 items', 'paid [card] - 2 items'];
        yield 'number before a card with short outer groups' => ['12 41 1111 1111 1111 11', '12 [card]'];
        yield 'numbers on both sides of a card with short outer groups' => ['12 41 1111 1111 1111 11 34', '12 [card] 34'];
        yield 'number before a card with one short outer group' => ['12-4-1111-1111-1111-111', '12-[card]'];
        yield 'card with short outer groups after another card' => ['5500 0000 0000 0004 12 41 1111 1111 1111 11', '[card] 12 [card]'];
    }

    #[DataProvider('textsWithCardsNextToDigits')]
    public function testCardNextToOtherDigitsIsMaskedAndTheDigitsStay(string $text, string $stored): void
    {
        self::assertSame($stored, (new Scrubber())->scrubString($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function longIds(): iterable
    {
        yield 'unseparated id containing a card number' => ['id 41111111111111111234'];
        yield 'separated id longer than a card' => ['trace 1234567890-4111111111111112-99'];
        yield 'dates in a row' => ['2026-12-23 2026-12-24 2026-12-25'];
        yield 'columns separated by two spaces' => ['4111  1111  1111  1111'];
        yield 'list of small numbers' => ['10 20 30 40 50 60 70 80 90 100'];
        yield 'list of two-digit numbers containing the digits of a card' => ['12 41 11 11 11 11 11 11 11'];
        yield 'list of numbers with short ones between long ones' => ['12 4111 11 11 1111 1111'];
    }

    #[DataProvider('longIds')]
    public function testLongIdIsStoredUnchanged(string $id): void
    {
        $scrubber = new Scrubber();

        self::assertSame($id, $scrubber->scrubString($id));
        self::assertSame('q='.$id, $scrubber->scrubQueryString('q='.$id));
    }

    public function testSpacedIbanIsMaskedAsAWholeWhenItsDigitsLookLikeACard(): void
    {
        self::assertSame('to [iban]', (new Scrubber())->scrubString('to DE77 3704 0044 0532 0008 00'));
    }

    public function testCardUsedAsAKeyInEventDataIsMasked(): void
    {
        $event = EventFactory::normalized([
            'tags' => ['4111111111111111' => 'a', 'token 5500-0000-0000-0004' => 'b', '404' => 'c'],
            'contexts' => ['app' => ['4111 1111 1111 1111' => 'a', 'name' => 'shop']],
            'extra' => ['4111111111111111' => 'a', 'nested' => ['4111111111111111' => ['5500000000000004' => 'b']], 'list' => ['x', 'y']],
            'request' => ['data' => ['4111-1111-1111-1111' => 'a', 'step' => 2]],
        ]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame(['[card]' => 'a', 'token [card]' => Scrubber::FILTERED, 404 => 'c'], $scrubbed->tags);
        self::assertSame(['app' => ['[card]' => 'a', 'name' => 'shop']], $scrubbed->contexts);
        self::assertSame(['[card]' => 'a', 'nested' => ['[card]' => ['[card]' => 'b']], 'list' => ['x', 'y']], $scrubbed->extra);
        self::assertSame(['data' => ['[card]' => 'a', 'step' => 2]], $scrubbed->request);
    }

    public function testEveryValueStaysWhenKeysOfOneMapAreMaskedToTheSameText(): void
    {
        $cards = ['4111111111111111' => 'a', '5500-0000-0000-0004' => 'b', '[card] 2' => 'c', '3782 822463 10005' => 'd'];
        $stored = ['[card]' => 'a', '[card] 2' => 'b', '[card] 2 2' => 'c', '[card] 3' => 'd'];
        $event = EventFactory::normalized([
            'tags' => $cards,
            'contexts' => $cards,
            'extra' => ['nested' => $cards, 'masked' => ['token 4111111111111111' => 'x', 'token 5500000000000004' => 'y']],
            'request' => ['query_string' => $cards, 'data' => $cards],
        ]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame($stored, $scrubbed->tags);
        self::assertSame($stored, $scrubbed->contexts);
        self::assertSame(['nested' => $stored, 'masked' => ['token [card]' => Scrubber::FILTERED, 'token [card] 2' => Scrubber::FILTERED]], $scrubbed->extra);
        self::assertSame(['query_string' => $stored, 'data' => $stored], $scrubbed->request);
    }

    public function testManyKeysMaskedToTheSameTextAreStoredInTime(): void
    {
        $keys = [];
        for ($number = 0; \count($keys) < 40_000; ++$number) {
            $key = \sprintf('4%015d', $number);
            if (Checksum::luhn($key)) {
                $keys[$key] = $number;
            }
        }

        $stored = self::resultInLinearTime(
            static fn (): mixed => (new Scrubber())->scrub(\array_slice($keys, 0, 10_000, true)),
            static fn (): mixed => (new Scrubber())->scrub($keys),
        );
        self::assertIsArray($stored);
        self::assertTrue(array_values($keys) === array_values($stored), 'Every value must stay in its place.');
        self::assertSame('[card] 40000', array_key_last($stored));
    }

    public function testCardStoredAsAnIntegerIsMaskedAndOrdinaryIntegersStay(): void
    {
        $values = ['card' => 4111111111111111, 'cards' => [378282246310005], 'order' => 4111111111111112, 'at_ms' => 1700000000004, 'step' => 2];

        self::assertSame(
            ['card' => '[card]', 'cards' => ['[card]'], 'order' => 4111111111111112, 'at_ms' => 1700000000004, 'step' => 2],
            (new Scrubber())->scrub($values),
        );
    }

    public function testMasksValidIbans(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('to [iban]', $scrubber->scrubString('to DE89 3704 0044 0532 0130 00'));
        self::assertSame('to [iban]', $scrubber->scrubString('to GB82WEST12345698765432'));
        self::assertSame('to GB00WEST12345698765432', $scrubber->scrubString('to GB00WEST12345698765432'));
    }

    public function testScrubsTransactionAndPreservesNull(): void
    {
        $scrubber = new Scrubber();
        $event = EventFactory::normalized(['transaction' => '/payments/4111111111111111/DE89370400440532013000']);

        self::assertSame('/payments/[card]/[iban]', $scrubber->scrubEvent($event)->transaction);
        self::assertNull($scrubber->scrubEvent(EventFactory::normalized([]))->transaction);
    }

    public function testFiltersQueryStringsAndUrls(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('page=2&token=[filtered]&api%5Fkey=[filtered]', $scrubber->scrubQueryString('page=2&token=abc&api%5Fkey=x'));
        self::assertSame('', $scrubber->scrubQueryString(''));
        self::assertSame('https://shop.example.com/a?session=[filtered]&q=1#top', $scrubber->scrubUrl('https://shop.example.com/a?session=s1&q=1#top'));
        self::assertSame('https://shop.example.com/a?q=1', $scrubber->scrubUrl('https://shop.example.com/a?q=1'));
        self::assertSame('https://shop.example.com/a', $scrubber->scrubUrl('https://shop.example.com/a'));
        self::assertSame('https://shop.example.com/a#access_token=[filtered]&state=1', $scrubber->scrubUrl('https://shop.example.com/a#access_token=abc&state=1'));
        self::assertSame('https://shop.example.com/#access_token=[filtered]&redirect=/pay?step=1', $scrubber->scrubUrl('https://shop.example.com/#access_token=abc&redirect=/pay?step=1'));
        self::assertSame('https://shop.example.com/a?q=1#/pay?token=[filtered]', $scrubber->scrubUrl('https://shop.example.com/a?q=1#/pay?token=abc'));
        self::assertSame('https://shop.example.com/#/session/[card]', $scrubber->scrubUrl('https://shop.example.com/#/session/4111111111111111'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urlsWithSeveralFragments(): iterable
    {
        yield 'secret in the last fragment' => ['/a#/b?token=abc&q=1#/c?token=def#/d?token=ghi', '/a#/b?token=[filtered]&q=1#/c?token=[filtered]#/d?token=[filtered]'];
        yield 'secret in a fragment without a question mark' => ['/a#/b?q=1#token=abc&step=2', '/a#/b?q=1#token=[filtered]&step=2'];
        yield 'fragments before a parameter' => ['/a#b#c?token=abc', '/a#b#c?token=[filtered]'];
        yield 'card in the last fragment' => ['/a#/b?q=1#/c/4111%201111%201111%201111', '/a#/b?q=1#/c/[card]'];
        yield 'empty parts' => ['?#?#', '?#?#'];
    }

    #[DataProvider('urlsWithSeveralFragments')]
    public function testSecretInAnyFragmentOfAUrlIsFiltered(string $url, string $stored): void
    {
        self::assertSame($stored, (new Scrubber())->scrubUrl($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function repeatedUrlParts(): iterable
    {
        yield 'fragments with parameters' => ['#?', '#?token=abc'];
        yield 'fragments without parameters' => ['#', '?token=abc'];
        yield 'fragments with a path' => ['#a?b', '#?token=abc'];
    }

    #[DataProvider('repeatedUrlParts')]
    public function testMegabyteOfUrlFragmentsIsFilteredWithinTheWorkerMemoryLimit(string $repeated, string $end): void
    {
        $autoload = var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true);
        $url = \sprintf('str_repeat(%s, %d).%s', var_export($repeated, true), intdiv(1_048_576, \strlen($repeated)), var_export($end, true));
        $process = new PhpProcess("<?php ini_set('memory_limit', '64M'); require $autoload; echo (new App\\Processing\\Scrubber())->scrubUrl($url);", timeout: 20);

        $process->run();

        self::assertSame(0, $process->getExitCode(), substr($process->getOutput().$process->getErrorOutput(), -500));
        self::assertTrue(str_repeat($repeated, intdiv(1_048_576, \strlen($repeated))).str_replace('abc', Scrubber::FILTERED, $end) === $process->getOutput(), 'Only the token may change.');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function digitGroupBodies(): iterable
    {
        yield 'single spaces' => ['', '1 ', 'x 4111 1111 1111 1111'];
        yield 'double spaces' => ['', '1  ', 'x 4111 1111 1111 1111'];
        yield 'form body' => ['q=', '1+', 'x&card=4111+1111+1111+1111'];
        yield 'encoded spaces' => ['q=', '1%20', 'x&card=4111+1111+1111+1111'];
        yield 'escaped JSON spaces' => ['{"q":"', '1\u0020', 'x","card":"4111\u00201111\u00201111\u00201111'];
    }

    #[DataProvider('digitGroupBodies')]
    public function testMegabyteOfDigitGroupsIsMaskedWithinTheWorkerMemoryLimit(string $start, string $repeated, string $end): void
    {
        $count = intdiv(1_048_576, \strlen($repeated));
        $autoload = var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true);
        $body = \sprintf('%s.str_repeat(%s, %d).%s', var_export($start, true), var_export($repeated, true), $count, var_export($end, true));
        // The worker has 64M, about 20M of which the application takes before the event.
        $process = new PhpProcess("<?php ini_set('memory_limit', '32M'); require $autoload; echo (new App\\Processing\\Scrubber())->scrubBody($body);", timeout: 60);

        $process->run();

        self::assertSame(0, $process->getExitCode(), substr($process->getOutput().$process->getErrorOutput(), -500));
        $stored = $process->getOutput();
        self::assertSame('[card]', substr($stored, -6));
        self::assertTrue(str_starts_with($stored, $start.str_repeat($repeated, $count)), 'The text before the card must stay unchanged.');
    }

    public function testScrubsAWholeEvent(): void
    {
        $event = EventFactory::normalized([
            'message' => 'Card 4111 1111 1111 1111 declined',
            'logentry' => ['message' => 'Card 4111 1111 1111 1111 declined'],
            'exception' => ['values' => [[
                'type' => 'PaymentError',
                'value' => 'IBAN DE89370400440532013000 rejected',
                'stacktrace' => ['frames' => [['function' => 'pay', 'vars' => ['password' => 'hunter2', 'amount' => 10]], ['function' => 'main']]],
            ]]],
            'tags' => ['auth_mode' => 'basic', 'browser' => 'Firefox', '404' => 'numeric key'],
            'contexts' => ['app' => ['secret' => 'x', 'name' => 'shop']],
            'request' => [
                'url' => 'https://shop.example.com/pay?token=abc&step=2',
                'query_string' => 'token=abc&step=2',
                'headers' => ['Authorization' => 'Bearer abc', 'Cookie' => 'sid=1', 'X-Api-Key' => 'k', 'X-Forwarded-For' => '192.0.2.4', 'Accept' => 'json'],
                'env' => ['REMOTE_ADDR' => '192.0.2.4', 'SERVER_NAME' => 'shop'],
                'data' => ['card' => '4111111111111111', 'csrf_token' => 't'],
            ],
            'user' => ['id' => '1', 'email' => 'someone@example.com', 'session' => 's'],
            'extra' => ['private' => 'x', 'note' => 'ok'],
        ]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame('Card [card] declined', $scrubbed->message);
        self::assertSame('Card [card] declined', $scrubbed->messageTemplate);
        self::assertSame('IBAN [iban] rejected', $scrubbed->exceptions[0]['value']);
        self::assertSame(['password' => Scrubber::FILTERED, 'amount' => 10], $scrubbed->exceptions[0]['frames'][0]['vars']);
        self::assertNull($scrubbed->exceptions[0]['frames'][1]['vars']);
        self::assertSame(['auth_mode' => Scrubber::FILTERED, 'browser' => 'Firefox', 404 => 'numeric key'], $scrubbed->tags);
        self::assertSame(['app' => ['secret' => Scrubber::FILTERED, 'name' => 'shop']], $scrubbed->contexts);
        $request = $scrubbed->request ?? [];
        self::assertSame(['card' => '[card]', 'csrf_token' => Scrubber::FILTERED], $request['data']);
        self::assertSame(['X-Api-Key' => Scrubber::FILTERED, 'Accept' => 'json'], $request['headers']);
        self::assertSame('https://shop.example.com/pay?token=[filtered]&step=2', $request['url']);
        self::assertSame('token=[filtered]&step=2', $request['query_string']);
        self::assertSame(['SERVER_NAME' => 'shop'], $request['env']);
        self::assertSame(['id' => '1', 'email' => 'someone@example.com', 'session' => Scrubber::FILTERED], $scrubbed->user);
        self::assertSame(['private' => Scrubber::FILTERED, 'note' => 'ok'], $scrubbed->extra);
    }

    public function testBreadcrumbsAreStoredWithoutSecrets(): void
    {
        $event = EventFactory::normalized(['breadcrumbs' => [
            [
                'type' => 'card 4111111111111111',
                'category' => 'pay 4111111111111111',
                'message' => 'Paid with 4111 1111 1111 1111 to DE89370400440532013000',
                'data' => [
                    'password' => 'hunter2',
                    'URL' => 'https://shop.example.com/pay?token=abc&step=2#access_token=def',
                    'from' => '/login?session=s1',
                    'to' => '/cart?page=2',
                    'http.query' => 'api_key=abc&card=4111+1111+1111+1111',
                    'http.fragment' => '/done?token=abc',
                    'query_string' => [['token', 'abc'], ['page', '2']],
                    'request' => ['url' => '/pay?token=abc', 'headers' => ['Authorization' => 'Bearer abc'], 'card' => 4111111111111111],
                    '4111111111111111' => 'card as a key',
                    'note' => 'IBAN DE89370400440532013000',
                    'status_code' => 200,
                ],
            ],
            ['data' => []],
        ]]);

        $breadcrumbs = (new Scrubber())->scrubEvent($event)->breadcrumbs;

        self::assertSame('card [card]', $breadcrumbs[0]['type']);
        self::assertSame('pay [card]', $breadcrumbs[0]['category']);
        self::assertSame('Paid with [card] to [iban]', $breadcrumbs[0]['message']);
        self::assertSame([
            'password' => Scrubber::FILTERED,
            'URL' => 'https://shop.example.com/pay?token=[filtered]&step=2#access_token=[filtered]',
            'from' => '/login?session=[filtered]',
            'to' => '/cart?page=2',
            'http.query' => 'api_key=[filtered]&card=[card]',
            'http.fragment' => '/done?token=[filtered]',
            'query_string' => [['token', Scrubber::FILTERED], ['page', '2']],
            'request' => ['url' => '/pay?token=[filtered]', 'headers' => ['Authorization' => Scrubber::FILTERED], 'card' => '[card]'],
            '[card]' => 'card as a key',
            'note' => 'IBAN [iban]',
            'status_code' => 200,
        ], $breadcrumbs[0]['data']);
        self::assertSame($event->breadcrumbs[1], $breadcrumbs[1]);
    }

    public function testAddressAndQueryRulesApplyAtEveryLevelOfBreadcrumbData(): void
    {
        $stored = self::storedBreadcrumbData([
            'query' => [
                'url' => 'https://example.org/?token=test',
                'filter' => ['to' => '/a?token=test', 'query' => 'token=test&page=2'],
            ],
            'query_string' => [['url', 'https://example.org/?token=test'], ['page', 2]],
            'url' => ['https://example.org/?token=test'],
            'http.query' => ['token=test&page=2'],
        ]);

        self::assertSame([
            'query' => [
                'url' => 'https://example.org/?token=[filtered]',
                'filter' => ['to' => '/a?token=[filtered]', 'query' => 'token=[filtered]&page=2'],
            ],
            'query_string' => [['url', 'https://example.org/?token=[filtered]'], ['page', 2]],
            'url' => ['https://example.org/?token=[filtered]'],
            'http.query' => ['token=[filtered]&page=2'],
        ], $stored);
    }

    public function testEncodedParameterNamesInQueryArraysAreSensitive(): void
    {
        $scrubber = new Scrubber();
        $pairs = EventFactory::normalized(['request' => ['query_string' => [['%74oken', 'test'], ['p%61ge', '2']]]]);
        $map = EventFactory::normalized(['request' => ['query_string' => ['%74oken' => 'test', 'p%61ge' => '2']]]);

        self::assertSame(['query_string' => [['%74oken', Scrubber::FILTERED], ['p%61ge', '2']]], $scrubber->scrubEvent($pairs)->request);
        self::assertSame(['query_string' => ['%74oken' => Scrubber::FILTERED, 'p%61ge' => '2']], $scrubber->scrubEvent($map)->request);
        self::assertSame(['query' => [['%74oken', Scrubber::FILTERED]]], self::storedBreadcrumbData(['query' => [['%74oken', 'test']]]));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function userInfoInUrls(): iterable
    {
        yield 'user and password' => ['https://', 'user:test', 'user:[filtered]', 'example.org/a?page=2'];
        yield 'user only' => ['https://', 'user', '[filtered]', 'example.org'];
        yield 'at sign in the password' => ['https://', 'user:te@st', 'user:[filtered]', 'example.org/a'];
        yield 'question mark later' => ['https://', 'user:a=b', 'user:[filtered]', 'example.org/?page=2#/b?step=1'];
        yield 'no scheme' => ['//', 'user:test', '[filtered]', 'example.org/a'];
        yield 'address in a parameter' => ['/login?next=https://', 'user:test', 'user:[filtered]', 'example.org/a'];
    }

    #[DataProvider('userInfoInUrls')]
    public function testUserInfoInAUrlIsFiltered(string $start, string $userInfo, string $masked, string $end): void
    {
        $url = $start.$userInfo.'@'.$end;
        $stored = $start.$masked.'@'.$end;
        $request = EventFactory::normalized(['request' => ['url' => $url]]);

        self::assertSame($stored, (new Scrubber())->scrubUrl($url));
        self::assertSame(['url' => $stored], (new Scrubber())->scrubEvent($request)->request);
        self::assertSame(['url' => $stored], self::storedBreadcrumbData(['url' => $url]));
    }

    public function testAnAtSignInASecretParameterDoesNotExposeTheRestOfIt(): void
    {
        $scrubber = new Scrubber();

        foreach (['?', '#'] as $start) {
            $url = '/a'.$start.'next=//example.org&token=te@st';

            self::assertSame('/a'.$start.'next=//example.org&token='.Scrubber::FILTERED, $scrubber->scrubUrl($url));
        }
    }

    public function testAtSignBehindTheHostStays(): void
    {
        $scrubber = new Scrubber();

        foreach (['https://example.org/@user', 'https://example.org?to=a@example.org', 'https://example.org#a@b'] as $url) {
            self::assertSame($url, $scrubber->scrubUrl($url));
        }
    }

    public function testScrubsArrayQueryStringsAndKeepsEmptyParts(): void
    {
        $event = EventFactory::normalized(['request' => ['query_string' => ['token' => 'x', 'q' => 'y'], 'headers' => ['Cookie' => 'a']]]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame(['query_string' => ['token' => Scrubber::FILTERED, 'q' => 'y']], $scrubbed->request);

        $empty = (new Scrubber())->scrubEvent(EventFactory::normalized([]));
        self::assertNull($empty->message);
        self::assertNull($empty->request);
        self::assertNull($empty->user);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authSensitiveKeys(): iterable
    {
        foreach (['auth', 'auth_token', 'x-auth-token', 'Authorization', 'authorisation', 'X-Auth', 'AUTH', 'basicAuth', 'basic_auth', 'bearer'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('authSensitiveKeys')]
    public function testAuthKeyIsSensitiveAsSegment(string $key): void
    {
        self::assertTrue((new Scrubber())->isSensitiveKey($key));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authNonSensitiveKeys(): iterable
    {
        foreach (['author', 'author_id', 'authority', 'oauth_provider_name', 'oauth', 'coauthor'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('authNonSensitiveKeys')]
    public function testAuthKeyIsNotSensitiveWhenNotASegment(string $key): void
    {
        self::assertFalse((new Scrubber())->isSensitiveKey($key));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rawBodies(): iterable
    {
        yield 'JSON' => [
            '{"email":"a@example.com","password":"hunter2","total":10.0,"items":{}}',
            '{"email":"a@example.com","password":"[filtered]","total":10.0,"items":{}}',
        ];
        yield 'nested JSON' => [
            '{"user": {"name": "Ann", "tokens": [{"id": 1}, "abc"], "pass\u0077ord" : "a\"b,c"}, "cards": ["4111111111111111"], "note": "password: none"}',
            '{"user": {"name": "Ann", "tokens": "[filtered]", "pass\u0077ord" : "[filtered]"}, "cards": ["[card]"], "note": "password: none"}',
        ];
        yield 'form' => ['password=hunter2&step=2&api%5Fkey=x', 'password=[filtered]&step=2&api%5Fkey=[filtered]'];
        yield 'JSON cut inside a secret' => ['{"step":2,"token":"abc","password":"hunt', '{"step":2,"token":"[filtered]","password":"[filtered]"'];
        yield 'JSON cut after an escape character' => ['{"step":2,"password":"hunt\\', '{"step":2,"password":"[filtered]"'];
        yield 'JSON cut inside a secret object' => ['[{"step":2,"session":{"id":"s1","ip":["a"', '[{"step":2,"session":"[filtered]"'];
        yield 'JSON cut inside a harmless value' => ['{"password":"hunter2","email":"a@exam', '{"password":"[filtered]","email":"a@exam'];
        yield 'plain text' => ['Reset your password, card 4111 1111 1111 1111, step = 2', 'Reset your password, card [card], step = 2'];
    }

    #[DataProvider('rawBodies')]
    public function testRawRequestBodyIsStoredWithoutSecrets(string $body, string $stored): void
    {
        $event = EventFactory::normalized(['request' => ['method' => 'POST', 'data' => $body]]);

        self::assertSame(['method' => 'POST', 'data' => $stored], (new Scrubber())->scrubEvent($event)->request);
    }

    public function testQueryStringPairsAreStoredWithoutSecrets(): void
    {
        $event = EventFactory::normalized(['request' => ['query_string' => [['token', 'abc'], ['page', '2'], ['card', '4111111111111111']]]]);

        self::assertSame(
            ['query_string' => [['token', Scrubber::FILTERED], ['page', '2'], ['card', '[card]']]],
            (new Scrubber())->scrubEvent($event)->request,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function queriesWithCards(): iterable
    {
        yield 'spaces as plus signs' => ['card=4111+1111+1111+1111&step=2', 'card=[card]&step=2'];
        yield 'spaces as %20' => ['card=4111%201111%201111%201111&step=2', 'card=[card]&step=2'];
        yield 'encoded dashes' => ['card=5500%2D0000%2d0000-0004', 'card=[card]'];
        yield 'encoded digits' => ['card=%34111%31111+11111111', 'card=[card]'];
        yield 'encoded space before the card' => ['note=paid%204111111111111111%20today', 'note=paid%20[card]%20today'];
        yield 'number after the card' => ['card=4111111111111111+2', 'card=[card]+2'];
        yield 'sensitive key' => ['token4111111111111111=x', 'token[card]=[filtered]'];
        yield 'sensitive key with encoded spaces' => ['token%204111+1111%201111+1111=x&q=1', 'token%20[card]=[filtered]&q=1'];
        yield 'harmless key' => ['4111+1111+1111+1111=x', '[card]=x'];
        yield 'expiry date after plus signs' => ['card=4111+1111+1111+1111+12/27', 'card=[card]+12/27'];
        yield 'expiry date after %20' => ['card=4111%201111%201111%201111%2012%2F27&step=2', 'card=[card]%2012%2F27&step=2'];
        yield 'number before the card' => ['card=12%204111+1111+1111+1111', 'card=12%20[card]'];
        yield 'number before a card with short outer groups' => ['card=12+41%201111+1111+1111+11', 'card=12+[card]'];
        yield 'digits of an escape in front of a number' => ['q=abc%2012345678901', 'q=abc%2012345678901'];
        yield 'digits of an escape in front of a card' => ['q=abc%204111111111111111', 'q=abc%20[card]'];
    }

    #[DataProvider('queriesWithCards')]
    public function testCardInAnEncodedQueryIsMasked(string $query, string $stored): void
    {
        $scrubber = new Scrubber();

        self::assertSame($stored, $scrubber->scrubQueryString($query));
        self::assertSame($stored, $scrubber->scrubBody($query));
        self::assertSame('https://shop.example.com/a?'.$stored, $scrubber->scrubUrl('https://shop.example.com/a?'.$query));
    }

    public function testCardWithEncodedSpacesInAUrlPathOrFragmentIsMasked(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('https://shop.example.com/pay%20now/[card]', $scrubber->scrubUrl('https://shop.example.com/pay%20now/4111%201111%201111%201111'));
        self::assertSame('https://shop.example.com/#/pay/[card]', $scrubber->scrubUrl('https://shop.example.com/#/pay/4111%201111%201111%201111'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jsonBodiesWithCards(): iterable
    {
        yield 'escaped spaces' => ['{"card":"4111\u00201111\u00201111\u00201111","step":2}', '{"card":"[card]","step":2}'];
        yield 'escaped dashes and digits' => ['{"card":"\u0035500\u002D0000\u002d0000-0004"}', '{"card":"[card]"}'];
        yield 'escapes around the card' => ['{"note":"paid\u00204111 1111 1111 1111\ntoday"}', '{"note":"paid\u0020[card]\ntoday"}'];
        yield 'key' => ['{"4111\u00201111\u00201111\u00201111":"x"}', '{"[card]":"x"}'];
        yield 'sensitive key' => ['{"token\u00204111\u00201111\u00201111\u00201111":"x"}', '{"token\u0020[card]":"[filtered]"}'];
        yield 'expiry date after the card' => ['{"card":"4111\u00201111\u00201111\u00201111\u002012/27"}', '{"card":"[card]\u002012/27"}'];
        yield 'number before the card' => ['{"card":"12\u00204111\u00201111\u00201111\u00201111"}', '{"card":"12\u0020[card]"}'];
        yield 'digits of an escape in front of a number' => ['{"q":"abc\u002012345678901"}', '{"q":"abc\u002012345678901"}'];
        yield 'digits after an escaped backslash' => ['{"path":"C:\\\\4111111111111111"}', '{"path":"C:\\\\[card]"}'];
        yield 'card after a broken escape' => ['{"path":"C:\4111111111111111"}', '{"path":"C:\[card]"}'];
        yield 'JSON cut after the card' => ['{"card":"4111\u00201111\u00201111\u00201111\u00', '{"card":"[card]\u00'];
    }

    #[DataProvider('jsonBodiesWithCards')]
    public function testCardWithJsonEscapesIsMasked(string $body, string $stored): void
    {
        self::assertSame($stored, (new Scrubber())->scrubBody($body));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function encodedTextsWithIbans(): iterable
    {
        yield 'spaces as plus signs' => ['iban=DE89+3704+0044+0532+0130+00&step=2', 'iban=[iban]&step=2'];
        yield 'spaces as %20' => ['iban=DE89%203704%200044%200532%200130%2000&step=2', 'iban=[iban]&step=2'];
        yield 'encoded letters and digits' => ['iban=%44%4589370400440532013%30%300', 'iban=[iban]'];
        yield 'letters inside the IBAN' => ['iban=GB82+%57%45ST+1234+5698+7654+32', 'iban=[iban]'];
        yield 'encoded space before the IBAN' => ['note=to%20DE89370400440532013000%20today', 'note=to%20[iban]%20today'];
        yield 'digits that look like a card' => ['iban=DE77+3704+0044+0532+0008+00', 'iban=[iban]'];
        yield 'card after the IBAN' => ['pay=DE89+3704+0044+0532+0130+00+4111+1111+1111+1111', 'pay=[iban]+[card]'];
        yield 'wrong checksum' => ['iban=DE88+3704+0044+0532+0130+00', 'iban=DE88+3704+0044+0532+0130+00'];
        yield 'word in capital letters after the IBAN' => ['iban=DE89370400440532013000+ABC', 'iban=[iban]+ABC'];
        yield 'escape that looks like a country code' => ['q=%DE89370400440532013000', 'q=%DE89370400440532013000'];
        yield 'escaped JSON spaces' => ['{"iban":"DE89\u00203704\u00200044\u00200532\u00200130\u002000","step":2}', '{"iban":"[iban]","step":2}'];
        yield 'escaped JSON letters and digits' => ['{"iban":"\u0044\u0045\u003889370400440532013000"}', '{"iban":"\u0044\u0045\u003889370400440532013000"}'];
        yield 'escaped JSON letters of a valid IBAN' => ['{"iban":"\u0044\u0045\u00389370400440532013000"}', '{"iban":"[iban]"}'];
        yield 'JSON line break before the IBAN' => ['{"note":"to\nDE89370400440532013000\nnow"}', '{"note":"to\n[iban]\nnow"}'];
    }

    #[DataProvider('encodedTextsWithIbans')]
    public function testEncodedIbanInARawBodyIsMasked(string $body, string $stored): void
    {
        self::assertSame($stored, (new Scrubber())->scrubBody($body));
    }

    public function testEncodedIbanInAUrlIsMasked(): void
    {
        self::assertSame(
            'https://shop.example.com/to/[iban]?from=[iban]#/[iban]',
            (new Scrubber())->scrubUrl('https://shop.example.com/to/DE89%203704%200044%200532%200130%2000?from=GB82+WEST+1234+5698+7654+32#/%44E89370400440532013000'),
        );
    }

    public function testTimestampUsedAsAKeyStaysAndACardUsedAsAnIntegerKeyIsMasked(): void
    {
        self::assertSame(
            ['points' => [1700000000004 => 'a', '[card]' => 'b']],
            (new Scrubber())->scrub(['points' => [1700000000004 => 'a', 4111111111111111 => 'b']]),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'invalid UTF-8 in a JSON value' => ["{\"name\":\"Zo\xEB\",\"card\":\"4111111111111111\"}", "{\"name\":\"Zo\xEB\",\"card\":\"[card]\"}"];
        yield 'invalid UTF-8 in a sensitive JSON key' => ["{\"password\xC3\":\"hunter2\",\"step\":2}", "{\"password\xC3\":\"[filtered]\",\"step\":2}"];
        yield 'invalid UTF-8 in a form' => ["name=Zo\xEB&password=hunter2\xFF", "name=Zo\xEB&password=[filtered]"];
        yield 'invalid UTF-8 in plain text' => ["\xC3\x28 card 4111111111111111 \xFF", "\xC3\x28 card [card] \xFF"];
        yield 'missing comma' => ['{"password":"hunter2" "card":"4111111111111111","step":2}', '{"password":"[filtered]","step":2}'];
        yield 'quote inside a secret' => ['{"password":"hun"ter2","step":2}', '{"password":"[filtered]"'];
        yield 'extra closing brackets' => ['{"password":"hunter2"}]}}', '{"password":"[filtered]"}]}}'];
        yield 'secret without a value' => ['{"password":}', '{"password":"[filtered]"}'];
        yield 'single opening bracket' => ['{', '{'];
        yield 'broken unicode escape in a key' => ['{"\u00zztoken":"abc","step":2}', '{"\u00zztoken":"[filtered]","step":2}'];
        yield 'one JSON document per line' => ["{\"token\":\"abc\"}\n{\"password\":\"hunter2\"}", "{\"token\":\"[filtered]\"}\n{\"password\":\"[filtered]\"}"];
        yield 'missing closing quote before a secret' => ['{"x":"oops,"token":"abc"}', '{"x":"oops,"token":"[filtered]"}'];
        yield 'missing closing quote before an escaped secret key' => ['{"x":"oops,"pass\u0077ord":"abc","step":2}', '{"x":"oops,"pass\u0077ord":"[filtered]","step":2}'];
        yield 'missing opening quote of a secret key' => ['{"step":2,token":"abc"}', '{"step":2,token":"[filtered]"}'];
        yield 'missing closing quote of a secret key' => ['{"token:"abc","step":2}', '{"token:"[filtered]","step":2}'];
        yield 'secret key without quotes' => ['{step:2,token:"abc"}', '{step:2,token:"[filtered]"}'];
        yield 'escaped secret key without quotes on its own line' => ["{\n  pass\\u0077ord: \"abc\"\n}", "{\n  pass\\u0077ord: \"[filtered]\"}"];
        yield 'escaped quote inside a secret key' => ['{"x":"oops,"token\"x":"abc"}', '{"x":"oops,"token\"x":"[filtered]"}'];
        yield 'secret in JSON inside a string that is cut off' => ['{"body":"{\"token\":\"abc\",\"st', '{"body":"{\"token\":"[filtered]"'];
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedBodyIsStoredWithoutSecretsInsteadOfFailing(string $body, string $stored): void
    {
        $event = EventFactory::normalized(['message' => 'Declined', 'request' => ['method' => 'POST', 'data' => $body]]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame('Declined', $scrubbed->message);
        self::assertSame(['method' => 'POST', 'data' => $stored], $scrubbed->request);
    }

    public function testTextThatLooksLikeASecretStaysInCorrectJson(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('{"note":"password: none"}', $scrubber->scrubBody('{"note":"password: none"}'));
        self::assertSame("\xEF\xBB\xBF{\"note\":\"password: none\"}", $scrubber->scrubBody("\xEF\xBB\xBF{\"note\":\"password: none\"}"));
        self::assertSame("{\"note\":\"Zo\xEB password: none\"}", $scrubber->scrubBody("{\"note\":\"Zo\xEB password: none\"}"));
    }

    public function testCardUsedAsAQueryKeyIsMasked(): void
    {
        $scrubber = new Scrubber();
        $pairs = EventFactory::normalized(['request' => ['query_string' => [['token4111111111111111', 'abc'], ['4111 1111 1111 1111', 'x'], ['page', '2']]]]);
        $map = EventFactory::normalized(['request' => ['query_string' => ['token 4111 1111 1111 1111' => 'abc', '5500000000000004' => 'x', 'page' => '2', 7 => 'y']]]);

        self::assertSame(['query_string' => [['token[card]', Scrubber::FILTERED], ['[card]', 'x'], ['page', '2']]], $scrubber->scrubEvent($pairs)->request);
        self::assertSame(['query_string' => ['token [card]' => Scrubber::FILTERED, '[card]' => 'x', 'page' => '2', 7 => 'y']], $scrubber->scrubEvent($map)->request);
    }

    public function testOrdinaryEncodedValuesAreStoredUnchanged(): void
    {
        $scrubber = new Scrubber();
        $query = 'q=red+shoes%20%2d+50%25&name=Zo%c3%AB&order=4111+1111+1111+1112&at=2026-12-23+10%3A15';
        $json = '{"q":"red\u0020shoes \/ \u002d","name":"Zo\u00eb","order":"4111\u00201111\u00201111\u00201112","path":"C:\\\\u0034"}';

        self::assertSame($query, $scrubber->scrubQueryString($query));
        self::assertSame($json, $scrubber->scrubBody($json));
        self::assertSame('token_count=[filtered]', $scrubber->scrubBody('token_count=42 text'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hostileBodies(): iterable
    {
        yield 'encoded spaces' => ['q=', '%20', '&card=4111+1111+1111+1111'];
        yield 'separated digits' => ['q=', '1+', 'x&card=4111+1111+1111+1111'];
        yield 'encoded digits' => ['q=', '%31', '&card=4111+1111+1111+1111'];
        yield 'plain digits' => ['q=', '1', '&card=4111+1111+1111+1111'];
        yield 'escaped JSON spaces' => ['{"q":"', '1\u0020', 'x","card":"4111\u00201111\u00201111\u00201111'];
        yield 'separated groups' => ['q=', '111+', 'x&card=4111+1111+1111+1111+12/27+4111+1111+1111+1111'];
        yield 'groups separated by %20' => ['q=', '1%20', 'x&card=4111+1111+1111+1111'];
        yield 'separated groups in plain text' => ['', '111 ', 'x 4111 1111 1111 1111'];
        yield 'double spaces in plain text' => ['', '1  ', 'x 4111 1111 1111 1111'];
        yield 'escaped JSON backslashes' => ['{"q":"', '\\\\', '","card":"4111\u00201111\u00201111\u00201111'];
        yield 'many parameters' => ['', 'a&', 'card=4111+1111+1111+1111'];
        yield 'nested JSON lists' => ['', '[', '"4111\u00201111\u00201111\u00201111'];
        yield 'many JSON strings' => ['[', '"a", ', '"4111\u00201111\u00201111\u00201111'];
        yield 'words that start like an IBAN' => ['q=', 'DE89+', 'x.&card=4111+1111+1111+1111'];
        yield 'encoded letters' => ['q=', '%44', '&card=4111+1111+1111+1111'];
        yield 'escaped JSON letters' => ['{"q":"', '\u0044', '","card":"4111\u00201111\u00201111\u00201111'];
        yield 'groups with short outer ones' => ['q=', '41+1111+1111+1112+11+', 'x&card=4111+1111+1111+1111'];
        yield 'JSON strings without a closing quote' => ['{', '"x":"oops,', '"card":"4111\u00201111\u00201111\u00201111'];
        yield 'JSON quotes' => ['{', '"', ':"4111\u00201111\u00201111\u00201111'];
        yield 'JSON colons' => ['{', 'a:', '"4111\u00201111\u00201111\u00201111'];
        yield 'spaces after JSON quotes' => ['{', '"          ', '"4111\u00201111\u00201111\u00201111'];
        yield 'passwords without a host' => ['', '://a:', ' x 4111 1111 1111 1111'];
        yield 'encoded passwords without a host' => ['', '%3A%2F%2Fa%3A', ' x 4111 1111 1111 1111'];
        yield 'long name of a secret without a value' => ['', 'token', ' x 4111 1111 1111 1111'];
        yield 'harmless pairs' => ['x ', 'a=', ' x 4111 1111 1111 1111'];
        yield 'backslashes in plain text' => ['x ', '\\', ' x 4111 1111 1111 1111'];
        yield 'nested percent signs' => ['x ', '%25', ' x 4111 1111 1111 1111'];
        yield 'percent sign encoded many times' => ['x %', '25', ' x 4111 1111 1111 1111'];
    }

    #[DataProvider('hostileBodies')]
    public function testCardAfterAMegabyteOfHostileInputIsMaskedInTime(string $start, string $repeated, string $end): void
    {
        $count = intdiv(1_048_576, \strlen($repeated));
        $body = $start.str_repeat($repeated, $count).$end;

        $stored = self::scrubBodyInLinearTime($start, $repeated, $count, $end);

        self::assertSame('[card]', substr($stored, -6));
        self::assertTrue(str_starts_with($stored, substr($body, 0, -\strlen($end))), 'The text before the card must stay unchanged.');
    }

    public function testMegabyteOfSecretsIsFilteredInTime(): void
    {
        $count = intdiv(1_048_576, \strlen('{"token":["a",{}]},'));

        $stored = self::scrubBodyInLinearTime('[', '{"token":["a",{}]},', $count);

        self::assertSame('['.str_repeat('{"token":"[filtered]"},', $count), $stored);
    }

    public function testMegabyteOfSecretsInBrokenJsonIsFilteredInTime(): void
    {
        $count = intdiv(1_048_576, \strlen('"x":"oops,"token":"abc",'));

        $stored = self::scrubBodyInLinearTime('{', '"x":"oops,"token":"abc",', $count);

        self::assertTrue('{'.str_repeat('"x":"oops,"token":"[filtered]",', $count) === $stored, 'Only the tokens may change.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function repeatedSecretsInText(): iterable
    {
        yield 'pairs' => ['/a?token=abc ', '/a?token=[filtered] '];
        yield 'encoded pairs' => ['%3Ftoken%3Dabc%26', '%3Ftoken%3D[filtered]%26'];
        yield 'quoted values' => ['token="a b" ', 'token=[filtered] '];
        yield 'working directories' => ['PWD=/', 'PWD=/'];
        yield 'passwords' => ['db://u:abc@h/x ', 'db://u:[filtered]@h/x '];
    }

    #[DataProvider('repeatedSecretsInText')]
    public function testMegabyteOfSecretsInPlainTextIsFilteredInTime(string $repeated, string $stored): void
    {
        $count = intdiv(1_048_576, \strlen($repeated));

        $result = self::scrubBodyInLinearTime('x ', $repeated, $count);

        self::assertTrue('x '.str_repeat($stored, $count) === $result, 'Only the secrets may change.');
    }

    public function testExceptionTypeScrubbed(): void
    {
        $event = EventFactory::normalized([
            'exception' => ['values' => [[
                'type' => 'Error 4111 1111 1111 1111',
                'value' => 'IBAN DE89370400440532013000 found',
                'stacktrace' => ['frames' => []],
            ]]],
        ]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame('Error [card]', $scrubbed->exceptions[0]['type']);
        self::assertSame('IBAN [iban] found', $scrubbed->exceptions[0]['value']);
    }

    public function testExceptionTypeNullPassthrough(): void
    {
        $event = EventFactory::normalized([
            'exception' => ['values' => [[
                'type' => null,
                'value' => null,
                'stacktrace' => ['frames' => []],
            ]]],
        ]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertNull($scrubbed->exceptions[0]['type']);
        self::assertNull($scrubbed->exceptions[0]['value']);
    }

    public function testScrubsExceptionMechanismAndFrameContext(): void
    {
        $event = EventFactory::normalized([
            'exception' => ['values' => [[
                'mechanism' => ['type' => 'generic', 'data' => ['token' => 'secret', 'card' => '4111111111111111'], 0 => '4111111111111111'],
                'stacktrace' => ['frames' => [[
                    'function' => 'pay',
                    'pre_context' => ['before 4111111111111111', 'unchanged'],
                    'context_line' => 'pay 4111111111111111',
                    'post_context' => ['after DE89370400440532013000'],
                    'vars' => ['password' => 'secret', 'iban' => 'DE89370400440532013000'],
                ]]],
            ]]],
        ]);

        $exception = (new Scrubber())->scrubEvent($event)->exceptions[0];
        $frame = $exception['frames'][0];

        self::assertSame(['type' => 'generic', 'data' => ['token' => Scrubber::FILTERED, 'card' => '[card]'], 0 => '[card]'], $exception['mechanism']);
        self::assertSame('pay', $frame['function']);
        self::assertSame(['before [card]', 'unchanged'], $frame['pre_context']);
        self::assertSame('pay [card]', $frame['context_line']);
        self::assertSame(['after [iban]'], $frame['post_context']);
        self::assertSame(['password' => Scrubber::FILTERED, 'iban' => '[iban]'], $frame['vars']);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function storedBreadcrumbData(array $data): array
    {
        return (new Scrubber())->scrubEvent(EventFactory::normalized(['breadcrumbs' => [['data' => $data]]]))->breadcrumbs[0]['data'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsWithSecrets(): iterable
    {
        $secret = self::syntheticSecret();

        yield 'query parameter' => ["GET https://example.invalid/?token=$secret&page=2 failed", 'GET https://example.invalid/?token=[filtered]&page=2 failed'];
        yield 'encoded parameter name' => ["GET /a?api%5Fkey=$secret&page=2", 'GET /a?api%5Fkey=[filtered]&page=2'];
        yield 'key=value' => ["Login with password=$secret, retry", 'Login with password=[filtered], retry'];
        yield 'key: value' => ["client_secret: $secret (rejected)", 'client_secret: [filtered] (rejected)'];
        yield 'value in quotes' => ["password = \"$secret and $secret\" rejected", 'password = "[filtered]" rejected'];
        yield 'value without a closing quote' => ["{\"token\":\"$secret", '{"token":"[filtered]'];
        yield 'JSON' => ["Sent {\"api_key\": \"$secret\", \"step\": 2}", 'Sent {"api_key": "[filtered]", "step": 2}'];
        yield 'escaped JSON' => ["{\\\"password\\\":\\\"$secret\\\",\\\"step\\\":2}", '{\"password\":\"[filtered]\",\"step\":2}'];
        yield 'nested JSON' => ["{\"session\":{\"id\":\"$secret\"},\"step\":2}", '{"session":[filtered],"step":2}'];
        yield 'PHP array' => ["['password' => '$secret', 'step' => 2]", "['password' => '[filtered]', 'step' => 2]"];
        yield 'PHP assignment' => ["\$config['password'] = '$secret';", "\$config['password'] = '[filtered]';"];
        yield 'printed array' => ["[secret] => $secret", '[secret] => [filtered]'];
        yield 'Authorization header' => ["Authorization: Basic $secret rejected", 'Authorization: [filtered] rejected'];
        yield 'Authorization header with parameters' => ["Authorization: Digest username=\"a b\", response=\"$secret\" rejected", 'Authorization: [filtered] rejected'];
        yield 'Authorization header in quotes' => ["curl -H \"Authorization: Bearer $secret\" https://example.invalid/", 'curl -H "Authorization: [filtered]" https://example.invalid/'];
        yield 'Bearer value' => ["Header Bearer $secret rejected", 'Header Bearer [filtered] rejected'];
        yield 'Bearer value behind another name' => ["token: Bearer $secret rejected", 'token: [filtered] rejected'];
        yield 'cookies' => ["Cookie: sid=$secret; theme=$secret rejected", 'Cookie: [filtered] rejected'];
        yield 'login in a URL' => ["postgres://app:$secret@db.example.invalid/shop is down", 'postgres://db.example.invalid/shop is down'];
        yield 'login with an at sign' => ["https://app:$secret@$secret@example.invalid/app.js", 'https://example.invalid/app.js'];
        yield 'login in an escaped URL' => ["https:\\/\\/app:$secret@example.invalid\\/app.js", 'https:\/\/example.invalid\/app.js'];
        yield 'login cut by a length limit' => ["Cannot reach https://app:$secret", 'Cannot reach https://'];
        yield 'encoded card in a URL' => ['GET /pay?card=4111%201111%201111%201111 failed', 'GET /pay?card=[card] failed'];
        yield 'invalid UTF-8' => ["Zo\xEB sent token=$secret", 'Zo? sent token=[filtered]'];
        yield 'already filtered' => ['GET /a?token=[filtered]&page=2', 'GET /a?token=[filtered]&page=2'];
    }

    #[DataProvider('textsWithSecrets')]
    public function testSecretInFreeTextIsFiltered(string $text, string $printed): void
    {
        self::assertSame($printed, (new Scrubber())->scrubText($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmlessTexts(): iterable
    {
        foreach ([
            'Unexpected token < in JSON at position 0',
            'App\Security\TokenExpiredException: Signature is too old',
            'Token::create() failed',
            'if ($token === null) {',
            'thrown in /srv/shop/src/Token.php:42',
            'author: Ann, step=2',
            'Mail to someone@example.invalid bounced',
            'https://cdn.example.invalid/npm/react@18/index.js',
            'Cannot reach redis://cache.example.invalid:6379.',
            'Żółw: brak pliku',
            '',
        ] as $text) {
            yield "text: $text" => [$text];
        }
    }

    #[DataProvider('harmlessTexts')]
    public function testFreeTextWithoutSecretsStays(string $text): void
    {
        self::assertSame($text, (new Scrubber())->scrubText($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileTextParts(): iterable
    {
        foreach (['a', 'a ', ' ', '"', '"]', '\\', '[', '%', '//a', '://a:', '@', 'token=', 'token:"', 'token:[', 'auth: a, ', 'cookie: a; ', 'bearer ', "\xFF"] as $part) {
            yield bin2hex($part) => [$part];
        }
    }

    #[DataProvider('hostileTextParts')]
    public function testSecretBehindHostileTextIsFilteredInTime(string $repeated): void
    {
        $secret = self::syntheticSecret();
        $count = intdiv(262_144, \strlen($repeated));
        $quarter = str_repeat($repeated, intdiv($count, 4))." password=$secret";
        $whole = str_repeat($repeated, $count)." password=$secret";

        $printed = self::resultInLinearTime(
            static fn (): string => (new Scrubber())->scrubText($quarter),
            static fn (): string => (new Scrubber())->scrubText($whole),
        );

        self::assertStringContainsString(Scrubber::FILTERED, $printed);
        self::assertFalse(str_contains($printed, $secret), 'The secret must be filtered.');
    }

    private static function syntheticSecret(): string
    {
        return implode('-', ['synthetic', 'value', '42']);
    }

    private static function scrubBodyInLinearTime(string $start, string $repeated, int $count, string $end = ''): string
    {
        $quarter = $start.str_repeat($repeated, intdiv($count, 4)).$end;
        $whole = $start.str_repeat($repeated, $count).$end;

        return self::resultInLinearTime(
            static fn (): string => (new Scrubber())->scrubBody($quarter),
            static fn (): string => (new Scrubber())->scrubBody($whole),
        );
    }

    /**
     * @template T
     *
     * @param \Closure(): T $quarter
     * @param \Closure(): T $whole
     *
     * @return T
     */
    private static function resultInLinearTime(\Closure $quarter, \Closure $whole): mixed
    {
        $attempts = 0;
        do {
            $startedAt = hrtime(true);
            $quarter();
            $quarterEndedAt = hrtime(true);
            $result = $whole();
            $growth = (hrtime(true) - $quarterEndedAt) / ($quarterEndedAt - $startedAt);
        } while ($growth >= 8.0 && ++$attempts < 3);

        self::assertLessThan(8.0, $growth, 'Four times the input must not take eight times longer.');

        return $result;
    }
}
