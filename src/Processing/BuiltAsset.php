<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Names of bundled JavaScript files and functions without the parts that change in every build.
 */
final class BuiltAsset
{
    private const string FILE = '~^((?:.*/)?)([^/]+?)((?:\.(?:min|chunk|bundle|esm))*\.[cm]?js)$~Dis';
    private const string WORD = '[A-Z]?[a-z]*(?:[A-Z][a-z]+)*\d*';

    /**
     * Removes the host and the query string of an address and the query string of a script.
     */
    public static function path(string $file): string
    {
        return (string) preg_replace(['~^https?://[^/?#]*([^?#]*).*$~is', '~(\.[cm]?js)[?#].*$~is'], '$1', $file);
    }

    /**
     * Returns the path with the build hash replaced, or null when the file name has no such hash.
     */
    public static function name(string $file): ?string
    {
        if (1 !== preg_match(self::FILE, self::path($file), $match)) {
            return null;
        }

        [, $directory, $stem, $extension] = $match;
        $hash = self::hash($stem);

        return null === $hash ? null : $directory.substr($stem, 0, -\strlen($hash)).'<hash>'.$extension;
    }

    /**
     * Returns the function without minified names, or an empty string when its own name is minified.
     */
    public static function readableFunction(string $function): string
    {
        if (1 === preg_match('~\[as ([^\]]+)\]$~D', $function, $alias)) {
            $function = $alias[1];
        }

        $names = explode('.', (string) preg_replace('~^(?:(?:async|new|get|set|static)[ *])+|(?:/<)+$~D', '', $function));
        if (self::isMinified($names[array_key_last($names)])) {
            return '';
        }

        return implode('.', array_filter($names, static fn (string $name): bool => !self::isMinified($name)));
    }

    private static function isMinified(string $name): bool
    {
        return \strlen($name) <= 2 || \in_array($name, ['<anonymous>', 'anonymous'], true);
    }

    /**
     * Finds the hash at the end of a file name: 7 or 8 base64url, base32 or base36 characters, or 4 to 64 hex ones in one letter case.
     */
    private static function hash(string $stem): ?string
    {
        if (1 === preg_match('~[.-]([\w-]{8}|[\w-]{7})$~D', $stem, $match) && self::isMixed($match[1])) {
            return $match[1];
        }

        if (1 === preg_match('~(?:^|[.-])([0-9a-f]{4,64}|[0-9A-F]{4,64})$~D', $stem, $match) && self::isHex(strtolower($match[1]), $match[1] === $stem)) {
            return $match[1];
        }

        return null;
    }

    private static function isMixed(string $text): bool
    {
        $hasUpper = 1 === preg_match('~[A-Z]~', $text);
        $hasLower = 1 === preg_match('~[a-z]~', $text);

        return match (true) {
            $hasUpper && $hasLower => 1 !== preg_match('~^'.self::WORD.'(?:[-_]'.self::WORD.')*$~D', $text),
            $hasUpper => 1 === preg_match('~^[A-Z2-7]{8}$~D', $text),
            default => 1 === preg_match('~^(?!\d+[a-z]+\d+$)[a-z]*\d+[a-z]+\d+[a-z\d]*$~D', $text),
        };
    }

    /**
     * A short name such as "ed25519" is a word with a number, and a file named only by a short hash cannot be told from a word.
     */
    private static function isHex(string $text, bool $isWholeName): bool
    {
        if (1 !== preg_match('~\d~', $text) || 1 !== preg_match('~[a-f]~', $text)) {
            return false;
        }

        return \strlen($text) >= 8 || (!$isWholeName && 1 !== preg_match('~^[a-f]+\d+$~D', $text));
    }
}
