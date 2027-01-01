<?php
declare(strict_types=1);

/**
 * Hardware Store POS & ERP - Safe Incremental Database Migration Runner
 * 
 * CLI ONLY (SEC-07): any web request is refused with 403 before
 * anything else runs -- no token, key or session makes this file
 * web-runnable, so a GET can never trigger migrations and there is
 * no unaudited/unthrottled web path to protect. The no-shell
 * fallback is the authenticated ADMIN-only API route
 * POST /api/system/migrations/run (audited in index.php).
 * Non-destructive: Does NOT drop tables or delete production data.
 */

namespace App;

// Load .env (same rules as index.php) so DB settings configured
// for cPanel actually apply here too.
$envFile = __DIR__ . '/.env';
if (file_exists($envFile) && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if (getenv($k) === false) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }
    }
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/core/Response.php';
require_once __DIR__ . '/core/CnicCrypto.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Migrator.php';

use App\Core\Database;
use App\Core\Migrator;
use PDOException;

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Migration runner is CLI-only. Use the server shell, or the ADMIN-only migration API route.',
    ]);
    exit;
}

// 2. Connect to Database & Run Migrator
try {
    $pdo = Database::getConnection();
    $migrator = new Migrator($pdo, __DIR__ . '/migrations');

    $action = $argv[1] ?? '--run';
    // D-05: an unknown action must never fall through to running
    // migrations, and every failure path exits non-zero so cron /
    // CI / shell scripts can tell success from failure (the run
    // path used to print [ERROR] and still exit 0).
    if (!in_array($action, ['--run', 'run', '--status', 'status'], true)) {
        fwrite(STDERR, "Usage: php migrate_schema.php [--run|--status]\n");
        exit(2);
    }

    if ($action === '--status' || $action === 'status') {
        $status = $migrator->getStatus();
    echo "==================================================\n";
        echo "DATABASE MIGRATION STATUS\n";
        echo "==================================================\n";
        echo "Total Migration Files: " . $status['total_files'] . "\n";
        echo "Applied Migrations:    " . $status['applied_count'] . "\n";
        echo "Pending Migrations:    " . $status['pending_count'] . "\n";
        if (!empty($status['pending'])) {
            echo "\nPending:\n";
            foreach ($status['pending'] as $p) {
                echo "  - {$p}\n";
            }
        } else {
            echo "\nAll migrations are up to date.\n";
        }
        // DB-02/SEC-03: shape mismatches, drift, missing files
        // and key warnings must be visible where the operator
        // actually looks, not only in the JSON status.
        echo "Schema Shape Check:    "
            . (($status['schema_ok'] ?? true)
                ? "OK ({$status['schema_tables_checked']} tables, "
                    . "{$status['schema_columns_checked']} columns verified)\n"
                : count($status['schema_mismatches']) . " MISMATCH(ES)\n");
        foreach ($status['schema_mismatches'] ?? [] as $mismatch) {
            echo "  [SCHEMA] {$mismatch}\n";
        }
        foreach ($status['drifted'] ?? [] as $drifted) {
            echo "  [DRIFTED] {$drifted} changed after it was applied\n";
        }
        foreach ($status['missing_files'] ?? [] as $missing) {
            echo "  [MISSING FILE] {$missing} is recorded applied but not on disk\n";
        }
        foreach ($status['warnings'] ?? [] as $warning) {
            echo "  [WARNING] {$warning}\n";
        }
        // D-05: pending migrations are information (exit 0); a
        // wrong-shape schema, drifted file or missing applied
        // file is a failure the caller must not miss.
        $statusOk = ($status['schema_ok'] ?? true)
            && empty($status['drifted'])
            && empty($status['missing_files']);
        exit($statusOk ? 0 : 1);
    }

    // Run pending migrations
    $results = $migrator->runPending();
    if (!empty($results['applied'])) {
        try {
            $pdo->prepare('INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address) VALUES (NULL, ?, ?, NULL, ?, ?)')
                ->execute(['MIGRATION_RUN', 'System', 'Applied ' . count($results['applied']) . ' migrations via migrate_schema.php (CLI): ' . implode(', ', $results['applied']), '127.0.0.1']);
        } catch (\Throwable $ignored) {
        }
    }

    echo "==================================================\n";
    echo "HARDWARE STORE DATABASE MIGRATIONS\n";
    echo "==================================================\n";
        if (empty($results['applied']) && empty($results['errors'])) {
        echo "No pending migrations found. Database is already up to date.\n";
        } else {
            foreach ($results['applied'] as $mig) {
            echo "[SUCCESS] Applied: {$mig}\n";
            }
            foreach ($results['errors'] as $err) {
            echo "[ERROR] Failed: " . json_encode($err) . "\n";
            }
        }
    foreach ($results['schema_mismatches'] ?? [] as $mismatch) {
        echo "[SCHEMA] " . $mismatch . "\n";
        }
    foreach ($results['warnings'] ?? [] as $warn) {
        echo "[WARNING] " . $warn . "\n";
        }
    // D-05: migration errors or post-run schema mismatches are a
    // failed run, however many files applied before them.
    if (!empty($results['errors']) || !empty($results['schema_mismatches'])) {
        echo "[FAILED] Migration run did not complete cleanly. Fix the cause above and run it again.\n";
        exit(1);
    }
    exit(0);

} catch (PDOException $e) {
    echo "[FATAL PDO ERROR]: " . $e->getMessage() . "
";
    exit(1);
} catch (\Throwable $t) {
    echo "[FATAL ERROR]: " . $t->getMessage() . "
";
    exit(1);
}
