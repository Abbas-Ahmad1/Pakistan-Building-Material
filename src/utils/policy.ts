// Cashier caps (FE-09): the ONE frontend copy of the limits the backend
// enforces in php-backend/core/Policy.php (CASHIER_DISCOUNT_MAX_PERCENT,
// CASHIER_CASH_EXPENSE_MAX, CASHIER_CASH_EXPENSE_DAILY_MAX). These are UI
// hints/guards only — the server remains the authority and re-checks every
// submission. If the owner changes a cap, change Policy.php and this file.
export const CASHIER_DISCOUNT_CAP_PERCENT = 5;
export const CASHIER_CASH_EXPENSE_MAX = 5000;
export const CASHIER_CASH_EXPENSE_DAILY_MAX = 10000;

/** Cashier discount cap in rupees for a goods subtotal (floored, as before). */
export const cashierDiscountCapRs = (subtotal: number): number =>
  Math.floor(Math.max(0, subtotal) * CASHIER_DISCOUNT_CAP_PERCENT) / 100;

export const cashierCashExpenseCapMessage = (): string =>
  `Cashier cash expense limit is Rs. ${CASHIER_CASH_EXPENSE_MAX.toLocaleString()} per entry ` +
  `(Rs. ${CASHIER_CASH_EXPENSE_DAILY_MAX.toLocaleString()} per day). ` +
  'Ask an ADMIN to record a larger cash expense.';
