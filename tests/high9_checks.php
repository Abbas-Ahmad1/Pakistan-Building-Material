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
 * HIGH-9 regression checks (OPS-07): SEC-01 setup-token fail-closed
 * logic and DB-01 fresh-install guard, plus the docs that describe
 * them. No packages, no database, no network: pure unit checks of
 * AuthController::setupConfigurationError() and static assertions
 * over the shipped files, so it runs anywhere PHP CLI runs:
 *
 *   php tests/high9_checks.php
 *
 * Exit code 0 = every check passed, 1 = at least one failure
 * (each failure is printed; nothing here passes by construction —
 * e.g. the DB-01 guard table list is compared against the actual
 * DROP TABLE list parsed out of database.sql).
 *
 * What this does NOT cover (see tests/README.md): live HTTP setup
 * flow, executing the SQL guard against MariaDB/MySQL, and the
 * Hawala/Paint/storefront-toggle/void modules, which are covered by
 * the laptop PowerShell + Docker-MySQL suite before each push.
 */

use App\Controllers\AuthController;

if (PHP_SAPI !== 'cli') {
    echo "tests/high9_checks.php is a CLI script.\n";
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

echo "== SEC-01: setup-token fail-closed logic (unit) ==\n";

require_once $root . '/php-backend/controllers/AuthController.php';

$token32 = str_repeat('a', 32);
$token31 = str_repeat('a', 31);
$token64 = str_repeat('b', 64);

// [APP_ENV, SETUP_TOKEN, setup must be refused?, label]
$matrix = [
    ['production', null, true, 'production + no token refused'],
    ['production', '', true, 'production + blank token refused'],
    ['production', '   ', true, 'production + whitespace token refused'],
    ['production', 'short', true, 'production + short token refused'],
    ['production', $token31, true, 'production + 31-char token refused'],
    ['production', $token32, false, 'production + 32-char token allowed'],
    ['production', $token64, false, 'production + 64-char token allowed'],
    ['production', '  ' . $token32 . '  ', false, 'production + padded 32-char token allowed (trimmed)'],
    [null, null, true, 'unset APP_ENV counts as production: no token refused'],
    ['', null, true, 'blank APP_ENV counts as production: no token refused'],
    ['staging', null, true, 'staging + no token refused'],
    ['prod', null, true, 'unknown APP_ENV value + no token refused'],
    ['local', null, false, 'local + no token allowed (explicit dev)'],
    ['development', null, false, 'development + no token allowed'],
    ['dev', null, false, 'dev + no token allowed'],
    [' LOCAL ', null, false, 'APP_ENV matching is case/space-insensitive'],
    ['local', 'anything-set', false, 'local + token set allowed (match still enforced in setup())'],
];
foreach ($matrix as [$appEnv, $token, $mustRefuse, $label]) {
    $error = AuthController::setupConfigurationError($appEnv, $token);
    check($mustRefuse ? $error !== null : $error === null, $label,
        'setupConfigurationError(' . var_export($appEnv, true) . ', '
        . ($token === null ? 'null' : 'len ' . strlen($token)) . ') returned '
        . var_export($error, true));
}

$unsetError = AuthController::setupConfigurationError('production', null) ?? '';
check(str_contains($unsetError, 'SETUP_TOKEN') && str_contains($unsetError, '32')
    && str_contains($unsetError, 'disabled'),
    'refusal message names SETUP_TOKEN, the 32-char minimum, and that setup is disabled',
    $unsetError);
$shortError = AuthController::setupConfigurationError('production', 'short') ?? '';
check(str_contains($shortError, 'too short'),
    'short-token refusal says the token is too short', $shortError);
check(AuthController::SETUP_TOKEN_MIN_LENGTH === 32,
    'SETUP_TOKEN_MIN_LENGTH is 32');
check(AuthController::isLocalEnv('local') && !AuthController::isLocalEnv('production')
    && !AuthController::isLocalEnv(null) && !AuthController::isLocalEnv(''),
    'isLocalEnv: only explicit local/development/dev is local');

echo "\n== SEC-01: wiring (static) ==\n";

$auth = slurp($root . '/php-backend/controllers/AuthController.php');
check($auth !== '', 'AuthController.php readable');
check(substr_count($auth, 'setupConfigurationError(') >= 3,
    'setupConfigurationError is defined and called from setupStatus() and setup()',
    'occurrences: ' . substr_count($auth, 'setupConfigurationError('));
check(str_contains($auth, 'Response::error($configurationError, 503)'),
    'setup() refuses misconfigured production setup with 503');
check(str_contains($auth, 'hash_equals($configuredToken, $provided)'),
    'configured token still compared with hash_equals');
check(str_contains($auth, "'setup_blocked'") && str_contains($auth, "'setup_blocked_reason'"),
    'setup-status exposes setup_blocked/setup_blocked_reason');
check(str_contains($auth, "Response::error('Setup is already complete. Please sign in.', 409)"),
    'setup() still 409s once a user exists (token removal after setup stays safe)');

$login = slurp($root . '/src/pages/Login.tsx');
check(str_contains($login, 'setup_blocked_reason') && str_contains($login, 'setupBlockedReason'),
    'Login.tsx reads and renders the setup-blocked reason');
check(str_contains($login, 'setupRequired === true && setupBlockedReason !== null'),
    'Login.tsx disables the setup submit button while setup is blocked');

echo "\n== DB-01: fresh-install guard in database.sql (static) ==\n";

$sql = slurp($root . '/php-backend/database.sql');
check($sql !== '', 'database.sql readable');
check(str_contains($sql, 'FRESH INSTALL ONLY'),
    'database.sql header warns fresh-install only');
$abortPos = strpos($sql, 'ABORT_existing_data_found_do_not_reimport_database_sql');
$firstDropPos = strpos($sql, 'DROP TABLE');
check($abortPos !== false && $firstDropPos !== false && $abortPos < $firstDropPos,
    'guard abort is positioned before the first DROP TABLE');
check(stripos($sql, 'DELIMITER') === false,
    'no DELIMITER directive (phpMyAdmin/mysql/PDO importers all accept the guard)');
check(str_contains($sql, 'information_schema.TABLES') && str_contains($sql, 'PREPARE pos_guard_abort_stmt'),
    'guard inspects information_schema and aborts via prepared statement');

preg_match_all('/^DROP TABLE IF EXISTS `(\w+)`;/m', $sql, $dropMatches);
$drops = $dropMatches[1];
check(count($drops) >= 50, 'database.sql drops every business table (>= 50)',
    'found ' . count($drops));

$guardList = [];
if (preg_match('/AND TABLE_NAME IN \((.*?)\)\s*;/s', $sql, $guardMatch) === 1) {
    preg_match_all("/'(\w+)'/", $guardMatch[1], $guardMatches);
    $guardList = $guardMatches[1];
}
$sortedDrops = $drops;
$sortedGuard = $guardList;
sort($sortedDrops);
sort($sortedGuard);
check($sortedGuard === $sortedDrops,
    'guard checks exactly the tables the file drops (no table unguarded, none extra)',
    'guard=' . count($guardList) . ' drops=' . count($drops)
    . ' missing-from-guard=[' . implode(',', array_diff($drops, $guardList)) . ']'
    . ' extra-in-guard=[' . implode(',', array_diff($guardList, $drops)) . ']');
check(!in_array('schema_migrations', $guardList, true)
    && !in_array('schema_migrations', $drops, true)
    && !in_array('schema_migration_statements', $drops, true),
    'migration bookkeeping tables are neither dropped nor guard-checked');

preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`/m', $sql, $createMatches);
check(count($createMatches[1]) === count($drops) + 2,
    'database.sql creates dropped tables + 2 bookkeeping tables',
    'creates=' . count($createMatches[1]) . ' drops=' . count($drops));

preg_match_all("/\\('(\\d{3}_[a-z0-9_]+\\.sql)'\\)/", $sql, $migrationMatches);
$recorded = $migrationMatches[1];
$migrationFiles = array_values(array_filter(
    scandir($root . '/php-backend/migrations') ?: [],
    static fn (string $name): bool => str_ends_with($name, '.sql')
));
sort($migrationFiles);
check($recorded === $migrationFiles,
    'fresh install records exactly the migrations on disk, in order',
    'recorded=' . count($recorded) . ' on-disk=' . count($migrationFiles));
$lastMigration = $migrationFiles[count($migrationFiles) - 1] ?? '';
check(count($recorded) === count($migrationFiles)
    && str_starts_with($recorded[0] ?? '', '001_')
    && ($recorded[count($recorded) - 1] ?? '') === $lastMigration,
    'recorded migrations run 001 to latest on disk (' . $lastMigration . ')');

echo "\n== Docs describe the guards ==\n";

$deployment = slurp($root . '/DEPLOYMENT_CPANEL.md');
check(str_contains($deployment, 'empty-database checklist') && str_contains($deployment, 'SHOW TABLES'),
    'DEPLOYMENT_CPANEL.md has the backup + empty-database checklist before import');
check(str_contains($deployment, 'ABORT_existing_data_found_do_not_reimport_database_sql'),
    'DEPLOYMENT_CPANEL.md names the guard abort error');
check(str_contains($deployment, 'setup_blocked') && str_contains($deployment, 'fail closed'),
    'DEPLOYMENT_CPANEL.md documents SEC-01 fail-closed setup');
$latestPrefix = substr($lastMigration, 0, 3);
check(str_contains($deployment, '001-' . $latestPrefix) && !str_contains($deployment, '001-024'),
    'DEPLOYMENT_CPANEL.md migration range ends at latest migration ' . $latestPrefix);

$backendEnv = slurp($root . '/php-backend/.env.example');
check(str_contains($backendEnv, 'SEC-01') && str_contains($backendEnv, '32 characters'),
    'php-backend/.env.example documents the 32-char fail-closed SETUP_TOKEN');

$backendReadme = slurp($root . '/php-backend/README.md');
check(str_contains($backendReadme, 'fresh-install guard (DB-01)'),
    'php-backend/README.md documents the DB-01 guard');

$e2e = slurp($root . '/test_e2e.py');
check(str_contains($e2e, 'DISPOSABLE'),
    'test_e2e.py still carries its disposable-database warning');

echo "\n==================================================\n";
if ($failures === []) {
    echo "ALL {$passed} CHECKS PASSED\n";
    exit(0);
}
echo count($failures) . " FAILURE(S), {$passed} passed:\n";
foreach ($failures as $failure) {
    echo "  - {$failure}\n";
}
exit(1);
