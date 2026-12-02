<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

/**
 * Nano amounts in raw, the integer unit the protocol settles in: 1 XNO = 10^30 raw. Every amount is derived
 * here from the sale price (in cents, as BuyCoursesPlugin::priceToCents() gives it) and the administrator's
 * rate, with integer string arithmetic only, so no amount is ever rounded through a float.
 */
final class BuyCoursesNanoAmount
{
    public const RAW_DECIMALS = 30;

    /**
     * A rate has at most 28 decimals, so that cents (2 decimals) times the rate stays within one raw.
     */
    public const RATE_DECIMALS = 28;

    /**
     * Raw for a decimal XNO amount ("0.5" -> "500000000000000000000000000000"). More than 30 decimals is below
     * one raw and is refused rather than truncated.
     */
    public static function xnoToRaw(string $xno): string
    {
        if (1 !== preg_match('/^(\d+)(?:\.(\d+))?$/', trim($xno), $m)) {
            throw new InvalidArgumentException('An XNO amount is a non-negative decimal.');
        }

        $fraction = $m[2] ?? '';
        if (strlen($fraction) > self::RAW_DECIMALS) {
            throw new InvalidArgumentException('An XNO amount cannot be finer than one raw (10^-30 XNO).');
        }

        return self::trimInteger($m[1].str_pad($fraction, self::RAW_DECIMALS, '0'));
    }

    /**
     * Decimal XNO for a raw amount, for display only ("500000000000000000000000000000" -> "0.5").
     */
    public static function rawToXno(string $raw): string
    {
        $raw = str_pad(self::normalizeRaw($raw), self::RAW_DECIMALS + 1, '0', STR_PAD_LEFT);
        $integer = self::trimInteger(substr($raw, 0, -self::RAW_DECIMALS));
        $fraction = rtrim(substr($raw, -self::RAW_DECIMALS), '0');

        return '' === $fraction ? $integer : $integer.'.'.$fraction;
    }

    public static function isValidRate(string $rate): bool
    {
        if (1 !== preg_match('/^(\d+)(?:\.(\d{1,'.self::RATE_DECIMALS.'}))?$/', trim($rate), $m)) {
            return false;
        }

        return '0' !== self::trimInteger($m[1].($m[2] ?? ''));
    }

    /**
     * Raw owed for a price in cents at a rate of XNO per one unit of the sale currency.
     */
    public static function rawForCents(int $cents, string $xnoPerUnit): string
    {
        if ($cents <= 0) {
            throw new InvalidArgumentException('A Nano payment needs a positive price.');
        }
        if (!self::isValidRate($xnoPerUnit)) {
            throw new InvalidArgumentException('The XNO rate is a positive decimal with at most 28 decimals.');
        }

        preg_match('/^(\d+)(?:\.(\d+))?$/', trim($xnoPerUnit), $m);
        $rateFraction = $m[2] ?? '';
        // cents * rate / 100, as an integer number of raw: scale both to raw, then divide by 100 exactly.
        $rateRaw = self::trimInteger($m[1].str_pad($rateFraction, self::RAW_DECIMALS, '0'));
        $product = self::multiplyIntegers((string) $cents, $rateRaw);

        // The rate has at most 28 decimals, so rateRaw is a multiple of 100 and this division is exact.
        if (strlen($product) <= 2) {
            throw new InvalidArgumentException('The Nano amount for this price is below one raw.');
        }

        return self::trimInteger(substr($product, 0, -2));
    }

    public static function isRaw(string $value): bool
    {
        return 1 === preg_match('/^\d{1,39}$/', trim($value));
    }

    public static function normalizeRaw(string $value): string
    {
        if (!self::isRaw($value)) {
            throw new InvalidArgumentException('A raw amount is an integer of 1 to 39 digits.');
        }

        return self::trimInteger(trim($value));
    }

    /**
     * True when the raw amount $paid is at least $required.
     */
    public static function atLeast(string $paid, string $required): bool
    {
        $paid = self::normalizeRaw($paid);
        $required = self::normalizeRaw($required);

        if (strlen($paid) !== strlen($required)) {
            return strlen($paid) > strlen($required);
        }

        return strcmp($paid, $required) >= 0;
    }

    private static function multiplyIntegers(string $a, string $b): string
    {
        $a = self::trimInteger($a);
        $b = self::trimInteger($b);
        if ('0' === $a || '0' === $b) {
            return '0';
        }

        $result = array_fill(0, strlen($a) + strlen($b), 0);
        $aDigits = array_reverse(str_split($a));
        $bDigits = array_reverse(str_split($b));

        foreach ($aDigits as $i => $da) {
            foreach ($bDigits as $j => $db) {
                $result[$i + $j] += (int) $da * (int) $db;
                $result[$i + $j + 1] += intdiv($result[$i + $j], 10);
                $result[$i + $j] %= 10;
            }
        }

        return self::trimInteger(implode('', array_reverse($result)));
    }

    private static function trimInteger(string $digits): string
    {
        $digits = ltrim($digits, '0');

        return '' === $digits ? '0' : $digits;
    }
}
