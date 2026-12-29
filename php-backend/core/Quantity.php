<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Shared quantity validator (BIZ-11). Quantities are DECIMAL(12,2)
 * everywhere; a finer fraction (0.001, 1.005) would be rounded by
 * the database while PHP money/stock math used the raw value,
 * desyncing the two. Every quantity entry point (purchases,
 * transfers, sales, returns) rejects >2dp instead of silently
 * rounding what the user typed. Booleans, non-numeric strings,
 * INF/NAN (JSON 1e999) and absurd magnitudes are rejected too.
 */
class Quantity
{
    /** Positive (> 0) 2dp quantity, or null when invalid. */
    public static function positive(mixed $raw): ?float
    {
        $qty = self::parse($raw);
        return ($qty !== null && $qty > 0) ? $qty : null;
    }

    /** Non-negative (>= 0) 2dp quantity, or null when invalid. */
    public static function nonNegative(mixed $raw): ?float
    {
        return self::parse($raw);
    }

    private static function parse(mixed $raw): ?float
    {
        if (is_bool($raw) || $raw === null || is_array($raw) || is_object($raw)) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '' || !is_numeric($raw)) {
                return null;
            }
        }
        $qty = (float)$raw;
        if (!is_finite($qty) || $qty < 0 || $qty > 1000000000) {
            return null;
        }
        if (abs($qty - round($qty, 2)) > 0.0000001) {
            return null;
        }
        return round($qty, 2);
    }
}
