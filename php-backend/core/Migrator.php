<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

class Migrator
{
    /**
     * Audited one-time edits to already-applied migrations, as
     * migration file => [recorded statement hash => current
     * statement hash]. A database that recorded the old text is
     * treated as up to date for that statement (not drifted, not
     * replayed); any other change still fails the drift check.
     *
     * DB-03: migration 003's opening-batch INSERT gained a
     * NOT EXISTS guard so a crash-replay cannot double opening
     * stock layers. Databases that already ran the unguarded text
     * keep their (single, unless the crash actually happened)
     * opening batches; the guard only skips rows the old text
     * would have duplicated.
     */
    private const SUPERSEDED_STATEMENT_HASHES = [
        '003_dynamic_costing_and_price_history.sql' => [
            '186492ddf05dd7bc8c8e747988539bdb3e81da1cad9f7d2b371d7ffc0ecdff08'
                => '2a2348a97803fcd8ee6b479b8b4f8ebba739ee8e87c931ecaa9d8bd2da54a6b3',
        ],
    ];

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
            'schema_mismatches' => [],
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

        // DB-02: a clean run is not proof of shape either (a
        // wrong-shape pre-existing table is skipped, not fixed).
        // Verify after applying and surface mismatches in the run
        // output itself, not only in a later status call.
        if ($results['errors'] === []) {
            try {
                $verification = $this->verifySchemaShape($this->getAppliedMigrationNames());
                $results['schema_mismatches'] = $verification['mismatches'];
                if ($verification['mismatches'] !== []) {
                    $results['warnings'][] = 'Schema shape verification (DB-02) found '
                        . count($verification['mismatches']) . ' mismatch(es) after '
                        . 'migrating (see schema_mismatches). Nothing was changed '
                        . 'automatically; back up first, then fix the named '
                        . 'table/column manually.';
                }
            } catch (\Throwable $e) {
                $results['warnings'][] = 'Schema shape verification (DB-02) could '
                    . 'not run: ' . $e->getMessage();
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
                if (!hash_equals($tracked[$index], $hash)
                    && !self::isSupersededStatement($migrationFile, $tracked[$index], $hash)) {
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
                && !preg_match('/\bNOT\s+EXISTS\s*\(/i', $statement)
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
     * Errors that mean "this DDL statement's effect is already in
     * place", on MySQL AND MariaDB (DB-08; production is MariaDB):
     * 1050 table exists, 1060 duplicate column, 1061 duplicate key
     * name, 1068 multiple primary key, 1091 cannot drop (already
     * dropped), 1359 trigger already exists, 1826 duplicate
     * constraint name (MySQL: foreign key; MariaDB:
     * ER_DUP_CONSTRAINT_NAME, incl. duplicate CHECK name), 3822
     * duplicate CHECK constraint name (MySQL 8 only; MariaDB uses
     * 1826 for that).
     *
     * MariaDB reports a duplicate FOREIGN KEY constraint name
     * differently: 1005 "Can't create table ... (errno: 121
     * \"Duplicate key on write or update\")" on 10.6-11.8 (MySQL
     * 5.7 used 1022 for the same). 1005/1022 also cover real
     * create-table failures, so they count as already-applied ONLY
     * when the message carries the duplicate-key marker; any other
     * 1005 (errno 150 FK mismatch, missing referenced table, ...)
     * still halts the migration.
     */
    private static function isAlreadyAppliedError(PDOException $e): bool
    {
        $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        if (in_array($code, [1050, 1060, 1061, 1068, 1091, 1359, 1826, 3822], true)) {
            return true;
        }
        if ($code === 1005 || $code === 1022) {
            $message = $e->getMessage();
            return str_contains($message, 'errno: 121')
                || str_contains($message, 'Duplicate key on write or update')
                || str_contains($message, "Can't write; duplicate key in table");
        }
        return false;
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
        // Normalize line endings so statement hashes are identical on
        // Windows (CRLF checkout) and Linux (LF) copies of the repo.
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);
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

    /** Whether a recorded statement hash is an audited superseded edit. */
    private static function isSupersededStatement(
        string $migrationFile,
        string $recordedHash,
        string $currentHash
    ): bool {
        $map = self::SUPERSEDED_STATEMENT_HASHES[$migrationFile] ?? [];
        return isset($map[$recordedHash])
            && hash_equals($map[$recordedHash], $currentHash);
    }

    /**
     * DB-02: verify the actual schema shape against what the
     * applied migrations (plus the fresh-install schema) say it
     * must be, using information_schema.
     *
     * Why: CREATE TABLE IF NOT EXISTS and already-applied DDL
     * skipping mean a pre-existing WRONG-SHAPE table (the demo
     * hawala/paint iteration hit exactly this) is silently accepted
     * and the migration recorded as applied; the failure then
     * surfaces later as missing-column errors in unrelated screens.
     * "Applied" must not be the only evidence. This pass reports
     * every missing table/column and every column whose type is
     * narrower/different than expected, naming the migration that
     * introduced it. It NEVER changes anything: no auto-drop, no
     * auto-alter -- fixing a wrong-shape table is a manual,
     * backup-first decision for the operator.
     *
     * Expectations are derived, not hand-listed, so they cannot go
     * stale: baseline tables/columns come from database.sql, and
     * each applied migration's CREATE TABLE / ADD COLUMN / MODIFY
     * COLUMN effects are replayed over them in file order. A column
     * introduced by a still-pending migration is not expected yet,
     * and a baseline column whose type a pending migration would
     * change is checked for existence only (its pre-migration type
     * is not recorded anywhere to compare against).
     *
     * L-14: indexes and foreign keys are checked the same
     * read-only way (presence by name only, from
     * information_schema.STATISTICS / TABLE_CONSTRAINTS). A
     * skipped ADD INDEX / ADD FOREIGN KEY (already-applied
     * error swallowed, conditional dynamic DDL) otherwise left
     * "applied" claiming a constraint the database does not
     * enforce. Extra indexes/FKs are never flagged, and nothing
     * is created or dropped here. Conditionally-added indexes
     * whose DDL lives in a string literal (017/033/035, skipped
     * on duplicate data by design) are deliberately NOT
     * expected; 017 keeps its dedicated status warning.
     *
     * @param string[] $appliedNames
     * @return array{ok: bool, mismatches: string[], tables_checked: int, columns_checked: int, indexes_checked: int, foreign_keys_checked: int}
     */
    public function verifySchemaShape(array $appliedNames): array
    {
        $expected = $this->expectedSchema($appliedNames);

        $actual = [];
        $stmt = $this->pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE,
                    CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $actual[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']] = $row;
        }

        $mismatches = [];
        $tablesChecked = 0;
        $columnsChecked = 0;
        foreach ($expected as $table => $columns) {
            if ($columns === []) {
                continue;
            }
            $tablesChecked++;
            if (!isset($actual[$table])) {
                $first = reset($columns);
                $mismatches[] = "table `{$table}` is missing (expected from {$first['source']})";
                continue;
            }
            foreach ($columns as $column => $expectation) {
                $columnsChecked++;
                if (!isset($actual[$table][$column])) {
                    $type = $expectation['type'] ?? 'column';
                    $mismatches[] = "`{$table}`.`{$column}` is missing "
                        . "(expected {$type} from {$expectation['source']})";
                } elseif ($expectation['type'] !== null
                    && !self::columnTypeMatches($expectation['type'], $actual[$table][$column])) {
                    $mismatches[] = "`{$table}`.`{$column}` is "
                        . strtolower((string)$actual[$table][$column]['COLUMN_TYPE'])
                        . ", expected {$expectation['type']} (from {$expectation['source']})";
                }
            }
        }

        // L-14: index / foreign-key presence (read-only).
        [$expectedIndexes, $expectedForeignKeys] = $this->expectedIndexesAndForeignKeys($appliedNames);
        $actualIndexes = [];
        $stmt = $this->pdo->query(
            "SELECT DISTINCT TABLE_NAME, INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $actualIndexes[(string)$row['TABLE_NAME']][(string)$row['INDEX_NAME']] = true;
        }
        $actualForeignKeys = [];
        $stmt = $this->pdo->query(
            "SELECT TABLE_NAME, CONSTRAINT_NAME
             FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $actualForeignKeys[(string)$row['TABLE_NAME']][(string)$row['CONSTRAINT_NAME']] = true;
        }
        $indexesChecked = 0;
        foreach ($expectedIndexes as $table => $indexes) {
            if (!isset($actual[$table])) {
                continue; // Missing table already reported above.
            }
            foreach ($indexes as $index => $source) {
                $indexesChecked++;
                if (!isset($actualIndexes[$table][$index])) {
                    $mismatches[] = "index `{$index}` on `{$table}` is missing "
                        . "(expected from {$source})";
                }
            }
        }
        $foreignKeysChecked = 0;
        foreach ($expectedForeignKeys as $table => $foreignKeys) {
            if (!isset($actual[$table])) {
                continue;
            }
            foreach ($foreignKeys as $constraint => $source) {
                $foreignKeysChecked++;
                if (!isset($actualForeignKeys[$table][$constraint])) {
                    $mismatches[] = "foreign key `{$constraint}` on `{$table}` is missing "
                        . "(expected from {$source})";
                }
            }
        }

        if (count($mismatches) > 100) {
            $extra = count($mismatches) - 100;
            $mismatches = array_slice($mismatches, 0, 100);
            $mismatches[] = "... and {$extra} more schema mismatch(es) not listed";
        }

        return [
            'ok' => $mismatches === [],
            'mismatches' => $mismatches,
            'tables_checked' => $tablesChecked,
            'columns_checked' => $columnsChecked,
            'indexes_checked' => $indexesChecked,
            'foreign_keys_checked' => $foreignKeysChecked,
        ];
    }

    /**
     * Expected table => column => {type, source} for the applied
     * migration set. Type is null for existence-only checks.
     *
     * @param string[] $appliedNames
     */
    private function expectedSchema(array $appliedNames): array
    {
        $appliedSet = array_fill_keys($appliedNames, true);
        $allFiles = $this->getAllMigrationFiles();

        $effectsByFile = [];
        $introducedBy = [];
        $touchedByMigration = [];
        foreach ($allFiles as $file) {
            $sql = file_get_contents($this->migrationsDir . '/' . $file);
            $effects = $sql === false ? [] : self::migrationColumnEffects($sql);
            $effectsByFile[$file] = $effects;
            foreach ($effects as [$table, $column, $type]) {
                $key = $table . "\0" . $column;
                if (!isset($introducedBy[$key])) {
                    $introducedBy[$key] = $file;
                }
                $touchedByMigration[$key] = true;
            }
        }

        $expected = [];
        $freshSchema = dirname($this->migrationsDir) . '/database.sql';
        if (is_file($freshSchema)) {
            $sql = file_get_contents($freshSchema);
            if ($sql !== false) {
                foreach (self::splitStatements($sql) as $statement) {
                    $created = self::parseCreateTable($statement);
                    if ($created === null) {
                        continue;
                    }
                    [$table, $columns] = $created;
                    foreach ($columns as $column => $type) {
                        $key = $table . "\0" . $column;
                        // Introduced by a pending migration: not
                        // expected on this database yet.
                        if (isset($introducedBy[$key])
                            && !isset($appliedSet[$introducedBy[$key]])) {
                            continue;
                        }
                        $expected[$table][$column] = [
                            // A migration changes this column's type;
                            // the applied-migration replay below sets
                            // the expectation for the applied set, and
                            // until one applies only existence is known.
                            'type' => isset($touchedByMigration[$key]) ? null : $type,
                            'source' => 'database.sql (fresh-install schema)',
                        ];
                    }
                }
            }
        }

        foreach ($allFiles as $file) {
            if (!isset($appliedSet[$file])) {
                continue;
            }
            foreach ($effectsByFile[$file] as [$table, $column, $type]) {
                if ($type === null) {
                    unset($expected[$table][$column]);
                } else {
                    $expected[$table][$column] = ['type' => $type, 'source' => $file];
                }
            }
        }

        return $expected;
    }

    /**
     * L-14: expected index and foreign-key names per table for
     * the applied migration set, derived exactly like
     * expectedSchema(): baseline from database.sql (skipping
     * anything first introduced by a still-pending migration),
     * then applied migrations' CREATE TABLE / ALTER ADD/DROP
     * INDEX and FOREIGN KEY effects replayed in file order.
     * Presence by name only; column lists and referential
     * actions are not compared (a same-named index over wrong
     * columns still passes -- narrower than columns, but it
     * catches the skipped-DDL case without false alarms).
     *
     * @param string[] $appliedNames
     * @return array{0: array<string, array<string, string>>, 1: array<string, array<string, string>>}
     *         [table => index => source, table => constraint => source]
     */
    private function expectedIndexesAndForeignKeys(array $appliedNames): array
    {
        $appliedSet = array_fill_keys($appliedNames, true);
        $allFiles = $this->getAllMigrationFiles();

        $effectsByFile = [];
        $introducedBy = [];
        foreach ($allFiles as $file) {
            $sql = file_get_contents($this->migrationsDir . '/' . $file);
            $effects = $sql === false ? [] : self::migrationIndexFkEffects($sql);
            $effectsByFile[$file] = $effects;
            foreach ($effects as [$kind, $table, $name, $isAdd]) {
                if (!$isAdd) {
                    continue;
                }
                $key = $kind . "\0" . $table . "\0" . $name;
                if (!isset($introducedBy[$key])) {
                    $introducedBy[$key] = $file;
                }
            }
        }

        $indexes = [];
        $foreignKeys = [];
        $freshSchema = dirname($this->migrationsDir) . '/database.sql';
        if (is_file($freshSchema)) {
            $sql = file_get_contents($freshSchema);
            if ($sql !== false) {
                foreach (self::splitStatements($sql) as $statement) {
                    $created = self::parseCreateTableIndexes($statement);
                    if ($created === null) {
                        continue;
                    }
                    [$table, $tableIndexes, $tableForeignKeys] = $created;
                    foreach ($tableIndexes as $name) {
                        $key = "index\0" . $table . "\0" . $name;
                        if (isset($introducedBy[$key])
                            && !isset($appliedSet[$introducedBy[$key]])) {
                            continue; // Introduced by a pending migration.
                        }
                        $indexes[$table][$name] = 'database.sql (fresh-install schema)';
                    }
                    foreach ($tableForeignKeys as $name) {
                        $key = "fk\0" . $table . "\0" . $name;
                        if (isset($introducedBy[$key])
                            && !isset($appliedSet[$introducedBy[$key]])) {
                            continue;
                        }
                        $foreignKeys[$table][$name] = 'database.sql (fresh-install schema)';
                    }
                }
            }
        }

        foreach ($allFiles as $file) {
            if (!isset($appliedSet[$file])) {
                continue;
            }
            foreach ($effectsByFile[$file] as [$kind, $table, $name, $isAdd]) {
                if ($kind === 'index') {
                    if ($isAdd) {
                        $indexes[$table][$name] = $file;
                    } else {
                        unset($indexes[$table][$name]);
                    }
                } elseif ($isAdd) {
                    $foreignKeys[$table][$name] = $file;
                } else {
                    unset($foreignKeys[$table][$name]);
                }
            }
        }

        return [$indexes, $foreignKeys];
    }

    /**
     * Index/FK effects of one migration file, in statement
     * order: list of [kind ('index'|'fk'), table, name, isAdd]
     * from CREATE TABLE definitions, CREATE [UNIQUE] INDEX, and
     * ALTER ADD/DROP INDEX/KEY/PRIMARY KEY/FOREIGN KEY actions.
     * Unnamed foreign keys are skipped (the server invents the
     * constraint name); an unnamed index takes its first
     * column's name, as MySQL/MariaDB name it. DDL inside string
     * literals (conditional dynamic SQL in 017/033/035, skipped
     * on duplicate data by design) is ignored so a deliberate
     * skip is not reported as drift.
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: bool}>
     */
    private static function migrationIndexFkEffects(string $sql): array
    {
        $effects = [];
        foreach (self::splitStatements($sql) as $statement) {
            $created = self::parseCreateTableIndexes($statement);
            if ($created !== null) {
                [$table, $tableIndexes, $tableForeignKeys] = $created;
                foreach ($tableIndexes as $name) {
                    $effects[] = ['index', $table, $name, true];
                }
                foreach ($tableForeignKeys as $name) {
                    $effects[] = ['fk', $table, $name, true];
                }
                continue;
            }
            $bare = self::stripStringLiterals($statement);
            if (preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?([A-Za-z0-9_]+)`?\s+ON\s+`([^`]+)`/i', $bare, $m)) {
                $effects[] = ['index', $m[2], $m[1], true];
                continue;
            }
            if (!preg_match('/^\s*ALTER\s+TABLE\s+`([^`]+)`/i', $bare, $m)) {
                continue;
            }
            $table = $m[1];
            foreach (self::splitAlterActions($bare) as $actionSql) {
                $action = trim((string)preg_replace(
                    '/^\s*ALTER\s+TABLE\s+`[^`]+`\s+/i',
                    '',
                    $actionSql
                ));
                if (preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)(?:\s+IF\s+NOT\s+EXISTS)?\s*(?:`([A-Za-z0-9_]+)`|([A-Za-z0-9_]+))?\s*\(\s*`?([A-Za-z0-9_]+)`?/i', $action, $am)) {
                    $name = ($am[1] ?? '') !== '' ? $am[1]
                        : ((($am[2] ?? '') !== '' && strtoupper($am[2]) !== 'IF') ? $am[2] : $am[3]);
                    $effects[] = ['index', $table, $name, true];
                } elseif (preg_match('/^ADD\s+PRIMARY\s+KEY\b/i', $action)) {
                    $effects[] = ['index', $table, 'PRIMARY', true];
                } elseif (preg_match('/^ADD\s+CONSTRAINT\s+`?([A-Za-z0-9_]+)`?\s+FOREIGN\s+KEY\b/i', $action, $am)) {
                    $effects[] = ['fk', $table, $am[1], true];
                } elseif (preg_match('/^DROP\s+(?:INDEX|KEY)\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $action, $am)) {
                    $effects[] = ['index', $table, $am[1], false];
                } elseif (preg_match('/^DROP\s+PRIMARY\s+KEY\b/i', $action)) {
                    $effects[] = ['index', $table, 'PRIMARY', false];
                } elseif (preg_match('/^DROP\s+(?:FOREIGN\s+KEY|CONSTRAINT)\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $action, $am)) {
                    $effects[] = ['fk', $table, $am[1], false];
                } elseif (preg_match('/^RENAME\s+(?:INDEX|KEY)\s+`?([A-Za-z0-9_]+)`?\s+TO\s+`?([A-Za-z0-9_]+)`?/i', $action, $am)) {
                    $effects[] = ['index', $table, $am[1], false];
                    $effects[] = ['index', $table, $am[2], true];
                }
            }
        }
        return $effects;
    }

    /**
     * Parse a CREATE TABLE statement into
     * [table, index names, foreign-key constraint names], or
     * null when the statement is not one. Only named indexes
     * (plus PRIMARY KEY and unnamed indexes, named after their
     * first column) and named FK constraints count; inline
     * column UNIQUE/PRIMARY KEY and CHECK constraints are not
     * index/FK shape here.
     *
     * @return ?array{0: string, 1: string[], 2: string[]}
     */
    private static function parseCreateTableIndexes(string $statement): ?array
    {
        $body = self::createTableBody($statement);
        if ($body === null) {
            return null;
        }
        [$table, $bodyText] = $body;
        $indexes = [];
        $foreignKeys = [];
        foreach (self::splitTopLevel($bodyText) as $definition) {
            $definition = trim($definition);
            if (preg_match('/^(?:UNIQUE\s+)?(?:INDEX|KEY)\s+(?:`([A-Za-z0-9_]+)`|([A-Za-z0-9_]+))?\s*\(\s*`?([A-Za-z0-9_]+)`?/i', $definition, $dm)) {
                $indexes[] = ($dm[1] ?? '') !== '' ? $dm[1]
                    : ((($dm[2] ?? '') !== '') ? $dm[2] : $dm[3]);
            } elseif (preg_match('/^PRIMARY\s+KEY\b/i', $definition)) {
                $indexes[] = 'PRIMARY';
            } elseif (preg_match('/^CONSTRAINT\s+`?([A-Za-z0-9_]+)`?\s+FOREIGN\s+KEY\b/i', $definition, $dm)) {
                $foreignKeys[] = $dm[1];
            }
        }
        return [$table, $indexes, $foreignKeys];
    }

    /**
     * [table, column-list body] of a CREATE TABLE statement, or
     * null. Shared by the column and index/FK parsers.
     *
     * @return ?array{0: string, 1: string}
     */
    private static function createTableBody(string $statement): ?array
    {
        if (!preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([^`]+)`\s*\(/i', $statement, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $table = $m[1][0];
        $start = $m[0][1] + strlen($m[0][0]) - 1; // offset of '('
        $depth = 0;
        $length = strlen($statement);
        $end = null;
        for ($i = $start; $i < $length; $i++) {
            $ch = $statement[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    $c = $statement[$i];
                    $i++;
                    if ($c === '\\' && $quote !== '`' && $i < $length) {
                        $i++;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i < $length && $statement[$i] === $quote) {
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
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            return null;
        }
        return [$table, substr($statement, $start + 1, $end - $start - 1)];
    }

    /** Blank out single/double-quoted string literals (quotes kept). */
    private static function stripStringLiterals(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            if ($ch !== "'" && $ch !== '"') {
                $out .= $ch;
                continue;
            }
            $out .= $ch;
            $i++;
            while ($i < $length) {
                $c = $sql[$i];
                $i++;
                if ($c === '\\' && $i < $length) {
                    $i++;
                    continue;
                }
                if ($c === $ch) {
                    if ($i < $length && $sql[$i] === $ch) {
                        $i++;
                        continue;
                    }
                    break;
                }
            }
            $out .= $ch;
            $i--; // outer loop advances past the closing quote
        }
        return $out;
    }

    /**
     * Column effects of one migration file, in statement order:
     * list of [table, column, normalized type|null-for-drop] from
     * CREATE TABLE column lists and ALTER ADD/MODIFY/CHANGE/DROP
     * COLUMN actions. Index/constraint/foreign-key actions are not
     * column shape and are ignored here (migration 017's skipped
     * index has its own status warning).
     *
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    private static function migrationColumnEffects(string $sql): array
    {
        $effects = [];
        foreach (self::splitStatements($sql) as $statement) {
            $created = self::parseCreateTable($statement);
            if ($created !== null) {
                [$table, $columns] = $created;
                foreach ($columns as $column => $type) {
                    $effects[] = [$table, $column, $type];
                }
                continue;
            }
            if (!preg_match('/^\s*ALTER\s+TABLE\s+`([^`]+)`/i', $statement, $m)) {
                continue;
            }
            $table = $m[1];
            foreach (self::splitAlterActions($statement) as $actionSql) {
                $action = trim((string)preg_replace(
                    '/^\s*ALTER\s+TABLE\s+`[^`]+`\s+/i',
                    '',
                    $actionSql
                ));
                if (preg_match('/^(?:ADD|MODIFY)(?:\s+COLUMN)?\s+(?:IF\s+NOT\s+EXISTS\s+)?`([^`]+)`\s+(.+)$/is', $action, $am)) {
                    $type = self::parseColumnType($am[2]);
                    if ($type !== null) {
                        $effects[] = [$table, $am[1], $type];
                    }
                } elseif (preg_match('/^CHANGE(?:\s+COLUMN)?\s+`([^`]+)`\s+`([^`]+)`\s+(.+)$/is', $action, $am)) {
                    $effects[] = [$table, $am[1], null];
                    $type = self::parseColumnType($am[3]);
                    if ($type !== null) {
                        $effects[] = [$table, $am[2], $type];
                    }
                } elseif (preg_match('/^DROP(?:\s+COLUMN)?\s+(?:IF\s+EXISTS\s+)?`([^`]+)`/i', $action, $am)) {
                    $effects[] = [$table, $am[1], null];
                }
            }
        }
        return $effects;
    }

    /**
     * Parse a CREATE TABLE statement into [table, column => type],
     * or null when the statement is not one. Only backticked
     * column definitions count; INDEX/CONSTRAINT/CHECK lines are
     * skipped. The column list is split on top-level commas only,
     * so ENUM values, DECIMAL(12,2) and generated-column
     * expressions containing commas stay in one definition.
     *
     * @return ?array{0: string, 1: array<string, string>}
     */
    private static function parseCreateTable(string $statement): ?array
    {
        $body = self::createTableBody($statement);
        if ($body === null) {
            return null;
        }
        [$table, $bodyText] = $body;
        $columns = [];
        foreach (self::splitTopLevel($bodyText) as $definition) {
            if (preg_match('/^\s*`([^`]+)`\s+(.+)$/s', $definition, $dm)) {
                $type = self::parseColumnType($dm[2]);
                if ($type !== null) {
                    $columns[$dm[1]] = $type;
                }
            }
        }
        return [$table, $columns];
    }

    /** Split on top-level commas (quotes and parentheses honoured). */
    private static function splitTopLevel(string $text): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buffer .= $ch;
                $i++;
                while ($i < $length) {
                    $c = $text[$i];
                    $buffer .= $c;
                    $i++;
                    if ($c === '\\' && $quote !== '`' && $i < $length) {
                        $buffer .= $text[$i];
                        $i++;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i < $length && $text[$i] === $quote) {
                            $buffer .= $text[$i];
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
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $ch;
        }
        if (trim($buffer) !== '') {
            $parts[] = $buffer;
        }
        return $parts;
    }

    /**
     * Normalized column type from the text after a column name,
     * e.g. "VARCHAR(255) DEFAULT NULL" => "varchar(255)",
     * "ENUM('A', 'B') NOT NULL" => "enum('a','b')",
     * "INT AUTO_INCREMENT" => "int". Null when no type is present.
     */
    private static function parseColumnType(string $rest): ?string
    {
        if (!preg_match('/^\s*([A-Za-z]+(?:\s+[A-Za-z]+)?)\s*(\((?:[^()]|\([^()]*\))*\))?/', $rest, $m)) {
            return null;
        }
        $base = strtolower((string)preg_replace('/\s+/', ' ', trim($m[1])));
        if (!in_array($base, ['double precision', 'character varying'], true)) {
            $base = explode(' ', $base)[0];
        }
        $params = isset($m[2]) ? strtolower(trim($m[2])) : '';
        if ($params !== '') {
            $params = (string)preg_replace('/\s*,\s*/', ',', $params);
            $params = (string)preg_replace('/\(\s+/', '(', $params);
            $params = (string)preg_replace('/\s+\)/', ')', $params);
        }
        return $base . $params;
    }

    /**
     * Whether an information_schema.COLUMNS row satisfies an
     * expected normalized type. Wider-than-expected string/decimal
     * columns pass (they hold everything the code writes);
     * narrower, different-family, and different ENUM/SET value
     * lists fail. Integer display widths (int(11) vs int,
     * tinyint(1) vs tinyint) are ignored: MySQL and MariaDB report
     * them differently for the same storage.
     */
    private static function columnTypeMatches(string $expected, array $actualRow): bool
    {
        if (!preg_match('/^([a-z ]+?)(?:\((.*)\))?$/', $expected, $m)) {
            return true;
        }
        $aliases = [
            'integer' => 'int',
            'numeric' => 'decimal',
            'bool' => 'tinyint',
            'boolean' => 'tinyint',
            'double precision' => 'double',
            'character varying' => 'varchar',
        ];
        $expectedBase = $aliases[$m[1]] ?? $m[1];
        $actualBase = strtolower((string)($actualRow['DATA_TYPE'] ?? ''));
        $actualBase = $aliases[$actualBase] ?? $actualBase;
        if ($expectedBase !== $actualBase) {
            return false;
        }
        $params = $m[2] ?? '';
        if (in_array($expectedBase, ['varchar', 'char', 'binary', 'varbinary'], true)
            && $params !== '') {
            $actualLength = $actualRow['CHARACTER_MAXIMUM_LENGTH'] ?? null;
            return $actualLength === null || (int)$actualLength >= (int)$params;
        }
        if ($expectedBase === 'decimal' && $params !== '') {
            $parts = array_map('intval', explode(',', $params));
            $precision = $actualRow['NUMERIC_PRECISION'] ?? null;
            $scale = $actualRow['NUMERIC_SCALE'] ?? null;
            if ($precision !== null && (int)$precision < ($parts[0] ?? 0)) {
                return false;
            }
            return $scale === null || (int)$scale === ($parts[1] ?? 0);
        }
        if (in_array($expectedBase, ['enum', 'set'], true)) {
            $actualType = strtolower((string)preg_replace(
                '/\s*,\s*/',
                ',',
                trim((string)($actualRow['COLUMN_TYPE'] ?? ''))
            ));
            return $actualType === $expected;
        }
        return true;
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
                if (!isset($statements[$index])) {
                    $drifted[] = $name;
                    break;
                }
                $currentHash = hash('sha256', $statements[$index]);
                if (!hash_equals((string)$row['statement_hash'], $currentHash)
                    && !self::isSupersededStatement($name, (string)$row['statement_hash'], $currentHash)) {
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

        // DB-02: "applied" is not proof of shape (IF NOT EXISTS +
        // already-applied skipping accept a wrong-shape table).
        // Verify tables/columns/types against information_schema
        // and report mismatches by name; never auto-drop or
        // auto-alter anything here.
        $schemaMismatches = [];
        $schemaTablesChecked = 0;
        $schemaColumnsChecked = 0;
        $schemaIndexesChecked = 0;
        $schemaForeignKeysChecked = 0;
        try {
            $verification = $this->verifySchemaShape($appliedNames);
            $schemaMismatches = $verification['mismatches'];
            $schemaTablesChecked = $verification['tables_checked'];
            $schemaColumnsChecked = $verification['columns_checked'];
            $schemaIndexesChecked = $verification['indexes_checked'];
            $schemaForeignKeysChecked = $verification['foreign_keys_checked'];
            if ($schemaMismatches !== []) {
                $warnings[] = 'Schema shape verification (DB-02) found '
                    . count($schemaMismatches) . ' mismatch(es): applied migrations '
                    . 'do not match the actual tables/columns (see schema_mismatches). '
                    . 'Nothing was changed automatically; back up first, then fix the '
                    . 'named table/column manually.';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Schema shape verification (DB-02) could not run: '
                . $e->getMessage();
        }

        // SEC-03: production without a CNIC encryption key stores
        // hawala CNICs in plaintext. Warn here (ADMIN-only status /
        // CLI), never on the public setup-status/health endpoints.
        $cnicWarning = CnicCrypto::configurationWarning();
        if ($cnicWarning !== null) {
            $warnings[] = $cnicWarning;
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
            'schema_ok' => $schemaMismatches === [],
            'schema_mismatches' => $schemaMismatches,
            'schema_tables_checked' => $schemaTablesChecked,
            'schema_columns_checked' => $schemaColumnsChecked,
            'schema_indexes_checked' => $schemaIndexesChecked,
            'schema_foreign_keys_checked' => $schemaForeignKeysChecked,
        ];
    }
}
