<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Filters text that is printed for a reader, so unlike TextSecretFilter it also reads "key: value" and drops whole logins. When the end of a value is unclear it filters more, not less.
 */
final class PrintedTextFilter
{
    private const string WHOLE_LOGIN = '(?:[^\s/?#"<>@]++@++)++';
    private const string CUT_LOGIN = '(?<=://|:\\\\/\\\\/)[^\s/?#"<>@:\[]++:\d*+[^\s/?#"<>@\d.,;:!)\]\'][^\s/?#"<>@]*+\z';
    private const string LOGIN = '~(\\\\?/\\\\?/)(?:'.self::WHOLE_LOGIN.'|'.self::CUT_LOGIN.')~';
    private const string NAME = '[\w.\-%\[\]\x80-\xFF]';
    private const string SEPARATOR = '[\\\\"\']*+\]?+[ \t]*+(?:=>|:=|=(?!=++\s)|:(?!:))[ \t]*+';
    private const string AFTER_BEARER = '(?<=bearer)(?:[ \t]++|\+|%20)(?![ \t:=])';
    private const string KEY = '/(?<!'.self::NAME.')(bearer(?=%20)|'.self::NAME.'++)(?:'.self::SEPARATOR.'|'.self::AFTER_BEARER.')/i';
    private const string CLASS_OR_FILE = '/(?:error|exception|\.(?:php|[cm]?[jt]sx?|vue|py|rb|go|java))$/iD';

    private const string QUOTED = '/\G(\\\\*+["\'])(.*?)(?:(?<!\\\\)\1|\z)/s';
    private const string UNQUOTED = '/\G(?:(?:bearer|basic)[ \t]++)?[^\s&"\']++/i';
    private const string CREDENTIALS_PART = '(?:="[^"\r\n]*+"?+|[^\s&"\',])++';
    private const string CREDENTIALS = '/\G(?:[a-z][\w-]*+[ \t]++)?'.self::CREDENTIALS_PART.'(?:,[ \t]*+(?=[\w-]++=)'.self::CREDENTIALS_PART.')*+/i';
    private const string COOKIE_PART = '(?:="[^"\r\n]*+"?+|[^\s"\'])++';
    private const string COOKIES = '/\G'.self::COOKIE_PART.'(?:(?<=;)[ \t]++(?=[^\s"\';=]++=)'.self::COOKIE_PART.')*+/';
    private const string CLOSING_PUNCTUATION = ',;)}>.\\';

    /**
     * Drops a login from every URL too, also one that a length limit cut before the "@".
     *
     * @param \Closure(string): bool $isSecretKey
     */
    public static function filter(string $text, \Closure $isSecretKey): string
    {
        $text = preg_replace(self::LOGIN, '$1', $text) ?? Scrubber::FILTERED;
        $filtered = '';
        $offset = 0;
        while (1 === ($found = preg_match(self::KEY, $text, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            $valueStart = $match[0][1] + \strlen($match[0][0]);
            $filtered .= substr($text, $offset, $valueStart - $offset);
            $offset = $valueStart;
            $key = urldecode($match[1][0]);
            if (1 !== preg_match(self::CLASS_OR_FILE, $key) && $isSecretKey($key)) {
                [$replacement, $offset] = self::filterValue($text, $valueStart, $key);
                $filtered .= $replacement;
            }
        }

        return $filtered.(false === $found ? Scrubber::FILTERED : substr($text, $offset));
    }

    /**
     * @return array{string, int} the replacement and the offset behind the value
     */
    private static function filterValue(string $text, int $offset, string $key): array
    {
        $isQuoted = preg_match(self::QUOTED, $text, $match, 0, $offset);
        if (false === $isQuoted) {
            return [Scrubber::FILTERED, \strlen($text)];
        }
        if (1 === $isQuoted) {
            $closing = substr($match[0], \strlen($match[1]) + \strlen($match[2]));

            return [$match[1].Scrubber::FILTERED.$closing, $offset + \strlen($match[0])];
        }

        $isAlreadyFiltered = 0 === substr_compare($text, Scrubber::FILTERED, $offset, \strlen(Scrubber::FILTERED));
        if (!$isAlreadyFiltered && \in_array($text[$offset] ?? '', ['[', '{'], true)) {
            return [Scrubber::FILTERED, JsonSecretFilter::findValueEnd($text, $offset)];
        }

        $pattern = match (true) {
            false !== stripos($key, 'cookie') => self::COOKIES,
            false !== stripos($key, 'auth') => self::CREDENTIALS,
            default => self::UNQUOTED,
        };
        $isFound = preg_match($pattern, $text, $match, 0, $offset);
        if (false === $isFound) {
            return [Scrubber::FILTERED, \strlen($text)];
        }
        $value = rtrim($match[0] ?? '', self::CLOSING_PUNCTUATION);

        return ['' === $value ? '' : Scrubber::FILTERED, $offset + \strlen($value)];
    }
}
