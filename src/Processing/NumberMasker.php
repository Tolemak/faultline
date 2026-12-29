<?php

declare(strict_types=1);

namespace App\Processing;

final class NumberMasker
{
    private const string CARD = '[card]';
    private const string IBAN = '[iban]';

    private const string SEPARATOR = '/([ +-]|(?:%|\\\\u00)2[0D])/i';
    private const string RUN_BREAK = '/((?:[ +-]|(?:%|\\\\u00)2[0D]){2,64}+|(?:[ +-]|(?:%|\\\\u00)2[0D])\z)/i';
    private const string SHORT_GROUP = '/(?<!\d)\d{1,2}(?!\d)/';
    private const string ENCODED_BYTE = '/(?:%|\\\\u00)([\dA-F]{2})/i';
    private const string TIMESTAMP = '/^1\d{12}(?:\d{3}){0,2}$/';
    private const int MIN_CARD_LENGTH = 13;
    private const int MAX_CARD_LENGTH = 19;
    private const int MIN_CARD_GROUP = 3;

    public static function mask(string $text, TextEncoding $encoding = TextEncoding::Plain): string
    {
        if (TextEncoding::Plain !== $encoding) {
            $text = self::maskNumbers($text, $encoding->encodedIbanPattern(), $encoding->encodedCardPattern());
        }

        return self::maskNumbers($text, $encoding->plainIbanPattern(), $encoding->plainCardPattern());
    }

    /**
     * Leaves Unix timestamps in milliseconds, microseconds and nanoseconds alone.
     */
    public static function maskInteger(int $value): int|string
    {
        $digits = (string) $value;

        return 1 !== preg_match(self::TIMESTAMP, $digits) && Checksum::luhn($digits) ? self::CARD : $value;
    }

    /**
     * Masks IBANs before cards, because their digits may look like a card, and again once a card behind an IBAN is gone.
     */
    private static function maskNumbers(string $text, string $ibanPattern, string $cardPattern): string
    {
        return self::maskIbans(self::maskCards(self::maskIbans($text, $ibanPattern), $cardPattern), $ibanPattern);
    }

    private static function maskIbans(string $text, string $pattern): string
    {
        return preg_replace_callback(
            $pattern,
            static fn (array $match): string => Checksum::iban(str_replace('+', ' ', self::decode($match[0]))) ? self::IBAN : $match[0],
            $text,
        ) ?? Scrubber::FILTERED;
    }

    private static function maskCards(string $text, string $pattern): string
    {
        return preg_replace_callback(
            $pattern,
            static fn (array $match): string => \strlen($match[0]) < self::MIN_CARD_LENGTH ? $match[0] : self::maskCardsInRuns($match[0]),
            $text,
        ) ?? Scrubber::FILTERED;
    }

    private static function maskCardsInRuns(string $digits): string
    {
        $masked = '';
        foreach (self::split(self::RUN_BREAK, $digits) as [$run, $break]) {
            $masked .= self::maskCardsInRun($run).$break;
        }

        return $masked;
    }

    /**
     * Yields every piece with the delimiter behind it. Unlike preg_split it builds no array, which for a
     * megabyte of short groups would not fit in the worker memory.
     *
     * @return \Generator<int, array{string, string}>
     */
    private static function split(string $pattern, string $text): \Generator
    {
        $offset = 0;
        while (1 === ($found = preg_match($pattern, $text, $match, \PREG_OFFSET_CAPTURE, $offset))) {
            yield [substr($text, $offset, $match[0][1] - $offset), $match[0][0]];
            $offset = $match[0][1] + \strlen($match[0][0]);
        }

        yield [false === $found ? Scrubber::FILTERED : substr($text, $offset), ''];
    }

    /**
     * Allows short outer groups only when nothing better fits, so an expiry date next to a card stays.
     */
    private static function maskCardsInRun(string $run): string
    {
        $masked = self::maskGroups($run, self::MIN_CARD_GROUP);
        if ($masked === $run && Checksum::luhn(self::decode($run))) {
            return self::CARD;
        }

        return implode(self::CARD, array_map(
            static fn (string $rest): string => self::maskGroups($rest, 1),
            explode(self::CARD, $masked),
        ));
    }

    /**
     * Masks whole groups only, so an unseparated id longer than a card is never cut.
     */
    private static function maskGroups(string $run, int $minOuterGroup): string
    {
        if (\strlen($run) < self::MIN_CARD_LENGTH) {
            return $run;
        }

        $decoded = self::decode($run);
        if ($minOuterGroup < self::MIN_CARD_GROUP && 1 !== preg_match(self::SHORT_GROUP, $decoded)) {
            return $run;
        }

        $pieces = self::split(self::SEPARATOR, $run);
        $parts = $groups = [];
        $masked = '';
        $maskedUntil = -1;
        for ($index = 0, $read = 0;; ++$index) {
            // A card cannot reach further, as every group of it holds at least one of its digits.
            for (; $read <= $index + self::MAX_CARD_LENGTH && $pieces->valid(); ++$read, $pieces->next()) {
                $parts[$read] = $pieces->current();
                $groups[$read] = self::decode($parts[$read][0]);
            }
            if (!isset($parts[$index])) {
                return $masked;
            }

            $cardEnd = self::findCardEnd($groups, $index, $minOuterGroup);
            if (null !== $cardEnd) {
                $masked .= $index > $maskedUntil ? self::CARD : '';
                $maskedUntil = max($maskedUntil, $cardEnd);
            }
            if ($index > $maskedUntil) {
                $masked .= $parts[$index][0];
            }
            if ($index >= $maskedUntil) {
                $masked .= $parts[$index][1];
            }
            unset($parts[$index], $groups[$index]);
        }
    }

    /**
     * @param array<int, string> $groups
     */
    private static function findCardEnd(array $groups, int $start, int $minOuterGroup): ?int
    {
        $digits = '';
        $end = null;
        for ($index = $start; \strlen($groups[$index] ?? '') >= $minOuterGroup; ++$index) {
            $digits .= $groups[$index];
            if (\strlen($digits) > self::MAX_CARD_LENGTH) {
                break;
            }
            if (\strlen($digits) >= self::MIN_CARD_LENGTH && Checksum::luhn($digits)) {
                $end = $index;
            }
            if ($index > $start && \strlen($groups[$index]) < self::MIN_CARD_GROUP) {
                break;
            }
        }

        return $end;
    }

    private static function decode(string $text): string
    {
        return (string) preg_replace_callback(
            self::ENCODED_BYTE,
            static fn (array $match): string => (string) hex2bin($match[1]),
            $text,
        );
    }
}
