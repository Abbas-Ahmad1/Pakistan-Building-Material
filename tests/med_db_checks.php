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
 * MEDIUM DB/CNIC regression checks (DB-02, DB-03, DB-04, SEC-03).
 * No packages, no database, no network: unit checks of
 * App\Core\CnicCrypto plus static assertions over the shipped
 * files, so it runs anywhere PHP CLI runs:
 *
 *   php tests/med_db_checks.php
 *
 * Exit code 0 = every check passed, 1 = at least one failure.
 *
 * What this does NOT cover (see tests/README.md): executing
 * migrations or the schema-shape verification against MariaDB/MySQL
 * (disposable database + laptop suite), and the live Hawala HTTP
 * flows. The DB-02 verifier itself needs a database; here only its
 * wiring and report-only nature are asserted statically.
 */

use App\Core\CnicCrypto;
use App\Core\Migrator;

if (PHP_SAPI !== 'cli') {
    echo "tests/med_db_checks.php is a CLI script.\n";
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

require_once $root . '/php-backend/core/CnicCrypto.php';
require_once $root . '/php-backend/core/Migrator.php';

$plain = '35202-1234567-1';

echo "== SEC-03: no key = fail-closed unless explicit plaintext opt-out ==\n";

putenv('CNIC_ENCRYPTION_KEY');
putenv('ALLOW_PLAINTEXT_CNIC');
putenv('APP_ENV=production');
check(!CnicCrypto::keyConfigured() && !CnicCrypto::encryptionEnabled()
    && !CnicCrypto::plaintextAllowed(),
    'no key + no opt-out: encryption and plaintext storage both disabled');
$threw = false;
try {
    CnicCrypto::encryptForStorage($plain);
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'CNIC_ENCRYPTION_KEY is not set')
        && str_contains($e->getMessage(), 'ALLOW_PLAINTEXT_CNIC=1');
}
check($threw,
    'no key + no opt-out: encrypt throws instead of storing plaintext');
check(CnicCrypto::lookupHash($plain) === null,
    'no key: no lookup hash stored (a plain SHA-256 of 13 digits would be brute-forceable)');
check(CnicCrypto::decryptFromStorage($plain) === $plain,
    'no key: legacy plaintext remains readable');
check(CnicCrypto::encryptForStorage(null) === null
    && CnicCrypto::decryptFromStorage(null) === null
    && CnicCrypto::lookupHash(null) === null,
    'null CNIC stays null in every direction');
$warning = CnicCrypto::configurationWarning() ?? '';
check(str_contains($warning, 'CNIC_ENCRYPTION_KEY')
    && str_contains($warning, 'refused')
    && str_contains($warning, 'plaintext')
    && str_contains($warning, 'unrecoverable')
    && str_contains($warning, 'ALLOW_PLAINTEXT_CNIC=1'),
    'production + no key warns (writes refused + key-loss consequence)', $warning);
putenv('APP_ENV=local');
check(CnicCrypto::configurationWarning() !== null,
    'local env alone does not bypass fail-closed warning');
putenv('APP_ENV');

putenv('ALLOW_PLAINTEXT_CNIC=1');
check(CnicCrypto::plaintextAllowed()
    && CnicCrypto::encryptForStorage($plain) === $plain,
    'explicit ALLOW_PLAINTEXT_CNIC=1: plaintext storage allowed for local/demo');
check(CnicCrypto::lookupHash($plain) === null,
    'plaintext opt-out: still no unkeyed lookup hash stored');
$warning = CnicCrypto::configurationWarning() ?? '';
check(str_contains($warning, 'ALLOW_PLAINTEXT_CNIC=1')
    && str_contains($warning, 'PLAINTEXT'),
    'plaintext opt-out: configuration warning remains visible', $warning);
putenv('ALLOW_PLAINTEXT_CNIC');

echo "\n== SEC-03: base64 key encrypts, decrypts, hashes ==\n";

$keyBytes = random_bytes(32);
putenv('CNIC_ENCRYPTION_KEY=' . base64_encode($keyBytes));
check(CnicCrypto::keyConfigured() && CnicCrypto::encryptionEnabled(),
    'base64 32-byte key accepted');
check(CnicCrypto::configurationWarning() === null,
    'valid key: no configuration warning');
$cipher1 = CnicCrypto::encryptForStorage($plain) ?? '';
$cipher2 = CnicCrypto::encryptForStorage($plain) ?? '';
check(str_starts_with($cipher1, CnicCrypto::PREFIX)
    && !str_contains($cipher1, '35202')
    && strlen($cipher1) <= 255,
    'ciphertext is enc:v1: prefixed, hides the CNIC, fits VARCHAR(255)', $cipher1);
check($cipher1 !== $cipher2,
    'fresh random IV per value (same CNIC encrypts differently)');
check(CnicCrypto::decryptFromStorage($cipher1) === $plain
    && CnicCrypto::decryptFromStorage($cipher2) === $plain,
    'decrypt round-trips to the normalized CNIC');
check(CnicCrypto::decryptFromStorage($plain) === $plain,
    'legacy plaintext still readable with a key configured');
$hash = CnicCrypto::lookupHash($plain) ?? '';
check(preg_match('/^[0-9a-f]{64}$/', $hash) === 1
    && $hash === CnicCrypto::lookupHash('3520212345671')
    && $hash !== CnicCrypto::lookupHash('35202-7654321-2')
    && $hash !== hash('sha256', '3520212345671'),
    'lookup hash is a stable keyed HMAC over the digits, not a plain SHA-256');

echo "\n== SEC-03: hex key equivalence, wrong/invalid/missing key fail closed ==\n";

putenv('CNIC_ENCRYPTION_KEY=' . bin2hex($keyBytes));
check(CnicCrypto::encryptionEnabled()
    && CnicCrypto::decryptFromStorage($cipher1) === $plain,
    'same key as 64 hex characters decrypts base64-key ciphertext');

putenv('CNIC_ENCRYPTION_KEY=' . base64_encode(random_bytes(32)));
$threw = false;
try {
    CnicCrypto::decryptFromStorage($cipher1);
} catch (RuntimeException $e) {
    $threw = true;
}
check($threw, 'wrong key: decrypt throws instead of returning garbage/ciphertext');

putenv('CNIC_ENCRYPTION_KEY=not-a-32-byte-key');
check(CnicCrypto::keyConfigured() && !CnicCrypto::encryptionEnabled(),
    'invalid key detected as configured-but-unusable');
$threw = false;
try {
    CnicCrypto::encryptForStorage($plain);
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'Refusing to store');
}
check($threw, 'invalid key: encrypt refuses instead of silently storing plaintext');
check(str_contains(CnicCrypto::configurationWarning() ?? '', 'not a 32-byte key'),
    'invalid key: configuration warning names the problem');

putenv('CNIC_ENCRYPTION_KEY');
$threw = false;
try {
    CnicCrypto::decryptFromStorage($cipher1);
} catch (RuntimeException $e) {
    $threw = true;
}
check($threw, 'encrypted row + key removed: decrypt throws (caller shows masked placeholder)');

echo "\n== DB-03: migration 003 opening-batch replay guard ==\n";

$migration003 = slurp($root . '/php-backend/migrations/003_dynamic_costing_and_price_history.sql');
$statements003 = Migrator::splitStatements($migration003);
$openingInsert = end($statements003) ?: '';
check(str_contains($openingInsert, 'INSERT INTO `inventory_batches`')
    && str_contains($openingInsert, 'NOT EXISTS')
    && str_contains($openingInsert, 'BATCH-INIT-'),
    '003 opening-batch INSERT is NOT EXISTS-guarded on the BATCH-INIT identity');
$migratorSource = slurp($root . '/php-backend/core/Migrator.php');
check(str_contains($migratorSource, 'SUPERSEDED_STATEMENT_HASHES')
    && str_contains($migratorSource, hash('sha256', $openingInsert)),
    'Migrator carries the superseded-hash record for the edited 003 statement '
    . '(databases that ran the unguarded text are not reported drifted)');

echo "\n== DB-04: connection collation pinned ==\n";

$databaseSource = slurp($root . '/php-backend/core/Database.php');
check(str_contains($databaseSource, 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci'),
    'Database connection executes SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');

echo "\n== DB-02: schema-shape verification wiring (report-only) ==\n";

check(str_contains($migratorSource, 'function verifySchemaShape')
    && str_contains($migratorSource, 'information_schema.COLUMNS')
    && str_contains($migratorSource, "'schema_mismatches'")
    && str_contains($migratorSource, "'schema_ok'"),
    'Migrator verifies shape via information_schema and reports schema_mismatches/schema_ok');
$verifyStart = strpos($migratorSource, 'function verifySchemaShape');
$verifyEnd = strpos($migratorSource, 'function expectedSchema');
$verifyBody = ($verifyStart !== false && $verifyEnd !== false && $verifyEnd > $verifyStart)
    ? substr($migratorSource, $verifyStart, $verifyEnd - $verifyStart)
    : '';
check($verifyBody !== ''
    && !str_contains($verifyBody, 'DROP TABLE')
    && !str_contains($verifyBody, 'ALTER TABLE')
    && !str_contains($verifyBody, '->exec('),
    'verification is report-only: no DROP/ALTER/exec inside verifySchemaShape');
$migrateCli = slurp($root . '/php-backend/migrate_schema.php');
check(str_contains($migrateCli, 'Schema Shape Check')
    && str_contains($migrateCli, '[SCHEMA]'),
    'CLI --status prints the schema shape result where the operator looks');

echo "\n== SEC-03: migration 031 + fresh-install parity + controller wiring ==\n";

$migration031 = slurp($root . '/php-backend/migrations/031_cnic_encryption.sql');
check(str_contains($migration031, 'MODIFY COLUMN `receiver_cnic` VARCHAR(255)')
    && substr_count($migration031, 'receiver_cnic_hash` CHAR(64)') === 2
    && str_contains($migration031, 'idx_hawala_receivers_cnic_hash')
    && str_contains($migration031, 'idx_hawala_payments_cnic_hash'),
    '031 widens both CNIC columns and adds hash columns + indexes');
$freshSchema = slurp($root . '/php-backend/database.sql');
check(substr_count($freshSchema, '`receiver_cnic` VARCHAR(255)') === 2
    && substr_count($freshSchema, '`receiver_cnic_hash` CHAR(64)') === 2
    && str_contains($freshSchema, "('031_cnic_encryption.sql')")
    && !str_contains($freshSchema, '`receiver_cnic` VARCHAR(15)'),
    'database.sql parity: widened CNIC + hash columns, 031 recorded, no VARCHAR(15) left');
$hawala = slurp($root . '/php-backend/controllers/HawalaController.php');
check(str_contains($hawala, 'CnicCrypto::encryptForStorage')
    && str_contains($hawala, 'CnicCrypto::decryptFromStorage')
    && str_contains($hawala, 'CnicCrypto::lookupHash')
    && str_contains($hawala, 'cnicWriteBlocker'),
    'HawalaController encrypts on write, decrypts on read, hashes for lookup, blocks unsafe writes');
$response = slurp($root . '/php-backend/core/Response.php');
check(str_contains($response, "'receiver_cnic_hash' => true"),
    'Response strips receiver_cnic_hash centrally (never an API field)');
check(is_file($root . '/php-backend/scripts/encrypt-cnic.php')
    && str_contains(slurp($root . '/php-backend/scripts/encrypt-cnic.php'), '--apply'),
    'legacy-plaintext backfill script exists with dry-run/--apply');

echo "\n== Docs describe key management ==\n";

$deployment = slurp($root . '/DEPLOYMENT_CPANEL.md');
check(str_contains($deployment, 'CNIC_ENCRYPTION_KEY')
    && str_contains($deployment, 'unrecoverable')
    && str_contains($deployment, 'encrypt-cnic.php')
    && preg_match('/001-0\d\d/', $deployment) === 1,
    'DEPLOYMENT_CPANEL.md documents key generation/backup/loss, backfill, migration range');
$backendEnv = slurp($root . '/php-backend/.env.example');
check(str_contains($backendEnv, 'CNIC_ENCRYPTION_KEY')
    && str_contains($backendEnv, 'unrecoverable'),
    'php-backend/.env.example documents the key and the loss consequence');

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
