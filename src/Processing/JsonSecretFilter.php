<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Works on the text instead of decoded data, so JSON cut off by the SDK is filtered too and the rest keeps its form.
 */
final class JsonSecretFilter
{
    private const string OPEN_STRING = '"(?:[^"\\\\]++|\\\\.)*+';
    private const string KEY = '/('.self::OPEN_STRING.'")\s*+:\s*+|'.self::OPEN_STRING.'(?:"|\\\\?\z)(*SKIP)(*FAIL)/s';
    private const string VALUE_TOKEN = '/\G(?:'.self::OPEN_STRING.'(?:"|\\\\?\z)|[{}\[\],]|[^"{}\[\],]++)/s';

    /**
     * @param \Closure(string): bool $isSecretKey
     */
    public static function filter(string $json, \Closure $isSecretKey): string
    {
        $filtered = '';
        $offset = 0;
        while (1 === ($found = preg_match(self::KEY, $json, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            $valueStart = $match[0][1] + \strlen($match[0][0]);
            $filtered .= substr($json, $offset, $valueStart - $offset);
            $offset = $valueStart;
            if ($isSecretKey(self::decodeKey($match[1][0]))) {
                $filtered .= '"'.Scrubber::FILTERED.'"';
                $offset = self::findValueEnd($json, $valueStart);
            }
        }

        return $filtered.(false === $found ? Scrubber::FILTERED : substr($json, $offset));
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
        $decoded = json_decode($key, flags: \JSON_INVALID_UTF8_SUBSTITUTE);

        return \is_string($decoded) ? $decoded : $key;
    }
}
