<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Ingest\IngestException;
use App\Ingest\JsonDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpProcess;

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

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function documentsWithinTheLimit(): iterable
    {
        yield 'empty containers' => ['{"a":[],"b":{},"c":[],"d":{}}', 4];
        yield 'brackets and commas in strings' => ['{"a":"'.str_repeat('[{,', 50).'"}', 1];
        yield 'escaped quotes' => ['{"a":"'.str_repeat('\"[{,', 50).'"}', 1];
        yield 'escaped backslashes' => ['{"a\\\\":"\\\\","b":"\\\\\"'.str_repeat(',', 50).'"}', 2];
    }

    #[DataProvider('documentsWithinTheLimit')]
    public function testCountsOnlyTokensOutsideStrings(string $json, int $elements): void
    {
        self::assertCount($elements, (new JsonDecoder(8, 4))->decodeObject($json));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documentsBeyondTheLimit(): iterable
    {
        yield 'after an escaped backslash' => ['{"a":"\\\\","b":['.str_repeat('[],', 50).'[]]}', 'Too many JSON elements.'];
        yield 'after an escaped quote' => ['{"a":"\"","b":['.str_repeat('[],', 50).'[]]}', 'Too many JSON elements.'];
        yield 'with a lone surrogate' => ['{"a":"\ud83d","b":['.str_repeat('[],', 50).'[]]}', 'Too many JSON elements.'];
        yield 'invalid syntax' => ['{"a":['.str_repeat('0,', 50), 'Invalid JSON: Syntax error'];
        yield 'too deep' => [str_repeat('[', 50), 'Invalid JSON: Maximum stack depth exceeded'];
    }

    #[DataProvider('documentsBeyondTheLimit')]
    public function testRejectsTooManyTokens(string $json, string $message): void
    {
        $this->expectException(IngestException::class);
        $this->expectExceptionMessage($message);

        (new JsonDecoder(8, 4))->decodeObject($json);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function megabyteBodies(): iterable
    {
        $arrays = self::nested('[', ']', 8500);
        $objects = self::nested('{"a":', '}', 491);
        $largest = '{"r":['.$objects.str_repeat(',0', 47).',"';

        yield 'nested arrays' => ['['.$arrays.']', 'Too many JSON elements.'];
        yield 'nested arrays in an object' => ['{"a":['.$arrays.']}', 'Too many JSON elements.'];
        yield 'nested arrays after escapes' => ['{"\"[":"\\\\","a":['.$arrays.']}', 'Too many JSON elements.'];
        yield 'largest accepted body' => [$largest.str_repeat('x', 1_048_576 - \strlen($largest) - 3).'"]}', '30000'];
        yield 'most brackets and commas accepted' => ['{"a":['.str_repeat('[],', 29_998).'[]]}', '30000'];
    }

    #[DataProvider('megabyteBodies')]
    public function testStaysWithinTheWebMemoryLimit(string $json, string $output): void
    {
        self::assertLessThanOrEqual(1_048_576, \strlen($json));
        $process = $this->decodeInProcess($json, 'count((new App\Ingest\JsonDecoder(64, 30000))->decodeObject($body), COUNT_RECURSIVE)');

        self::assertSame(0, $process->getExitCode(), substr($process->getOutput().$process->getErrorOutput(), -500));
        self::assertSame($output, $process->getOutput());
    }

    public function testEnvelopeItemHeadersStayWithinTheWebMemoryLimit(): void
    {
        $body = "{}\n".str_repeat('{"type":"session","a":['.self::nested('[', ']', 480)."]}\n\n", 17);
        self::assertLessThanOrEqual(1_048_576, \strlen($body));
        $process = $this->decodeInProcess($body, 'count((new App\Ingest\Envelope\EnvelopeParser(new App\Ingest\JsonDecoder(64, 30000), 100))->parse($body)->items)');

        self::assertSame(0, $process->getExitCode(), substr($process->getOutput().$process->getErrorOutput(), -500));
        self::assertSame('17', $process->getOutput());
    }

    private static function nested(string $open, string $close, int $count): string
    {
        $value = str_repeat($open, 60).'0'.str_repeat($close, 60);

        return str_repeat($value.',', $count - 1).$value;
    }

    private function decodeInProcess(string $body, string $expression): PhpProcess
    {
        $autoload = var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true);
        $gzip = var_export(base64_encode((string) gzencode($body)), true);
        $process = new PhpProcess(<<<PHP
            <?php
            ini_set('memory_limit', '96M');
            require $autoload;
            try {
                \$body = (new App\\Ingest\\BodyDecoder(1048576, 1048576))->decode(base64_decode($gzip), 'gzip');
                echo $expression;
            } catch (App\\Ingest\\IngestException \$e) {
                echo \$e->getMessage();
            }
            PHP, timeout: 60);
        $process->run();

        return $process;
    }
}
