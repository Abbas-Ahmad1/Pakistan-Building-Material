<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

class Auth
{
    // SEC-09: new passwords need at least 10 characters and are
    // hashed with bcrypt cost 12. Existing passwords/hashes keep
    // working (login has no length rule); a successful login
    // transparently rehashes an older-cost hash. The 72-byte cap is
    // bcrypt's input limit: longer input would be silently
    // truncated, so it is refused instead of pretending to count.
    public const PASSWORD_MIN_LENGTH = 10;
    public const PASSWORD_MAX_BYTES = 72;
    public const PASSWORD_BCRYPT_COST = 12;

    /** Error message when a NEW password breaks policy, else null. */
    public static function newPasswordError(string $password): ?string
    {
        if (strlen($password) < self::PASSWORD_MIN_LENGTH) {
            return 'Password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters.';
        }
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            return 'Password must be at most ' . self::PASSWORD_MAX_BYTES . ' characters.';
        }
        return null;
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::PASSWORD_BCRYPT_COST]);
    }

    /**
     * Verify token and return user session object or null
     */
    public static function verifySession(?string $token): ?array
    {
        if (!$token || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            // Issued tokens are 64 hex chars; anything else can never
            // match and should not cost a database query.
            return null;
        }

        $pdo = Database::getConnection();

        // 1. Query persistent user_sessions table
        $sql = "
            SELECT 
                s.token,
                s.user_id as userId,
                s.branch_id as branchId,
                s.expires_at,
                u.name,
                u.username,
                u.email,
                u.status,
                r.name as role,
                b.name as branch_name,
                b.code as branch_code
            FROM user_sessions s
            INNER JOIN users u ON s.user_id = u.id
            INNER JOIN roles r ON u.role_id = r.id
            INNER JOIN branches b ON s.branch_id = b.id AND b.status = 'ACTIVE'
            WHERE s.token = :token_hash AND s.expires_at > NOW() AND u.status = 'active'
            LIMIT 1
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':token_hash' => hash('sha256', $token)]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($session) {
            return [
                'token'       => $token,
                'userId'      => (int)$session['userId'],
                'username'    => $session['username'],
                'name'        => $session['name'],
                'email'       => $session['email'],
                'role'        => strtoupper($session['role']),
                'branchId'    => (int)$session['branchId'],
                'branch_name' => $session['branch_name'],
                'branch_code' => $session['branch_code'],
            ];
        }

        return null;
    }

    /**
     * Require authenticated session or abort with 401
     */
    public static function requireAuth(Request $request): array
    {
        $token = $request->getBearerToken();
        $session = self::verifySession($token);

        if (!$session) {
            Response::error('Unauthorized: Invalid or expired authentication session.', 401);
            exit;
        }

        // General request throttle (MEDIUM batch): per user+IP and
        // per IP overall. Defaults are far above normal POS use
        // (screens fire a handful of calls; a busy counter stays in
        // the low hundreds per minute) but stop runaway clients and
        // stolen-session scraping. RATE_LIMIT_*_PER_MINUTE=0 in .env
        // disables a bucket if a deployment ever needs that.
        $ip = $request->getClientIp();
        $userLimit = RateLimiter::limitFromEnv('RATE_LIMIT_USER_PER_MINUTE', 1200);
        $ipLimit = RateLimiter::limitFromEnv('RATE_LIMIT_IP_PER_MINUTE', 3000);
        if (!headers_sent() && $userLimit > 0) {
            header('X-RateLimit-Limit: ' . $userLimit);
        }
        if (!RateLimiter::hit('auth:user:' . (int)$session['userId'] . ':' . $ip, $userLimit)
            || !RateLimiter::hit('auth:ip:' . $ip, $ipLimit)) {
            if (!headers_sent()) {
                header('Retry-After: 60');
            }
            Response::error('Too many requests. Please slow down and try again shortly.', 429);
            exit;
        }

        return $session;
    }

    /**
     * BE-07: throttle an unauthenticated (public storefront) GET.
     * Authenticated traffic is throttled in requireAuth() above, but
     * the public catalog/categories/settings/health endpoints never
     * reach it, so one IP could scrape/hammer them (and the DB)
     * without limit. Per-endpoint bucket plus an overall public-IP
     * bucket (3x, a storefront page load fires several GETs and
     * shared NATs put many shoppers on one IP). Default 300/min per
     * endpoint is far above browsing; RATE_LIMIT_PUBLIC_GET_PER_MINUTE
     * in .env overrides (0 disables, like the auth buckets).
     * Fails open only if the counter store is unavailable (see
     * RateLimiter); the payloads stay the safe public shapes.
     */
    public static function throttlePublic(Request $request, string $bucket): void
    {
        $ip = $request->getClientIp();
        $limit = RateLimiter::limitFromEnv('RATE_LIMIT_PUBLIC_GET_PER_MINUTE', 300);
        if (!RateLimiter::hit('public:' . $bucket . ':' . $ip, $limit)
            || !RateLimiter::hit('public:ip:' . $ip, $limit > 0 ? $limit * 3 : 0)) {
            if (!headers_sent()) {
                header('Retry-After: 60');
            }
            Response::error('Too many requests. Please slow down and try again shortly.', 429);
            exit;
        }
    }

    /**
     * Require ADMIN role or abort with 403
     */
    public static function requireAdmin(array $session): void
    {
        if (($session['role'] ?? '') !== 'ADMIN') {
            Response::error('Forbidden: Administrator privileges required for this action.', 403);
            exit;
        }
    }

    /**
     * Create a secure persistent session token
     */
    public static function createSession(int $userId, int $branchId, ?string $ip = null, ?string $ua = null): string
    {
        $pdo = Database::getConnection();
        $token = bin2hex(random_bytes(32)); // 64-char cryptographically secure token
        $config = require __DIR__ . '/../config/config.php';
        $lifetime = (int)($config['session_lifetime'] ?? 86400);
        // A mistyped SESSION_LIFETIME (0, negative, or years) must
        // not silently expire every session at once or make tokens
        // effectively permanent: clamp to 5 minutes .. 7 days, with
        // non-positive values falling back to the 24h default.
        if ($lifetime <= 0) {
            $lifetime = 86400;
        }
        $lifetime = max(300, min(604800, $lifetime));
        $expiresAt = date('Y-m-d H:i:s', time() + $lifetime);
        // Opportunistic cleanup so expired sessions do not pile up.
        $pdo->exec('DELETE FROM user_sessions WHERE expires_at < NOW()');

        $stmt = $pdo->prepare("
            INSERT INTO user_sessions (token, user_id, branch_id, ip_address, user_agent, expires_at)
            VALUES (:token, :user_id, :branch_id, :ip, :ua, :expires_at)
        ");

        $stmt->execute([
            ':token'      => hash('sha256', $token), // Only the SHA-256 hash is stored
            ':user_id'    => $userId,
            ':branch_id'  => $branchId,
            ':ip'         => $ip,
            ':ua'         => $ua ? substr($ua, 0, 255) : null,
            ':expires_at' => $expiresAt,
        ]);

        return $token;
    }

    /**
     * Destroy session on logout
     */
    public static function destroySession(string $token): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE token = :token");
        return $stmt->execute([':token' => hash('sha256', $token)]);
    }

    /**
     * Update active branch for current session
     */
    public static function updateSessionBranch(string $token, int $branchId): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE user_sessions SET branch_id = :branch_id WHERE token = :token");
        return $stmt->execute([':branch_id' => $branchId, ':token' => hash('sha256', $token)]);
    }

    /**
     * Revoke every session of a user except the current one (password change).
     */
    public static function revokeOtherSessions(int $userId, string $currentToken): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE user_id = :user_id AND token <> :token");
        $stmt->execute([':user_id' => $userId, ':token' => hash('sha256', $currentToken)]);
    }

    /**
     * Revoke all sessions of a user (deactivation / admin password reset).
     */
    public static function revokeAllSessions(int $userId): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE user_id = :user_id");
        $stmt->execute([':user_id' => $userId]);
    }

    /**
     * Record an event in the audit log
     */
    public static function logAudit(?int $userId, string $action, string $module, ?int $recordId = null, ?string $details = null, ?string $ip = null): void
    {
        $pdo = Database::getConnection();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                VALUES (:user_id, :action, :module, :record_id, :details, :ip)
            ");
            $stmt->execute([
                ':user_id'   => $userId,
                // Column lengths: an over-long value must not be the
                // reason an audit row fails to write.
                ':action'    => substr($action, 0, 100),
                ':module'    => substr($module, 0, 50),
                ':record_id' => $recordId,
                ':details'   => $details,
                ':ip'        => $ip !== null ? substr($ip, 0, 45) : null,
            ]);
        } catch (\Throwable $e) {
            // MEDIUM batch (audit swallow): inside a transaction the
            // audit row is part of the operation — rethrow so the
            // caller rolls everything back instead of committing an
            // unaudited change. Outside a transaction the operation
            // already happened; log loudly instead of swallowing.
            if ($pdo->inTransaction()) {
                throw $e;
            }
            error_log("Audit log write failed ({$action}/{$module}): " . $e->getMessage());
        }
    }
}
