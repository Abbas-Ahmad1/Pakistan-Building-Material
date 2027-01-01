<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class UsersController
{
    /** Strict positive-int body field: 12 and "12" pass, "12abc"/1.5/true do not. */
    private static function strictInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            return (int)trim($value);
        }
        return null;
    }

    /**
     * B-15: role ids resolved by NAME from the roles table,
     * never assumed to be 1=ADMIN / 2=CASHIER (a reseeded or
     * imported database may number them differently, and the
     * old literals would then demote/promote the wrong people
     * or miscount the last admin). Returns
     * ['ADMIN' => id, 'CASHIER' => id], or null when either
     * role row is missing (callers fail closed with a clear
     * 500 instead of guessing an id).
     *
     * @return array{ADMIN:int, CASHIER:int}|null
     */
    private static function roleIds(PDO $pdo): ?array
    {
        $stmt = $pdo->query(
            "SELECT id, name FROM roles WHERE name IN ('ADMIN', 'CASHIER')"
        );
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[strtoupper((string)$row['name'])] = (int)$row['id'];
        }
        return isset($ids['ADMIN'], $ids['CASHIER'])
            ? ['ADMIN' => $ids['ADMIN'], 'CASHIER' => $ids['CASHIER']]
            : null;
    }

    /**
     * B-03 defence in depth: delete every passkey credential +
     * pending challenge of a user inside the caller's
     * transaction, so an admin password reset / role change /
     * status change can never leave a live fingerprint login
     * behind even before migration 051's triggers exist.
     * No-op before migration 048 (tables absent); any other
     * failure throws and rolls the user update back.
     */
    private static function purgePasskeys(PDO $pdo, int $userId): void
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

    /**
     * GET /api/users
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $pdo = Database::getConnection();
        $stmt = $pdo->query("
            SELECT 
                u.id, u.name, u.username, u.email, u.status, u.created_at,
                r.name as role, r.id as role_id,
                b.name as branch_name, b.id as branch_id
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            LEFT JOIN branches b ON u.branch_id = b.id
            ORDER BY u.id ASC
            LIMIT 500
        ");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($users);
    }

    /**
     * POST /api/users (ADMIN only)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $name = trim((string)$request->stringBody('name', ''));
        $username = trim((string)$request->stringBody('username', ''));
        $email = trim((string)$request->stringBody('email', ''));
        $password = (string)$request->stringBody('password', '');
        // No silent defaults (MEDIUM batch): omitting role_id used
        // to create a Cashier and omitting branch_id assigned
        // branch 1, which may not be the intended branch at all.
        $roleId = self::strictInt($request->body('role_id'));
        $branchId = self::strictInt($request->body('branch_id'));

        if ($name === '' || $username === '' || $password === '') {
            Response::error('Name, username, and password are required.', 422);
            return;
        }
        if (strlen($name) > 100 || strlen($username) > 50 || strlen($email) > 100) {
            Response::error('Name, username or email is too long.', 422);
            return;
        }
        if ($roleId === null || $branchId === null || $branchId <= 0) {
            Response::error('Role and branch are required.', 422);
            return;
        }
        // users.email is NOT NULL UNIQUE and doubles as a login
        // identifier, so it is required and must be valid (Batch 3:
        // an empty email used to reach the INSERT as NULL and fail
        // with a raw database error instead of a clear message).
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email address is required for the user account.', 422);
            return;
        }
        $passwordError = Auth::newPasswordError($password);
        if ($passwordError !== null) {
            Response::error($passwordError, 422);
            return;
        }
        if (strlen($password) > 72) { // BE-11 bcrypt 72-byte limit (bytes, not characters)
            Response::error('Password is too long: maximum 72 bytes (bcrypt limit). Please choose a shorter password.', 422);
            return;
        }
        // Login identifiers must stay unambiguous (re-audit major 6):
        // a username may not look like an email, and neither field may
        // equal another account's other identifier.
        if (str_contains($username, '@')) {
            Response::error('Username cannot be an email address. Choose a plain username without @.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // B-15: the submitted role_id must be the ADMIN or
        // CASHIER role as seeded in THIS database.
        $roleIds = self::roleIds($pdo);
        if ($roleIds === null) {
            Response::error('System roles are not seeded. Import seed.sql first.', 500);
            return;
        }
        if (!in_array($roleId, $roleIds, true)) {
            Response::error('Invalid role.', 422);
            return;
        }

        // Check unique username
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            Response::error('A user with this username already exists.', 409);
            return;
        }
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $emailCheck->execute([$email]);
        if ($emailCheck->fetch()) {
            // B-13: duplicate email is a conflict (409), matching
            // the duplicate-username and UNIQUE-backstop answers.
            Response::error('A user with this email address already exists.', 409);
            return;
        }
        $crossCheck = $pdo->prepare(
            "SELECT id FROM users WHERE email = ? OR username = ?"
        );
        $crossCheck->execute([$username, $email]);
        if ($crossCheck->fetch()) {
            Response::error('Username and email must not match another account\'s login identifier.', 422);
            return;
        }

        $branchCheck = $pdo->prepare("SELECT status FROM branches WHERE id = ?");
        $branchCheck->execute([$branchId]);
        if ($branchCheck->fetchColumn() !== 'ACTIVE') {
            Response::error('Assigned branch must exist and be active.', 422);
            return;
        }

        $hash = Auth::hashPassword($password);

        // Insert + audit in one transaction. The pre-checks above
        // can race a concurrent create; the UNIQUE indexes are the
        // backstop and surface as a clean 409, not a raw 500.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO users (name, username, email, password_hash, role_id, branch_id, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([$name, $username, $email, $hash, $roleId, $branchId]);
            $id = (int)$pdo->lastInsertId();
            Auth::logAudit($session['userId'], 'CREATE_USER', 'Users', $id, "Created user: {$username}", $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('A user with this username or email already exists.', 409);
                return;
            }
            error_log('Failed to create user: ' . $e->getMessage());
            Response::error('Unable to create user. Please try again.', 500);
            return;
        }

        Response::success(['id' => $id, 'username' => $username], 'User created successfully', 201);
    }

    /**
     * PUT /api/users/{id} (ADMIN only)
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        // One transaction, locking the target row and every ADMIN
        // row in id order: two admins demoting/deactivating each
        // other concurrently used to both pass the last-admin count
        // check and leave zero active admins. Update, session
        // revocation and audit commit together.
        $pdo->beginTransaction();
        try {
            // B-15: ADMIN role id by name, not the literal 1.
            $roleIds = self::roleIds($pdo);
            if ($roleIds === null) {
                $pdo->rollBack();
                Response::error('System roles are not seeded. Import seed.sql first.', 500);
                return;
            }
            $adminRoleId = $roleIds['ADMIN'];
            $lockStmt = $pdo->prepare(
                "SELECT id, name, username, email, role_id, branch_id, status
                 FROM users WHERE id = ? OR role_id = ?
                 ORDER BY id ASC FOR UPDATE"
            );
            $lockStmt->execute([$id, $adminRoleId]);
            $existing = null;
            $activeAdmins = 0;
            foreach ($lockStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((int)$row['id'] === $id) {
                    $existing = $row;
                }
                if ((int)$row['role_id'] === $adminRoleId && $row['status'] === 'active') {
                    $activeAdmins++;
                }
            }
            if (!$existing) {
                $pdo->rollBack();
                Response::error('User not found.', 404);
                return;
            }

            $name = trim((string)$request->stringBody('name', (string)$existing['name']));
            $email = trim((string)$request->stringBody('email', (string)$existing['email']));
            $roleId = $request->body('role_id') === null
                ? (int)$existing['role_id'] : self::strictInt($request->body('role_id'));
            $branchId = $request->body('branch_id') === null
                ? (int)$existing['branch_id'] : self::strictInt($request->body('branch_id'));
            $status = $request->stringBody('status', (string)$existing['status']);
            $password = (string)$request->stringBody('password', '');

            $fail = static function (string $message, int $code) use ($pdo): void {
                $pdo->rollBack();
                Response::error($message, $code);
            };

            if ($name === '' || strlen($name) > 100 || strlen($email) > 100) {
                $fail('Name is required and name/email must not be too long.', 422);
                return;
            }
            if ($roleId === null || $branchId === null || $branchId <= 0
                || !in_array($roleId, $roleIds, true)
                || !in_array($status, ['active', 'inactive'], true)) {
                $fail('Invalid role, branch or status.', 422);
                return;
            }
            // users.email is NOT NULL UNIQUE (login identifier): clearing
            // it or reusing another user's email is a clear 422, never a
            // raw database error.
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $fail('A valid email address is required for the user account.', 422);
                return;
            }
            $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $emailCheck->execute([$email, $id]);
            if ($emailCheck->fetch()) {
                $fail('Another user with this email address already exists.', 409);
                return;
            }
            // New email must not equal any username (including this
            // account's own), or login would be ambiguous (major 6).
            $crossCheck = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $crossCheck->execute([$email]);
            if ($crossCheck->fetch()) {
                $fail('Email must not match a username. Choose a different email address.', 422);
                return;
            }
            $branchCheck = $pdo->prepare("SELECT status FROM branches WHERE id = ?");
            $branchCheck->execute([$branchId]);
            if ($branchCheck->fetchColumn() !== 'ACTIVE') {
                $fail('Assigned branch must exist and be active.', 422);
                return;
            }
            if ($password !== '' && ($passwordError = Auth::newPasswordError($password)) !== null) {
                $fail($passwordError, 422);
                return;
            }
            if ($password !== '' && strlen($password) > 72) { // BE-11
                $fail('Password is too long: maximum 72 bytes (bcrypt limit). Please choose a shorter password.', 422);
                return;
            }
            // Prevent lockout: an admin cannot demote/deactivate themselves,
            // and the last active admin cannot be demoted or deactivated.
            // $activeAdmins was counted on locked rows above.
            $isSelf = $id === (int)$session['userId'];
            $losesAdmin = (int)$existing['role_id'] === $adminRoleId && ($roleId !== $adminRoleId || $status !== 'active');
            if ($isSelf && $losesAdmin) {
                $fail('You cannot demote or deactivate your own administrator account.', 422);
                return;
            }
            if ($losesAdmin && $activeAdmins <= 1) {
                $fail('The last active administrator cannot be demoted or deactivated.', 422);
                return;
            }

            if ($password !== '') {
                $hash = Auth::hashPassword($password);
                $stmt = $pdo->prepare("
                    UPDATE users SET name = ?, email = ?, role_id = ?, branch_id = ?, status = ?, password_hash = ?
                    WHERE id = ?
                ");
                $stmt->execute([$name, $email, $roleId, $branchId, $status, $hash, $id]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE users SET name = ?, email = ?, role_id = ?, branch_id = ?, status = ?
                    WHERE id = ?
                ");
                $stmt->execute([$name, $email, $roleId, $branchId, $status, $id]);
            }

            // Admin password reset / role change / status change
            // purges passkeys + challenges + sessions in this
            // same transaction (B-03; migration 051 triggers are
            // the DB-level backstop). A branch-only move revokes
            // sessions but keeps the fingerprint.
            if ($password !== '' || $status !== $existing['status'] || $roleId !== (int)$existing['role_id']) {
                self::purgePasskeys($pdo, $id);
                Auth::revokeAllSessions($id);
            } elseif ($branchId !== (int)$existing['branch_id']) {
                Auth::revokeAllSessions($id);
            }

            Auth::logAudit($session['userId'], 'UPDATE_USER', 'Users', $id, "Updated user: {$existing['username']}", $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('Another user with this email address already exists.', 409);
                return;
            }
            error_log('Failed to update user: ' . $e->getMessage());
            Response::error('Unable to update user. Please try again.', 500);
            return;
        }

        Response::success(null, 'User updated successfully');
    }

    /**
     * DELETE /api/users/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        if ($id === (int)$session['userId']) {
            Response::error('You cannot deactivate your own account.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            // B-15: ADMIN role id by name, not the literal 1.
            $roleIds = self::roleIds($pdo);
            if ($roleIds === null) {
                Database::rollBack();
                Response::error('System roles are not seeded. Import seed.sql first.', 500);
                return;
            }
            $adminRoleId = $roleIds['ADMIN'];
            // Lock target + ADMIN rows in id order so the last-admin
            // check cannot race a concurrent demote/deactivate.
            $lockStmt = $pdo->prepare(
                "SELECT id, role_id, status FROM users
                 WHERE id = ? OR role_id = ?
                 ORDER BY id ASC FOR UPDATE"
            );
            $lockStmt->execute([$id, $adminRoleId]);
            $existing = null;
            $activeAdmins = 0;
            foreach ($lockStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((int)$row['id'] === $id) {
                    $existing = $row;
                }
                if ((int)$row['role_id'] === $adminRoleId && $row['status'] === 'active') {
                    $activeAdmins++;
                }
            }
            if (!$existing) {
                Database::rollBack();
                Response::error('User not found.', 404);
                return;
            }
            if ((int)$existing['role_id'] === $adminRoleId && $existing['status'] === 'active'
                && $activeAdmins <= 1) {
                Database::rollBack();
                Response::error('The last active administrator cannot be deactivated.', 422);
                return;
            }
            $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$id]);
            self::purgePasskeys($pdo, $id);
            Auth::revokeAllSessions($id);
            // Direct audit insert in the same transaction (major 11):
            // every delete/deactivation is audited or it does not happen.
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DEACTIVATE_USER', 'Users', $id,
                "Deactivated user ID: {$id}", substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to deactivate user: ' . $e->getMessage());
            Response::error('Unable to deactivate user. Please try again.', 500);
            return;
        }

        Response::success(null, 'User deactivated successfully');
    }
}
