<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Pakistani mobile number identity for customers.
 *
 * A customer's mobile number is his unique khata identity, so the same
 * person must never be duplicated by formatting: 03001234567,
 * 0300-1234567, +92 300 1234567 and 00923001234567 are one number.
 * Canonical stored form is 03xxxxxxxxx (11 digits). Matching against
 * existing records compares the last 10 digits of the digits-only
 * value, so legacy rows stored in any of those formats still match.
 */
class PhoneNumber
{
    /**
     * Normalize a Pakistani mobile to canonical 03xxxxxxxxx form.
     * Returns null when the input is not a valid PK mobile number.
     */
    public static function normalizePkMobile(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($digits, '0092')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '92') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '3')) {
            $digits = '0' . $digits;
        }
        return preg_match('/^03\d{9}$/', $digits) === 1 ? $digits : null;
    }

    /** Last 10 digits of a canonical number: the format-proof match key. */
    public static function matchKey(string $canonical): string
    {
        return substr($canonical, 1);
    }

    /**
     * Find a non-walk-in customer by canonical mobile, matching legacy
     * rows stored as +92..., 0092..., with spaces or dashes. Returns
     * the customer id, or null when no customer has this number.
     */
    public static function findCustomerIdByMobile(PDO $pdo, string $canonical, ?int $excludeId = null): ?int
    {
        $sql = "SELECT id FROM customers
                WHERE is_walk_in = 0
                  AND phone IS NOT NULL AND phone <> ''
                  AND RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = ?";
        $bindings = [self::matchKey($canonical)];
        if ($excludeId !== null) {
            $sql .= " AND id <> ?";
            $bindings[] = $excludeId;
        }
        $sql .= " ORDER BY id ASC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $found = $stmt->fetchColumn();
        return $found ? (int)$found : null;
    }
}
