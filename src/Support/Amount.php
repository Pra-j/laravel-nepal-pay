<?php

namespace NepalPay\Support;

/**
 * Amounts are integers in paisa everywhere inside the package. Rupee
 * strings exist only at the gateway boundary, and floats never appear.
 */
final class Amount
{
    /**
     * Format paisa as a rupee string: 11000 => "110", 11050 => "110.50".
     *
     * eSewa compares this string literally when signing and when checking
     * status, so the same amount must always produce the same string.
     */
    public static function toRupees(int $paisa): string
    {
        $rupees = intdiv($paisa, 100);
        $rest = $paisa % 100;

        return $rest === 0 ? (string) $rupees : sprintf('%d.%02d', $rupees, $rest);
    }

    /**
     * Parse a rupee amount from a gateway ("1,000.0", "110.50", 110.5) into
     * paisa. Returns null for anything that is not a plain, non-negative
     * amount with at most two decimals.
     */
    public static function parseRupees(string|int|float|null $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value)) {
            // Refuse floats with more than two decimals instead of rounding them.
            if (! is_finite($value) || $value < 0 || abs(round($value * 100) - $value * 100) > 1e-6) {
                return null;
            }
            $value = number_format($value, 2, '.', '');
        }

        $value = str_replace(',', '', trim((string) $value));

        if (! preg_match('/^(\d{1,15})(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }
}
