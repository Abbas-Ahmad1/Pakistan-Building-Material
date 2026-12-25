<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small fixed-window request throttle (MEDIUM batch, B2 general
 * throttle). Login/setup/change-password already have DB-backed
 * failure lockouts in AuthController; this covers overall request
 * volume so a stolen session or a runaway client cannot hammer the
 * API (and the database) without limit.
 *
 * Counters live in one small file per bucket under the system temp
 * directory (shared hosting has no Redis/APCu guarantee). Writes are
 * flock-serialized. If the temp directory is unavailable the limiter
 * fails OPEN with an error_log entry: a broken temp dir must not take
 * the whole POS down, and the DB-backed login lockouts (which fail
 * closed) still protect credentials.
 */
class RateLimiter
{
    /**
     * Record one hit for $key; true when within $limit hits per
     * $windowSeconds, false when the bucket is exhausted.
     */
    public static function hit(string $key, int $limit, int $windowSeconds = 60): bool
    {
        if ($limit <= 0) {
            return true; // Explicitly disabled via configuration.
        }
        $dir = sys_get_temp_dir() . '/pos_rate_limit';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log('RateLimiter: cannot create counter directory; failing open.');
            return true;
        }
        $file = $dir . '/' . hash('sha256', $key) . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            error_log('RateLimiter: cannot open counter file; failing open.');
            return true;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return true;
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
            $count++;
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string)json_encode(['start' => $start, 'count' => $count]));
            fflush($handle);
            flock($handle, LOCK_UN);
            return $count <= $limit;
        } catch (\Throwable $e) {
            error_log('RateLimiter error (failing open): ' . $e->getMessage());
            return true;
        } finally {
            fclose($handle);
        }
    }

    /** Configured limit from the environment, with a sane default. */
    public static function limitFromEnv(string $envName, int $default): int
    {
        $raw = getenv($envName);
        if ($raw === false || trim((string)$raw) === '' || !is_numeric(trim((string)$raw))) {
            return $default;
        }
        return max(0, (int)$raw);
    }
}
