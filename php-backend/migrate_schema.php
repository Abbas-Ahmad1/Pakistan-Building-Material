<?php
declare(strict_types=1);

/**
 * Hardware Store POS & ERP - Safe Incremental Database Migration Runner
 * 
 * Safe for CLI and shared hosting / cPanel environments.
 * Prevents unauthorized public access.
 * Non-destructive: Does NOT drop tables or delete production data.
 */

namespace App;

// Load .env (same rules as index.php) so MIGRATION_KEY and DB settings
// configured for cPanel actually apply here too.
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
require_once __DIR__ . '/core/Auth.php';

use App\Core\Database;
use App\Core\Migrator;
use App\Core\Auth;
use PDOException;

$isCli = (php_sapi_name() === 'cli');

// 1. Enforce Authorization if executed via Web
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');

    $authorized = false;

    // Check Bearer Token (Admin Role)
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
        $token = $matches[1];
        $session = Auth::verifySession($token);
        if ($session && strtoupper($session['role'] ?? '') === 'ADMIN') {
            $authorized = true;
        }
    }

    // Check Secret Key: header only, and only when a key is configured.
    // There is no default secret; unset MIGRATION_KEY disables this path.
    $secretKey = getenv('MIGRATION_KEY') ?: null;
    $providedKey = $_SERVER['HTTP_X_MIGRATION_KEY'] ?? '';
    if ($secretKey !== null && $providedKey !== '' && hash_equals($secretKey, (string)$providedKey)) {
        $authorized = true;
    }

    if (!$authorized) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Unauthorized access to database migration runner.',
        ], JSON_PRETTY_PRINT);
        exit;
    }
}

// 2. Connect to Database & Run Migrator
try {
    $pdo = Database::getConnection();
    $migrator = new Migrator($pdo, __DIR__ . '/migrations');

    $action = $isCli ? ($argv[1] ?? '--run') : ($_GET['action'] ?? 'run');

    if ($action === '--status' || $action === 'status') {
        $status = $migrator->getStatus();
        if ($isCli) {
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
        } else {
            echo json_encode([
                'success' => true,
                'status' => $status,
            ], JSON_PRETTY_PRINT);
        }
        exit(0);
    }

    // Run pending migrations
    $results = $migrator->runPending();

    if ($isCli) {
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
    } else {
        echo json_encode([
            'success' => empty($results['errors']),
            'message' => empty($results['errors']) 
                ? (empty($results['applied']) ? 'Database is up to date.' : 'Migrations applied successfully.') 
                : 'Migration execution encountered errors.',
            'results' => $results,
            'current_status' => $migrator->getStatus(),
        ], JSON_PRETTY_PRINT);
    }

} catch (PDOException $e) {
    if ($isCli) {
        echo "[FATAL PDO ERROR]: " . $e->getMessage() . "\n";
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Database connection or query failure.',
        ]);
    }
    exit(1);
} catch (\Throwable $t) {
    if ($isCli) {
        echo "[FATAL ERROR]: " . $t->getMessage() . "\n";
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Migration runner error.',
        ]);
    }
    exit(1);
}
