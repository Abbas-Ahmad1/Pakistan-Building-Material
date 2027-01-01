<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Policy;
use App\Core\InputValidation;
use App\Core\RateLimiter;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class AuthController
{
    // Valid bcrypt hash of a random throwaway value, used so that login
    // attempts for nonexistent users take the same time as real ones.
    // Cost 12 to match SEC-09 hashes, so unknown-user timing
    // matches a real (rehashed) account.
    private const DUMMY_HASH = '$2y$12$s0ORNHQ/eYdHsOzeGa6g7uAoHREaiVLy4hCSP7JHoUZNTSQsfKQ5K';
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;
    // Distributed-attack guard (re-audit major 7): this many failures
    // for one account across ALL IPs inside the lockout window means
    // someone is rotating IPs. From then on only an IP that has
    // successfully signed in to this account before may keep trying;
    // unknown IPs get 429 until the window passes. A hard global lock
    // would let an attacker lock the owner out at will (DoS), so the
    // owner's known IP is never blocked by other people's failures
    // (its own per-IP cap above still applies).
    private const GLOBAL_FAILED_ATTEMPTS = 25;
    // Credential-stuffing guard: failures from one IP across all
    // accounts inside the window.
    private const IP_FAILED_ATTEMPTS = 100;
    // Change-password: failed current-password guesses per user+IP.
    private const CHANGE_PASSWORD_MAX_FAILED = 5;

    /** Minimum SETUP_TOKEN length outside local development (SEC-01). */
    public const SETUP_TOKEN_MIN_LENGTH = 32;

    /** Configured one-time setup token, or null when unset/blank. */
    private static function setupToken(): ?string
    {
        $token = getenv('SETUP_TOKEN');
        $token = is_string($token) ? trim($token) : '';
        return $token === '' ? null : $token;
    }

    /** Raw APP_ENV value, or null when unset. */
    private static function appEnv(): ?string
    {
        $env = getenv('APP_ENV');
        return is_string($env) ? $env : null;
    }

    /**
     * Same env convention as config/config.php and config/database.php:
     * only an explicit local/development/dev APP_ENV is local; unset or
     * anything else (production, staging, typos) is treated as
     * production, so a forgotten APP_ENV can never open setup up.
     */
    public static function isLocalEnv(?string $appEnv): bool
    {
        return in_array(strtolower(trim((string)$appEnv)), ['local', 'development', 'dev'], true);
    }

    /**
     * SEC-01 fail-closed setup configuration check (pure, unit-tested
     * by tests/high9_checks.php). Returns a clear operator-facing
     * error when first-ADMIN setup must be refused, or null when the
     * configuration allows it:
     *  - local/dev (explicit APP_ENV): allowed with or without a token;
     *    a token that IS set must still match (enforced in setup()).
     *  - everywhere else: SETUP_TOKEN must be set and at least
     *    SETUP_TOKEN_MIN_LENGTH characters, otherwise setup is
     *    disabled entirely instead of claimable by the first visitor.
     */
    public static function setupConfigurationError(?string $appEnv, ?string $configuredToken): ?string
    {
        if (self::isLocalEnv($appEnv)) {
            return null;
        }
        $token = trim((string)$configuredToken);
        if ($token === '') {
            return 'Initial setup is disabled on this server: SETUP_TOKEN is not set. '
                . 'Set a random SETUP_TOKEN of at least ' . self::SETUP_TOKEN_MIN_LENGTH
                . ' characters in php-backend/.env, then reload this page. '
                . '(Local development only: set APP_ENV=local to allow setup without a token.)';
        }
        if (strlen($token) < self::SETUP_TOKEN_MIN_LENGTH) {
            return 'Initial setup is disabled on this server: SETUP_TOKEN is too short. '
                . 'Set a random SETUP_TOKEN of at least ' . self::SETUP_TOKEN_MIN_LENGTH
                . ' characters in php-backend/.env, then reload this page. '
                . '(Local development only: set APP_ENV=local to allow setup without a token.)';
        }
        return null;
    }

    /**
     * GET /api/auth/setup-status
     * Setup is available only while no user account exists at all.
     * setup_token_required only says whether the form must ask for
     * the deployment token; the token itself is never exposed.
     * setup_blocked/setup_blocked_reason (SEC-01) tell the form that
     * setup is fail-closed by server configuration (production
     * without a long enough SETUP_TOKEN) so it can show the operator
     * exactly what to fix instead of a form that can never succeed.
     */
    public function setupStatus(Request $request, array $params = []): void
    {
        // Unauthenticated + touches the DB: throttle per IP.
        if (!RateLimiter::hit('auth:setup-status:' . $request->getClientIp(),
                RateLimiter::limitFromEnv('RATE_LIMIT_PUBLIC_PER_MINUTE', 120), 60, true)) {
            Response::error('Too many requests. Please try again shortly.', 429);
            return;
        }
        $pdo = Database::getConnection();
        $count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $configuredToken = self::setupToken();
        $configurationError = $count === 0
            ? self::setupConfigurationError(self::appEnv(), $configuredToken)
            : null;
        Response::success([
            'setup_required' => $count === 0,
            'setup_token_required' => !self::isLocalEnv(self::appEnv()) || $configuredToken !== null,
            'setup_blocked' => $configurationError !== null,
            'setup_blocked_reason' => $configurationError,
        ]);
    }

    /**
     * POST /api/auth/setup
     * One-time creation of the first ADMIN account. Permanently disabled
     * (409) as soon as any user exists; there are no default credentials.
     *
     * SEC-01 (fail closed): outside explicit local development
     * (APP_ENV=local/development/dev; unset APP_ENV counts as
     * production, same convention as config/), setup is refused with
     * 503 unless SETUP_TOKEN is set in php-backend/.env and at least
     * 32 characters long — a fresh deployment whose operator forgot
     * the token must not be claimable by the first visitor. When a
     * token is configured (any environment) the request must carry
     * the matching setup_token field; wrong-token guesses are
     * throttled per IP like login failures. Local/dev installs keep
     * working without a token, explicitly via APP_ENV. Remove/rotate
     * SETUP_TOKEN after the first ADMIN exists (setup then 409s).
     */
    public function setup(Request $request, array $params = []): void
    {
        $pdo = Database::getConnection();
        // Already-complete first: after the ADMIN exists the operator
        // removes SETUP_TOKEN per the deployment guide, and a stray
        // setup POST must say "already complete", not "set a token".
        // The authoritative re-check under lock happens below.
        $existingUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        if ($existingUsers > 0) {
            Response::error('Setup is already complete. Please sign in.', 409);
            return;
        }

        $configuredToken = self::setupToken();
        $configurationError = self::setupConfigurationError(self::appEnv(), $configuredToken);
        if ($configurationError !== null) {
            Response::error($configurationError, 503);
            return;
        }

        if ($configuredToken !== null) {
            $ip = $request->getClientIp();
            // B-01 reserve-before-check: record the attempt BEFORE
            // verifying, then count including our own row. A
            // parallel burst can no longer all pass the lockout
            // check before any failure is recorded: at most
            // MAX_FAILED_ATTEMPTS reservations can see a count
            // within the cap. Over-cap reservations delete
            // themselves so locked-out retries do not extend the
            // lockout window; a wrong token keeps its row (it IS
            // the recorded failure), a correct one clears them.
            $reservationId = $this->recordAttempt($pdo, 'setup-token', $ip, false);
            if ($reservationId === 0
                || $this->isLockedOut($pdo, ['setup-token'], $ip, self::MAX_FAILED_ATTEMPTS + 1)) {
                $this->deleteAttempt($pdo, $reservationId);
                Response::error('Too many failed setup attempts. Please try again later.', 429);
                return;
            }
            $provided = $request->body('setup_token', '');
            $provided = is_string($provided) ? trim($provided) : '';
            if (!hash_equals($configuredToken, $provided)) {
                Response::error('Setup token is missing or incorrect. Enter the SETUP_TOKEN value from the server .env file.', 403);
                return;
            }
            $this->clearFailedAttempts($pdo, ['setup-token'], $ip);
        }

        $name = trim((string)$request->stringBody('name', ''));
        $username = trim((string)$request->stringBody('username', ''));
        $email = trim((string)$request->stringBody('email', ''));
        $password = (string)$request->stringBody('password', '');

        if ($name === '' || $username === '' || $email === '' || $password === '') {
            Response::error('Name, username, email and password are required.', 422);
            return;
        }
        if (strlen($name) > 100 || strlen($username) > 50 || strlen($email) > 100) {
            Response::error('Name, username or email is too long.', 422);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email address is required.', 422);
            return;
        }
        $passwordError = Auth::newPasswordError($password);
        if ($passwordError !== null) {
            Response::error($passwordError, 422);
            return;
        }
        // BE-11: bcrypt silently truncates past 72 BYTES (strlen is
        // bytes, so multibyte characters count double+). Reject
        // instead of storing a hash of only the first 72 bytes.
        // Existing >72-byte passwords still log in (verify truncates
        // the same way); rotation note in DEPLOYMENT_CPANEL.md.
        if (strlen($password) > 72) {
            Response::error('Password is too long: maximum 72 bytes (bcrypt limit). Please choose a shorter password.', 422);
            return;
        }
        // Username and email are both login identifiers: a username
        // that looks like an email (or equals the email) would make
        // login ambiguous between accounts (re-audit major 6).
        if (str_contains($username, '@') || strcasecmp($username, $email) === 0) {
            Response::error('Username cannot be an email address. Choose a plain username without @.', 422);
            return;
        }

        $pdo->beginTransaction();
        try {
            // Lock the ADMIN role row so two concurrent setup requests
            // cannot both pass the "no users" check.
            $roleStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'ADMIN' FOR UPDATE");
            $roleStmt->execute();
            $roleId = $roleStmt->fetchColumn();
            if (!$roleId) {
                $pdo->rollBack();
                Response::error('System roles are not seeded. Import seed.sql first.', 500);
                return;
            }

            $count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            if ($count > 0) {
                $pdo->rollBack();
                Response::error('Setup is already complete. Please sign in.', 409);
                return;
            }

            $branchStmt = $pdo->query(
                "SELECT id FROM branches WHERE status = 'ACTIVE' ORDER BY is_main DESC, id ASC LIMIT 1"
            );
            $branchId = $branchStmt->fetchColumn();
            if (!$branchId) {
                $pdo->rollBack();
                Response::error('No active branch exists. Import seed.sql first.', 500);
                return;
            }

            $stmt = $pdo->prepare("
                INSERT INTO users (name, username, email, password_hash, role_id, branch_id, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([
                $name,
                $username,
                $email,
                Auth::hashPassword($password),
                (int)$roleId,
                (int)$branchId,
            ]);
            $userId = (int)$pdo->lastInsertId();
            // Audit inside the transaction: the first ADMIN must
            // never exist without its audit row.
            Auth::logAudit($userId, 'INITIAL_SETUP', 'Auth', $userId, 'First administrator account created via one-time setup', $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Initial setup failed: ' . $e->getMessage());
            Response::error('Setup failed. Please try again.', 500);
            return;
        }

        Response::success(['id' => $userId, 'username' => $username], 'Administrator account created. Please sign in.', 201);
    }

    /**
     * POST /api/auth/login
     * Session branch is always the user's assigned branch; any branch_id in
     * the request is ignored. Failed attempts are rate limited per
     * account + IP: username and email are two identifiers for the SAME
     * account, so attempts under either one share one lockout bucket
     * (Batch 2 audit item 30). Alternating identifiers cannot double the
     * allowance. Unknown identifiers keep their own submitted-name bucket.
     */
    public function login(Request $request, array $params = []): void
    {
        $username = trim((string)$request->stringBody('username', ''));
        $password = (string)$request->stringBody('password', '');
        $ip = $request->getClientIp();

        if ($username === '' || $password === '') {
            Response::error('Username and password are required.', 422);
            return;
        }
        // Overall login volume per IP (successes included): the
        // failure lockouts below do not stop bcrypt-cost flooding
        // or success-path abuse. Generous for a shared shop NAT.
        if (!RateLimiter::hit('auth:login:' . $ip,
                RateLimiter::limitFromEnv('RATE_LIMIT_LOGIN_PER_MINUTE', 120), 60, true)) {
            Response::error('Too many login attempts. Please try again shortly.', 429);
            return;
        }

        $pdo = Database::getConnection();

        // Resolve the account first so the lockout can count failures
        // recorded under BOTH its username and its email. The response
        // shapes below stay identical for unknown/inactive accounts.
        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.username, u.email, u.password_hash, u.status, u.branch_id,
                   r.name as role_name
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            WHERE u.username = :username OR u.email = :email
            ORDER BY CASE WHEN :is_email = 1 AND u.email = :email2 THEN 0
                          WHEN :is_email2 = 0 AND u.username = :username2 THEN 0
                          ELSE 1 END, u.id ASC
            LIMIT 1
        ");
        $isEmailIdentifier = str_contains($username, '@') ? 1 : 0;
        $stmt->execute([
            ':username' => $username, ':email' => $username,
            ':is_email' => $isEmailIdentifier, ':email2' => $username,
            ':is_email2' => $isEmailIdentifier, ':username2' => $username,
        ]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Every identifier that maps to this account (submitted value plus
        // the stored username/email), de-duplicated case-insensitively.
        $identifiers = [$username];
        if ($user) {
            $identifiers[] = (string)$user['username'];
            $identifiers[] = (string)$user['email'];
        }
        $identifiers = array_values(array_unique(
            // Truncated to the login_attempts column width so the
            // count queries match the reservation row recordAttempt
            // stores for an over-long submitted identifier.
            array_map(static fn(string $v): string => substr(strtolower(trim($v)), 0, 191), $identifiers)
        ));
        // New attempts are always recorded under the canonical username,
        // so the bucket can never split again. D-09: an UNKNOWN
        // identifier is recorded under a hashed bucket, never the
        // raw submitted value — otherwise an attacker could
        // pre-pollute the failure bucket of a username/email that
        // does not exist yet (locking that account the day it is
        // created), fill login_attempts with arbitrary strings,
        // or collide distinct over-long identifiers on their
        // shared 191-char prefix. The hash keeps per-identifier
        // lockout + IP-stuffing counting identical.
        if ($user) {
            $attemptKey = strtolower((string)$user['username']);
        } else {
            $attemptKey = 'unknown:' . hash('sha256', strtolower(trim($username)));
            $identifiers = [$attemptKey];
        }

        // B-01 reserve-before-check (see setup()): the attempt row
        // is inserted first and every cap is counted including it
        // (hence cap + 1 thresholds), so a parallel burst gets at
        // most the capped number of bcrypt verifies instead of
        // all of them passing a check-then-record race. Over-cap
        // reservations delete themselves (locked retries must not
        // extend the window); the row stays as the recorded
        // failure when the password is wrong, and success clears
        // it with the other failures below.
        $reservationId = $this->recordAttempt($pdo, $attemptKey, $ip, false);
        if ($reservationId === 0
            || $this->isLockedOut($pdo, $identifiers, $ip, self::MAX_FAILED_ATTEMPTS + 1)
            || $this->isIpStuffing($pdo, $ip, self::IP_FAILED_ATTEMPTS + 1)
            || $this->isGloballyAttacked($pdo, $identifiers, $ip, self::GLOBAL_FAILED_ATTEMPTS + 1)) {
            $this->deleteAttempt($pdo, $reservationId);
            Response::error('Too many failed login attempts. Please try again later.', 429);
            return;
        }

        // Always run bcrypt verify (dummy hash for unknown users) and check
        // account status only afterwards, so responses do not reveal
        // whether an account exists or is inactive.
        $hash = $user ? (string)$user['password_hash'] : self::DUMMY_HASH;
        $passwordValid = password_verify($password, $hash);

        if (!$user || !$passwordValid || $user['status'] !== 'active') {
            // The reservation row is the recorded failure.
            if ($user && $passwordValid && $user['status'] !== 'active') {
                // B-03: a deactivated account must not keep live
                // passkeys/sessions for a later reactivation to
                // resurrect. Proven password + inactive status is
                // a safe moment to purge both.
                try {
                    $this->revokePasskeys($pdo, (int)$user['id']);
                    Auth::revokeAllSessions((int)$user['id']);
                } catch (\Throwable $e) {
                    error_log('Deactivated-account credential purge failed: ' . $e->getMessage());
                }
            }
            Response::error('Username or password is incorrect. Please try again.', 401);
            return;
        }

        $branchId = (int)($user['branch_id'] ?? 0);
        $branchStmt = $pdo->prepare("SELECT id, name, code, status FROM branches WHERE id = ?");
        $branchStmt->execute([$branchId]);
        $branch = $branchStmt->fetch(PDO::FETCH_ASSOC);

        if (!$branch || $branch['status'] !== 'ACTIVE') {
            // Password was correct: not a guessing failure.
            $this->deleteAttempt($pdo, $reservationId);
            Response::error('Your assigned branch is inactive. Please contact the administrator.', 403);
            return;
        }

        // Session, attempt bookkeeping and audit commit together:
        // no live session without its audit row, and a failed
        // session insert does not clear the failure history.
        $pdo->beginTransaction();
        try {
            // SEC-09: upgrade an older-cost hash (e.g. cost 10) to
            // cost 12 now that the password is proven; existing
            // passwords themselves are never invalidated.
            if (password_needs_rehash((string)$user['password_hash'], PASSWORD_BCRYPT, ['cost' => Auth::PASSWORD_BCRYPT_COST])) {
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                    ->execute([Auth::hashPassword($password), (int)$user['id']]);
            }
            $this->recordAttempt($pdo, $attemptKey, $ip, true);
            $this->clearFailedAttempts($pdo, $identifiers, $ip);
            if (strtoupper((string)$user['role_name']) !== 'ADMIN') {
                // B-03 demotion guard: passkeys are ADMIN-only, so
                // a demoted account's credentials are deleted at
                // its next proven login instead of surviving for a
                // later re-promotion. (Passkey login also refuses
                // and purges non-ADMIN credentials itself.)
                $this->revokePasskeys($pdo, (int)$user['id']);
            }
            $token = Auth::createSession(
                (int)$user['id'],
                $branchId,
                $ip,
                $_SERVER['HTTP_USER_AGENT'] ?? null
            );
            Auth::logAudit((int)$user['id'], 'LOGIN', 'Auth', (int)$user['id'], "User logged in via branch {$branch['name']}", $ip);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Login session creation failed: ' . $e->getMessage());
            Response::error('Login failed. Please try again.', 500);
            return;
        }

        Response::success([
            'token' => $token,
            'user'  => [
                'id'          => (int)$user['id'],
                'username'    => $user['username'],
                'name'        => $user['name'],
                'email'       => $user['email'],
                'role'        => strtoupper($user['role_name']),
                'branch_id'   => $branchId,
                'branch_name' => $branch['name'],
                'branch_code' => $branch['code'],
                'limits'      => Policy::limitsFor(['role' => strtoupper($user['role_name'])]),
            ],
        ], 'Login successful. Welcome back!');
    }

    /**
     * @param string[] $identifiers Lower-cased username/email values that
     *                              all belong to the same account (or just
     *                              the submitted value when unknown).
     */
    private function isLockedOut(PDO $pdo, array $identifiers, string $ip, int $maxFailed = self::MAX_FAILED_ATTEMPTS): bool
    {
        try {
            $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM login_attempts
                WHERE LOWER(username) IN ({$placeholders})
                  AND ip_address = ? AND success = 0
                  AND attempted_at > (NOW() - INTERVAL ? MINUTE)
            ");
            $stmt->execute([...$identifiers, $ip, self::LOCKOUT_MINUTES]);
            return (int)$stmt->fetchColumn() >= $maxFailed;
        } catch (\Throwable $e) {
            // Fail CLOSED (MEDIUM batch): if the attempts table is
            // missing/broken (migration 007 not run), unlimited
            // password guessing is worse than a visible lockout
            // that forces the deployment to be fixed.
            error_log('Login rate-limit check unavailable (failing closed): ' . $e->getMessage());
            return true;
        }
    }

    /**
     * True when this account is under a distributed guessing attack
     * (GLOBAL_FAILED_ATTEMPTS failures across all IPs in the window)
     * AND this IP has never successfully signed in to it. Known IPs
     * are exempt so an attacker cannot lock the owner out.
     *
     * @param string[] $identifiers
     */
    private function isGloballyAttacked(PDO $pdo, array $identifiers, string $ip, int $threshold = self::GLOBAL_FAILED_ATTEMPTS): bool
    {
        try {
            $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM login_attempts
                WHERE LOWER(username) IN ({$placeholders})
                  AND success = 0
                  AND attempted_at > (NOW() - INTERVAL ? MINUTE)
            ");
            $stmt->execute([...$identifiers, self::LOCKOUT_MINUTES]);
            if ((int)$stmt->fetchColumn() < $threshold) {
                return false;
            }
            $knownStmt = $pdo->prepare("
                SELECT COUNT(*) FROM login_attempts
                WHERE LOWER(username) IN ({$placeholders})
                  AND ip_address = ? AND success = 1
            ");
            $knownStmt->execute([...$identifiers, $ip]);
            return (int)$knownStmt->fetchColumn() === 0;
        } catch (\Throwable $e) {
            error_log('Login global rate-limit check unavailable (failing closed): ' . $e->getMessage());
            return true;
        }
    }

    /** True when one IP is failing across many accounts (stuffing). */
    private function isIpStuffing(PDO $pdo, string $ip, int $threshold = self::IP_FAILED_ATTEMPTS): bool
    {
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM login_attempts
                WHERE ip_address = ? AND success = 0
                  AND attempted_at > (NOW() - INTERVAL ? MINUTE)
            ");
            $stmt->execute([$ip, self::LOCKOUT_MINUTES]);
            return (int)$stmt->fetchColumn() >= $threshold;
        } catch (\Throwable $e) {
            error_log('Login IP rate-limit check unavailable (failing closed): ' . $e->getMessage());
            return true;
        }
    }

    /**
     * Record an attempt; returns its row id, or 0 when recording
     * failed. B-01 callers reserve with this BEFORE verifying a
     * secret and fail closed on 0 (no reservation, no verify).
     */
    private function recordAttempt(PDO $pdo, string $username, string $ip, bool $success): int
    {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, ?)"
            );
            // Column is VARCHAR(191): a longer submitted identifier
            // must not make the reservation insert fail (which
            // would fail closed for the wrong reason).
            $stmt->execute([substr($username, 0, 191), $ip, $success ? 1 : 0]);
            $id = (int)$pdo->lastInsertId();
            // Opportunistic cleanup of old rows.
            $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 30 DAY)");
            return $id;
        } catch (\Throwable $e) {
            error_log('Login attempt recording unavailable: ' . $e->getMessage());
            return 0;
        }
    }

    /** Remove one reservation row (over-cap or proven-correct). */
    private function deleteAttempt(PDO $pdo, int $id): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            $pdo->prepare("DELETE FROM login_attempts WHERE id = ?")->execute([$id]);
        } catch (\Throwable $e) {
            error_log('Login attempt reservation cleanup unavailable: ' . $e->getMessage());
        }
    }

    /**
     * B-03: delete every passkey credential + pending challenge
     * of a user. No-op before migration 048 (tables absent);
     * any other failure throws so a surrounding transaction
     * (password change) rolls back instead of leaving a live
     * fingerprint login behind a changed password.
     */
    private function revokePasskeys(PDO $pdo, int $userId): void
    {
        $probe = $pdo->query("SHOW TABLES LIKE 'passkey_credentials'");
        if (!$probe || !$probe->fetch()) {
            return;
        }
        $pdo->prepare("DELETE FROM passkey_credentials WHERE user_id = ?")
            ->execute([$userId]);
        $probe = $pdo->query("SHOW TABLES LIKE 'passkey_challenges'");
        if ($probe && $probe->fetch()) {
            $pdo->prepare("DELETE FROM passkey_challenges WHERE user_id = ?")
                ->execute([$userId]);
        }
    }

    /** @param string[] $identifiers All identifiers of the account. */
    private function clearFailedAttempts(PDO $pdo, array $identifiers, string $ip): void
    {
        try {
            $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
            $stmt = $pdo->prepare(
                "DELETE FROM login_attempts
                 WHERE LOWER(username) IN ({$placeholders})
                   AND ip_address = ? AND success = 0"
            );
            $stmt->execute([...$identifiers, $ip]);
        } catch (\Throwable $e) {
            error_log('Login attempt cleanup unavailable: ' . $e->getMessage());
        }
    }

    /**
     * POST /api/auth/change-password
     */
    public function changePassword(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $current = (string)$request->stringBody('current_password', '');
        $new = (string)$request->stringBody('new_password', '');

        if ($current === '' || $new === '') {
            Response::error('Current and new password are required.', 422);
            return;
        }
        $passwordError = Auth::newPasswordError($new);
        if ($passwordError !== null) {
            Response::error(str_replace('Password', 'New password', $passwordError), 422);
            return;
        }
        if (strlen($new) > 72) { // BE-11 bcrypt 72-byte limit
            Response::error('New password is too long: maximum 72 bytes (bcrypt limit). Please choose a shorter password.', 422);
            return;
        }
        if (hash_equals($current, $new)) {
            Response::error('New password must be different from the current password.', 422);
            return;
        }

        $pdo = Database::getConnection();
        // Rate limit current-password guesses (re-audit major 7): a
        // stolen session must not become an offline-speed password
        // oracle. Failures are recorded in login_attempts under a
        // change-password key so they never pollute login lockouts.
        $attemptKey = 'change-password:' . (int)$session['userId'];
        $ip = $request->getClientIp();
        // B-01 reserve-before-check, same as login.
        $reservationId = $this->recordAttempt($pdo, $attemptKey, $ip, false);
        if ($reservationId === 0
            || $this->isLockedOut($pdo, [$attemptKey], $ip, self::CHANGE_PASSWORD_MAX_FAILED + 1)) {
            $this->deleteAttempt($pdo, $reservationId);
            Response::error('Too many failed attempts. Please try again later.', 429);
            return;
        }
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$session['userId']]);
        $hash = $stmt->fetchColumn();

        if (!$hash || !password_verify($current, (string)$hash)) {
            // The reservation row is the recorded failure.
            Response::error('Current password is incorrect.', 401);
            return;
        }
        $this->clearFailedAttempts($pdo, [$attemptKey], $ip);

        // Password change, session revocation and audit are one
        // transaction: never a new password with old sessions still
        // alive because a later step failed.
        $token = $request->getBearerToken();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                ->execute([Auth::hashPassword($new), $session['userId']]);
            if ($token) {
                Auth::revokeOtherSessions((int)$session['userId'], $token);
            } else {
                Auth::revokeAllSessions((int)$session['userId']);
            }
            // B-03: a fingerprint registered under the old
            // password must not survive the change (it may be
            // exactly the credential being rotated away from a
            // compromise). The current session stays: it just
            // proved the old password and set the new one.
            $this->revokePasskeys($pdo, (int)$session['userId']);
            Auth::logAudit((int)$session['userId'], 'CHANGE_PASSWORD', 'Auth', (int)$session['userId'], 'Password changed; other sessions and fingerprint devices revoked', $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Password change failed: ' . $e->getMessage());
            Response::error('Password change failed. Please try again.', 500);
            return;
        }
        Response::success(null, 'Password changed successfully. Other sessions and fingerprint devices have been signed out; register your fingerprint again from Settings if needed.');
    }

    /**
     * GET /api/auth/me
     */
    public function me(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.username, u.email, u.status,
                   r.name as role, b.id as branch_id, b.name as branch_name, b.code as branch_code
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            LEFT JOIN branches b ON b.id = :branch_id
            WHERE u.id = :user_id
            LIMIT 1
        ");
        $stmt->execute([
            ':branch_id' => $session['branchId'],
            ':user_id'   => $session['userId']
        ]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            Response::error('User not found.', 404);
            return;
        }

        Response::success([
            'id'          => (int)$user['id'],
            'username'    => $user['username'],
            'name'        => $user['name'],
            'email'       => $user['email'],
            'role'        => strtoupper($user['role']),
            'branch_id'   => (int)$session['branchId'],
            'branch_name' => $user['branch_name'] ?? 'Main Branch',
            'branch_code' => $user['branch_code'] ?? 'MB-01',
            'limits' => Policy::limitsFor($session),
        ]);
    }

    /**
     * POST /api/auth/logout
     */
    public function logout(Request $request, array $params = []): void
    {
        // L-10: logout was the one unthrottled auth endpoint —
        // each call costs a session lookup (and an audit write
        // for a live token), so token-spraying it was free DB
        // load. Same per-IP fixed window as login/setup-status,
        // generous for a shared shop NAT; fail-closed like the
        // other auth buckets.
        if (!RateLimiter::hit('auth:logout:' . $request->getClientIp(),
                RateLimiter::limitFromEnv('RATE_LIMIT_LOGOUT_PER_MINUTE', 120), 60, true)) {
            Response::error('Too many requests. Please try again shortly.', 429);
            return;
        }
        $token = $request->getBearerToken();
        if ($token) {
            // BE-10: LOGIN was audited but LOGOUT was not. Audit only
            // a real session (an invalid/expired token stays a silent
            // success, as before) and before destroying it.
            $session = Auth::verifySession($token);
            if ($session) {
                Auth::logAudit((int)$session['userId'], 'LOGOUT', 'Auth', (int)$session['userId'], 'User logged out', $request->getClientIp());
            }
            Auth::destroySession($token);
        }

        Response::success(null, 'Logged out successfully');
    }

    /**
     * POST /api/auth/switch-branch (ADMIN only; cashiers stay on their
     * assigned branch)
     */
    public function switchBranch(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $token = $request->getBearerToken();

        $branchId = InputValidation::positiveId($request->body('branch_id'));
        if ($branchId === null) {
            Response::error('Branch ID is required.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, name, code, status FROM branches WHERE id = ?");
        $stmt->execute([$branchId]);
        $branch = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$branch || $branch['status'] !== 'ACTIVE') {
            Response::error('Invalid or inactive branch.', 404);
            return;
        }

        $pdo->beginTransaction();
        try {
            Auth::updateSessionBranch($token, $branchId);
            Auth::logAudit($session['userId'], 'SWITCH_BRANCH', 'Branches', $branchId, "Switched session to branch: {$branch['name']}", $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Branch switch failed: ' . $e->getMessage());
            Response::error('Branch switch failed. Please try again.', 500);
            return;
        }

        Response::success([
            'branch_id'   => (int)$branch['id'],
            'branch_name' => $branch['name'],
            'branch_code' => $branch['code'],
        ], "Active branch switched to {$branch['name']}");
    }
}
