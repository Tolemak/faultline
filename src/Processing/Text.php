<?php

declare(strict_types=1);

namespace App\Processing;

final class Text
{
    private const int MIN_NUMBER_LENGTH = 6;

    public static function of(mixed $value, int $maxLength): ?string
    {
        $text = match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            \is_bool($value) => $value ? 'true' : 'false',
            default => null,
        };

        if (null === $text) {
            return null;
        }

        $text = trim(mb_scrub($text, 'UTF-8'));

        return '' === $text ? null : self::cut($text, $maxLength);
    }

    /**
     * Drops a long number that the limit would cut, because its rest is too short for the NumberMasker to recognise.
     */
    private static function cut(string $text, int $maxLength): string
    {
        $head = mb_substr($text, 0, $maxLength);
        if (1 !== preg_match('/^[ +-]?\d/', substr($text, \strlen($head), 2))) {
            return $head;
        }

        $kept = rtrim($head, '0..9 +-');
        $digits = preg_match_all('/\d/', substr($head, \strlen($kept)));

        return $digits < self::MIN_NUMBER_LENGTH ? $head : $kept;
    }
}
