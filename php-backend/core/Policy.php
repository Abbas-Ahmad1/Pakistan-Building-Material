<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Owner-approved cashier limits (Abbas, 2026-12-21, re-audit major 1):
 * - a cashier's total discount on a sale or quotation is at most 5% of
 *   the goods subtotal (line discounts + order discount combined);
 * - the wholesale price tier and custom quotation unit prices are
 *   ADMIN-only (a cashier sells/quotes at the retail/selling price);
 * - a cashier cash expense (expenses screen or drawer petty cash) is
 *   at most Rs. 5,000 per expense.
 * ADMIN is uncapped. These constants are the single source of truth;
 * login/me responses expose them as `limits` so the frontend can hint
 * the same caps before submitting (server still enforces).
 */
class Policy
{
    public const CASHIER_DISCOUNT_MAX_PERCENT = 5.0;
    public const CASHIER_CASH_EXPENSE_MAX = 5000.0;

    public static function isAdmin(array $session): bool
    {
        return (($session['role'] ?? '') === 'ADMIN');
    }

    /** Limits payload for login/me (UI hints; null = uncapped ADMIN). */
    public static function limitsFor(array $session): array
    {
        if (self::isAdmin($session)) {
            return [
                'discount_max_percent' => null,
                'wholesale_price_allowed' => true,
                'custom_quotation_price_allowed' => true,
                'cash_expense_max' => null,
            ];
        }
        return [
            'discount_max_percent' => self::CASHIER_DISCOUNT_MAX_PERCENT,
            'wholesale_price_allowed' => false,
            'custom_quotation_price_allowed' => false,
            'cash_expense_max' => self::CASHIER_CASH_EXPENSE_MAX,
        ];
    }

    /**
     * Reject (403, exits) when a non-admin's total discount exceeds
     * 5% of the goods subtotal. A 1-paisa tolerance absorbs rounding.
     */
    public static function assertCashierDiscount(array $session, float $subtotal, float $totalDiscount): void
    {
        if (self::isAdmin($session)) {
            return;
        }
        $cap = self::cashierDiscountCap($subtotal);
        if ($totalDiscount > $cap + 0.01) {
            Response::error(
                'Cashier discount zyada se zyada 5% (Rs. ' . number_format($cap, 2)
                . ') ho sakta hai. Is se zyada discount ke liye ADMIN se kahein. '
                . '(Cashier discount is capped at 5% of the subtotal; ask an ADMIN for a larger discount.)',
                403
            );
        }
    }

    /** Cashier discount cap in rupees for a goods subtotal. */
    public static function cashierDiscountCap(float $subtotal): float
    {
        return round(max(0.0, $subtotal) * self::CASHIER_DISCOUNT_MAX_PERCENT / 100, 2);
    }

    /** Reject (403, exits) a non-admin cash expense above Rs. 5,000. */
    public static function assertCashierCashExpense(array $session, float $amount): void
    {
        if (self::isAdmin($session)) {
            return;
        }
        if ($amount > self::CASHIER_CASH_EXPENSE_MAX + 0.005) {
            Response::error(
                'Cashier cash expense zyada se zyada Rs. 5,000 ho sakta hai. '
                . 'Is se bara cash expense ADMIN record karega. '
                . '(Cashier cash expenses are capped at Rs. 5,000; ask an ADMIN to record a larger one.)',
                403
            );
        }
    }
}
