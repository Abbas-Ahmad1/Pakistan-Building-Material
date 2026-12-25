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
            if (preg_match('/^\s*INSERT\s+INTO/i', $statement)
                && !preg_match('/\bON\s+DUPLICATE\s+KEY\b/i', $statement)
                && !preg_match('/^\s*INSERT\s+IGNORE\b/i', $statement)) {
                // A crash between this INSERT committing and its
                // tracking row being written replays it on rerun and
                // can duplicate data. Migrations must write data
                // idempotently (ON DUPLICATE KEY UPDATE / INSERT
                // IGNORE / guarded UPDATE); warn loudly when they
                // do not, instead of discovering it after a crash.
                $warnings[] = "{$migrationFile} statement " . ($index + 1)
                    . " is a plain INSERT: a crash-replay could duplicate its rows. "
                    . "Make data statements idempotent.";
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
                // DDL commit and recording it. A single-action DDL
                // statement is atomic, so "already exists" means the
                // whole statement applied; skipping it loses nothing.
                // A multi-action ALTER is NOT atomic in that sense:
                // "ADD COLUMN a, ADD COLUMN b" fails on a alone and
                // b never lands, so retry each action on its own and
                // skip only the ones already in place.
                $actions = self::splitAlterActions($statement);
                if (count($actions) > 1) {
                    foreach ($actions as $actionSql) {
                        try {
                            $this->pdo->exec($actionSql);
                        } catch (PDOException $actionError) {
                            if (!self::isAlreadyAppliedError($actionError)) {
                                throw $actionError;
                            }
                        }
                    }
                    $warnings[] = "{$migrationFile} statement " . ($index + 1)
                        . " partially applied earlier; remaining ALTER actions applied individually.";
                } else {
                    $warnings[] = "{$migrationFile} statement " . ($index + 1)
                        . " already applied, skipped ({$e->getMessage()})";
                }
            }
            $recordStmt->execute([$migrationFile, $index, $hash]);
        }
    }

    /**
     * MySQL errors that mean "this DDL statement's effect is already
     * in place": 1050 table exists, 1060 duplicate column, 1061
     * duplicate key name, 1068 multiple primary key, 1091 cannot drop
     * (already dropped), 1826 duplicate foreign-key constraint name,
     * 1359 trigger already exists, 3822 duplicate CHECK constraint name.
     */
    private static function isAlreadyAppliedError(PDOException $e): bool
    {
        $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        return in_array($code, [1050, 1060, 1061, 1068, 1091, 1359, 1826, 3822], true);
    }

    /**
     * Split a migration file into statements with a real scanner:
     * semicolons and comment markers inside single/double-quoted
     * strings or backtick identifiers do not split or strip, ''
     * and \' escapes are honoured, -- and # line comments and
     * block comments are removed only outside strings, and
     * DELIMITER directives (triggers/procedures) are supported.
     * The previous regex stripper silently mangled strings that
     * contained "--" or "/*" and split on quoted semicolons in
     * double-quoted text.
     *
     * @return string[]
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $delimiter = ';';
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            // DELIMITER directive at the start of a line, only
            // between statements.
            if (trim($buffer) === ''
                && ($i === 0 || $sql[$i - 1] === "\n")
                && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/i', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $i += strlen($m[0]);
                continue;
            }
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            // Comments (outside strings; strings are consumed below
            // as whole units before their contents are examined).
            if (($ch === '-' && $next === '-'
                    && ($i + 2 >= $length || ctype_space($sql[$i + 2])))
                || $ch === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }

            // Quoted string / identifier: copy verbatim.
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buffer .= $ch;
                $i++;
                while ($i < $length) {
                    $c = $sql[$i];
                    $buffer .= $c;
                    $i++;
                    if ($c === '\\' && $quote !== '`' && $i < $length) {
                        $buffer .= $sql[$i];
                        $i++;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i < $length && $sql[$i] === $quote) {
                            // Doubled quote = escaped quote, stay inside.
                            $buffer .= $sql[$i];
                            $i++;
                            continue;
                        }
                        break;
                    }
                }
                continue;
            }

            if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
                $stmt = trim($buffer);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                $i += strlen($delimiter);
                continue;
            }

            $buffer .= $ch;
            $i++;
        }
        $stmt = trim($buffer);
        if ($stmt !== '') {
            $statements[] = $stmt;
        }
        return $statements;
    }

    /**
     * Split a multi-action ALTER TABLE into one statement per
     * action (top-level commas only). Returns the original
     * statement as a single-element list when it is not a
     * multi-action ALTER.
     *
     * @return string[]
     */
    public static function splitAlterActions(string $statement): array
    {
        if (!preg_match('/^\s*ALTER\s+TABLE\s+(`[^`]+`(?:\s*\.\s*`[^`]+`)?|[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)?)\s+(.+)$/is', $statement, $m)) {
            return [$statement];
        }
        $table = $m[1];
        $rest = $m[2];
        $actions = [];
        $buffer = '';
        $depth = 0;
        $length = strlen($rest);
        for ($i = 0; $i < $length; $i++) {
            $ch = $rest[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buffer .= $ch;
                $i++;
                while ($i < $length) {
                    $c = $rest[$i];
                    $buffer .= $c;
                    $i++;
                    if ($c === '\\' && $quote !== '`' && $i < $length) {
                        $buffer .= $rest[$i];
                        $i++;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i < $length && $rest[$i] === $quote) {
                            $buffer .= $rest[$i];
                            $i++;
                            continue;
                        }
                        break;
                    }
                }
                $i--; // outer loop advances past the closing quote
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === ',' && $depth === 0) {
                $actions[] = trim($buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $ch;
        }
        if (trim($buffer) !== '') {
            $actions[] = trim($buffer);
        }
        if (count($actions) <= 1) {
            return [$statement];
        }
        return array_map(
            static fn(string $action): string => "ALTER TABLE {$table} {$action}",
            $actions
        );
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

        // Applied migrations whose file was deleted/renamed, and
        // applied files edited after the fact (statement hashes no
        // longer match what ran). Both mean the recorded history
        // cannot be trusted as-is; surface them instead of silently
        // reporting "0 pending".
        $missingFiles = array_values(array_diff($appliedNames, $all));
        $drifted = [];
        $trackedStmt = $this->pdo->prepare(
            "SELECT statement_index, statement_hash
             FROM `schema_migration_statements` WHERE `migration` = ?"
        );
        foreach ($appliedNames as $name) {
            if (!in_array($name, $all, true)) {
                continue;
            }
            $trackedStmt->execute([$name]);
            $tracked = $trackedStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($tracked === []) {
                continue; // Baseline-recorded (fresh install): nothing ran here.
            }
            $sql = file_get_contents($this->migrationsDir . '/' . $name);
            if ($sql === false) {
                continue;
            }
            $statements = self::splitStatements($sql);
            foreach ($tracked as $row) {
                $index = (int)$row['statement_index'];
                if (!isset($statements[$index])
                    || !hash_equals((string)$row['statement_hash'], hash('sha256', $statements[$index]))) {
                    $drifted[] = $name;
                    break;
                }
            }
        }

        // Migration 017 deliberately skips its unique index when
        // duplicate mobiles exist, so "applied" does not prove the
        // index is there. Surface that silent skip in status until
        // an ADMIN merges duplicates and adds the index manually
        // (instructions in the 017 file header).
        $warnings = [];
        try {
            $indexStmt = $this->pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'customers'
                   AND INDEX_NAME = 'uq_customers_phone_canonical'"
            );
            $customersExist = (int)$this->pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers'"
            )->fetchColumn() > 0;
            if ($customersExist && (int)$indexStmt->fetchColumn() === 0) {
                $warnings[] = 'uq_customers_phone_canonical index is missing (migration 017 skipped it, '
                    . 'likely duplicate customer mobiles). Merge duplicates and add the index manually; '
                    . 'see migrations/017_customer_mobile_unique.sql header.';
            }
        } catch (\Throwable $ignored) {
            // Status must still answer if information_schema is odd.
        }

        return [
            'warnings' => $warnings,
            'total_files' => count($all),
            'applied_count' => count($applied),
            'pending_count' => count($pending),
            'applied' => $applied,
            'pending' => $pending,
            'missing_files' => $missingFiles,
            'drifted' => $drifted,
        ];
    }
}
