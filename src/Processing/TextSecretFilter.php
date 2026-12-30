<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Finds passwords in URLs and values of secret keys in key=value pairs inside any text. A failed match hides the rest.
 * (*SKIP) goes on behind the text already read instead of reading it again, which keeps the time linear.
 */
final class TextSecretFilter
{
    /** The "://user:" part, no port behind it, then everything up to the last "@" in front of the path. */
    private const string PASSWORD = '~(:(?:\\\\?+/){2}(?!\[)[^\s/?#:"]*+:)(?!\d{1,5}\\\\?+[/?#])[^\s"@]*+(*SKIP)@(?:[^\s/?#"@]*+@)*+~';

    /** A key, also with an encoded "[", "]", "_", "-" or ".", and "=" or its encoded form. An escape in front, such as %3F, is no part of the key. */
    private const string PAIR = '~(?:%[\dA-F]{2})?+((?:[\w.\-\[\]]++|%(?:5[BDF]|2[DE]))++)(*SKIP)(=|%3D)~i';

    /** Whole escapes such as \/ or \\ are read, but never the backslash of an escaped quote. */
    private const string VALUE_TEXT = '[^\s&#"\'<>\\\\%]++|\\\\[^\s"\']';
    private const string QUOTED = '(\\\\*+["\'])(?:(?!\1)\\\\?+.)*+\1?+';
    private const string VALUE = '~\G(?:'.self::QUOTED.')?+(?:'.self::VALUE_TEXT.'|%)*+~';
    private const string ENCODED_VALUE = '~\G(?:'.self::VALUE_TEXT.'|%(?!26))*+~';

    /**
     * @param \Closure(string): bool $isSecretKey
     */
    public static function filter(string $text, \Closure $isSecretKey): string
    {
        $text = self::filterPasswords($text);
        $filtered = '';
        $offset = 0;
        while (1 === ($found = preg_match(self::PAIR, $text, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            $valueStart = $match[0][1] + \strlen($match[0][0]);
            $filtered .= substr($text, $offset, $valueStart - $offset);
            $offset = $valueStart;
            if (!$isSecretKey(rawurldecode($match[1][0]))) {
                continue;
            }
            if (1 !== preg_match('=' === $match[2][0] ? self::VALUE : self::ENCODED_VALUE, $text, $value, 0, $offset)) {
                return $filtered.Scrubber::FILTERED;
            }
            if ('' !== $value[0]) {
                $filtered .= Scrubber::FILTERED;
                $offset += \strlen($value[0]);
            }
        }

        return $filtered.(false === $found ? Scrubber::FILTERED : substr($text, $offset));
    }

    public static function filterPasswords(string $text): string
    {
        return preg_replace(self::PASSWORD, '$1'.Scrubber::FILTERED.'@', $text) ?? Scrubber::FILTERED;
    }
}
