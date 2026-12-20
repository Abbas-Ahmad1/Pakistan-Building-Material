<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class AuthController
{
    // Valid bcrypt hash of a random throwaway value, used so that login
    // attempts for nonexistent users take the same time as real ones.
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    /**
     * GET /api/auth/setup-status
     * Setup is available only while no user account exists at all.
     */
    public function setupStatus(Request $request, array $params = []): void
    {
        $pdo = Database::getConnection();
        $count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        Response::success(['setup_required' => $count === 0]);
    }

    /**
     * POST /api/auth/setup
     * One-time creation of the first ADMIN account. Permanently disabled
     * (409) as soon as any user exists; there are no default credentials.
     */
    public function setup(Request $request, array $params = []): void
    {
        $name = trim((string)$request->body('name', ''));
        $username = trim((string)$request->body('username', ''));
        $email = trim((string)$request->body('email', ''));
        $password = (string)$request->body('password', '');

        if ($name === '' || $username === '' || $email === '' || $password === '') {
            Response::error('Name, username, email and password are required.', 422);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email address is required.', 422);
            return;
        }
        if (strlen($password) < 8) {
            Response::error('Password must be at least 8 characters.', 422);
            return;
        }

        $pdo = Database::getConnection();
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
                password_hash($password, PASSWORD_BCRYPT),
                (int)$roleId,
                (int)$branchId,
            ]);
            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Initial setup failed: ' . $e->getMessage());
            Response::error('Setup failed. Please try again.', 500);
            return;
        }

        Auth::logAudit($userId, 'INITIAL_SETUP', 'Auth', $userId, 'First administrator account created via one-time setup', $request->getClientIp());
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
        $username = trim((string)$request->body('username', ''));
        $password = (string)$request->body('password', '');
        $ip = $request->getClientIp();

        if ($username === '' || $password === '') {
            Response::error('Username and password are required.', 400);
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
            LIMIT 1
        ");
        $stmt->execute([':username' => $username, ':email' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Every identifier that maps to this account (submitted value plus
        // the stored username/email), de-duplicated case-insensitively.
        $identifiers = [$username];
        if ($user) {
            $identifiers[] = (string)$user['username'];
            $identifiers[] = (string)$user['email'];
        }
        $identifiers = array_values(array_unique(
            array_map(static fn(string $v): string => strtolower(trim($v)), $identifiers)
        ));
        // New attempts are always recorded under the canonical username
        // (or the submitted value when no account matches), so the bucket
        // can never split again.
        $attemptKey = $user ? strtolower((string)$user['username']) : strtolower($username);

        if ($this->isLockedOut($pdo, $identifiers, $ip)) {
            Response::error('Too many failed login attempts. Please try again later.', 429);
            return;
        }

        // Always run bcrypt verify (dummy hash for unknown users) and check
        // account status only afterwards, so responses do not reveal
        // whether an account exists or is inactive.
        $hash = $user ? (string)$user['password_hash'] : self::DUMMY_HASH;
        $passwordValid = password_verify($password, $hash);

        if (!$user || !$passwordValid || $user['status'] !== 'active') {
            $this->recordAttempt($pdo, $attemptKey, $ip, false);
            Response::error('Username or password is incorrect. Please try again.', 401);
            return;
        }

        $branchId = (int)($user['branch_id'] ?? 0);
        $branchStmt = $pdo->prepare("SELECT id, name, code, status FROM branches WHERE id = ?");
        $branchStmt->execute([$branchId]);
        $branch = $branchStmt->fetch(PDO::FETCH_ASSOC);

        if (!$branch || $branch['status'] !== 'ACTIVE') {
            Response::error('Your assigned branch is inactive. Please contact the administrator.', 403);
            return;
        }

        $this->recordAttempt($pdo, $attemptKey, $ip, true);
        $this->clearFailedAttempts($pdo, $identifiers, $ip);

        $token = Auth::createSession(
            (int)$user['id'],
            $branchId,
            $ip,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        );

        Auth::logAudit((int)$user['id'], 'LOGIN', 'Auth', (int)$user['id'], "User logged in via branch {$branch['name']}", $ip);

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
            ],
        ], 'Login successful. Welcome back!');
    }

    /**
     * @param string[] $identifiers Lower-cased username/email values that
     *                              all belong to the same account (or just
     *                              the submitted value when unknown).
     */
    private function isLockedOut(PDO $pdo, array $identifiers, string $ip): bool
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
            return (int)$stmt->fetchColumn() >= self::MAX_FAILED_ATTEMPTS;
        } catch (\Throwable $e) {
            // If migration 007 has not run yet, do not lock everyone out;
            // the migration is part of this stage's deployment checklist.
            error_log('Login rate-limit check unavailable: ' . $e->getMessage());
            return false;
        }
    }

    private function recordAttempt(PDO $pdo, string $username, string $ip, bool $success): void
    {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, ?)"
            );
            $stmt->execute([$username, $ip, $success ? 1 : 0]);
            // Opportunistic cleanup of old rows.
            $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)");
        } catch (\Throwable $e) {
            error_log('Login attempt recording unavailable: ' . $e->getMessage());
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
        $current = (string)$request->body('current_password', '');
        $new = (string)$request->body('new_password', '');

        if ($current === '' || $new === '') {
            Response::error('Current and new password are required.', 422);
            return;
        }
        if (strlen($new) < 8) {
            Response::error('New password must be at least 8 characters.', 422);
            return;
        }
        if (hash_equals($current, $new)) {
            Response::error('New password must be different from the current password.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$session['userId']]);
        $hash = $stmt->fetchColumn();

        if (!$hash || !password_verify($current, (string)$hash)) {
            Response::error('Current password is incorrect.', 401);
            return;
        }

        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
            ->execute([password_hash($new, PASSWORD_BCRYPT), $session['userId']]);

        $token = $request->getBearerToken();
        if ($token) {
            Auth::revokeOtherSessions((int)$session['userId'], $token);
        }

        Auth::logAudit((int)$session['userId'], 'CHANGE_PASSWORD', 'Auth', (int)$session['userId'], 'Password changed; other sessions revoked', $request->getClientIp());
        Response::success(null, 'Password changed successfully. Other sessions have been signed out.');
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
        ]);
    }

    /**
     * POST /api/auth/logout
     */
    public function logout(Request $request, array $params = []): void
    {
        $token = $request->getBearerToken();
        if ($token) {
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

        $branchId = (int)$request->body('branch_id', 0);
        if ($branchId <= 0) {
            Response::error('Branch ID is required.', 400);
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

        Auth::updateSessionBranch($token, $branchId);

        Auth::logAudit($session['userId'], 'SWITCH_BRANCH', 'Branches', $branchId, "Switched session to branch: {$branch['name']}", $request->getClientIp());

        Response::success([
            'branch_id'   => (int)$branch['id'],
            'branch_name' => $branch['name'],
            'branch_code' => $branch['code'],
        ], "Active branch switched to {$branch['name']}");
    }
}
