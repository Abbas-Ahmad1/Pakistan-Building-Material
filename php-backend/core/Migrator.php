<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

class Migrator
{
    private PDO $pdo;
    private string $migrationsDir;

    public function __construct(PDO $pdo, ?string $migrationsDir = null)
    {
        $this->pdo = $pdo;
        $this->migrationsDir = $migrationsDir ?: dirname(__DIR__) . '/migrations';

        if (!is_dir($this->migrationsDir)) {
            mkdir($this->migrationsDir, 0755, true);
        }

        $this->ensureMigrationsTable();
    }

    /**
     * Ensure the tracking table exists
     */
    public function ensureMigrationsTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `migration` VARCHAR(255) NOT NULL UNIQUE,
                `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ";
        $this->pdo->exec($sql);
        // Per-statement tracking (re-audit major 13): MySQL DDL commits
        // implicitly, so a migration file cannot run in one transaction.
        // Recording each applied statement lets a rerun after a mid-file
        // failure skip what already succeeded instead of dying on the
        // first duplicate column/index and leaving a partial schema.
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `schema_migration_statements` (
                `migration` VARCHAR(255) NOT NULL,
                `statement_index` INT NOT NULL,
                `statement_hash` CHAR(64) NOT NULL,
                `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`migration`, `statement_index`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Get list of already applied migrations
     */
    public function getAppliedMigrations(): array
    {
        $stmt = $this->pdo->query("SELECT `migration`, `applied_at` FROM `schema_migrations` ORDER BY `id` ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get list of applied migration filenames
     */
    public function getAppliedMigrationNames(): array
    {
        $applied = $this->getAppliedMigrations();
        return array_column($applied, 'migration');
    }

    /**
     * Get all migration files from the migrations folder
     */
    public function getAllMigrationFiles(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $files = glob($this->migrationsDir . '/*.sql');
        if ($files === false) {
            return [];
        }

        $migrations = array_map('basename', $files);
        sort($migrations, SORT_NATURAL);
        return $migrations;
    }

    /**
     * Get pending migrations
     */
    public function getPendingMigrations(): array
    {
        $all = $this->getAllMigrationFiles();
        $applied = $this->getAppliedMigrationNames();

        return array_values(array_diff($all, $applied));
    }

    /**
     * Run all pending migrations
     */
    public function runPending(): array
    {
        $results = [
            'total' => 0,
            'applied' => [],
            'errors' => [],
            'warnings' => [],
        ];

        // Serialize migrator runs: two concurrent runners must never
        // interleave statements of the same file.
        $lockStmt = $this->pdo->prepare("SELECT GET_LOCK('pos_schema_migrator', 30)");
        $lockStmt->execute();
        if ((int)$lockStmt->fetchColumn() !== 1) {
            $results['errors'][] = 'Another migration run is in progress. Please retry shortly.';
            return $results;
        }

        try {
            $pending = $this->getPendingMigrations();
            $results['total'] = count($pending);

            foreach ($pending as $migrationFile) {
                $filePath = $this->migrationsDir . '/' . $migrationFile;
                $sql = file_get_contents($filePath);

                if ($sql === false) {
                    $results['errors'][] = "Unable to read migration file: {$migrationFile}";
                    break;
                }

                try {
                    $this->executeMigrationSql($migrationFile, $sql, $results['warnings']);

                    // Record into schema_migrations (idempotent: a crash
                    // between the last statement and this insert must
                    // not make the rerun fail on the unique key).
                    $stmt = $this->pdo->prepare(
                        "INSERT INTO `schema_migrations` (`migration`) VALUES (?)
                         ON DUPLICATE KEY UPDATE `migration` = `migration`"
                    );
                    $stmt->execute([$migrationFile]);

                    $results['applied'][] = $migrationFile;
                } catch (\Throwable $e) {
                    $results['errors'][] = [
                        'migration' => $migrationFile,
                        'error' => $e->getMessage(),
                    ];
                    // Halt on first failure to prevent subsequent broken
                    // migrations. Statements already applied are tracked,
                    // so fixing the cause and rerunning resumes safely.
                    break;
                }
            }
        } finally {
            try {
                $this->pdo->prepare("SELECT RELEASE_LOCK('pos_schema_migrator')")->execute();
            } catch (\Throwable $ignored) {
            }
        }

        return $results;
    }

    /**
     * Execute SQL statements from a migration file
     */
    private function executeMigrationSql(string $migrationFile, string $sql, array &$warnings): void
    {
        $statements = self::splitStatements($sql);

        $trackedStmt = $this->pdo->prepare(
            "SELECT statement_index, statement_hash
             FROM `schema_migration_statements` WHERE `migration` = ?"
        );
        $trackedStmt->execute([$migrationFile]);
        $tracked = [];
        foreach ($trackedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tracked[(int)$row['statement_index']] = (string)$row['statement_hash'];
        }
        $recordStmt = $this->pdo->prepare(
            "INSERT INTO `schema_migration_statements`
                (`migration`, `statement_index`, `statement_hash`)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE `statement_hash` = VALUES(`statement_hash`)"
        );

        foreach ($statements as $index => $statement) {
            $hash = hash('sha256', $statement);
            if (isset($tracked[$index])) {
                if (!hash_equals($tracked[$index], $hash)) {
                    throw new RuntimeException(
                        "Migration {$migrationFile} statement " . ($index + 1)
                        . " changed after it was already applied. "
                        . "Applied migrations must never be edited; add a new migration instead."
                    );
                }
                continue; // Already applied in an earlier (failed) run.
            }
            try {
                $this->pdo->exec($statement);
            } catch (PDOException $e) {
                if (!self::isAlreadyAppliedError($e)) {
                    throw $e;
                }
                // The statement's effect already exists: either a run
                // before statement tracking existed applied it and then
                // failed later in the file, or a crash hit between the
                // DDL commit and recording it. A single MySQL DDL
                // statement is atomic, so "already exists" means the
                // whole statement applied; skipping it loses nothing.
                $warnings[] = "{$migrationFile} statement " . ($index + 1)
                    . " already applied, skipped ({$e->getMessage()})";
            }
            $recordStmt->execute([$migrationFile, $index, $hash]);
        }
    }

    /**
     * MySQL errors that mean "this DDL statement's effect is already
     * in place": 1050 table exists, 1060 duplicate column, 1061
     * duplicate key name, 1068 multiple primary key, 1091 cannot drop
     * (already dropped), 1826 duplicate foreign-key constraint name,
     * 1359 trigger already exists.
     */
    private static function isAlreadyAppliedError(PDOException $e): bool
    {
        $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        return in_array($code, [1050, 1060, 1061, 1068, 1091, 1359, 1826], true);
    }

    /**
     * Split a migration file into statements. Comment lines are
     * stripped and semicolons inside single-quoted strings do not
     * split (the old explode(';') broke on such strings).
     *
     * @return string[]
     */
    public static function splitStatements(string $sql): array
    {
        $cleaned = preg_replace('/--.*$/m', '', $sql);
        $cleaned = preg_replace('/\/\*.*?\*\//s', '', $cleaned ?? '') ?? '';

        $statements = [];
        $buffer = '';
        $inString = false;
        $length = strlen($cleaned);
        for ($i = 0; $i < $length; $i++) {
            $ch = $cleaned[$i];
            if ($ch === "'") {
                // '' is an escaped quote inside a string.
                if ($inString && $i + 1 < $length && $cleaned[$i + 1] === "'") {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                $inString = !$inString;
                $buffer .= $ch;
                continue;
            }
            if ($ch === ';' && !$inString) {
                $stmt = trim($buffer);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                continue;
            }
            $buffer .= $ch;
        }
        $stmt = trim($buffer);
        if ($stmt !== '') {
            $statements[] = $stmt;
        }
        return $statements;
    }

    /**
     * Get system migration status report
     */
    public function getStatus(): array
    {
        $all = $this->getAllMigrationFiles();
        $applied = $this->getAppliedMigrations();
        $appliedNames = array_column($applied, 'migration');
        $pending = array_values(array_diff($all, $appliedNames));

        return [
            'total_files' => count($all),
            'applied_count' => count($applied),
            'pending_count' => count($pending),
            'applied' => $applied,
            'pending' => $pending,
        ];
    }
}
