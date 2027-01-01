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
 * LOW backend regression checks (BE-07..BE-13, DB-05..DB-08).
 * No packages, no database, no network: static assertions over the
 * shipped files, so it runs anywhere PHP CLI runs:
 *
 *   php tests/low_be_checks.php
 *
 * Exit code 0 = every check passed, 1 = at least one failure.
 * Executing migration 033 against MariaDB (widening, RESTRICT FKs,
 * 017 index retry with/without duplicates) and the live HTTP flows
 * belong to the disposable-database laptop suite.
 */

if (PHP_SAPI !== 'cli') {
    echo "tests/low_be_checks.php is a CLI script.\n";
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

$backend = $root . '/php-backend';
$auth = slurp($backend . '/core/Auth.php');
$migrator = slurp($backend . '/core/Migrator.php');
$branches = slurp($backend . '/controllers/BranchesController.php');
$expenses = slurp($backend . '/controllers/ExpensesController.php');
$authCtl = slurp($backend . '/controllers/AuthController.php');
$users = slurp($backend . '/controllers/UsersController.php');
$migration = slurp($backend . '/migrations/033_low_backend.sql');
$databaseSql = slurp($backend . '/database.sql');

echo "== BE-07 public GET throttling ==\n";
check(str_contains($auth, 'function throttlePublic') && str_contains($auth, 'RATE_LIMIT_PUBLIC_GET_PER_MINUTE'),
    'Auth::throttlePublic exists with its own env limit');
foreach (['ProductsController' => 'products', 'CategoriesController' => 'categories', 'SettingsController' => 'settings'] as $file => $bucket) {
    check(str_contains(slurp("{$backend}/controllers/{$file}.php"), "throttlePublic(\$request, '{$bucket}')"),
        "public {$bucket} GET is throttled");
}
check(str_contains(slurp($backend . '/index.php'), "throttlePublic(\$req, 'health')"),
    'public health GET is throttled');

echo "\n== BE-08 branch delete/deactivate ==\n";
foreach (['paint_card_returns', 'paint_card_claim_settlements', 'hawala_payments',
          'hawala_client_funds', 'hawala_orders', 'hawala_order_receivers',
          'sale_loading_fee_adjustments'] as $table) {
    check(str_contains($branches, "FROM {$table} WHERE branch_id = ?"),
        "branch delete names {$table} blockers");
}
check(str_contains($branches, "status = 'OPEN'") && str_contains($branches, 'switch to another branch before deactivating'),
    'deactivate refuses own session branch and open shifts');

echo "\n== BE-09 status codes ==\n";
$allPhp = '';
foreach (glob($backend . '/controllers/*.php') ?: [] as $file) {
    $allPhp .= slurp($file);
}
foreach (glob($backend . '/core/*.php') ?: [] as $file) {
    $allPhp .= slurp($file);
}
check(!preg_match('/Response::error\([^)]*,\s*400\)/', $allPhp),
    'no Response::error(..., 400) remains (422 validation / 409 conflict / 500 failure)');

echo "\n== BE-10/SEC-11 audit gaps ==\n";
check(str_contains($authCtl, "'LOGOUT', 'Auth'"), 'logout is audited');
check(str_contains(slurp($backend . '/migrate_schema.php'), "'MIGRATION_RUN'"),
    'migrate_schema.php audits applied runs');
$auditCtl = slurp($backend . '/controllers/AuditLogsController.php');
foreach (['Auth', 'Branches', 'CashDrawer', 'Categories', 'Customers', 'Expenses',
          'Hawala', 'Inventory', 'OpeningBalances', 'PaintCards', 'Products',
          'Purchases', 'Quotations', 'Sales', 'Settings', 'Suppliers', 'System',
          'Uploads', 'Users', 'Zakat'] as $module) {
    check(str_contains($auditCtl, "'{$module}'"), "audit module list contains {$module}");
}

echo "\n== BE-11 bcrypt 72-byte cap ==\n";
check(substr_count($authCtl, 'strlen($password) > 72') === 1
    && substr_count($authCtl, 'strlen($new) > 72') === 1
    && substr_count($users, 'strlen($password) > 72') === 2,
    'setup, change-password, user create and user update reject >72-byte passwords');
check(str_contains(slurp($root . '/DEPLOYMENT_CPANEL.md'), '72 bytes')
    && str_contains(slurp($root . '/DEPLOYMENT_CPANEL.md'), 'rotate it'),
    'deployment guide carries the rotation note');

echo "\n== BE-12 expense categories + strict casts ==\n";
check(str_contains($expenses, 'scopeBranch') && str_contains($expenses, 'AND branch_id = ?'),
    'expense categories are branch-scoped for cashiers');
check(str_contains($expenses, 'stringBody') && str_contains($expenses, 'more than 2 decimal places') === false
    && str_contains($expenses, 'DECIMAL(14,2)'),
    'expense amount/title/category use strict validation');

echo "\n== BE-13 transfer residuals ==\n";
check(str_contains($branches, "'total' => \$total") && str_contains($branches, 'transfer_id IN'),
    'transfers list paginates with total and one items query');
check(str_contains($branches, 'round($weightedCost / $qty, 4)'),
    'transfer unit cost keeps 4dp');

echo "\n== DB-05/DB-06/DB-07 migration 033 + parity ==\n";
check($migration !== '' && str_contains($databaseSql, "('033_low_backend.sql')"),
    'migration 033 exists and fresh installs record it');
preg_match_all('/MODIFY `(\w+)` (DECIMAL\([\d,]+\))/', $migration, $modifies, PREG_SET_ORDER);
check(count($modifies) === 39, '033 widens 39 money columns', 'found ' . count($modifies));
foreach (['fk_transfer_items_transfer', 'fk_drawer_exp_shift', 'fk_purchase_items_purchase',
          'fk_sale_items_sale', 'fk_del_sale', 'fk_del_item', 'fk_ret_items_return',
          'fk_batch_tx_batch'] as $fk) {
    check(str_contains($migration, "ADD CONSTRAINT `{$fk}`")
        && preg_match('/CONSTRAINT `' . $fk . '`[^\n]*ON DELETE RESTRICT/', $databaseSql) === 1,
        "{$fk} is RESTRICT in 033 and database.sql");
}
check(str_contains($migration, 'uq_customers_phone_canonical')
    && str_contains($migration, '@dup_count_033'),
    '033 retries the 017 unique index only when no duplicates remain');

echo "\n== DB-08 MariaDB migrator error codes ==\n";
check(str_contains($migrator, 'errno: 121') && str_contains($migrator, '$code === 1005'),
    'MariaDB duplicate-FK 1005/errno 121 counts as already-applied (message-gated)');
check(str_contains($migrator, '1826') && str_contains($migrator, '3822'),
    'duplicate constraint codes cover MariaDB 1826 and MySQL 3822');

echo "\n==================================================\n";
if ($failures === []) {
    echo "ALL {$passed} CHECKS PASSED\n";
    exit(0);
}
echo count($failures) . " FAILURE(S) of " . ($passed + count($failures)) . ":\n";
foreach ($failures as $failure) {
    echo " - {$failure}\n";
}
exit(1);
