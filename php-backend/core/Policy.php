<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Owner-approved cashier limits (Abbas, 2026-12-21, re-audit major 1):
 * - a cashier's total discount on a sale or quotation is at most 5% of
 *   the goods subtotal (line discounts + order discount combined);
 * - the wholesale price tier and custom quotation unit prices are
 *   ADMIN-only (a cashier sells/quotes at the retail/selling price);
 * - a cashier expense (expenses screen or drawer petty cash, ANY
 *   payment method since M-17 2026-12-31) is at most Rs. 5,000 per
 *   expense and Rs. 10,000 in total per day across all methods
 *   (Abbas, 2026-12-22; Claude prompt Task 1).
 * ADMIN is uncapped. These constants are the single source of truth;
 * login/me responses expose them as `limits` so the frontend can hint
 * the same caps before submitting (server still enforces).
 */
class Policy
{
    public const CASHIER_DISCOUNT_MAX_PERCENT = 5.0;
    public const CASHIER_CASH_EXPENSE_MAX = 5000.0;
    public const CASHIER_CASH_EXPENSE_DAILY_MAX = 10000.0;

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
                'cash_expense_daily_max' => null,
            ];
        }
        return [
            'discount_max_percent' => self::CASHIER_DISCOUNT_MAX_PERCENT,
            'wholesale_price_allowed' => false,
            'custom_quotation_price_allowed' => false,
            'cash_expense_max' => self::CASHIER_CASH_EXPENSE_MAX,
            'cash_expense_daily_max' => self::CASHIER_CASH_EXPENSE_DAILY_MAX,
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

    /** Whether migration 039 (expenses.status/voided_at) has run. */
    public static function expensesHaveStatus(\PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM expenses LIKE 'status'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $exists = false;
            }
        }
        return $exists;
    }

    /**
     * Reject (403, exits) a non-admin expense above Rs. 5,000.
     * M-17: applies to every payment method, not only Cash — a
     * cashier non-cash expense hits P&L exactly like a cash one.
     */
    public static function assertCashierCashExpense(array $session, float $amount): void
    {
        if (self::isAdmin($session)) {
            return;
        }
        if ($amount > self::CASHIER_CASH_EXPENSE_MAX + 0.005) {
            Response::error(
                'Cashier expense zyada se zyada Rs. 5,000 ho sakta hai. '
                . 'Is se bara expense ADMIN record karega. '
                . '(Cashier expenses are capped at Rs. 5,000 per entry, any payment method; ask an ADMIN to record a larger one.)',
                403
            );
        }
    }

    /**
     * Reject (403, exits) when a non-admin's expenses for today
     * (all payment methods combined, M-17) plus $amount would
     * exceed Rs. 10,000. VOID expenses (migration 039) free the
     * allowance, like the old hard delete did.
     *
     * MUST be called inside a transaction: the cashier's user row is
     * locked FOR UPDATE so simultaneous requests (expenses screen and
     * drawer petty cash at once) serialize and cannot both pass.
     * Both screens mirror every cash expense into `expenses` AND
     * `drawer_expenses`, so the total is counted from `expenses`
     * only — counting both tables would double-count each expense.
     * Expense delete is a hard delete (ADMIN only), so a deleted
     * expense naturally frees its allowance again. "Today" is the
     * shop-local day: config/config.php sets the PHP timezone from
     * APP_TIMEZONE (Asia/Karachi) and expense_date is stored in the
     * same local time. ADMIN is uncapped.
     */
    /**
     * Lock the cashier's user row (inside caller's transaction).
     * Expense endpoints take this lock BEFORE re-checking idempotent
     * replay and the daily cap, so a concurrent retry of an expense
     * that filled the cap waits for the original to commit, then
     * replays it instead of hitting the cap (403).
     */
    public static function lockCashierUserRow(\PDO $pdo, array $session): void
    {
        if (self::isAdmin($session)) {
            return;
        }
        $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([(int)($session['userId'] ?? 0)]);
        $lock->fetchColumn();
    }

    public static function assertCashierDailyCashExpense(\PDO $pdo, array $session, float $amount): void
    {
        if (self::isAdmin($session)) {
            return;
        }
        $userId = (int)($session['userId'] ?? 0);
        self::lockCashierUserRow($pdo, $session);

        $todayStart = (new \DateTimeImmutable('today'))->format('Y-m-d H:i:s');
        $tomorrowStart = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s');
        $statusSql = self::expensesHaveStatus($pdo) ? " AND status = 'ACTIVE'" : '';
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM expenses
             WHERE recorded_by = ?{$statusSql}
               AND expense_date >= ? AND expense_date < ?"
        );
        $stmt->execute([$userId, $todayStart, $tomorrowStart]);
        $usedToday = round((float)$stmt->fetchColumn(), 2);
        $remaining = round(self::CASHIER_CASH_EXPENSE_DAILY_MAX - $usedToday, 2);
        if ($amount > $remaining + 0.005) {
            Database::rollBack();
            Response::error(
                'Cashier expense ki roz ki had Rs. 10,000 hai (sab payment methods mila kar). '
                . 'Aaj Rs. ' . number_format($usedToday, 2) . ' ho chuka hai, '
                . 'sirf Rs. ' . number_format(max(0.0, $remaining), 2) . ' baqi hai. '
                . 'Is se zyada ke liye ADMIN se kahein. '
                . '(Cashier expenses are capped at Rs. 10,000 per day across all payment methods; Rs. '
                . number_format(max(0.0, $remaining), 2) . ' remains today. Ask an ADMIN.)',
                403
            );
        }
    }
}
