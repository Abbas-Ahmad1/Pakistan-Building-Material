<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

class Database
{
    private static ?PDO $instance = null;

    /**
     * Get singleton PDO connection instance
     */
    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $config = require __DIR__ . '/../config/database.php';
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['database'],
                $config['charset']
            );

            try {
                self::$instance = new PDO(
                    $dsn,
                    $config['username'],
                    $config['password'],
                    $config['options']
                );
                // DB-04: pin the connection collation to the schema's
                // utf8mb4_unicode_ci. config/database.php always
                // declared it, but nothing applied it: the DSN charset
                // alone leaves MariaDB connections on the server
                // default (utf8mb4_general_ci), so string literals and
                // parameters compared against unicode_ci columns hit
                // "Illegal mix of collations" -- previously spot-patched
                // with per-query COLLATE clauses. SET NAMES with an
                // explicit COLLATE makes connection, client and
                // results collations all match the columns. The pair
                // is hardcoded (config/database.php declares the same
                // values) so nothing from config/env is interpolated
                // into this statement.
                self::$instance->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
                // Batch 2 (item 40): pin the MySQL session timezone so
                // NOW()/CURRENT_TIMESTAMP match PHP dates (expense
                // "today", quotation valid_until/expiry, report days).
                // Batch 3: derive the offset from APP_TIMEZONE (the
                // same zone config/config.php applies to PHP, default
                // Asia/Karachi = +05:00) instead of hard-coding +05:00,
                // so the two can never drift apart if the zone changes.
                $appTimezone = getenv('APP_TIMEZONE') ?: 'Asia/Karachi';
                if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
                    $appTimezone = 'Asia/Karachi';
                }
                $offsetSeconds = (new \DateTimeZone($appTimezone))->getOffset(new \DateTimeImmutable('now'));
                $sign = $offsetSeconds < 0 ? '-' : '+';
                $offsetSeconds = abs($offsetSeconds);
                $offset = sprintf(
                    '%s%02d:%02d',
                    $sign,
                    intdiv($offsetSeconds, 3600),
                    intdiv($offsetSeconds % 3600, 60)
                );
                self::$instance->exec("SET time_zone = '{$offset}'");
            } catch (PDOException $e) {
                error_log('Database connection failed: ' . $e->getMessage());
                Response::json([
                    'success' => false,
                    'message' => 'Database connection failed. Please contact the administrator.',
                ], 500);
                exit;
            }
        }

        return self::$instance;
    }

    /**
     * Start a database transaction
     */
    public static function beginTransaction(): bool
    {
        $pdo = self::getConnection();
        if (!$pdo->inTransaction()) {
            return $pdo->beginTransaction();
        }
        return true;
    }

    /**
     * Commit active transaction
     */
    public static function commit(): bool
    {
        $pdo = self::getConnection();
        if ($pdo->inTransaction()) {
            return $pdo->commit();
        }
        return true;
    }

    /**
     * Rollback active transaction
     */
    public static function rollBack(): bool
    {
        $pdo = self::getConnection();
        if ($pdo->inTransaction()) {
            return $pdo->rollBack();
        }
        return true;
    }

    /**
     * Execute a statement with parameters
     */
    public static function execute(string $sql, array $params = []): bool
    {
        $stmt = self::getConnection()->prepare($sql);
        return $stmt->execute($params);
    }

    /**
     * Fetch all rows
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch single row
     */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Fetch single scalar value
     */
    public static function fetchValue(string $sql, array $params = []): mixed
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * Get last insert ID
     */
    public static function lastInsertId(): int
    {
        return (int)self::getConnection()->lastInsertId();
    }
}
