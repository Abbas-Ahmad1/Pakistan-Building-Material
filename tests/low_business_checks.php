<?php
declare(strict_types=1);

// PHP 8 polyfills so checks also run on older PHP (CI run3 hit PHP 7.4).
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) { return $needle === '' || strpos($haystack, $needle) !== false; }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) { return $needle === '' || strpos($haystack, $needle) === 0; }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) { return $needle === '' || substr($haystack, -strlen($needle)) === $needle; }
}

/**
 * LOW business regression checks (BIZ-19/20/21/23/24, OPS-04).
 * Static assertions over the shipped files; no database, no network:
 *
 *   php tests/low_business_checks.php
 *
 * Exit code 0 = every check passed, 1 = at least one failure.
 * Behavioural coverage (expense bypass, CNIC change confirm, report
 * 422s) belongs to the laptop disposable-database suite.
 */

if (PHP_SAPI !== 'cli') {
    echo "tests/low_business_checks.php is a CLI script.\n";
    exit(2);
}

$root = dirname(__DIR__);
$passed = 0;
$failures = [];

function check(bool $condition, string $name, string $detail = ''): void
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failures[] = $detail === '' ? $name : "{$name} -- {$detail}";
        echo "[FAIL] {$name}" . ($detail === '' ? '' : " -- {$detail}") . "\n";
    }
}

function slurp(string $path): string
{
    $contents = is_file($path) ? file_get_contents($path) : false;
    return $contents === false ? '' : $contents;
}

$quotations = slurp($root . '/php-backend/controllers/QuotationsController.php');
$quotationsView = slurp($root . '/src/pages/QuotationsView.tsx');
$expenses = slurp($root . '/php-backend/controllers/ExpensesController.php');
$expensesView = slurp($root . '/src/pages/ExpensesView.tsx');
$hawala = slurp($root . '/php-backend/controllers/HawalaController.php');
$hawalaView = slurp($root . '/src/pages/HawalaView.tsx');
$invoiceHelper = slurp($root . '/php-backend/core/InvoiceHelper.php');
$reports = slurp($root . '/php-backend/controllers/ReportsController.php');
$branches = slurp($root . '/php-backend/controllers/BranchesController.php');
$databaseSql = slurp($root . '/php-backend/database.sql');
$migration035 = slurp($root . '/php-backend/migrations/035_low_business.sql');

echo "== BIZ-19: loading-fee estimate, ADMIN converts ==\n";
check(str_contains($quotations, "'requires_admin_conversion'")
    && str_contains($quotations, 'an ADMIN must convert it to a sale'),
    'quotation payloads flag ADMIN-only conversion with a clear note');
check(str_contains($quotations, 'Loading fee wali quotation cashier convert nahi kar sakta'),
    'cashier conversion with a loading fee is still refused server-side');
check(str_contains($quotationsView, 'ADMIN must convert (loading fee)'),
    'quotations list shows ADMIN-must-convert instead of a dead-end button');

echo "== BIZ-20: expense idempotency + ADMIN drawer bypass ==\n";
check(str_contains($expenses, "Idempotency::requireKey(\$request, 'record an expense')"),
    'expense creation requires an Idempotency-Key');
check(str_contains($expenses, 'drawer_bypass_reason')
    && str_contains($expenses, 'No open cash drawer shift found. Open a shift'),
    'ADMIN cash expense without a shift needs a recorded bypass reason');
check(str_contains($expensesView, 'drawer_bypass_reason')
    && str_contains($expensesView, 'Drawer Bypass Reason'),
    'expense form collects the bypass reason for ADMIN cash');

echo "== BIZ-21: CNIC change needs explicit confirmation ==\n";
check(str_contains($hawala, 'cnic_change_confirmed')
    && str_contains($hawala, 'is different from the CNIC already recorded'),
    'paying with a different CNIC 422s unless confirmed');
check(str_contains($hawala, 'CNIC changed from'),
    'confirmed CNIC change is audit-logged (masked)');
check(str_contains($hawalaView, 'cnic_change_confirmed')
    && str_contains($hawalaView, 'I confirm the change'),
    'pay modal has an explicit CNIC-change confirmation');

echo "== BIZ-23: invoice sequence gaps documented, uniqueness verified ==\n";
check(str_contains($invoiceHelper, 'BIZ-23 sequence gaps')
    && str_contains($invoiceHelper, 'must NOT be "fixed" by renumbering'),
    'gap causes documented; no renumbering');
check(str_contains($migration035, 'uq_sales_invoice_number')
    && str_contains($migration035, 'uq_purchases_purchase_number')
    && str_contains($migration035, 'uq_quotations_quotation_number'),
    'migration 035 adds missing unique indexes (skips on duplicates)');
check(str_contains($databaseSql, '`invoice_number` VARCHAR(100) NOT NULL UNIQUE')
    && str_contains($databaseSql, '`drawer_bypass_reason` VARCHAR(255) DEFAULT NULL')
    && str_contains($databaseSql, "('035_low_business.sql')"),
    'database.sql parity: unique invoice number, bypass column, 035 recorded');

echo "== BIZ-24: report parameter validation ==\n";
check(str_contains($reports, 'must be a valid date (YYYY-MM-DD)')
    && str_contains($reports, 'date_from must be on or before date_to'),
    'bad/reversed report dates are a clear 422');
check(str_contains($reports, 'Selected branch does not exist.')
    && str_contains($reports, 'branch_id must be a valid branch id'),
    'bad/nonexistent report branch is a clear 422');
check(str_contains($reports, 'days must be a whole number between 1 and 3650')
    && str_contains($reports, 'threshold must be a number between 0 and 1000')
    && str_contains($reports, 'limit must be a whole number between 1 and 100'),
    'days/threshold/limit validated');

echo "== OPS-04: bounded lists, no N+1 on worst paths ==\n";
check(str_contains($branches, "matrix/stock")
    || str_contains($branches, "'total' => \$total"),
    'stock matrix is paginated with a total');
check(str_contains($branches, 'one IN query for all transfer items'),
    'transfer items batched (no N+1)');
$purchases = slurp($root . '/php-backend/controllers/PurchasesController.php');
$sales = slurp($root . '/php-backend/controllers/SalesController.php');
check(str_contains($purchases, 'one IN query for all return items')
    && str_contains($sales, 'one IN query for all return items'),
    'purchase/sale return items batched (no N+1)');
check(str_contains($reports, 'LIMIT :limit')
    && str_contains($reports, 'limit must be a whole number between 1 and 100'),
    'price-change alerts capped by validated limit');

echo "\n==================================================\n";
if ($failures === []) {
    echo "ALL {$passed} CHECKS PASSED\n";
    exit(0);
}
echo count($failures) . " FAILURE(S):\n";
foreach ($failures as $failure) {
    echo " - {$failure}\n";
}
exit(1);
