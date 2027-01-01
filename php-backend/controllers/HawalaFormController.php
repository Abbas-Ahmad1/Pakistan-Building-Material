<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\Auth;
use App\Core\Database;
use App\Core\InputValidation;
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
            Response::error('Wadi-AL-Maidan Group form is not set up on this server yet. Please run migration 037 first.', 409);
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

    /** Whether the B-05 idempotency_payload_hash column exists
     *  (fresh database.sql; existing databases need a migration).
     *  Until it does, payload binding compares the stored
     *  request/receivers against the incoming validated payload. */
    private static function idempotencyHashColumnExists(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'idempotency_payload_hash'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    /** Whether migration 042 has run (riyal_rate column + nullable
     *  sender_mobile). Until it has, submits still work: the rate
     *  is validated but not stored, and an empty sender mobile is
     *  stored as '' to satisfy the old NOT NULL column. */
    private static function riyalRateColumnExists(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'riyal_rate'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    /** Whether migration 044 has run (Riyal-first form proof
     *  columns). Until it has, submits still convert Riyal -> Rs.
     *  server-side and store the Rs. amounts; only the entered
     *  Riyal proof is not kept. */
    private static function riyalAmountColumnsExist(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_request_receivers LIKE 'riyal_amount'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'riyal_total'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    /** Whether migration 045 has run (auto Riyal link columns).
     *  Until it has, approval still auto-records Riyal Received
     *  via the deterministic idempotency key; only the explicit
     *  source link columns are skipped. */
    private static function riyalAutoColumnsExist(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM riyal_transactions LIKE 'source_request_id'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    private static function riyalTableExists(PDO $pdo): bool
    {
        try {
            return (bool)$pdo->query("SHOW TABLES LIKE 'riyal_transactions'")->fetchColumn();
        } catch (\Throwable $e) { return false; }
    }

    /** Whether migration 046 has run (request-level payment
     *  method + account number on requests and orders). Until it
     *  has, Cash submits still work; a non-cash method is refused
     *  with a clear 409 rather than silently losing the account
     *  number the shop needs to pay into. */
    private static function paymentMethodColumnsExist(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'payment_method'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'payment_account_number'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_orders LIKE 'payment_method'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_orders LIKE 'payment_account_number'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    /** Whether migration 047 has run (optional proof picture
     *  columns on requests and orders). Until it has, submits
     *  without a picture work exactly as before; a submit WITH
     *  a picture is refused with a clear 409 rather than
     *  silently dropping the proof the assistant sent. */
    private static function proofColumnsExist(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'proof_filename'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_requests LIKE 'proof_mime'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_orders LIKE 'proof_filename'"
                )->fetchColumn() && (bool)$pdo->query(
                    "SHOW COLUMNS FROM hawala_orders LIKE 'proof_mime'"
                )->fetchColumn();
            } catch (\Throwable $e) { $exists = false; }
        }
        return $exists;
    }

    private const PROOF_MAX_BYTES = 5 * 1024 * 1024;
    private const PROOF_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Directory proof pictures live in: uploads/proofs/, next
     *  to the public product images but NOT public itself. The
     *  directory carries a deny-all .htaccess (shipped in the
     *  repo/zip and rewritten here if missing, e.g. a fresh
     *  server where only code was extracted), filenames are
     *  random, and the only way in is the ADMIN-only proof
     *  endpoint below. Returns the dir with trailing slash, or
     *  null when it cannot be created. */
    private static function proofDir(): ?string
    {
        $config = require __DIR__ . '/../config/config.php';
        $uploadDir = rtrim((string)($config['upload_dir'] ?? (__DIR__ . '/../uploads')), '/\\');
        $dir = $uploadDir . '/proofs/';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log('Proof picture refused: uploads/proofs directory could not be created.');
            return null;
        }
        // D-01: proof pictures are private documents. The
        // directory is 0700 and stored files 0600 (below), on top
        // of the deny-all .htaccess and random filenames, so no
        // other account on shared hosting can read them even if
        // the web-server rules are misconfigured. Tightening an
        // existing 0755 directory here covers upgrades; proof
        // files stored before this change need a one-time
        // chmod 0600 on the server.
        @chmod($dir, 0700);
        if (!is_file($dir . '.htaccess')) {
            @file_put_contents($dir . '.htaccess',
                "# Wadi-AL-Maidan Group proof pictures (migration 047): never served directly.\n"
                . "# Only the ADMIN-only /api/hawala/.../proof endpoint reads these.\n"
                . "Options -ExecCGI -Indexes\nRequire all denied\n");
        }
        if (!is_file($dir . 'index.html')) {
            @file_put_contents($dir . 'index.html', '');
        }
        return $dir;
    }

    /** Validate the OPTIONAL proof picture in $_FILES['proof'].
     *  Returns [file|null, mime|null, ext|null, error|null]:
     *  no file sent is [null, null, null, null] (picture is
     *  optional, never required). A sent file must be a real
     *  JPG/PNG/WEBP (finfo MIME cross-checked against the image
     *  header, same as product uploads) of at most 5MB; anything
     *  else is a visible 422 and nothing is stored. */
    private static function validateProofFile(): array
    {
        if (empty($_FILES['proof']) || !is_array($_FILES['proof'])) {
            return [null, null, null, null];
        }
        $file = $_FILES['proof'];
        $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            return [null, null, null, null];
        }
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return [null, null, null, 'Proof picture is too large. Maximum size is 5MB.'];
        }
        if ($uploadError !== UPLOAD_ERR_OK
            || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return [null, null, null, 'Proof picture upload was interrupted. Please try again.'];
        }
        if ((int)($file['size'] ?? 0) > self::PROOF_MAX_BYTES) {
            return [null, null, null, 'Proof picture is too large. Maximum size is 5MB.'];
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!is_string($mime) || !isset(self::PROOF_MIMES[$mime])
            || $imageInfo === false
            || ($imageInfo['mime'] ?? '') !== $mime) {
            return [null, null, null, 'Proof picture must be a JPG, PNG or WEBP image.'];
        }
        $width = (int)$imageInfo[0];
        $height = (int)$imageInfo[1];
        if ($width <= 0 || $height <= 0 || $width > 12000 || $height > 12000
            || $width * $height > 40000000) {
            return [null, null, null, 'Proof picture dimensions are too large. Please resize it and try again.'];
        }
        return [$file, $mime, self::PROOF_MIMES[$mime], null];
    }

    /** Store a validated proof picture under a random name,
     *  re-encoded through GD so EXIF/GPS and any embedded
     *  payload are stripped (fail-closed, same rule as product
     *  uploads: if it cannot be re-encoded it is not stored).
     *  Returns the stored filename, or null on failure. */
    private static function storeProofFile(array $file, string $mime, string $ext): ?string
    {
        $dir = self::proofDir();
        if ($dir === null) return null;
        if (!is_writable($dir)) {
            error_log('Proof picture refused: uploads/proofs directory is not writable.');
            return null;
        }
        $filename = 'proof_' . bin2hex(random_bytes(16)) . '.' . $ext;
        $tmpDestination = $dir . '.tmp_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!UploadController::stripMetadata($file['tmp_name'], $tmpDestination, $mime)) {
            // stripMetadata logs the exact reason (GD missing,
            // decode failure, write failure). Fail-closed: the
            // original is never stored unstripped.
            error_log('Proof picture refused: metadata strip failed for ' . $mime . '.');
            if (is_file($tmpDestination)) @unlink($tmpDestination);
            return null;
        }
        if (!rename($tmpDestination, $dir . $filename)) {
            error_log('Proof picture refused: could not move stored file into uploads/proofs.');
            @unlink($tmpDestination);
            return null;
        }
        @chmod($dir . $filename, 0600); // D-01 private proof file
        return $filename;
    }

    private static function deleteProofFile(?string $filename): void
    {
        if ($filename === null || $filename === '') return;
        $dir = self::proofDir();
        if ($dir !== null && preg_match('/^proof_[0-9a-f]{32}\.(?:jpg|png|webp)$/', $filename)) {
            @unlink($dir . $filename);
        }
    }

    /** Stream a stored proof picture to an ADMIN. The filename
     *  comes from the DB row (never from the URL) and must match
     *  the exact random-name shape before it touches the disk. */
    private static function serveProof(?string $filename, ?string $mime): void
    {
        if ($filename === null || $filename === ''
            || !preg_match('/^proof_[0-9a-f]{32}\.(?:jpg|png|webp)$/', $filename)
            || $mime === null || !isset(self::PROOF_MIMES[$mime])) {
            Response::error('No proof picture attached.', 404);
            return;
        }
        $dir = self::proofDir();
        $path = $dir === null ? null : $dir . $filename;
        if ($path === null || !is_file($path)) {
            Response::error('Proof picture file is missing on the server.', 404);
            return;
        }
        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($path));
            header('Content-Disposition: inline; filename="proof.' . self::PROOF_MIMES[$mime] . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
        }
        readfile($path);
    }

    /** Canonical payment method for the whole request. Missing
     *  (old cached form) defaults to CASH; labels from the form
     *  dropdown are accepted. Null = invalid value. */
    private static function normalizePaymentMethod($raw): ?string
    {
        if ($raw === null || $raw === '') return 'CASH';
        if (!is_string($raw) && !is_int($raw)) return null;
        $key = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$raw) ?? '');
        return match ($key) {
            'CASH' => 'CASH',
            'BANK', 'BANKACCOUNT' => 'BANK',
            'JAZZCASH' => 'JAZZCASH',
            'EASYPAISA' => 'EASYPAISA',
            default => null,
        };
    }

    private static function paymentMethodLabel(string $method): string
    {
        return match ($method) {
            'BANK' => 'Bank Account',
            'JAZZCASH' => 'JazzCash',
            'EASYPAISA' => 'Easypaisa',
            default => 'Cash',
        };
    }

    /** Validate/normalize the account number for a non-cash
     *  method. Returns [normalized|null, error|null]. Bank:
     *  Pakistani IBAN (PK + 22) or 8-24 digit account number,
     *  spaces/hyphens ignored. JazzCash/Easypaisa: PK mobile
     *  03xxxxxxxxx. Cash needs no number and stores none. */
    private static function normalizePaymentAccount(string $method, $raw): array
    {
        if ($method === 'CASH') return [null, null];
        $label = self::paymentMethodLabel($method);
        if (!is_string($raw) && !is_int($raw)) {
            return [null, "Enter the {$label} account number."];
        }
        $value = trim((string)$raw);
        if ($value === '') return [null, "Enter the {$label} account number."];
        if (strlen($value) > 64) return [null, "Enter a valid {$label} account number."];
        if ($method === 'BANK') {
            $compact = strtoupper(preg_replace('/[\s-]+/', '', $value) ?? '');
            if (preg_match('/^PK\d{2}[A-Z]{4}[A-Z0-9]{16}$/', $compact)
                || preg_match('/^\d{8,24}$/', $compact)) {
                return [$compact, null];
            }
            return [null, 'Enter a valid Bank Account number or IBAN (e.g. PK36SCBL0000001123456702).'];
        }
        $mobile = PhoneNumber::normalizePkMobile($value);
        if ($mobile === null) {
            return [null, "Enter a valid {$label} number, e.g. 03001234567."];
        }
        return [$mobile, null];
    }

    /** Original request for (link, idempotency key), or null.
     *  $forUpdate makes it a current read inside the submit
     *  transaction so a just-committed concurrent winner is seen. */
    private static function findByIdempotencyKey(PDO $pdo, int $linkId, string $key, bool $forUpdate = false): ?array
    {
        $hashCol = self::idempotencyHashColumnExists($pdo)
            ? ', idempotency_payload_hash' : '';
        $sql = "SELECT id, total_amount{$hashCol} FROM hawala_requests WHERE link_id = ? AND idempotency_key = ? LIMIT 1";
        if ($forUpdate) $sql .= " FOR UPDATE";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$linkId, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Decimal string normalized to 2dp without float rounding. */
    private static function decimal2($value): ?string
    {
        if ($value === null || $value === '') return null;
        $parts = explode('.', trim((string)$value), 2);
        if (!preg_match('/^-?[0-9]+$/', $parts[0])) return (string)$value;
        return $parts[0] . '.' . str_pad(substr($parts[1] ?? '', 0, 2), 2, '0');
    }

    /**
     * B-05 payload binding: a reused idempotency key must carry
     * the SAME validated payload as the original request, else
     * 409 -- never a silent replay that loses the new entry.
     * With the hash column this is one hash_equals (the hash
     * covers the proof picture bytes too; the PIN is never in
     * it). Without it (pre-migration) or for a legacy NULL hash,
     * the stored request/receivers are compared field by field
     * (proof compared by presence/mime only there).
     * Returns true when the payload matches.
     */
    private static function payloadMatches(PDO $pdo, array $existing, string $payloadHash, array $canonical): bool
    {
        $storedHash = $existing['idempotency_payload_hash'] ?? null;
        if (is_string($storedHash) && $storedHash !== '') {
            return hash_equals($storedHash, $payloadHash);
        }
        $stmt = $pdo->prepare("SELECT * FROM hawala_requests WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$existing['id']]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$req) return false;
        $rs = $pdo->prepare(
            "SELECT receiver_name, mobile, address, amount"
            . (self::riyalAmountColumnsExist($pdo) ? ", riyal_amount" : "")
            . " FROM hawala_request_receivers WHERE request_id = ? ORDER BY id"
        );
        $rs->execute([(int)$existing['id']]);
        $storedReceivers = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $storedReceivers[] = [
                'name' => $r['receiver_name'],
                'mobile' => $r['mobile'],
                'address' => ($r['address'] ?? '') !== '' ? $r['address'] : null,
                'amount' => self::decimal2($r['amount']),
                'riyal_amount' => isset($r['riyal_amount']) ? self::decimal2($r['riyal_amount']) : null,
            ];
        }
        $stored = [
            'sender_name' => $req['sender_name'],
            'sender_mobile' => ($req['sender_mobile'] ?? '') !== '' ? $req['sender_mobile'] : null,
            'riyal_rate' => isset($req['riyal_rate']) && $req['riyal_rate'] !== null
                ? sprintf('%.4F', (float)$req['riyal_rate']) : null,
            'note' => ($req['note'] ?? '') !== '' ? $req['note'] : null,
            'payment_method' => self::normalizePaymentMethod($req['payment_method'] ?? null) ?? 'CASH',
            'payment_account_number' => ($req['payment_account_number'] ?? '') !== ''
                ? $req['payment_account_number'] : null,
            'receivers' => $storedReceivers,
            'proof_mime' => $req['proof_mime'] ?? null,
        ];
        $incoming = $canonical;
        unset($incoming['proof_hash']);
        // Fields the stored row predates (NULL rate / riyal proof)
        // cannot be verified; drop them from both sides rather
        // than 409ing a genuine retry of an old request.
        if ($stored['riyal_rate'] === null) {
            unset($stored['riyal_rate'], $incoming['riyal_rate']);
        }
        foreach ($stored['receivers'] as $i => $r) {
            if ($r['riyal_amount'] === null && isset($incoming['receivers'][$i])) {
                unset($stored['receivers'][$i]['riyal_amount'],
                      $incoming['receivers'][$i]['riyal_amount']);
            }
        }
        return $stored === $incoming;
    }

    /** 409 answer for same key + different payload. */
    private static function payloadConflict(): void
    {
        Response::error(
            'This form submission key was already used with different details. '
            . 'Please reload the form and send the new request again.',
            409
        );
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
        // L-09/L-18: strict text/branch parsing — an array label
        // used to become the literal "Array", an over-length one
        // a 500, and branch_id=abc silently fell back to the
        // session branch. All are visible 422s now.
        $client = InputValidation::text($request, 'label', 150);
        $pin = InputValidation::text($request, 'pin', 6);
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if ($client === null) { Response::error('Label must be text of at most 150 characters.', 422); return; }
        if ($pin === null) { Response::error('PIN must be 4 to 6 digits.', 422); return; }
        if (!$branchOk) { Response::error('branch_id must be a valid branch number.', 422); return; }
        $branchId = $requestedBranch ?? (int)$session['branchId'];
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
        $id = InputValidation::positiveId($params['id'] ?? null);
        if ($id === null) { Response::error('Form link not found or already inactive.', 404); return; }
        // B-11: deactivate + audit in ONE transaction (create /
        // approve already were); a failed audit rolls back.
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE hawala_form_links SET is_active = 0 WHERE id = ? AND is_active = 1");
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 0) {
                Database::rollBack();
                Response::error('Form link not found or already inactive.', 404);
                return;
            }
            Auth::logAudit((int)$session['userId'], 'DEACTIVATE', 'hawala_form_link', $id, null, $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) Database::rollBack();
            throw $e;
        }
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
        // D-02 per-IP volume throttle for the public submit:
        // every call costs a link lookup and (with a live token)
        // a bcrypt PIN verify, and valid-PIN calls can create
        // pending rows, so total volume per IP is capped before
        // any of that work, successes included. Generous for the
        // one assistant (50 accepted/day across all links) and shared NATs;
        // fail-closed like the other public auth buckets.
        if (!RateLimiter::hit('hawala-form-submit:' . $request->getClientIp(),
                RateLimiter::limitFromEnv('RATE_LIMIT_HAWALA_FORM_PER_MINUTE', 30), 60, true)) {
            Response::error('Too many attempts. Please wait a minute and try again.', 429); return;
        }
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        // Optional proof picture (migration 047): with a picture
        // the form submits multipart, fields as one JSON `payload`
        // next to the `proof` file. Swap the decoded payload in
        // as the body so every validation below sees exactly the
        // same shape as the plain JSON submit (which is unchanged
        // when no picture is attached).
        $payloadRaw = $request->body('payload');
        if (is_string($payloadRaw) && trim($payloadRaw) !== '') {
            if (strlen($payloadRaw) > 1048576) {
                Response::error('Form data is too large. Please try again.', 422); return;
            }
            $payload = json_decode($payloadRaw, true);
            if (!is_array($payload)) {
                Response::error('Form data could not be read. Please try again.', 422); return;
            }
            $request->setBodyParams($payload);
        }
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
        // Failure-only PIN throttle (M-06 + B-01): hit() the
        // failure buckets BEFORE verifying the PIN -- atomically,
        // so a parallel burst cannot all pass a peek() and guess
        // at once -- and release() both when the PIN is correct,
        // so successes never consume the failure budget and busy
        // legitimate use cannot lock the assistant out. Per
        // IP+token: 10 failures / 15 min; per link ceiling (all
        // IPs): 30 / 15 min. Fail-closed when no counter store
        // works.
        $ipFailKey = 'hawala-form-pin-fail:' . hash('sha256', $token) . ':' . $ip;
        $link = self::linkByToken($pdo, $token);
        if (!$link || !(int)$link['is_active']) {
            // Token guessing / dead-link probing counts as a
            // failure for this IP+token.
            if (!RateLimiter::hit($ipFailKey, 10, 900, true)) {
                Response::error('Too many attempts. Please wait 15 minutes and try again.', 429); return;
            }
            Response::error('This form link is not active. Please contact the shop.', 404); return;
        }
        $linkFailKey = 'hawala-form-pin-fail-link:' . (int)$link['id'];
        if (!RateLimiter::hit($ipFailKey, 10, 900, true)) {
            Response::error('Too many attempts. Please wait 15 minutes and try again.', 429); return;
        }
        if (!RateLimiter::hit($linkFailKey, 30, 900, true)) {
            RateLimiter::release($ipFailKey, 900);
            Response::error('Too many attempts. Please wait 15 minutes and try again.', 429); return;
        }
        $pin = InputValidation::text($request, 'pin', 6);
        if ($pin === null) $pin = ''; // non-text PIN: falls into the counted wrong-PIN path below
        if (!password_verify($pin, (string)$link['pin_hash'])) {
            // Both reservations stay: they are the recorded failure.
            Response::error('Wrong PIN. Please check and try again.', 403); return;
        }
        RateLimiter::release($ipFailKey, 900);
        RateLimiter::release($linkFailKey, 900);
        // B-05 valid-PIN throttle: knowing the PIN must not mean
        // unlimited submit volume (pending-request spam / proof
        // upload flooding) from one IP or against one link. The
        // 50/day accepted cap still applies on top; this only
        // slows bursts, including invalid-field retries.
        if (!RateLimiter::hit('hawala-form-valid:' . (int)$link['id'] . ':' . $ip,
                RateLimiter::limitFromEnv('RATE_LIMIT_HAWALA_FORM_VALID_PER_MINUTE', 20), 60, true)
            || !RateLimiter::hit('hawala-form-valid-link:' . (int)$link['id'],
                RateLimiter::limitFromEnv('RATE_LIMIT_HAWALA_FORM_VALID_LINK_PER_MINUTE', 30), 60, true)) {
            Response::error('Too many attempts. Please wait a minute and try again.', 429); return;
        }
        // Validate ALL fields before the daily cap is counted, so
        // invalid attempts never burn the 50/day allowance (M-06).
        $sender = InputValidation::text($request, 'sender_name', 150);
        if ($sender === null) { Response::error('Sender name must be text of at most 150 characters.', 422); return; }
        if ($sender === '') { Response::error('Enter the sender name.', 422); return; }
        // Sender mobile is OPTIONAL (Abbas, 2026-12-31): empty is
        // fine, but a provided number must be valid.
        $senderMobileRaw = InputValidation::text($request, 'sender_mobile', 20);
        if ($senderMobileRaw === null) { Response::error('Enter a valid sender mobile number, or leave it empty.', 422); return; }
        $senderMobile = null;
        if ($senderMobileRaw !== '') {
            $senderMobile = PhoneNumber::normalizePkMobile($senderMobileRaw);
            // Saudi numbers won't normalize as PK; accept 7-15 digit intl as-is.
            if ($senderMobile === null) {
                $rawMobile = preg_replace('/[^0-9+]/', '', $senderMobileRaw);
                if (preg_match('/^\+?[0-9]{7,15}$/', $rawMobile)) $senderMobile = $rawMobile;
            }
            if ($senderMobile === null) { Response::error('Enter a valid sender mobile number, or leave it empty.', 422); return; }
        }
        // Current Riyal rate (Rs. per Riyal): proof of the rate the
        // assistant collected at. Required, sane range only.
        // L-09: strict rate — '74abc' used to pass is_numeric
        // checks downstream as 74 and INF (JSON 1e999) reached
        // the DECIMAL column as a 500.
        $riyalRate = InputValidation::decimalRate($request->body('riyal_rate'), 4, 1000.0);
        if ($riyalRate === null) { Response::error('Enter a valid Riyal rate (Rs. per Riyal), e.g. 74.50.', 422); return; }
        $note = InputValidation::text($request, 'note', 255);
        if ($note === null) { Response::error('Note must be text of at most 255 characters.', 422); return; }
        $note = $note ?: null;
        // Payment method for the WHOLE request (Abbas, 2027-01-01):
        // Cash needs no number; Bank/JazzCash/Easypaisa require a
        // valid account number, checked here so a blank/invalid
        // number is a visible 422 and never a pending request the
        // shop cannot pay.
        $paymentMethod = self::normalizePaymentMethod($request->body('payment_method'));
        if ($paymentMethod === null) {
            Response::error('Select a payment method: Cash, Bank Account, JazzCash or Easypaisa.', 422); return;
        }
        [$paymentAccount, $paymentAccountError] = self::normalizePaymentAccount(
            $paymentMethod, $request->body('payment_account_number'));
        if ($paymentAccountError !== null) { Response::error($paymentAccountError, 422); return; }
        $raw = $request->body('receivers');
        if (!is_array($raw) || count($raw) === 0) { Response::error('Add at least one receiver.', 422); return; }
        if (count($raw) > 100) { Response::error('At most 100 receivers per request.', 422); return; }
        // L-09: strict receiver fields in integer cents.
        // '100abc' used to record Rs. 100, an array name became
        // "Array", INF/over-length values 500'd on insert, and
        // the float total could drift a paisa from the rows.
        // Amount/total columns are DECIMAL(12,2).
        $receivers = []; $totalCents = 0; $totalRiyalCents = 0;
        // Riyal-first (Abbas, 2026-12-31): the assistant enters
        // each receiver in Riyal and the server converts at the
        // entered rate, Rs. = Riyal x rate, rounded to 2dp per
        // receiver (integer arithmetic: riyal cents x rate scaled
        // by 10000, half-up). A client-sent Rs. amount is never
        // trusted when riyal_amount is present. An old cached
        // Rs.-first form (amount only) still works: Rs. is taken
        // as entered and the Riyal proof is derived at the rate.
        $rateScaled = (int)round($riyalRate * 10000);
        foreach (array_values($raw) as $i => $r) {
            $n = $i + 1;
            if (!is_array($r)) { Response::error("Receiver {$n} details are missing.", 422); return; }
            $name = InputValidation::textValue($r['receiver_name'] ?? $r['name'] ?? null, 150);
            $mobileRaw = InputValidation::textValue($r['mobile'] ?? $r['receiver_mobile'] ?? null, 20);
            $address = InputValidation::textValue($r['address'] ?? null, 255);
            if ($name === null) { Response::error("Receiver {$n} name must be text of at most 150 characters.", 422); return; }
            if ($name === '') { Response::error("Enter receiver {$n} name.", 422); return; }
            $mobile = $mobileRaw === null ? null : PhoneNumber::normalizePkMobile($mobileRaw);
            if ($mobile === null) { Response::error("Enter a valid mobile number for receiver {$n} ({$name}), e.g. 03001234567.", 422); return; }
            if ($address === null) { Response::error("Receiver {$n} address must be text of at most 255 characters.", 422); return; }
            if (array_key_exists('riyal_amount', $r) && $r['riyal_amount'] !== null && $r['riyal_amount'] !== '') {
                $riyalCents = InputValidation::moneyCents($r['riyal_amount'], 99999999999);
                if ($riyalCents === null || $riyalCents <= 0) { Response::error("Enter a valid Riyal amount for receiver {$n} ({$name}), e.g. 1000 or 1000.50.", 422); return; }
                $amountCents = intdiv($riyalCents * $rateScaled + 5000, 10000);
            } else {
                $amountCents = InputValidation::moneyCents($r['amount'] ?? null, 999999999999);
                if ($amountCents === null || $amountCents <= 0) { Response::error("Enter a valid Riyal amount for receiver {$n} ({$name}), e.g. 1000 or 1000.50.", 422); return; }
                $riyalCents = intdiv($amountCents * 10000 + intdiv($rateScaled, 2), $rateScaled);
            }
            if ($amountCents <= 0) { Response::error("Riyal amount for receiver {$n} ({$name}) is too small at this rate.", 422); return; }
            $totalCents += $amountCents;
            $totalRiyalCents += $riyalCents;
            if ($totalCents > 999999999999) { Response::error('Total amount is too large. Split this into two requests.', 422); return; }
            // Bind as exact decimal strings: a float bind of a
            // large DECIMAL(12,2) amount can round at bind time.
            $receivers[] = [$name, $mobile, $address ?: null,
                sprintf('%d.%02d', intdiv($amountCents, 100), $amountCents % 100),
                sprintf('%d.%02d', intdiv($riyalCents, 100), $riyalCents % 100)];
        }
        $total = $totalCents / 100;
        $totalRiyal = $totalRiyalCents / 100;
        // Optional proof picture: validated only after the PIN
        // and every field passed, so a wrong PIN or invalid entry
        // never stores a file. No picture = exactly as before.
        [$proofFile, $proofMime, $proofExt, $proofError] = self::validateProofFile();
        if ($proofError !== null) { Response::error($proofError, 422); return; }
        $hasProofColumns = self::proofColumnsExist($pdo);
        if ($proofFile !== null && !$hasProofColumns) {
            Response::error('Proof picture is not set up on this server yet. Please run migration 047 first, or send without a picture.', 409); return;
        }
        // B-05 canonical validated payload bound to the
        // idempotency key. Built from normalized values only
        // (never the PIN/token), so a retry that spells the same
        // entry the same way hashes identically, and any changed
        // sender/receiver/amount/rate/payment/proof is a 409
        // instead of a silent replay of the first request.
        $canonicalPayload = [
            'sender_name' => $sender,
            'sender_mobile' => $senderMobile,
            'riyal_rate' => sprintf('%.4F', $riyalRate),
            'note' => $note,
            'payment_method' => $paymentMethod,
            'payment_account_number' => $paymentAccount,
            'receivers' => array_map(static fn(array $r) => [
                'name' => $r[0], 'mobile' => $r[1], 'address' => $r[2],
                'amount' => $r[3], 'riyal_amount' => $r[4],
            ], $receivers),
            'proof_mime' => $proofFile !== null ? $proofMime : null,
            'proof_hash' => $proofFile !== null
                ? hash_file('sha256', $proofFile['tmp_name']) : null,
        ];
        $payloadHash = hash('sha256', (string)json_encode(
            $canonicalPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // Dedupe only when a key was sent AND migration 040 has run;
        // without the column the submit still works, just without
        // dedupe. A duplicate replays the original answer even if
        // today's cap is now full: it is not a new entry.
        $hasIdempotencyColumn = self::idempotencyColumnExists($pdo);
        $dedupe = $idempotencyKey !== null && $hasIdempotencyColumn;
        if ($dedupe) {
            $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey);
            if ($existing) {
                if (!self::payloadMatches($pdo, $existing, $payloadHash, $canonicalPayload)) {
                    self::payloadConflict(); return;
                }
                self::duplicateResponse($existing); return;
            }
        }
        $reqId = 0;
        $storedProofFilename = null;
        Database::beginTransaction();
        try {
            // Lock ALL link rows in id order: the daily cap is
            // across every link (R-21), so submits on different
            // links must serialize against each other too, in a
            // consistent order that cannot deadlock. Also
            // rechecks this link is still active at insert time.
            $ls = $pdo->query(
                "SELECT id, branch_id, is_active FROM hawala_form_links ORDER BY id ASC FOR UPDATE"
            );
            $locked = null;
            foreach ($ls->fetchAll(PDO::FETCH_ASSOC) as $linkRow) {
                if ((int)$linkRow['id'] === (int)$link['id']) {
                    $locked = $linkRow;
                    break;
                }
            }
            if (!$locked || !(int)$locked['is_active']) {
                Database::rollBack();
                Response::error('This form link is not active. Please contact the shop.', 404); return;
            }
            if ($dedupe) {
                $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey, true);
                if ($existing) {
                    $matches = self::payloadMatches($pdo, $existing, $payloadHash, $canonicalPayload);
                    Database::rollBack();
                    if (!$matches) { self::payloadConflict(); return; }
                    self::duplicateResponse($existing); return;
                }
            }
            // R-21 daily cap: 50 valid entries per day across ALL
            // form links (database date, matching created_at) —
            // regenerating a link must not reset the assistant's
            // allowance. REJECTED requests do not count (the shop
            // turned them away; they were never accepted work),
            // PENDING/APPROVED do. Counted from the requests
            // table itself, not a rate-limit bucket.
            $cs = $pdo->query(
                "SELECT COUNT(*) FROM hawala_requests
                 WHERE DATE(created_at) = CURDATE()
                   AND UPPER(status) <> 'REJECTED'"
            );
            if ((int)$cs->fetchColumn() >= 50) {
                Database::rollBack();
                Response::error('Daily limit reached for this form. Please contact the shop.', 429); return;
            }
            $hasRiyalRateColumn = self::riyalRateColumnExists($pdo);
            // Pre-042 the column is NOT NULL, so store '' for no
            // mobile; post-042 store a real NULL.
            $mobileToStore = $senderMobile ?? ($hasRiyalRateColumn ? null : '');
            $cols = ['link_id', 'branch_id', 'sender_name', 'sender_mobile', 'total_amount', 'note'];
            $vals = [(int)$link['id'], (int)$locked['branch_id'], $sender, $mobileToStore,
                sprintf('%d.%02d', intdiv($totalCents, 100), $totalCents % 100), $note];
            if ($hasRiyalRateColumn) { $cols[] = 'riyal_rate'; $vals[] = $riyalRate; }
            $hasRiyalAmountColumns = self::riyalAmountColumnsExist($pdo);
            if ($hasRiyalAmountColumns) { $cols[] = 'riyal_total'; $vals[] = sprintf('%d.%02d', intdiv($totalRiyalCents, 100), $totalRiyalCents % 100); }
            if ($hasIdempotencyColumn) { $cols[] = 'idempotency_key'; $vals[] = $idempotencyKey; }
            if ($hasIdempotencyColumn && self::idempotencyHashColumnExists($pdo)) {
                $cols[] = 'idempotency_payload_hash';
                $vals[] = $idempotencyKey !== null ? $payloadHash : null;
            }
            $hasPaymentMethodColumns = self::paymentMethodColumnsExist($pdo);
            if (!$hasPaymentMethodColumns && $paymentMethod !== 'CASH') {
                Database::rollBack();
                Response::error('Bank/JazzCash/Easypaisa payment is not set up on this server yet. Please run migration 046 first, or select Cash.', 409); return;
            }
            if ($hasPaymentMethodColumns) {
                $cols[] = 'payment_method'; $vals[] = $paymentMethod;
                $cols[] = 'payment_account_number'; $vals[] = $paymentAccount;
            }
            // Proof picture file is stored inside the transaction
            // window below; the row carries its random filename.
            // If storing fails the whole submit rolls back, so a
            // pending request never claims a proof that is not
            // there, and a stored file never outlives a failed
            // submit (deleted on rollback paths).
            if ($proofFile !== null) {
                $storedProofFilename = self::storeProofFile($proofFile, (string)$proofMime, (string)$proofExt);
                if ($storedProofFilename === null) {
                    Database::rollBack();
                    Response::error('Proof picture could not be saved on the server. Please try a different JPG, PNG or WEBP image, or send without a picture.', 422); return;
                }
                $cols[] = 'proof_filename'; $vals[] = $storedProofFilename;
                $cols[] = 'proof_mime'; $vals[] = $proofMime;
            }
            $stmt = $pdo->prepare("INSERT INTO hawala_requests (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
            $stmt->execute($vals);
            $reqId = (int)$pdo->lastInsertId();
            if ($hasRiyalAmountColumns) {
                $rs = $pdo->prepare("INSERT INTO hawala_request_receivers (request_id, receiver_name, mobile, address, amount, riyal_amount) VALUES (?, ?, ?, ?, ?, ?)");
                foreach ($receivers as $r) $rs->execute(array_merge([$reqId], $r));
            } else {
                $rs = $pdo->prepare("INSERT INTO hawala_request_receivers (request_id, receiver_name, mobile, address, amount) VALUES (?, ?, ?, ?, ?)");
                foreach ($receivers as $r) $rs->execute([$reqId, $r[0], $r[1], $r[2], $r[3]]);
            }
            Database::commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) Database::rollBack();
            // A stored proof file must not outlive a failed submit.
            self::deleteProofFile($storedProofFilename);
            // Concurrent duplicate race backstop: the unique index
            // (link_id, idempotency_key) rejected our insert because
            // the winner committed first; replay the winner.
            if ($dedupe && self::isUniqueViolation($e)) {
                $existing = self::findByIdempotencyKey($pdo, (int)$link['id'], $idempotencyKey);
                if ($existing) {
                    if (!self::payloadMatches($pdo, $existing, $payloadHash, $canonicalPayload)) {
                        self::payloadConflict(); return;
                    }
                    self::duplicateResponse($existing); return;
                }
            }
            throw $e;
        }
        Response::success(['request_id'=>$reqId,'total_amount'=>$total,'total_riyal'=>$totalRiyal,'riyal_rate'=>$riyalRate,'duplicate'=>false,
            'payment_method'=>$paymentMethod,'payment_account_number'=>$paymentAccount,
            'has_proof'=>$storedProofFilename !== null],
            'Request received. The shop will check and approve it before payment.', 201);
    }

    // ---- ADMIN: pending requests ----
    public function listRequests(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        // L-18: an unknown status/limit/offset is a visible 422,
        // not a silent fallback to PENDING/page 1 that looks like
        // "no requests". Absent parameters keep their defaults.
        $statusRaw = $request->query('status', 'PENDING');
        $status = is_string($statusRaw) ? strtoupper(trim($statusRaw)) : '';
        if (!in_array($status, ['PENDING','APPROVED','REJECTED','ALL'], true)) {
            Response::error('status must be PENDING, APPROVED, REJECTED or ALL.', 422); return;
        }
        $limit = InputValidation::pagination($request->query('limit'), 100, 1, 500);
        $offset = InputValidation::pagination($request->query('offset'), 0, 0, PHP_INT_MAX);
        if ($limit === null || $offset === null) {
            Response::error('limit and offset must be whole numbers (limit at least 1, offset at least 0).', 422); return;
        }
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
        // L-16: one receivers query for the whole page (was one
        // per request: up to 101 queries at the default limit).
        $receiversByRequest = [];
        if ($rows !== []) {
            $requestIds = array_map(fn($r) => (int)$r['id'], $rows);
            $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
            $recv = $pdo->prepare(
                "SELECT * FROM hawala_request_receivers WHERE request_id IN ({$placeholders}) ORDER BY id"
            );
            $recv->execute($requestIds);
            foreach ($recv->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $receiversByRequest[(int)$x['request_id']][] = [
                    'id'=>(int)$x['id'],'receiver_name'=>$x['receiver_name'],
                    'mobile'=>$x['mobile'],'address'=>$x['address'],'amount'=>(float)$x['amount'],
                    'riyal_amount'=>isset($x['riyal_amount']) && $x['riyal_amount'] !== null ? (float)$x['riyal_amount'] : null,
                ];
            }
        }
        foreach ($rows as &$r) {
            $r['id']=(int)$r['id']; $r['total_amount']=(float)$r['total_amount'];
            $r['riyal_rate'] = isset($r['riyal_rate']) && $r['riyal_rate'] !== null ? (float)$r['riyal_rate'] : null;
            $r['riyal_total'] = isset($r['riyal_total']) && $r['riyal_total'] !== null ? (float)$r['riyal_total'] : null;
            if (($r['sender_mobile'] ?? '') === '') $r['sender_mobile'] = null;
            // Pre-046 requests have no columns: they are Cash.
            $r['payment_method'] = self::normalizePaymentMethod($r['payment_method'] ?? null) ?? 'CASH';
            $r['payment_account_number'] = ($r['payment_account_number'] ?? '') !== ''
                ? $r['payment_account_number'] : null;
            // Proof picture (migration 047): ADMIN sees only that
            // one is attached; the stored filename never leaves
            // the API (Response also strips it centrally) and the
            // picture itself comes from the ADMIN-only endpoint.
            $r['has_proof'] = !empty($r['proof_filename']);
            unset($r['proof_filename'], $r['proof_mime']);
            // Never echo the client's idempotency key back (Response
            // also strips it centrally; belt and braces).
            unset($r['idempotency_key'], $r['idempotency_payload_hash']);
            $r['receivers'] = $receiversByRequest[$r['id']] ?? [];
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
        $id = InputValidation::positiveId($params['id'] ?? null);
        if ($id === null) { Response::error('Request not found.', 404); return; }
        $orderId = 0;
        $riyalAuto = null;
        $riyalAutoWarning = null;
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
            $rateNote = '';
            if (!empty($req['riyal_rate']) && (float)$req['riyal_rate'] > 0) {
                $rateText = rtrim(rtrim(number_format((float)$req['riyal_rate'], 4, '.', ''), '0'), '.');
                $rateNote = !empty($req['riyal_total']) && (float)$req['riyal_total'] > 0
                    ? ' | ' . number_format((float)$req['riyal_total'], 2) . ' Riyal at Rs. ' . $rateText . ' per Riyal'
                    : ' | Riyal rate Rs. ' . $rateText . ' per Riyal (approx. '
                        . number_format($total / (float)$req['riyal_rate'], 2) . ' Riyal)';
            }
            $note = trim('Online form request #' . $id . ($req['note'] ? ' — ' . $req['note'] : '') . $rateNote);
            // Approval copies the request-level payment method +
            // account number onto the order (migration 046).
            $orderPaymentMethod = self::normalizePaymentMethod($req['payment_method'] ?? null) ?? 'CASH';
            $orderPaymentAccount = ($req['payment_account_number'] ?? '') !== ''
                ? (string)$req['payment_account_number'] : null;
            $orderCols = ['branch_id', 'sender_name', 'sender_mobile', 'total_amount', 'order_date', 'note', 'created_by'];
            $orderVals = [(int)$req['branch_id'], $req['sender_name'], ($req['sender_mobile'] ?? '') !== '' ? $req['sender_mobile'] : null, $total, $note, (int)$session['userId']];
            // order_date is CURDATE() in SQL, not a bound value:
            // keep the placeholder list aligned by building it
            // alongside the columns.
            $orderMarks = ['?', '?', '?', '?', 'CURDATE()', '?', '?'];
            if (self::paymentMethodColumnsExist($pdo)) {
                $orderCols[] = 'payment_method'; $orderVals[] = $orderPaymentMethod; $orderMarks[] = '?';
                $orderCols[] = 'payment_account_number'; $orderVals[] = $orderPaymentAccount; $orderMarks[] = '?';
            }
            // Approval also copies the optional proof picture
            // (migration 047) so it stays viewable on the order.
            $orderHasProof = self::proofColumnsExist($pdo) && !empty($req['proof_filename']);
            if (self::proofColumnsExist($pdo)) {
                $orderCols[] = 'proof_filename'; $orderVals[] = $orderHasProof ? (string)$req['proof_filename'] : null; $orderMarks[] = '?';
                $orderCols[] = 'proof_mime'; $orderVals[] = $orderHasProof ? ($req['proof_mime'] ?? null) : null; $orderMarks[] = '?';
            }
            $os = $pdo->prepare("INSERT INTO hawala_orders (" . implode(', ', $orderCols) . ") VALUES (" . implode(', ', $orderMarks) . ")");
            $os->execute($orderVals);
            $orderId = (int)$pdo->lastInsertId();
            // L-16: one multi-row insert for all receivers (was
            // one INSERT per receiver, up to 100 per approval).
            $tuples = implode(', ', array_fill(0, count($receivers), '(?, ?, ?, ?, ?, ?, ?)'));
            $ins = $pdo->prepare("INSERT INTO hawala_order_receivers (order_id, branch_id, receiver_name, receiver_mobile, receiver_address, amount, created_by) VALUES {$tuples}");
            $insValues = [];
            foreach ($receivers as $r) {
                array_push($insValues, $orderId, (int)$req['branch_id'], $r['receiver_name'], $r['mobile'], $r['address'], (float)$r['amount'], (int)$session['userId']);
            }
            $ins->execute($insValues);
            $pdo->prepare("UPDATE hawala_requests SET status='APPROVED', reviewed_by=?, reviewed_at=NOW(), approved_order_id=? WHERE id=?")
                ->execute([(int)$session['userId'], $orderId, $id]);
            // Auto Riyal Received (Abbas/client, 2026-12-31): the
            // assistant collected this Riyal in Saudi, so approval
            // records it as received at the entered rate; selling
            // stays manual. Same transaction as the approval, so
            // order + Riyal row commit or roll back together.
            // Idempotent twice over: deterministic idempotency_key
            // (unique) and, post-045, UNIQUE source_request_id.
            // Requests without Riyal proof (pre-042/044) skip.
            $riyalRate = isset($req['riyal_rate']) && $req['riyal_rate'] !== null ? (float)$req['riyal_rate'] : 0.0;
            $riyalTotal = isset($req['riyal_total']) && $req['riyal_total'] !== null ? (float)$req['riyal_total'] : 0.0;
            if ($riyalTotal <= 0 && $riyalRate > 0) {
                $riyalTotal = round($total / $riyalRate, 2);
            }
            // R-21: a skipped auto-Riyal entry must warn loudly —
            // approval succeeding silently without the Riyal
            // receipt understates Riyal held until someone notices.
            if ($riyalTotal <= 0 || $riyalRate <= 0) {
                $riyalAutoWarning = 'Riyal was NOT recorded as received: this request has no Riyal amount/rate proof. Record the Riyal receipt manually in the Riyal section.';
            } elseif (!self::riyalTableExists($pdo)) {
                $riyalAutoWarning = 'Riyal was NOT recorded as received: the Riyal module is not set up on this server yet (migration 043). Record the Riyal receipt manually once it is set up.';
            }
            if ($riyalTotal > 0 && $riyalRate > 0 && self::riyalTableExists($pdo)) {
                $autoKey = 'hawala-form-request-' . $id;
                $autoNote = 'Auto — form request #' . $id . ' (order #' . $orderId . ')';
                $autoHash = hash('sha256', $id . '|' . $orderId . '|' . $riyalTotal . '|' . $riyalRate . '|' . $total);
                if (self::riyalAutoColumnsExist($pdo)) {
                    $autoStmt = $pdo->prepare(
                        "INSERT IGNORE INTO riyal_transactions
                            (branch_id, type, riyal_amount, rate, rs_amount, txn_date, note,
                             source_request_id, source_order_id, created_by,
                             idempotency_key, idempotency_request_hash)
                         VALUES (?, 'RECEIVED', ?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?)"
                    );
                    $autoStmt->execute([
                        (int)$req['branch_id'], $riyalTotal, $riyalRate, $total, $autoNote,
                        $id, $orderId, (int)$session['userId'], $autoKey, $autoHash,
                    ]);
                } else {
                    $autoStmt = $pdo->prepare(
                        "INSERT IGNORE INTO riyal_transactions
                            (branch_id, type, riyal_amount, rate, rs_amount, txn_date, note,
                             created_by, idempotency_key, idempotency_request_hash)
                         VALUES (?, 'RECEIVED', ?, ?, ?, CURDATE(), ?, ?, ?, ?)"
                    );
                    $autoStmt->execute([
                        (int)$req['branch_id'], $riyalTotal, $riyalRate, $total, $autoNote,
                        (int)$session['userId'], $autoKey, $autoHash,
                    ]);
                }
                $autoRowStmt = $pdo->prepare(
                    "SELECT id, riyal_amount, rate, rs_amount, status FROM riyal_transactions
                     WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1"
                );
                $autoRowStmt->execute([$autoKey]);
                $autoRow = $autoRowStmt->fetch(PDO::FETCH_ASSOC);
                if ($autoRow) {
                    $riyalAuto = [
                        'id' => (int)$autoRow['id'],
                        'riyal_amount' => (float)$autoRow['riyal_amount'],
                        'rate' => (float)$autoRow['rate'],
                        'rs_amount' => (float)$autoRow['rs_amount'],
                        'status' => $autoRow['status'],
                        'source_request_id' => $id,
                        'source_order_id' => $orderId,
                    ];
                    if (strtoupper((string)($autoRow['status'] ?? '')) === 'VOID') {
                        $riyalAutoWarning = 'Riyal was NOT recorded as received: the earlier auto Riyal entry for this request was voided. Record the Riyal receipt manually in the Riyal section if the Riyal was actually received.';
                    }
                    if ($autoStmt->rowCount() > 0) {
                        Auth::logAudit((int)$session['userId'], 'CREATE_RIYAL_RECEIVED', 'Wadi-AL-Maidan Group', (int)$autoRow['id'],
                            'Auto received ' . number_format($riyalTotal, 2) . ' Riyal at Rs. '
                            . number_format($riyalRate, 4) . ' per Riyal = Rs. ' . number_format($total, 2)
                            . ' (form request #' . $id . ', order #' . $orderId . ')',
                            $request->getClientIp());
                    }
                } else {
                    $riyalAutoWarning = 'Riyal was NOT recorded as received: the auto entry could not be created. Record the Riyal receipt manually in the Riyal section.';
                }
            }
            // Audit inside the transaction (M-06): logAudit rethrows
            // while in a transaction, so a failed audit rolls the
            // approval back instead of committing it unaudited.
            Auth::logAudit((int)$session['userId'], 'APPROVE', 'hawala_request', $id, 'order ' . $orderId, $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) Database::rollBack(); throw $e; }
        Response::success(
            ['request_id'=>$id,'order_id'=>$orderId,'riyal_auto'=>$riyalAuto,
             'riyal_auto_warning'=>$riyalAutoWarning,
             'payment_method'=>$orderPaymentMethod ?? 'CASH',
             'payment_account_number'=>$orderPaymentAccount ?? null,
             'has_proof'=>$orderHasProof ?? false],
            ($riyalAuto && $riyalAutoWarning === null)
                ? 'Request approved. Wadi-AL-Maidan Group order created and ' . number_format($riyalAuto['riyal_amount'], 2) . ' Riyal recorded as received.'
                : 'Request approved. Wadi-AL-Maidan Group order created.'
                    . ($riyalAutoWarning !== null ? ' WARNING: ' . $riyalAutoWarning : '')
        );
    }

    /** GET /api/hawala/requests/{id}/proof — ADMIN only.
     *  Cashiers cannot view proof pictures at all (403), and
     *  there is no public/guessable URL: the stored filename
     *  never leaves the server. */
    public function requestProof(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        if (!self::proofColumnsExist($pdo)) {
            Response::error('No proof picture attached.', 404); return;
        }
        $stmt = $pdo->prepare("SELECT proof_filename, proof_mime FROM hawala_requests WHERE id = ? LIMIT 1");
        $stmt->execute([InputValidation::positiveId($params['id'] ?? null) ?? 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { Response::error('Request not found.', 404); return; }
        self::serveProof($row['proof_filename'] ?? null, $row['proof_mime'] ?? null);
    }

    /** GET /api/hawala/orders/{id}/proof — ADMIN only, same
     *  rule as the request proof above. */
    public function orderProof(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        if (!self::proofColumnsExist($pdo)) {
            Response::error('No proof picture attached.', 404); return;
        }
        $stmt = $pdo->prepare("SELECT proof_filename, proof_mime FROM hawala_orders WHERE id = ? LIMIT 1");
        $stmt->execute([InputValidation::positiveId($params['id'] ?? null) ?? 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { Response::error('Order not found.', 404); return; }
        self::serveProof($row['proof_filename'] ?? null, $row['proof_mime'] ?? null);
    }

    public function rejectRequest(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request); Auth::requireAdmin($session);
        $pdo = Database::getConnection(); if (!self::guard($pdo)) return;
        $id = InputValidation::positiveId($params['id'] ?? null);
        if ($id === null) { Response::error('Request not found or already reviewed.', 409); return; }
        // Reason stays optional (the admin prompt says so), but a
        // non-text/over-length one is a 422, not "Array"/a 500.
        $reason = InputValidation::text($request, 'reason', 255);
        if ($reason === null) { Response::error('Reject reason must be text of at most 255 characters.', 422); return; }
        $reason = $reason ?: null;
        // B-11: reject + audit in ONE transaction; a failed
        // audit rolls the rejection back to PENDING.
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE hawala_requests SET status='REJECTED', reviewed_by=?, reviewed_at=NOW(), reject_reason=? WHERE id=? AND status='PENDING' COLLATE utf8mb4_unicode_ci");
            $stmt->execute([(int)$session['userId'], $reason, $id]);
            if ($stmt->rowCount() === 0) {
                Database::rollBack();
                Response::error('Request not found or already reviewed.', 409);
                return;
            }
            Auth::logAudit((int)$session['userId'], 'REJECT', 'hawala_request', $id, $reason, $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) Database::rollBack();
            throw $e;
        }
        Response::success(null, 'Request rejected.');
    }
}
