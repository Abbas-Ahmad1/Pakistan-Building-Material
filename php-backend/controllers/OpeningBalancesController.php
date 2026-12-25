<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

/**
 * Stage F: opening cash/bank balance per branch, recorded once at fresh
 * start from the physical register. One row per branch + account type;
 * ADMIN may correct it (audit logged). Informational only: it is shown
 * in the daily branch report as an opening figure and is never part of
 * net cash movement.
 */
class OpeningBalancesController
{
    /** GET /api/opening-balances */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $pdo = Database::getConnection();
        $sql = "SELECT ob.*, b.name AS branch_name, b.code AS branch_code
                FROM opening_balances ob
                JOIN branches b ON b.id = ob.branch_id";
        $args = [];
        if (!$isAdmin) {
            $sql .= " WHERE ob.branch_id = ?";
            $args[] = (int)$session['branchId'];
        }
        $sql .= " ORDER BY ob.branch_id ASC, ob.account_type ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['branch_id'] = (int)$r['branch_id'];
            $r['amount'] = (float)$r['amount'];
        }
        Response::success($rows);
    }

    /** POST /api/opening-balances (ADMIN only, upsert per branch+type) */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $branchId = (int)$request->body('branch_id', 0);
        $accountType = strtoupper(trim((string)$request->body('account_type', 'CASH')));
        $amountRaw = $request->body('amount');
        $amount = $amountRaw === null || $amountRaw === '' ? null : round((float)$amountRaw, 2);
        $balanceDate = trim((string)$request->body('balance_date', ''));
        if ($balanceDate === '') {
            $balanceDate = date('Y-m-d');
        }
        $notes = trim((string)$request->body('notes', '')) ?: null;

        if ($branchId <= 0 || !in_array($accountType, ['CASH', 'BANK'], true)
            || $amount === null || $amount < 0) {
            Response::error('Valid branch, account type (CASH/BANK) and amount >= 0 are required.', 422);
            return;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $balanceDate);
        if ($parsed === false || $parsed->format('Y-m-d') !== $balanceDate) {
            Response::error('balance_date must be a valid YYYY-MM-DD date.', 422);
            return;
        }
        // F-22: an opening balance is a past fresh-start figure; a
        // future date is a typo that would misplace it in reports.
        if ($balanceDate > date('Y-m-d')) {
            Response::error('balance_date cannot be in the future.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $branchStmt = $pdo->prepare("SELECT id FROM branches WHERE id = ? AND status = 'ACTIVE'");
        $branchStmt->execute([$branchId]);
        if (!$branchStmt->fetchColumn()) {
            Response::error('Branch must exist and be ACTIVE.', 422);
            return;
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "INSERT INTO opening_balances
                    (branch_id, account_type, amount, balance_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    amount = VALUES(amount), balance_date = VALUES(balance_date),
                    notes = VALUES(notes), created_by = VALUES(created_by)"
            )->execute([$branchId, $accountType, $amount, $balanceDate, $notes, (int)$session['userId']]);
            $idStmt = $pdo->prepare(
                "SELECT id FROM opening_balances WHERE branch_id = ? AND account_type = ?"
            );
            $idStmt->execute([$branchId, $accountType]);
            $id = (int)$idStmt->fetchColumn();
            // Audit inside the same transaction; failure rolls back.
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'SET_OPENING_BALANCE', 'OpeningBalances', ?, ?, ?)"
            )->execute([
                (int)$session['userId'], $id,
                "Opening {$accountType} balance branch {$branchId}: {$amount} on {$balanceDate}"
                    . ($notes ? " ({$notes})" : ''),
                $request->getClientIp(),
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Opening balance failed: ' . $e->getMessage());
            Response::error('Unable to save opening balance. Please try again.', 500);
            return;
        }

        Response::success([
            'id' => $id, 'branch_id' => $branchId, 'account_type' => $accountType,
            'amount' => $amount, 'balance_date' => $balanceDate, 'notes' => $notes,
        ], 'Opening balance saved.', 201);
    }
}
