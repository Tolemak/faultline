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
    private const string JSON_NUMERIC_ESCAPE = '\\\\(?:u[\dA-F]{4}|\\\\)';

    private const string PLAIN_CARD = '\d[\d -]{12,}+';
    private const string PLAIN_IBAN = '\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]){11,30}\b';

    public function plainCardPattern(): string
    {
        return '/'.$this->escapeSkip().self::PLAIN_CARD.'/';
    }

    public function plainIbanPattern(): string
    {
        return '/'.$this->escapeSkip().self::PLAIN_IBAN.'/';
    }

    /**
     * Matches runs of digits and single separators, starting on a digit.
     */
    public function encodedCardPattern(): string
    {
        return match ($this) {
            self::Plain => $this->plainCardPattern(),
            self::Url => self::buildCardPattern(self::URL_BYTE, '[\d +-]', self::URL_ESCAPE),
            self::Json => self::buildCardPattern(self::JSON_BYTE, '[\d -]', self::JSON_ESCAPE),
        };
    }

    public function encodedIbanPattern(): string
    {
        return match ($this) {
            self::Plain => $this->plainIbanPattern(),
            self::Url => self::buildIbanPattern(self::URL_BYTE, '[ +]', self::URL_ESCAPE),
            self::Json => self::buildIbanPattern(self::JSON_BYTE, '[ ]', self::JSON_ESCAPE),
        };
    }

    /**
     * Keeps the 20 of %20 out of a number and still finds a number behind a broken escape such as \4.
     */
    private function escapeSkip(): string
    {
        return match ($this) {
            self::Plain => '',
            self::Url => '(?i:'.self::URL_ESCAPE.')(*SKIP)(*FAIL)|',
            self::Json => '(?i:'.self::JSON_NUMERIC_ESCAPE.')(*SKIP)(*FAIL)|',
        };
    }

    private static function buildCardPattern(string $byte, string $literals, string $escape): string
    {
        return "/(?:\d|{$byte}3\d)(?:$literals++|{$byte}3\d|{$byte}2[0D])*+|$escape(*SKIP)(*FAIL)/is";
    }

    /**
     * Skips whole words and escapes, so the 20 of %20 is never read as text in front of an IBAN.
     */
    private static function buildIbanPattern(string $byte, string $space, string $escape): string
    {
        $letter = "(?:[A-Z]|(?i:$byte(?:4[1-9A-F]|5[\dA])))";
        $digit = "(?:\d|(?i:{$byte}3\d))";
        $word = "(?:\w|(?i:$byte(?:3\d|[46][1-9A-F]|[57][\dA]|5F)))";
        $separator = "(?:$space|(?i:{$byte}20))?";

        return "/{$letter}{2}{$digit}{2}(?:$separator(?:$letter|$digit)){11,30}(?!$word)|(?:$word++|(?i:$escape))(*SKIP)(*FAIL)/s";
    }
}
