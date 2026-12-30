<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Finds passwords in URLs and values of secret keys in key=value pairs inside any text. A failed match hides the rest.
 * (*SKIP) goes on behind the text already read instead of reading it again, which keeps the time linear.
 */
final class TextSecretFilter
{
    /** Characters of a value that decide whether it is a path, with an opening quote and escapes. */
    public const int VALUE_START_LENGTH = 8;

    private const string NEXT_PARAMETER = '&[^\s&=@]*+=';

    /** The "://user:" part, no port behind it, then everything up to the last "@" in front of the path or the next parameter. */
    private const string PASSWORD = '~(:(?:\\\\?+/){2}(?!\[)[^\s/?#:"]*+:)(?!\d{1,5}(?:\\\\?+[/?#]|'.self::NEXT_PARAMETER.'))[^\s"@]*+(*SKIP)@(?:(?:[^\s/?#&"@]++|(?!'.self::NEXT_PARAMETER.')&)*+@)*+~';

    /** The same "://user:" part when the SDK cut the text before the "@" and marked it with an ellipsis. Without the mark it looks like a port or a tag. */
    private const string CUT_PASSWORD = '~(:(?:\\\\?+/){2}(?!\[)[^\s/?#:"@]*+:)(?!\[|\d{1,5}(?:\.\.\.|…)\z)[^\s/?#"@]+?(?=(?:\.\.\.|…)\z)~';

    /** A key, also with an encoded "[", "]", "_", "-" or ".", and "=" or its encoded form. An escape in front, such as %3F, is no part of the key. */
    private const string PAIR = '~(?:%[\dA-F]{2})?+((?:[\w.\-\[\]]++|%(?:5[BDF]|2[DE]))++)(*SKIP)(=|%3D)~i';

    /** A quoted value ends at the first quote without a backslash, so an escaped opening quote hides too much rather than too little. */
    private const string VALUE = '~\G(?:\\\\*+(["\'])(?:(?!\1)\\\\?+.)*+\1?+)?+[^\s&#"\'<>]*+~';
    private const string ENCODED_VALUE = '~\G(?:[^\s&#"\'<>%]++|%(?!26))*+~';

    /**
     * @param \Closure(string, string): bool $isSecret gets the key and the start of the value
     */
    public static function filter(string $text, \Closure $isSecret): string
    {
        $text = self::filterPasswords($text);
        $filtered = '';
        $offset = 0;
        while (1 === ($found = preg_match(self::PAIR, $text, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            $valueStart = $match[0][1] + \strlen($match[0][0]);
            $filtered .= substr($text, $offset, $valueStart - $offset);
            $offset = $valueStart;
            if (!$isSecret(rawurldecode($match[1][0]), substr($text, $offset, self::VALUE_START_LENGTH))) {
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
        $text = preg_replace(self::PASSWORD, '$1'.Scrubber::FILTERED.'@', $text) ?? Scrubber::FILTERED;

        return preg_replace(self::CUT_PASSWORD, '$1'.Scrubber::FILTERED, $text) ?? Scrubber::FILTERED;
    }
}
