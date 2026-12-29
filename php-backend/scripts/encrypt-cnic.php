<?php
declare(strict_types=1);

use App\Core\CnicCrypto;
use App\Core\Database;

/**
 * CLI-only CNIC encryption backfill (SEC-03, migration 031).
 *
 * Usage (server shell, never via web):
 *   php php-backend/scripts/encrypt-cnic.php           # dry run: counts only
 *   php php-backend/scripts/encrypt-cnic.php --apply   # encrypt in place
 *
 * New CNIC writes are encrypted automatically once
 * CNIC_ENCRYPTION_KEY is set in php-backend/.env, but rows recorded
 * before that stay plaintext (readable, by design) until this
 * script encrypts them and fills receiver_cnic_hash. It is
 * idempotent: already-encrypted rows only get a missing hash
 * filled, plaintext rows are encrypted once, and a second run
 * changes nothing. Rows whose stored value is neither valid
 * plaintext CNIC nor readable ciphertext are reported by id and
 * left untouched -- never guessed at, never overwritten.
 *
 * Prerequisites: migration 031 applied (widened columns + hash
 * columns) and a valid 32-byte CNIC_ENCRYPTION_KEY. Take a backup
 * first (scripts/backup.php) and keep the key backed up separately
 * from the backups: without the key, encrypted CNICs are
 * unrecoverable. See DEPLOYMENT_CPANEL.md (SEC-03).
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Forbidden: encrypt-cnic is CLI only.\n";
    exit(1);
}

$apply = in_array('--apply', $argv ?? [], true);
if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage:\n";
    echo "  php encrypt-cnic.php           dry run: report plaintext/encrypted counts\n";
    echo "  php encrypt-cnic.php --apply   encrypt legacy plaintext CNICs in place\n";
    exit(0);
}

$backendDir = dirname(__DIR__);

// Load .env (same rules as index.php / migrate_schema.php).
$envFile = $backendDir . '/.env';
if (is_file($envFile) && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}

require_once $backendDir . '/config/config.php';
require_once $backendDir . '/core/Response.php';
require_once $backendDir . '/core/CnicCrypto.php';
require_once $backendDir . '/core/Database.php';

if (!CnicCrypto::keyConfigured()) {
    fwrite(STDERR, "CNIC_ENCRYPTION_KEY is not set in php-backend/.env. "
        . "Generate a 32-byte key, back it up separately, set it, run "
        . "migration 031, then re-run this script. Nothing was changed.\n");
    exit(1);
}
if (!CnicCrypto::encryptionEnabled()) {
    fwrite(STDERR, "CNIC_ENCRYPTION_KEY is set but is not a valid 32-byte key "
        . "(64 hex characters or base64). Fix it first; nothing was changed.\n");
    exit(1);
}

$pdo = Database::getConnection();
$tables = ['hawala_order_receivers', 'hawala_payments'];
$totalPlaintext = 0;
$totalEncrypted = 0;
$totalChanged = 0;
$problems = [];

foreach ($tables as $table) {
    // Migration 031 must have run for this table.
    try {
        $hashColumn = $pdo->query(
            "SHOW COLUMNS FROM {$table} LIKE 'receiver_cnic_hash'"
        )->fetchColumn();
    } catch (PDOException $e) {
        $hashColumn = false;
    }
    if (!$hashColumn) {
        fwrite(STDERR, "{$table}.receiver_cnic_hash is missing: run migration 031 "
            . "first (php migrate_schema.php). Nothing was changed for this table.\n");
        $problems[] = "{$table}: migration 031 not applied";
        continue;
    }

    $rows = $pdo->query(
        "SELECT id, receiver_cnic, receiver_cnic_hash FROM {$table}
         WHERE receiver_cnic IS NOT NULL AND receiver_cnic <> '' ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $plaintext = 0;
    $encrypted = 0;
    $changed = 0;
    $update = $pdo->prepare(
        "UPDATE {$table} SET receiver_cnic = ?, receiver_cnic_hash = ? WHERE id = ?"
    );

    foreach ($rows as $row) {
        $stored = (string)$row['receiver_cnic'];
        $isEncrypted = CnicCrypto::isEncrypted($stored);
        try {
            $plain = CnicCrypto::decryptFromStorage($stored);
        } catch (RuntimeException $e) {
            $problems[] = "{$table} #{$row['id']}: encrypted CNIC cannot be read "
                . 'with the configured key; left untouched';
            continue;
        }
        $digits = preg_replace('/\D+/', '', (string)$plain) ?? '';
        if (strlen($digits) !== 13) {
            $problems[] = "{$table} #{$row['id']}: stored value is not a valid "
                . '13-digit CNIC; left untouched';
            continue;
        }
        $normalized = substr($digits, 0, 5) . '-' . substr($digits, 5, 7)
            . '-' . substr($digits, 12, 1);
        $hash = CnicCrypto::lookupHash($normalized);

        if ($isEncrypted) {
            $encrypted++;
            if (($row['receiver_cnic_hash'] ?? null) === $hash) {
                continue; // Already done: idempotent no-op.
            }
            // Encrypted but hash missing/stale: fill the hash only,
            // keep the existing ciphertext byte-for-byte.
            if ($apply) {
                $update->execute([$stored, $hash, (int)$row['id']]);
            }
            $changed++;
        } else {
            $plaintext++;
            if ($apply) {
                $update->execute([
                    CnicCrypto::encryptForStorage($normalized),
                    $hash,
                    (int)$row['id'],
                ]);
            }
            $changed++;
        }
    }

    echo "{$table}: {$plaintext} plaintext, {$encrypted} already encrypted"
        . ($apply ? ", {$changed} row(s) updated\n" : ", {$changed} row(s) would change\n");
    $totalPlaintext += $plaintext;
    $totalEncrypted += $encrypted;
    $totalChanged += $changed;
}

foreach ($problems as $problem) {
    fwrite(STDERR, "[PROBLEM] {$problem}\n");
}

if (!$apply) {
    echo "Dry run only: nothing was changed. Re-run with --apply after a backup.\n";
} else {
    echo "Done: {$totalChanged} row(s) updated "
        . "({$totalPlaintext} plaintext encrypted, {$totalEncrypted} already encrypted).\n";
    echo "Keep CNIC_ENCRYPTION_KEY backed up separately from database backups: "
        . "without it these CNICs are unrecoverable.\n";
}
exit($problems === [] ? 0 : 1);
