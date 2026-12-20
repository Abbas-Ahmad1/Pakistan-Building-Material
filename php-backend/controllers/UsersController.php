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

        $name = trim((string)$request->body('name', ''));
        $username = trim((string)$request->body('username', ''));
        $email = trim((string)$request->body('email', ''));
        $password = (string)$request->body('password', '');
        $roleId = (int)$request->body('role_id', 2); // 1 = Admin, 2 = Cashier
        $branchId = (int)$request->body('branch_id', 1);

        if ($name === '' || $username === '' || $password === '') {
            Response::error('Name, username, and password are required.', 400);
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
        if (strlen($password) < 8) {
            Response::error('Password must be at least 8 characters.', 422);
            return;
        }
        if (!in_array($roleId, [1, 2], true)) {
            Response::error('Invalid role.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // Check unique username
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            Response::error('A user with this username already exists.', 400);
            return;
        }
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $emailCheck->execute([$email]);
        if ($emailCheck->fetch()) {
            Response::error('A user with this email address already exists.', 422);
            return;
        }

        $branchCheck = $pdo->prepare("SELECT status FROM branches WHERE id = ?");
        $branchCheck->execute([$branchId]);
        if ($branchCheck->fetchColumn() !== 'ACTIVE') {
            Response::error('Assigned branch must exist and be active.', 422);
            return;
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);

        $stmt = $pdo->prepare("
            INSERT INTO users (name, username, email, password_hash, role_id, branch_id, status)
            VALUES (?, ?, ?, ?, ?, ?, 'active')
        ");
        $stmt->execute([$name, $username, $email, $hash, $roleId, $branchId]);
        $id = (int)$pdo->lastInsertId();

        Auth::logAudit($session['userId'], 'CREATE_USER', 'Users', $id, "Created user: {$username}", $request->getClientIp());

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
        $user = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $user->execute([$id]);
        $existing = $user->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            Response::error('User not found.', 404);
            return;
        }

        $name = trim((string)$request->body('name', $existing['name']));
        $email = trim((string)$request->body('email', (string)$existing['email']));
        $roleId = (int)$request->body('role_id', $existing['role_id']);
        $branchId = (int)$request->body('branch_id', $existing['branch_id']);
        $status = $request->body('status', $existing['status']);
        $password = (string)$request->body('password', '');

        if (!in_array($roleId, [1, 2], true) || !in_array($status, ['active', 'inactive'], true)) {
            Response::error('Invalid role or status.', 422);
            return;
        }
        // users.email is NOT NULL UNIQUE (login identifier): clearing
        // it or reusing another user's email is a clear 422, never a
        // raw database error.
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email address is required for the user account.', 422);
            return;
        }
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $emailCheck->execute([$email, $id]);
        if ($emailCheck->fetch()) {
            Response::error('Another user with this email address already exists.', 422);
            return;
        }
        $branchCheck = $pdo->prepare("SELECT status FROM branches WHERE id = ?");
        $branchCheck->execute([$branchId]);
        if ($branchCheck->fetchColumn() !== 'ACTIVE') {
            Response::error('Assigned branch must exist and be active.', 422);
            return;
        }
        if ($password !== '' && strlen($password) < 8) {
            Response::error('Password must be at least 8 characters.', 422);
            return;
        }
        // Prevent lockout: an admin cannot demote/deactivate themselves,
        // and the last active admin cannot be demoted or deactivated.
        $isSelf = $id === (int)$session['userId'];
        $losesAdmin = (int)$existing['role_id'] === 1 && ($roleId !== 1 || $status !== 'active');
        if ($isSelf && $losesAdmin) {
            Response::error('You cannot demote or deactivate your own administrator account.', 422);
            return;
        }
        if ($losesAdmin) {
            $adminCount = (int)$pdo->query(
                "SELECT COUNT(*) FROM users WHERE role_id = 1 AND status = 'active'"
            )->fetchColumn();
            if ($adminCount <= 1) {
                Response::error('The last active administrator cannot be demoted or deactivated.', 422);
                return;
            }
        }

        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_BCRYPT);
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

        if ($password !== '' || $status !== $existing['status'] || $roleId !== (int)$existing['role_id'] || $branchId !== (int)$existing['branch_id']) {
            Auth::revokeAllSessions($id);
        }

        Auth::logAudit($session['userId'], 'UPDATE_USER', 'Users', $id, "Updated user: {$existing['username']}", $request->getClientIp());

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
        $existingStmt = $pdo->prepare("SELECT role_id, status FROM users WHERE id = ?");
        $existingStmt->execute([$id]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            Response::error('User not found.', 404);
            return;
        }
        if ((int)$existing['role_id'] === 1 && $existing['status'] === 'active') {
            $adminCount = (int)$pdo->query(
                "SELECT COUNT(*) FROM users WHERE role_id = 1 AND status = 'active'"
            )->fetchColumn();
            if ($adminCount <= 1) {
                Response::error('The last active administrator cannot be deactivated.', 422);
                return;
            }
        }
        $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$id]);
        Auth::revokeAllSessions($id);

        Auth::logAudit($session['userId'], 'DEACTIVATE_USER', 'Users', $id, "Deactivated user ID: {$id}", $request->getClientIp());

        Response::success(null, 'User deactivated successfully');
    }
}
