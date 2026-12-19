<?php

namespace App\Accounting;

use InvalidArgumentException;

/**
 * Money as whole cents (int), so sums and balance checks are exact. Amounts come in as
 * decimal strings (numeric columns, request input) or, from PhreeBooks, doubles.
 */
class Money
{
    /** Cents for an amount in dollars, rounded half away from zero. */
    public static function cents($amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_float($amount)) {
            if (!is_finite($amount)) {
                throw new InvalidArgumentException('Not an amount: ' . $amount);
            }
            return (int) round($amount * 100);
        }
        $text = trim((string) $amount);
        if (!preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new InvalidArgumentException('Not an amount: ' . $amount);
        }
        $decimals = str_pad($m[3] ?? '', 3, '0');
        $cents = (int) ($m[2] === '' ? '0' : $m[2]) * 100 + (int) substr($decimals, 0, 2);
        if ((int) $decimals[2] >= 5) {
            $cents++;
        }
        return $m[1] === '-' ? -$cents : $cents;
    }

    /** "12.34" for 1234 cents. */
    public static function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
