<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedBodyIsStoredWithoutSecretsInsteadOfFailing(string $body, string $stored): void
    {
        $event = EventFactory::normalized(['message' => 'Declined', 'request' => ['method' => 'POST', 'data' => $body]]);

        $scrubbed = (new Scrubber())->scrubEvent($event);

        self::assertSame('Declined', $scrubbed->message);
        self::assertSame(['method' => 'POST', 'data' => $stored], $scrubbed->request);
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
    }

    #[DataProvider('hostileBodies')]
    public function testCardAfterAMegabyteOfHostileInputIsMaskedInTime(string $start, string $repeated, string $end): void
    {
        $body = $start.str_repeat($repeated, intdiv(1_048_576, \strlen($repeated))).$end;
        $startedAt = hrtime(true);

        $stored = (new Scrubber())->scrubBody($body);

        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame('[card]', substr($stored, -6));
        self::assertTrue(str_starts_with($stored, substr($body, 0, -\strlen($end))), 'The text before the card must stay unchanged.');
    }

    public function testMegabyteOfSecretsIsFilteredInTime(): void
    {
        $count = intdiv(1_048_576, \strlen('{"token":["a",{}]},'));
        $startedAt = hrtime(true);

        $stored = (new Scrubber())->scrubBody('['.str_repeat('{"token":["a",{}]},', $count));

        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame('['.str_repeat('{"token":"[filtered]"},', $count), $stored);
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
}
