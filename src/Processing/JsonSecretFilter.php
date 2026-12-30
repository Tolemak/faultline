<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Works on the text instead of decoded data, so JSON cut off by the SDK is filtered too and the rest keeps its form.
 */
final class JsonSecretFilter
{
    private const string STRING_TEXT = '(?:[^"\\\\]++|\\\\.)*+';
    private const string OPEN_STRING = '"'.self::STRING_TEXT;
    private const string KEY = '/"('.self::STRING_TEXT.')"\s*+:\s*+|'.self::OPEN_STRING.'(?:"|\\\\?\z)(*SKIP)(*FAIL)/s';
    private const string LOOSE_TEXT = '(?:[^":\\\\]++|\\\\.)*+';
    private const string LOOSE_KEY = '/('.self::LOOSE_TEXT.')"?\s*+:\s*+|'.self::LOOSE_TEXT.'(?:"|\\\\?\z)(*SKIP)(*FAIL)/s';
    private const string ASCII_ESCAPE = '/\\\\u00([2-7][\dA-F])/i';
    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";
    private const string VALUE_TOKEN = '/\G(?:'.self::OPEN_STRING.'(?:"|\\\\?\z)|[{}\[\],]|[^"{}\[\],]++)/s';

    /**
     * In broken JSON a quote may be missing, so there any text in front of a colon counts as a key.
     *
     * @param \Closure(string, string): bool $isSecret gets the key and the start of the value
     */
    public static function filter(string $json, \Closure $isSecret): string
    {
        $pattern = self::isValid($json) ? self::KEY : self::LOOSE_KEY;
        $filtered = '';
        $offset = 0;
        while (1 === ($found = preg_match($pattern, $json, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            $valueStart = $match[0][1] + \strlen($match[0][0]);
            $filtered .= substr($json, $offset, $valueStart - $offset);
            $offset = $valueStart;
            if ($isSecret(self::decodeKey($match[1][0]), substr($json, $offset, TextSecretFilter::VALUE_START_LENGTH))) {
                $filtered .= '"'.Scrubber::FILTERED.'"';
                $offset = self::findValueEnd($json, $valueStart);
            }
        }

        return $filtered.(false === $found ? Scrubber::FILTERED : substr($json, $offset));
    }

    public static function isValid(string $json): bool
    {
        return json_validate(ltrim($json, self::BYTE_ORDER_MARK), flags: \JSON_INVALID_UTF8_IGNORE);
    }

    private static function findValueEnd(string $json, int $offset): int
    {
        $depth = 0;
        while (1 === preg_match(self::VALUE_TOKEN, $json, $match, 0, $offset)) {
            $step = match ($match[0]) {
                '{', '[' => 1,
                '}', ']' => -1,
                default => 0,
            };
            if (0 === $depth && (-1 === $step || ',' === $match[0])) {
                return $offset;
            }
            $depth += $step;
            $offset += \strlen($match[0]);
        }

        return \strlen($json);
    }

    private static function decodeKey(string $key): string
    {
        $decoded = json_decode('"'.$key.'"', flags: \JSON_INVALID_UTF8_SUBSTITUTE);

        return \is_string($decoded) ? $decoded : (string) preg_replace_callback(
            self::ASCII_ESCAPE,
            static fn (array $match): string => (string) hex2bin($match[1]),
            $key,
        );
    }
}
