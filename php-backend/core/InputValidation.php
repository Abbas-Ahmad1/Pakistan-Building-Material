<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Strict request-input parsing shared by the newer controllers
 * (LOW L-09/L-18). The plain casts these replace silently turned
 * bad input into plausible values: (float)'100abc' recorded
 * Rs. 100, (string) on an array became the literal "Array",
 * (int)'abc' became branch 0 (empty results, no error), and
 * JSON 1e999 (INF) reached DECIMAL columns as a 500. Every
 * helper here returns null / an invalid flag instead, so the
 * caller answers a visible English 422 and nothing is written.
 *
 * Money rule matches ExpensesController (BE-12): int, a finite
 * float with at most 2 decimal places, or a plain decimal
 * string; never bool/array/object, never '100abc', never >2dp
 * silently rounded, never beyond the DECIMAL column.
 */
class InputValidation
{
    /** DECIMAL(14,2) ceiling in cents; pass a smaller cap for
     *  narrower columns (e.g. hawala DECIMAL(12,2)). */
    public const MONEY_MAX_CENTS = 99999999999999;

    /**
     * Body field as trimmed text, or null when present but not
     * text (array/object/bool/non-finite float) or longer than
     * $maxLength characters (the column width, so an over-length
     * value is a 422 here instead of a truncated/500 insert).
     * Absent/null returns $default.
     */
    public static function text(Request $request, string $key, int $maxLength, ?string $default = ''): ?string
    {
        return self::textValue($request->body($key), $maxLength, $default);
    }

    /** text() for a nested value (e.g. one receiver row field). */
    public static function textValue(mixed $value, int $maxLength, ?string $default = ''): ?string
    {
        if ($value === null) {
            return $default;
        }
        if (is_float($value) && (!is_finite($value) || abs($value) >= 1e15)) {
            // Non-finite, or so large (string) would render it in
            // scientific notation ("1.0E+20") as if it were text.
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $text = trim((string)$value);
        return mb_strlen($text) > $maxLength ? null : $text;
    }

    /**
     * Unsigned money amount as integer cents, or null when the
     * value is not strict money (see class note) or exceeds
     * $maxCents. Sign is the caller's rule: a negative amount is
     * invalid money here, so "> 0" / ">= 0" messages stay true.
     */
    public static function moneyCents(mixed $value, int $maxCents = self::MONEY_MAX_CENTS): ?int
    {
        if (is_int($value)) {
            if ($value < 0 || $value > intdiv($maxCents, 100)) {
                return null;
            }
            return $value * 100;
        }
        if (is_float($value)) {
            if (!is_finite($value) || $value < 0) {
                return null;
            }
            if ($value > $maxCents / 100) {
                return null; // also keeps the (int) cast below in range
            }
            $cents = (int)round($value * 100);
            if (abs($value * 100 - $cents) > 0.000001 || $cents > $maxCents) {
                return null;
            }
            return $cents;
        }
        if (is_string($value)
            && preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/', trim($value), $m) === 1) {
            $cents = ((int)$m[1]) * 100;
            if (isset($m[2]) && $m[2] !== '') {
                $cents += (int)str_pad($m[2], 2, '0');
            }
            return $cents <= $maxCents ? $cents : null;
        }
        return null;
    }

    /**
     * Decimal rate (e.g. Rs. per Riyal, DECIMAL(10,4)): finite
     * number or plain decimal string with at most $decimals
     * places, 0 < rate <= $max. Null when invalid, so '74abc'
     * and INF are 422s instead of a stored 74 / a 500.
     */
    public static function decimalRate(mixed $value, int $decimals, float $max): ?float
    {
        if ($decimals < 0 || $decimals > 10 || !is_finite($max) || $max <= 0) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            if (!is_finite((float)$value)) {
                return null;
            }
            $rate = (float)$value;
            if (abs($rate - round($rate, $decimals)) > 0.0000001) {
                return null;
            }
        } elseif (is_string($value)
            && preg_match($decimals === 0
                ? '/^[0-9]{1,9}$/'
                : '/^[0-9]{1,9}(?:\.[0-9]{1,' . $decimals . '})?$/', trim($value)) === 1) {
            $rate = (float)trim($value);
        } else {
            return null;
        }
        return ($rate > 0 && $rate <= $max) ? round($rate, $decimals) : null;
    }

    /** Positive integer id (int or digit string), else null. */
    public static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', trim($value)) === 1) {
            // 18 digits max: a longer digit string would silently
            // saturate the (int) cast at PHP_INT_MAX and could be
            // mistaken for a real (huge) id downstream.
            return (int)trim($value);
        }
        return null;
    }

    /**
     * branch_id parameter: [true, null] when absent/empty (or
     * 'all' where the endpoint allows it), [true, id] for a
     * positive id, [false, null] for anything else ('abc', 0,
     * -1, 1.5, array) so the caller 422s instead of silently
     * falling back to the session branch or an empty list.
     *
     * @return array{0: bool, 1: ?int}
     */
    public static function branchId(mixed $value, bool $allowAll = false): array
    {
        if ($value === null || $value === '') {
            return [true, null];
        }
        if ($allowAll && is_string($value) && strtolower(trim($value)) === 'all') {
            return [true, null];
        }
        $id = self::positiveId($value);
        return $id !== null ? [true, $id] : [false, null];
    }

    /**
     * limit/offset parameter: absent returns $default, a digit
     * string/int in range returns itself (clamped to $max, the
     * documented page-size ceiling), anything else ('abc', 1.5,
     * negative, array) returns null for a 422 instead of the old
     * silent (int) cast to 0/1.
     */
    public static function pagination(mixed $value, int $default, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^-?[0-9]+$/', trim($value)) === 1) {
            $digits = ltrim(ltrim(trim($value), '-'), '0');
            if (strlen($digits) > 18) {
                // Beyond int range: negative is below any $min,
                // positive clamps to $max like any large page size.
                return str_starts_with(trim($value), '-') ? null : $max;
            }
            $n = (int)trim($value);
        } else {
            return null;
        }
        return $n < $min ? null : min($max, $n);
    }

    /**
     * Strict whole number in [$min, $max], else null: int, or a
     * plain digit string (optional leading '-'). Floats (even
     * 5.0), bools, '5abc', '1e3' and digit strings beyond int
     * range are null instead of a silent (int) cast (B-06).
     */
    public static function integer(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]{0,17})$/', trim($value)) === 1) {
            $n = (int)trim($value);
        } else {
            return null;
        }
        return ($n >= $min && $n <= $max) ? $n : null;
    }

    /**
     * Strict boolean, else null: a real bool, int 0/1, or the
     * strings '0'/'1'/'true'/'false' (form encoding). Anything
     * else ('yes', 2, array, null) is null, never a (bool) cast
     * where the string "false" would become true (B-06).
     */
    public static function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => null,
            };
        }
        return null;
    }
}
