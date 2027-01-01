<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small fixed-window request throttle (SEC-10).
 *
 * Counters are DB-backed in `rate_limit_buckets` (migration 034) so
 * they are shared across PHP workers and cannot be reset or read by
 * another tenant of a shared system temp directory. Before that
 * migration has run (or if the database is unreachable) the fallback
 * is a private directory inside php-backend/ (never the shared temp
 * dir, never web-reachable: php-backend/.htaccess denies everything
 * except index.php and uploads).
 *
 * Failure policy: auth-sensitive buckets (login, setup-status) fail
 * CLOSED when no counter store works at all -- unlimited password
 * guessing is worse than a visible 429 that forces the deployment
 * to be fixed, and the DB-backed login lockouts already fail closed
 * the same way. The general authenticated-volume bucket still fails
 * open (with an error_log entry) so a broken counter store cannot
 * take the whole POS down for signed-in staff.
 */
class RateLimiter
{
    /**
     * B-14: hard ceiling for any configured limit. The largest
     * legitimate bucket is the per-IP authenticated volume
     * (default 3000/min); an env typo like 999999999 used to
     * effectively disable throttling, and hit counts grew
     * without bound past the limit. Limits clamp to this
     * ceiling and stored counts cap at limit + 1 (enough to
     * know the bucket is exhausted).
     */
    public const MAX_LIMIT = 10000;

    private static function clampLimit(int $limit): int
    {
        return $limit <= 0 ? 0 : min($limit, self::MAX_LIMIT);
    }

    /**
     * Record one hit for $key; true when within $limit hits per
     * $windowSeconds, false when the bucket is exhausted (or, for
     * $failClosed buckets, when no counter store is available).
     */
    public static function hit(string $key, int $limit, int $windowSeconds = 60, bool $failClosed = false): bool
    {
        $limit = self::clampLimit($limit);
        if ($limit <= 0) {
            return true; // Explicitly disabled via configuration.
        }
        $dbResult = self::hitDatabase($key, $limit, $windowSeconds);
        if ($dbResult !== null) {
            return $dbResult;
        }
        $fileResult = self::hitPrivateFile($key, $limit, $windowSeconds);
        if ($fileResult !== null) {
            return $fileResult;
        }
        error_log('RateLimiter: no counter store available; '
            . ($failClosed ? 'failing closed.' : 'failing open.'));
        return !$failClosed;
    }

    /**
     * Current hit count for $key in its live window, WITHOUT
     * recording a hit. For failure-only throttles (e.g. wrong PIN):
     * peek() before the check, hit() only when the attempt fails,
     * so successes never consume the budget and cannot lock a
     * legitimate user out.
     *
     * Fail-closed like hit(..., true): when no counter store is
     * available at all this returns PHP_INT_MAX, so any
     * `peek(...) >= $limit` gate blocks instead of waving
     * unlimited guesses through. An expired window counts as 0,
     * mirroring the reset rule in hitDatabase()/hitPrivateFile().
     */
    public static function peek(string $key, int $windowSeconds = 60): int
    {
        $dbCount = self::peekDatabase($key, $windowSeconds);
        if ($dbCount !== null) {
            return $dbCount;
        }
        $fileCount = self::peekPrivateFile($key, $windowSeconds);
        if ($fileCount !== null) {
            return $fileCount;
        }
        error_log('RateLimiter: no counter store available; peek failing closed.');
        return PHP_INT_MAX;
    }

    /**
     * Give back one hit recorded by hit() for $key (B-01/B-05
     * reserve-then-verify): a failure-only throttle hits the
     * bucket BEFORE checking the secret -- atomically, so a
     * parallel burst cannot all pass a peek() and guess at once --
     * and releases it when the secret turns out correct, so
     * successes never consume the failure budget. Best-effort:
     * an expired window is left alone (the next hit resets it),
     * the count never goes below zero, and a missing bucket is
     * a no-op. Never throws.
     */
    public static function release(string $key, int $windowSeconds = 60): void
    {
        if (self::releaseDatabase($key, $windowSeconds)) {
            return;
        }
        self::releasePrivateFile($key, $windowSeconds);
    }

    /** True when a live DB bucket was decremented. */
    private static function releaseDatabase(string $key, int $windowSeconds): bool
    {
        try {
            $pdo = Database::getConnection();
            $bucket = hash('sha256', $key);
            // Existence first: rowCount() is 0 when the count is
            // already 0 or the window expired, and that must not
            // fall through to decrementing a stale file bucket.
            $check = $pdo->prepare(
                "SELECT COUNT(*) FROM rate_limit_buckets WHERE bucket_key = ?"
            );
            $check->execute([$bucket]);
            if ((int)$check->fetchColumn() === 0) {
                return false;
            }
            $pdo->prepare(
                "UPDATE rate_limit_buckets
                 SET hit_count = GREATEST(hit_count - 1, 0)
                 WHERE bucket_key = ? AND window_start > ?"
            )->execute([$bucket, time() - $windowSeconds]);
            return true;
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), 'rate_limit_buckets')) {
                error_log('RateLimiter release unavailable: ' . $e->getMessage());
            }
            return false;
        }
    }

    private static function releasePrivateFile(string $key, int $windowSeconds): void
    {
        $file = dirname(__DIR__) . '/storage/rate_limits/' . hash('sha256', $key) . '.json';
        if (!is_file($file)) {
            return;
        }
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($handle);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($state)) {
                $start = (int)($state['start'] ?? 0);
                if ($start > 0 && time() - $start < $windowSeconds) {
                    $count = max(0, (int)($state['count'] ?? 0) - 1);
                    rewind($handle);
                    ftruncate($handle, 0);
                    fwrite($handle, (string)json_encode(['start' => $start, 'count' => $count]));
                    fflush($handle);
                }
            }
            flock($handle, LOCK_UN);
        } catch (\Throwable $e) {
            error_log('RateLimiter file release error: ' . $e->getMessage());
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read-only DB bucket lookup. Returns null when the
     * table/database is unavailable so the caller can fall back;
     * never throws, never writes.
     */
    private static function peekDatabase(string $key, int $windowSeconds): ?int
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                "SELECT window_start, hit_count FROM rate_limit_buckets WHERE bucket_key = ? LIMIT 1"
            );
            $stmt->execute([hash('sha256', $key)]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return 0;
            }
            // Same expiry rule as the hitDatabase() upsert: a window
            // that started at or before now - window is stale.
            if ((int)$row['window_start'] <= time() - $windowSeconds) {
                return 0;
            }
            return max(0, (int)$row['hit_count']);
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), 'rate_limit_buckets')) {
                error_log('RateLimiter database counter unavailable: ' . $e->getMessage());
            }
            return null;
        }
    }

    /**
     * Read-only private-file bucket lookup. Returns null when the
     * store is unavailable; a missing bucket file is a live store
     * with zero hits, not an unavailable one.
     */
    private static function peekPrivateFile(string $key, int $windowSeconds): ?int
    {
        $dir = dirname(__DIR__) . '/storage/rate_limits';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $file = $dir . '/' . hash('sha256', $key) . '.json';
        if (!is_file($file)) {
            // Zero hits only if hit() could actually create the
            // bucket here; an unwritable store is unavailable and
            // must fail closed, not report a permanent 0.
            return is_writable($dir) ? 0 : null;
        }
        if (!is_writable($file)) {
            return null;
        }
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return null;
        }
        try {
            // Shared lock: waits out a concurrent hit() writer
            // (LOCK_EX) so we never read a half-written state.
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            $raw = stream_get_contents($handle);
            flock($handle, LOCK_UN);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($state)) {
                // Corrupt/empty file: hitPrivateFile() would reset
                // it on the next hit, so the live count is 0.
                return 0;
            }
            $start = (int)($state['start'] ?? 0);
            if ($start <= 0 || time() - $start >= $windowSeconds) {
                return 0;
            }
            return max(0, (int)($state['count'] ?? 0));
        } catch (\Throwable $e) {
            error_log('RateLimiter file counter error: ' . $e->getMessage());
            return null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Atomic fixed-window increment in rate_limit_buckets.
     * Returns null when the table/database is unavailable so the
     * caller can fall back; never throws.
     */
    private static function hitDatabase(string $key, int $limit, int $windowSeconds): ?bool
    {
        try {
            $pdo = Database::getConnection();
            $now = time();
            $bucket = hash('sha256', $key);
            // One atomic upsert: a stale window resets to 1, a live
            // window increments. Assignments evaluate left to right
            // in MySQL/MariaDB, so hit_count is decided before
            // window_start moves. LAST_INSERT_ID carries the new
            // count back without a second racy SELECT.
            $stmt = $pdo->prepare(
                "INSERT INTO rate_limit_buckets (bucket_key, window_start, hit_count)
                 VALUES (?, ?, LAST_INSERT_ID(1))
                 ON DUPLICATE KEY UPDATE
                   hit_count = LAST_INSERT_ID(IF(window_start <= ? - ?, 1, LEAST(hit_count + 1, ?))),
                   window_start = IF(window_start <= ? - ?, ?, window_start)"
            );
            $stmt->execute([$bucket, $now, $now, $windowSeconds, $limit + 1, $now, $windowSeconds, $now]);
            // Both branches set LAST_INSERT_ID to the new count
            // (1 on insert, incremented/reset on duplicate), so a
            // stale id from an earlier INSERT on this connection
            // can never be mistaken for the count.
            $count = max(1, (int)$pdo->lastInsertId());
            // Opportunistic cleanup, roughly 1 hit in 200, so stale
            // buckets do not accumulate forever.
            if (random_int(1, 200) === 1) {
                $pdo->prepare("DELETE FROM rate_limit_buckets WHERE window_start <= ?")
                    ->execute([$now - max($windowSeconds, 3600)]);
            }
            return $count <= $limit;
        } catch (\Throwable $e) {
            // Missing table (migration 034 not run yet) is expected
            // during upgrade; anything else is logged.
            if (!str_contains($e->getMessage(), 'rate_limit_buckets')) {
                error_log('RateLimiter database counter unavailable: ' . $e->getMessage());
            }
            return null;
        }
    }

    /**
     * Fallback counter in a private php-backend directory (0700),
     * flock-serialized. Returns null when unavailable.
     */
    private static function hitPrivateFile(string $key, int $limit, int $windowSeconds): ?bool
    {
        $dir = dirname(__DIR__) . '/storage/rate_limits';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $file = $dir . '/' . hash('sha256', $key) . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $now = time();
            $raw = stream_get_contents($handle);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $start = is_array($state) ? (int)($state['start'] ?? 0) : 0;
            $count = is_array($state) ? (int)($state['count'] ?? 0) : 0;
            if ($start <= 0 || $now - $start >= $windowSeconds) {
                $start = $now;
                $count = 0;
            }
            $count = min($count + 1, $limit + 1);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string)json_encode(['start' => $start, 'count' => $count]));
            fflush($handle);
            flock($handle, LOCK_UN);
            return $count <= $limit;
        } catch (\Throwable $e) {
            error_log('RateLimiter file counter error: ' . $e->getMessage());
            return null;
        } finally {
            fclose($handle);
        }
    }

    /** Configured limit from the environment, with a sane default. */
    public static function limitFromEnv(string $envName, int $default): int
    {
        $raw = getenv($envName);
        if ($raw === false || trim((string)$raw) === '' || !is_numeric(trim((string)$raw))) {
            return self::clampLimit($default);
        }
        // B-14: clamp the configured value too (a huge env number
        // must not silently disable the throttle; 0 still means
        // explicitly disabled, as documented for hit()).
        return self::clampLimit((int)$raw);
    }
}
