<?php

declare(strict_types=1);

namespace App\Processing;

final class Checksum
{
    private const array DOUBLED_DIGITS = [0, 2, 4, 6, 8, 1, 3, 5, 7, 9];

    public static function luhn(string $candidate): bool
    {
        $digits = ctype_digit($candidate) ? $candidate : preg_replace('/\D/', '', $candidate) ?? '';
        $length = \strlen($digits);
        if ($length < 13 || $length > 19) {
            return false;
        }

        $sum = 1 === $length % 2 ? (int) $digits[0] : 0;
        for ($i = $length % 2; $i < $length; $i += 2) {
            $sum += self::DOUBLED_DIGITS[(int) $digits[$i]] + (int) $digits[$i + 1];
        }

        return 0 === $sum % 10;
    }

    public static function iban(string $candidate): bool
    {
        $iban = strtoupper(str_replace(' ', '', $candidate));
        if (1 !== preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }

        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;
        foreach (str_split($rearranged) as $char) {
            $value = ctype_digit($char) ? $char : (string) (\ord($char) - 55);
            foreach (str_split($value) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return 1 === $remainder;
    }
}
