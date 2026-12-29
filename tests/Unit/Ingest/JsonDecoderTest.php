<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Ingest\IngestException;
use App\Ingest\JsonDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonDecoderTest extends TestCase
{
    public function testDecodesObjects(): void
    {
        $decoder = new JsonDecoder(8, 100);

        self::assertSame(['a' => 1, 'b' => ['c' => true]], $decoder->decodeObject('{"a":1,"b":{"c":true}}'));
        self::assertSame([], $decoder->decodeObject('{}'));
        self::assertSame(['1' => 'x'], $decoder->decodeObject('{"1":"x"}'));
    }

    public function testKeepsBigIntegersAsStrings(): void
    {
        self::assertSame(['n' => '123456789012345678901234567890'], (new JsonDecoder(8, 100))->decodeObject('{"n":123456789012345678901234567890}'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDocuments(): iterable
    {
        yield 'syntax' => ['{"a":'];
        yield 'list' => ['[1,2]'];
        yield 'scalar' => ['"text"'];
        yield 'too deep' => [str_repeat('{"a":', 9).'1'.str_repeat('}', 9)];
    }

    #[DataProvider('invalidDocuments')]
    public function testRejectsInvalidDocuments(string $json): void
    {
        $this->expectException(IngestException::class);

        (new JsonDecoder(8, 100))->decodeObject($json);
    }

    public function testReplacesLoneSurrogatesOnly(): void
    {
        $data = (new JsonDecoder(8, 100))->decodeObject('{"high":"abc\ud83d","low":"\udc00x","pair":"\ud83d\ude00","text":"\\\\ud83d","both":"\ud83d\ud83d\ude00"}');

        self::assertSame(['high' => "abc\u{FFFD}", 'low' => "\u{FFFD}x", 'pair' => "\u{1F600}", 'text' => '\\ud83d', 'both' => "\u{FFFD}\u{1F600}"], $data);
    }

    public function testLimitsTheNumberOfElements(): void
    {
        $decoder = new JsonDecoder(8, 4);

        self::assertSame(['a' => [1, 2, 3]], $decoder->decodeObject('{"a":[1,2,3]}'));

        $this->expectException(IngestException::class);
        $this->expectExceptionMessage('Too many JSON elements.');

        $decoder->decodeObject('{"a":[1,2,3,4]}');
    }
}
