<?php

declare(strict_types=1);

namespace App\Processing;

enum TextEncoding
{
    case Plain;
    case Url;
    case Json;

    private const string URL_BYTE = '%';
    private const string URL_ESCAPE = '%[\dA-F]{2}';
    private const string JSON_BYTE = '\\\\u00';
    private const string JSON_ESCAPE = '\\\\(?:u[\dA-F]{4}|.)';

    /**
     * Matches runs of digits and single separators, starting on a digit.
     */
    public function cardPattern(): string
    {
        return match ($this) {
            self::Plain => '/\d[\d -]{12,}+/',
            self::Url => self::encodedCardPattern(self::URL_BYTE, '[\d +-]', self::URL_ESCAPE),
            self::Json => self::encodedCardPattern(self::JSON_BYTE, '[\d -]', self::JSON_ESCAPE),
        };
    }

    public function ibanPattern(): string
    {
        return match ($this) {
            self::Plain => '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]){11,30}\b/',
            self::Url => self::encodedIbanPattern(self::URL_BYTE, '[ +]', self::URL_ESCAPE),
            self::Json => self::encodedIbanPattern(self::JSON_BYTE, '[ ]', self::JSON_ESCAPE),
        };
    }

    private static function encodedCardPattern(string $byte, string $literals, string $escape): string
    {
        return "/(?:\d|{$byte}3\d)(?:$literals++|{$byte}3\d|{$byte}2[0D])*+|$escape(*SKIP)(*FAIL)/is";
    }

    /**
     * Skips whole words and escapes, so the 20 of %20 is never read as text in front of an IBAN.
     */
    private static function encodedIbanPattern(string $byte, string $space, string $escape): string
    {
        $letter = "(?:[A-Z]|(?i:$byte(?:4[1-9A-F]|5[\dA])))";
        $digit = "(?:\d|(?i:{$byte}3\d))";
        $word = "(?:\w|(?i:$byte(?:3\d|[46][1-9A-F]|[57][\dA]|5F)))";
        $separator = "(?:$space|(?i:{$byte}20))?";

        return "/{$letter}{2}{$digit}{2}(?:$separator(?:$letter|$digit)){11,30}(?!$word)|(?:$word++|(?i:$escape))(*SKIP)(*FAIL)/s";
    }
}
