<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\Auth;
use App\Core\Database;
use App\Core\PhoneNumber;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use PDO;

/** Hawala public form (migration 037): private link + PIN, PENDING
 *  request, ADMIN approve -> existing hawala_orders. Hashes only. */
class HawalaFormController
{
    private static function tablesExist(PDO $pdo): bool
    {
        try {
            $s = $pdo->query("SHOW TABLES LIKE 'hawala_form_links'");
            return $s && $s->fetchColumn() !== false;
        } catch (\Throwable $e) { return false; }
    }
    private static function guard(PDO $pdo): bool
    {
        if (!self::tablesExist($pdo)) {
            Response::error('Hawala form is not set up on this server yet. Please run migration 037 first.', 409);
            return false;
        }
        return true;
    }
    private static function linkByToken(PDO $pdo, string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,128}$/', $token)) return null;
        $stmt = $pdo->prepare("SELECT * FROM hawala_form_links WHERE token_hash = ? COLLATE utf8mb4_unicode_ci LIMIT 1");
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Whether migration 040 has run (probe cached per request,
     *  same SHOW COLUMNS pattern as HawalaController). Until it
     *  has, submits still work, just without dedupe. */
    private static function idempotencyColumnExists(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'idempotency_key'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    /** Original request for (link, idempotency key), or null.
     *  $forUpdate makes it a current read inside the submit
     *  transaction so a just-committed concurrent winner is seen. */
    private static function findByIdempotencyKey(PDO $pdo, int $linkId, string $key, bool $forUpdate = false): ?array
    {
        $sql = "SELECT id, total_amount FROM hawala_requests WHERE link_id = ? AND idempotency_key = ? LIMIT 1";
        if ($forUpdate) $sql .= " FOR UPDATE";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$linkId, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function isUniqueViolation(\Throwable $e): bool
    {
        if ((string)$e->getCode() === '23000') return true;
        return $e instanceof \PDOException
            && isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062;
    }

    /** Replay answer for a duplicate submit: original id/total,
     *  200, duplicate flag, no new pending row. Exits. */
    private static function duplicateResponse(array $existing): void
    {
        Response::success(
            ['request_id' => (int)$existing['id'],
             'total_amount' => round((float)$existing['total_amount'], 2),
             'duplicate' => true],
            'Request already received. The shop will check and approve it before payment.',
            200
        );
    }

    // ---- ADMIN: form links ----
    public function listLinks(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $rows = $pdo->query(
            "SELECT l.id, l.branch_id, l.label, l.is_active, l.created_at, b.name AS branch_name,
                    (SELECT COUNT(*) FROM hawala_requests r WHERE r.link_id = l.id AND r.status = 'PENDING') AS pending_count
             FROM hawala_form_links l LEFT JOIN branches b ON b.id = l.branch_id ORDER BY l.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['id']=(int)$r['id']; $r['is_active']=(int)$r['is_active']; $r['pending_count']=(int)$r['pending_count']; }
        Response::success($rows);
    }

    public function createLink(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $client = trim((string)$request->body('label', ''));
        $pin = trim((string)$request->body('pin', ''));
        $branchId = (int)($request->body('branch_id') ?: $session['branchId']);
        if ($client === '') { Response::error('Enter a label, e.g. Saudi Assistant.', 422); return; }
        if (!preg_match('/^\d{4,6}$/', $pin)) { Response::error('PIN must be 4 to 6 digits.', 422); return; }
        // Validate the branch BEFORE touching the working link:
        // a bad/inactive branch must not deactivate the assistant's
        // current link and then fail the insert (M-06).
        $bs = $pdo->prepare("SELECT status FROM branches WHERE id = ? LIMIT 1");
        $bs->execute([$branchId]);
        $branchStatus = $bs->fetchColumn();
        if ($branchStatus === false) { Response::error('Selected branch does not exist. Choose a valid branch and try again.', 422); return; }
        if (strtoupper((string)$branchStatus) !== 'ACTIVE') { Response::error('Selected branch is not active. Choose an active branch and try again.', 422); return; }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pinHash = password_hash($pin, PASSWORD_DEFAULT);
        // ONE assistant link only: creating/regenerating deactivates
        // old. Deactivate + insert + audit in ONE transaction, so a
        // failed insert/audit rolls back and the old link keeps
        // working instead of leaving no active link at all.
        Database::beginTransaction();
        try {
            $pdo->prepare("UPDATE hawala_form_links SET is_active = 0 WHERE is_active = 1")->execute();
            $stmt = $pdo->prepare("INSERT INTO hawala_form_links (branch_id, label, token_hash, pin_hash, created_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$branchId, $client, hash('sha256', $token), $pinHash, (int)$session['userId']]);
            $linkId = (int)$pdo->lastInsertId();
            Auth::logAudit((int)$session['userId'], 'CREATE', 'hawala_form_link', $linkId, $client, $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) Database::rollBack(); throw $e; }
        // Raw token + PIN returned ONCE; only hashes are stored.
        Response::success(['id'=>$linkId,'label'=>$client,'token'=>$token,'pin'=>$pin,
            'form_path'=>'#/hawala-form/'.$token], 'Form link created. Copy it now, it will not be shown again.', 201);
    }

    public function deactivateLink(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $id = (int)($params['id'] ?? 0);
        $stmt = $pdo->prepare("UPDATE hawala_form_links SET is_active = 0 WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) { Response::error('Form link not found or already inactive.', 404); return; }
        Auth::logAudit((int)$session['userId'], 'DEACTIVATE', 'hawala_form_link', $id, null, $request->getClientIp());
        Response::success(null, 'Form link deactivated.');
    }

    // ---- PUBLIC ----
    public function publicInfo(Request $request, array $params = []): void
    {
        Auth::throttlePublic($request, 'hawala-form-info');
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $link = self::linkByToken($pdo, (string)($params['token'] ?? ''));
        if (!$link || !(int)$link['is_active']) { Response::error('This form link is not active. Please contact the shop.', 404); return; }
        Response::success(['label' => $link['label']]);
    }

    public function publicSubmit(Request $request, array $params = []): void
    {
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $token = (string)($params['token'] ?? '');
        $ip = $request->getClientIp();
        // Idempotency key (M-06): body field or Idempotency-Key
        // header. Optional so an old cached form without one still
        // works (absent = proceed without dedupe); when present it
        // must be 8-64 chars of [A-Za-z0-9_-] (UUIDs fit).
        $bodyKey = $request->body('idempotency_key');
        if ($bodyKey !== null && !is_string($bodyKey) && !is_int($bodyKey)) {
            Response::error('Idempotency key must be text of 8 to 64 characters (letters, digits, - and _).', 422); return;
        }
        $bodyKey = $bodyKey === null ? null : trim((string)$bodyKey);
        $headerKey = $request->header('idempotency-key');
        $headerKey = $headerKey === null ? null : trim($headerKey);
        if ($bodyKey !== null && $bodyKey !== '' && $headerKey !== null && $headerKey !== '' && $bodyKey !== $headerKey) {
            Response::error('Idempotency-Key header and idempotency_key field do not match.', 422); return;
        }
        $idempotencyKey = ($headerKey !== null && $headerKey !== '') ? $headerKey
            : (($bodyKey !== null && $bodyKey !== '') ? $bodyKey : null);
        if ($idempotencyKey !== null && !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $idempotencyKey)) {
            Response::error('Idempotency key must be 8 to 64 characters (letters, digits, - and _).', 422); return;
        }
        // Failure-only PIN throttle (M-06): peek the failure counts
        // before checking the PIN and hit() ONLY on failure, so a
        // correct PIN never consumes budget and busy legitimate use
        // cannot lock the assistant out. Per IP+token: 10 failures
        // / 15 min; per link ceiling (all IPs): 30 / 15 min. peek()
        // fails closed (PHP_INT_MAX) when no counter store works.
        $ipFailKey = 'hawala-form-pin-fail:' . hash('sha256', $token) . ':' . $ip;
        if (RateLimiter::peek($ipFailKey, 900) >= 10) {
            Response::error('Too many attempts. Please wait 15 minutes and try again.', 429); return;
        }
        $link = self::linkByToken($pdo, $token);
        if (!$link || !(int)$link['is_active']) {
            // Token guessing / dead-link probing counts as a
            // failure for this IP+token, as the old hit-before-
            // lookup throttle did.
            RateLimiter::hit($ipFailKey, 10, 900, true);
            Response::error('This form link is not active. Please contact the shop.', 404); return;
        }
        $linkFailKey = 'hawala-form-pin-fail-link:' . (int)$link['id'];
        if (RateLimiter::peek($linkFailKey, 900) >= 30) {
            Response::error('Too many attempts. Please wait 15 minutes and try again.', 429); return;
        }
        $pin = trim((string)$request->body('pin', ''));
        if (!password_verify($pin, (string)$link['pin_hash'])) {
            RateLimiter::hit($ipFailKey, 10, 900, true);
            RateLimiter::hit($linkFailKey, 30, 900, true);
            Response::error('Wrong PIN. Please check and try again.', 403); return;
        }
        // Validate ALL fields before the daily cap is counted, so
        // invalid attempts never burn the 50/day allowance (M-06).
        $sender = trim((string)$request->body('sender_name', ''));
        if ($sender === '') { Response::error('Enter the sender name.', 422); return; }
        $senderMobile = PhoneNumber::normalizePkMobile((string)$request->body('sender_mobile', ''));
        // Saudi numbers won't normalize as PK; accept 7-15 digit intl as-is.
        if ($senderMobile === null) {
            $rawMobile = preg_replace('/[^0-9+]/', '', (string)$request->body('sender_mobile', ''));
            if (preg_match('/^\+?[0-9]{7,15}$/', $rawMobile)) $senderMobile = $rawMobile;
        }
        if ($senderMobile === null) { Response::error('Enter a valid sender mobile number.', 422); return; }
        $note = trim((string)$request->body('note', '')) ?: null;
        $raw = $request->body('receivers');
        if (!is_array($raw) || count($raw) === 0) { Response::error('Add at least one receiver.', 422); return; }
        if (count($raw) > 100) { Response::error('At most 100 receivers per request.', 422); return; }
        $receivers = []; $total = 0.0;
        foreach (array_values($raw) as $i => $r) {
            $n = $i + 1;
            if (!is_array($r)) { Response::error("Receiver {$n} details are missing.", 422); return; }
            $name = trim((string)($r['receiver_name'] ?? $r['name'] ?? ''));
            $mobile = PhoneNumber::normalizePkMobile((string)($r['mobile'] ?? $r['receiver_mobile'] ?? ''));
            $address = trim((string)($r['address'] ?? '')) ?: null;
            $amount = round((float)($r['amount'] ?? 0), 2);
            if ($name === '') { Response::error("Enter receiver {$n} name.", 422); return; }
            if ($mobile === null) { Response::error("Enter a valid mobile number for receiver {$n} ({$name}), e.g. 03001234567.", 422); return; }
            if ($amount <= 0) { Response::error("Enter the amount for receiver {$n} ({$name}).", 422); return; }
            $receivers[] = [$name, $mobile, $address, $amount]; $total += $amount;
        }
        $total = round($total, 2);
        // Dedupe only when a key was sent AND migration 040 has run;
        // without the column the submit still works, just without
        // dedupe. A duplicate replays the original answer even if
        // today's cap is now full: it is not a new entry.
        $hasIdempotencyColumn = self::idempotencyColumnExists($pdo);
        $dedupe = $idempotencyKey !== null && $hasIdempotencyColumn;
        if ($dedupe) {
            $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey);
            if ($existing) { self::duplicateResponse($existing); return; }
        }
        $reqId = 0;
        Database::beginTransaction();
        try {
            // Lock the link row: serializes submits for this link so
            // dedupe recheck + daily-cap count + insert are atomic
            // against concurrent double-taps, and rechecks the link
            // is still active at insert time.
            $ls = $pdo->prepare("SELECT id, branch_id, is_active FROM hawala_form_links WHERE id = ? FOR UPDATE");
            $ls->execute([(int)$link['id']]);
            $locked = $ls->fetch(PDO::FETCH_ASSOC);
            if (!$locked || !(int)$locked['is_active']) {
                Database::rollBack();
                Response::error('This form link is not active. Please contact the shop.', 404); return;
            }
            if ($dedupe) {
                $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey, true);
                if ($existing) {
                    Database::rollBack();
                    self::duplicateResponse($existing); return;
                }
            }
            // Daily cap: 50 valid accepted entries per link per day
            // (database date, matching created_at). Counted from
            // the requests table itself, not a rate-limit bucket,
            // so only real entries count.
            $cs = $pdo->prepare("SELECT COUNT(*) FROM hawala_requests WHERE link_id = ? AND DATE(created_at) = CURDATE()");
            $cs->execute([(int)$link['id']]);
            if ((int)$cs->fetchColumn() >= 50) {
                Database::rollBack();
                Response::error('Daily limit reached for this form. Please contact the shop.', 429); return;
            }
            if ($hasIdempotencyColumn) {
                $stmt = $pdo->prepare("INSERT INTO hawala_requests (link_id, branch_id, sender_name, sender_mobile, total_amount, note, idempotency_key) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([(int)$link['id'], (int)$locked['branch_id'], $sender, $senderMobile, $total, $note, $idempotencyKey]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO hawala_requests (link_id, branch_id, sender_name, sender_mobile, total_amount, note) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([(int)$link['id'], (int)$locked['branch_id'], $sender, $senderMobile, $total, $note]);
            }
            $reqId = (int)$pdo->lastInsertId();
            $rs = $pdo->prepare("INSERT INTO hawala_request_receivers (request_id, receiver_name, mobile, address, amount) VALUES (?, ?, ?, ?, ?)");
            foreach ($receivers as $r) $rs->execute(array_merge([$reqId], $r));
            Database::commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) Database::rollBack();
            // Concurrent duplicate race backstop: the unique index
            // (link_id, idempotency_key) rejected our insert because
            // the winner committed first; replay the winner.
            if ($dedupe && self::isUniqueViolation($e)) {
                $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey);
                if ($existing) { self::duplicateResponse($existing); return; }
            }
            throw $e;
        }
        Response::success(['request_id'=>$reqId,'total_amount'=>$total,'duplicate'=>false],
            'Request received. The shop will check and approve it before payment.', 201);
    }

    // ---- ADMIN: pending requests ----
    public function listRequests(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $status = strtoupper(trim((string)$request->query('status', 'PENDING')));
        if (!in_array($status, ['PENDING','APPROVED','REJECTED','ALL'], true)) $status = 'PENDING';
        // Pagination (M-06): limit default 100, max 500; offset
        // default 0. Non-numeric input falls back to the defaults.
        $limitRaw = $request->query('limit');
        $limit = is_numeric($limitRaw) ? (int)$limitRaw : 100;
        $limit = max(1, min(500, $limit));
        $offsetRaw = $request->query('offset');
        $offset = is_numeric($offsetRaw) ? (int)$offsetRaw : 0;
        $offset = max(0, $offset);
        $where = $status !== 'ALL' ? " WHERE r.status = ? COLLATE utf8mb4_unicode_ci" : "";
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM hawala_requests r" . $where);
        $countStmt->execute($status !== 'ALL' ? [$status] : []);
        $total = (int)$countStmt->fetchColumn();
        $sql = "SELECT r.*, l.label, b.name AS branch_name FROM hawala_requests r
                JOIN hawala_form_links l ON l.id = r.link_id
                LEFT JOIN branches b ON b.id = r.branch_id"
                . $where
                . " ORDER BY r.id DESC LIMIT ? OFFSET ?";
        $stmt = $pdo->prepare($sql);
        $pos = 1;
        if ($status !== 'ALL') $stmt->bindValue($pos++, $status, PDO::PARAM_STR);
        $stmt->bindValue($pos++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($pos, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $recv = $pdo->prepare("SELECT * FROM hawala_request_receivers WHERE request_id = ? ORDER BY id");
        foreach ($rows as &$r) {
            $r['id']=(int)$r['id']; $r['total_amount']=(float)$r['total_amount'];
            // Never echo the client's idempotency key back (Response
            // also strips it centrally; belt and braces).
            unset($r['idempotency_key']);
            $recv->execute([(int)$r['id']]);
            $r['receivers'] = array_map(fn($x)=>['id'=>(int)$x['id'],'receiver_name'=>$x['receiver_name'],
                'mobile'=>$x['mobile'],'address'=>$x['address'],'amount'=>(float)$x['amount']],
                $recv->fetchAll(PDO::FETCH_ASSOC));
        }
        unset($r);
        $pending = (int)$pdo->query("SELECT COUNT(*) FROM hawala_requests WHERE status = 'PENDING' COLLATE utf8mb4_unicode_ci")->fetchColumn();
        Response::success($rows, '', 200, [
            'pending_count' => $pending,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'meta' => ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'pending_count' => $pending],
        ]);
    }

    public function approveRequest(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $id = (int)($params['id'] ?? 0);
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM hawala_requests WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]); $req = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$req) { Database::rollBack(); Response::error('Request not found.', 404); return; }
            if ($req['status'] !== 'PENDING') { Database::rollBack(); Response::error('This request is already ' . strtolower((string)$req['status']) . '.', 409); return; }
            $rs = $pdo->prepare("SELECT * FROM hawala_request_receivers WHERE request_id = ? ORDER BY id");
            $rs->execute([$id]); $receivers = $rs->fetchAll(PDO::FETCH_ASSOC);
            if (!$receivers) { Database::rollBack(); Response::error('Request has no receivers.', 422); return; }
            $total = round(array_sum(array_map(fn($r)=>(float)$r['amount'], $receivers)), 2);
            $note = trim('Online form request #' . $id . ($req['note'] ? ' — ' . $req['note'] : ''));
            $os = $pdo->prepare("INSERT INTO hawala_orders (branch_id, sender_name, sender_mobile, total_amount, order_date, note, created_by) VALUES (?, ?, ?, ?, CURDATE(), ?, ?)");
            $os->execute([(int)$req['branch_id'], $req['sender_name'], $req['sender_mobile'], $total, $note, (int)$session['userId']]);
            $orderId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO hawala_order_receivers (order_id, branch_id, receiver_name, receiver_mobile, receiver_address, amount, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
            foreach ($receivers as $r) $ins->execute([$orderId, (int)$req['branch_id'], $r['receiver_name'], $r['mobile'], $r['address'], (float)$r['amount'], (int)$session['userId']]);
            $pdo->prepare("UPDATE hawala_requests SET status='APPROVED', reviewed_by=?, reviewed_at=NOW(), approved_order_id=? WHERE id=?")
                ->execute([(int)$session['userId'], $orderId, $id]);
            // Audit inside the transaction (M-06): logAudit rethrows
            // while in a transaction, so a failed audit rolls the
            // approval back instead of committing it unaudited.
            Auth::logAudit((int)$session['userId'], 'APPROVE', 'hawala_request', $id, 'order ' . $orderId, $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) Database::rollBack(); throw $e; }
        Response::success(['request_id'=>$id,'order_id'=>$orderId], 'Request approved. Hawala order created.');
    }

    public function rejectRequest(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;
        $stmt = $pdo->prepare("UPDATE hawala_requests SET status='REJECTED', reviewed_by=?, reviewed_at=NOW(), reject_reason=? WHERE id=? AND status='PENDING' COLLATE utf8mb4_unicode_ci");
        $stmt->execute([(int)$session['userId'], $reason, $id]);
        if ($stmt->rowCount() === 0) { Response::error('Request not found or already reviewed.', 409); return; }
        Auth::logAudit((int)$session['userId'], 'REJECT', 'hawala_request', $id, $reason, $request->getClientIp());
        Response::success(null, 'Request rejected.');
    }
}
