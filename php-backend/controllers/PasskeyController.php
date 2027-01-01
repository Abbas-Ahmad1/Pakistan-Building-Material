<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\InputValidation;
use App\Core\Policy;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\WebAuthn;
use PDO;

/**
 * ADMIN-only fingerprint / passkey (WebAuthn) login.
 *
 * Abbas's rule (2027-01-01): fingerprint is for the ADMIN's own
 * device only. Cashier accounts can never register or use a
 * passkey — enforced here on every endpoint, not just hidden in
 * the UI — because the shop counter computer is shared and
 * accountability there needs per-person passwords. Password login
 * is unchanged and always remains the fallback.
 *
 * Flow: ADMIN signs in with password, registers this device from
 * Settings (platform authenticator, discoverable credential, user
 * verification required). Afterwards the login page offers
 * "Login with Fingerprint": usernameless assertion, server
 * verifies challenge/origin/RP/signature, then issues the same
 * session shape as password login.
 *
 * Challenges are server-side rows (migration 048), single-use and
 * 5-minute expiry, looked up by the hash of the challenge inside
 * clientDataJSON. Before migration 048 every endpoint answers a
 * clear 409; password login is never affected.
 */
class PasskeyController
{
    private const CHALLENGE_TTL_SECONDS = 300;
    private const MAX_CREDENTIALS_PER_USER = 10;
    private const NOT_READY = 'Fingerprint login is not set up on this server yet (migration 048 pending). Please sign in with your password.';

    // ---- helpers -----------------------------------------------------

    private function tablesReady(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'passkey_credentials'");
            if (!$stmt || !$stmt->fetch()) {
                return false;
            }
            $stmt = $pdo->query("SHOW TABLES LIKE 'passkey_challenges'");
            return (bool)($stmt && $stmt->fetch());
        } catch (\Throwable $e) {
            error_log('Passkey table probe failed: ' . $e->getMessage());
            return false;
        }
    }

    /** RP ID = request host without port; origin = scheme://host[:port]. */
    private function rpIdAndOrigin(): array
    {
        $hostPort = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        $host = $hostPort;
        if (preg_match('/^(.+):(\d+)$/', $hostPort, $m)) {
            $host = $m[1];
        }
        $host = trim($host, '[]');
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $scheme = $isHttps ? 'https' : 'http';
        return [$host, $scheme . '://' . $hostPort];
    }

    private function issueChallenge(PDO $pdo, string $purpose, ?int $userId): string
    {
        $challenge = random_bytes(32);
        // Opportunistic cleanup so expired rows never pile up.
        $pdo->exec('DELETE FROM passkey_challenges WHERE expires_at < NOW()');
        $stmt = $pdo->prepare(
            'INSERT INTO passkey_challenges (challenge_hash, purpose, user_id, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))'
        );
        $stmt->execute([
            hash('sha256', $challenge),
            $purpose,
            $userId,
            self::CHALLENGE_TTL_SECONDS,
        ]);
        return WebAuthn::base64UrlEncode($challenge);
    }

    /**
     * Consume a challenge exactly once. The delete commits on its
     * own (autocommit), BEFORE the caller's transaction, so even a
     * later verification failure burns the challenge and a replayed
     * assertion finds nothing. Returns the bound user id for
     * register challenges, null for login; throws unknown/expired.
     */
    private function consumeChallenge(PDO $pdo, string $purpose, string $challengeB64Url): ?int
    {
        $challengeBytes = WebAuthn::base64UrlDecode($challengeB64Url);
        $stmt = $pdo->prepare(
            'SELECT id, user_id FROM passkey_challenges
             WHERE challenge_hash = ? AND purpose = ? AND expires_at > NOW()'
        );
        $stmt->execute([hash('sha256', $challengeBytes), $purpose]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \InvalidArgumentException('Challenge unknown or expired');
        }
        $delete = $pdo->prepare('DELETE FROM passkey_challenges WHERE id = ?');
        $delete->execute([(int)$row['id']]);
        if ($delete->rowCount() !== 1) {
            // A concurrent request consumed it first.
            throw new \InvalidArgumentException('Challenge already used');
        }
        return $row['user_id'] === null ? null : (int)$row['user_id'];
    }

    private function requireAdminSession(Request $request): array
    {
        $session = Auth::requireAuth($request);
        if (($session['role'] ?? '') !== 'ADMIN') {
            Response::error('Fingerprint login is available for the administrator account only.', 403);
            exit;
        }
        return $session;
    }

    private function rateLimit(Request $request, string $bucket, int $perMinute): bool
    {
        return RateLimiter::hit(
            'auth:passkey:' . $bucket . ':' . $request->getClientIp(),
            RateLimiter::limitFromEnv('RATE_LIMIT_PASSKEY_PER_MINUTE', $perMinute),
            60,
            true
        );
    }


    /**
     * Registering or removing a fingerprint device is a credential
     * change, so it needs the current password again (same rule as
     * change-password): a stolen session alone must not be able to
     * add the attacker's finger. Failures share the change-password
     * lockout bucket shape under a passkey key.
     */
    private function verifyCurrentPassword(Request $request, PDO $pdo, array $session): bool
    {
        $current = (string)$request->stringBody('current_password', '');
        $attemptKey = 'passkey-password:' . (int)$session['userId'];
        $ip = $request->getClientIp();
        // B-01 reserve-before-check: insert the attempt first and
        // count including it, so a parallel burst cannot all pass
        // the lockout check before any failure is recorded. At
        // most 5 reservations see a count within the cap;
        // over-cap rows delete themselves so locked retries do
        // not extend the window. Fail closed when the attempts
        // store is unavailable.
        $reservationId = 0;
        try {
            $pdo->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, 0)')
                ->execute([$attemptKey, $ip]);
            $reservationId = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM login_attempts
                 WHERE username = ? AND ip_address = ? AND success = 0
                   AND attempted_at > (NOW() - INTERVAL 15 MINUTE)'
            );
            $stmt->execute([$attemptKey, $ip]);
            if ((int)$stmt->fetchColumn() > 5) {
                $pdo->prepare('DELETE FROM login_attempts WHERE id = ?')
                    ->execute([$reservationId]);
                Response::error('Too many failed attempts. Please try again later.', 429);
                return false;
            }
        } catch (\Throwable $e) {
            error_log('Passkey password rate-limit unavailable (failing closed): ' . $e->getMessage());
            Response::error('Too many failed attempts. Please try again later.', 429);
            return false;
        }
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([(int)$session['userId']]);
        $hash = $stmt->fetchColumn();
        if ($current === '' || !$hash || !password_verify($current, (string)$hash)) {
            // The reservation row is the recorded failure.
            Response::error('Current password is incorrect. Fingerprint devices can only be changed with your password.', 401);
            return false;
        }
        // Correct password: refund the reservation (prior real
        // failures still count, as before).
        try {
            $pdo->prepare('DELETE FROM login_attempts WHERE id = ?')
                ->execute([$reservationId]);
        } catch (\Throwable $ignored) {
        }
        return true;
    }

    // ---- registration (ADMIN, signed in) -----------------------------

    /** POST /api/auth/passkey/register/options */
    public function registerOptions(Request $request, array $params = []): void
    {
        $session = $this->requireAdminSession($request);
        if (!$this->rateLimit($request, 'register-options', 30)) {
            Response::error('Too many requests. Please try again shortly.', 429);
            return;
        }
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        [$rpId] = $this->rpIdAndOrigin();
        if ($rpId === '') {
            Response::error('Fingerprint login is unavailable on this host.', 409);
            return;
        }
        $stmt = $pdo->prepare('SELECT credential_id FROM passkey_credentials WHERE user_id = ?');
        $stmt->execute([(int)$session['userId']]);
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($existing) >= self::MAX_CREDENTIALS_PER_USER) {
            Response::error('Too many fingerprint devices registered. Remove an old device first.', 409);
            return;
        }
        $challenge = $this->issueChallenge($pdo, 'register', (int)$session['userId']);
        Response::success([
            'challenge' => $challenge,
            'rp' => ['id' => $rpId, 'name' => 'Pakistan Building Materials POS'],
            'user' => [
                // Discoverable credential: the authenticator stores
                // this handle and returns it at login, so no
                // username needs to be typed.
                'id' => WebAuthn::base64UrlEncode((string)(int)$session['userId']),
                'name' => (string)$session['username'],
                'displayName' => (string)$session['name'],
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],   // ES256
                ['type' => 'public-key', 'alg' => -257], // RS256
            ],
            'timeout' => 60000,
            'attestation' => 'none',
            'authenticatorSelection' => [
                'authenticatorAttachment' => 'platform',
                'residentKey' => 'required',
                'requireResidentKey' => true,
                'userVerification' => 'required',
            ],
            'excludeCredentials' => array_map(
                static fn($id) => ['type' => 'public-key', 'id' => (string)$id],
                $existing
            ),
        ]);
    }

    /** POST /api/auth/passkey/register/verify */
    public function registerVerify(Request $request, array $params = []): void
    {
        $session = $this->requireAdminSession($request);
        if (!$this->rateLimit($request, 'register-verify', 20)) {
            Response::error('Too many requests. Please try again shortly.', 429);
            return;
        }
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        if (!$this->verifyCurrentPassword($request, $pdo, $session)) {
            return;
        }
        [$rpId, $origin] = $this->rpIdAndOrigin();
        $deviceName = trim((string)$request->stringBody('device_name', ''));
        if ($deviceName === '') {
            $deviceName = 'This device';
        }
        $deviceName = mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '', $deviceName) ?: 'This device', 0, 100);
        $transports = $request->body('transports', []);
        $transports = is_array($transports)
            ? substr(implode(',', array_filter(array_map(
                static fn($t) => is_string($t) ? preg_replace('/[^a-z-]/', '', $t) : '',
                $transports
            ))), 0, 100)
            : '';

        try {
            $clientDataJson = WebAuthn::base64UrlDecode((string)$request->stringBody('client_data_json', ''));
            $attestationObject = WebAuthn::base64UrlDecode((string)$request->stringBody('attestation_object', ''));
            $clientData = json_decode($clientDataJson, true);
            $challenge = is_array($clientData) ? (string)($clientData['challenge'] ?? '') : '';

            $boundUserId = $this->consumeChallenge($pdo, 'register', $challenge);
            $pdo->beginTransaction();
            if ($boundUserId !== (int)$session['userId']) {
                throw new \InvalidArgumentException('Challenge belongs to another account');
            }
            WebAuthn::verifyClientData($clientDataJson, 'webauthn.create', $challenge, $origin);
            $verified = WebAuthn::verifyRegistration($attestationObject, $rpId);
            $credentialId = WebAuthn::base64UrlEncode($verified['credential_id']);
            // D-08: defence in depth beside WebAuthn's raw-length
            // cap — the stored/looked-up form must fit VARCHAR(512).
            if (strlen($credentialId) > 512) {
                throw new \InvalidArgumentException('Credential id too long');
            }

            // The id the browser reported must be the attested one.
            $reportedId = (string)$request->stringBody('credential_id', '');
            if ($reportedId !== '' && !hash_equals($credentialId, $reportedId)) {
                throw new \InvalidArgumentException('Credential id mismatch');
            }
            $countStmt = $pdo->prepare('SELECT COUNT(*) FROM passkey_credentials WHERE user_id = ?');
            $countStmt->execute([(int)$session['userId']]);
            if ((int)$countStmt->fetchColumn() >= self::MAX_CREDENTIALS_PER_USER) {
                $pdo->rollBack();
                Response::error('Too many fingerprint devices registered. Remove an old device first.', 409);
                return;
            }
            $stmt = $pdo->prepare(
                'INSERT INTO passkey_credentials
                    (user_id, credential_id, public_key_pem, sign_count, device_name, transports)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                (int)$session['userId'],
                $credentialId,
                $verified['public_key_pem'],
                $verified['sign_count'],
                $deviceName,
                $transports !== '' ? $transports : null,
            ]);
            $recordId = (int)$pdo->lastInsertId();
            Auth::logAudit((int)$session['userId'], 'PASSKEY_REGISTER', 'Auth', $recordId,
                "Fingerprint device registered: {$deviceName}", $request->getClientIp());
            $pdo->commit();
        } catch (\InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Passkey registration refused: ' . $e->getMessage());
            Response::error('Fingerprint registration could not be verified. Please try again.', 422);
            return;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Unique credential id: this device is already registered.
            if ((string)$e->getCode() === '23000') {
                Response::error('This device is already registered for fingerprint login.', 409);
                return;
            }
            error_log('Passkey registration failed: ' . $e->getMessage());
            Response::error('Fingerprint registration failed. Please try again.', 500);
            return;
        }
        Response::success(['id' => $recordId, 'device_name' => $deviceName],
            'Fingerprint login registered for this device.', 201);
    }

    /** GET /api/auth/passkey/credentials (ADMIN own devices) */
    public function listCredentials(Request $request, array $params = []): void
    {
        $session = $this->requireAdminSession($request);
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        $stmt = $pdo->prepare(
            'SELECT id, device_name, transports, created_at, last_used_at
             FROM passkey_credentials WHERE user_id = ? ORDER BY id ASC'
        );
        $stmt->execute([(int)$session['userId']]);
        $rows = array_map(static fn(array $row) => [
            'id' => (int)$row['id'],
            'device_name' => $row['device_name'],
            'transports' => $row['transports'],
            'created_at' => $row['created_at'],
            'last_used_at' => $row['last_used_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        Response::success($rows);
    }

    /** DELETE /api/auth/passkey/credentials/{id} (ADMIN own device) */
    public function deleteCredential(Request $request, array $params = []): void
    {
        $session = $this->requireAdminSession($request);
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        if (!$this->verifyCurrentPassword($request, $pdo, $session)) {
            return;
        }
        $id = InputValidation::positiveId($params['id'] ?? null);
        if ($id === null) {
            Response::error('Fingerprint device not found.', 404);
            return;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT device_name FROM passkey_credentials WHERE id = ? AND user_id = ? FOR UPDATE'
            );
            $stmt->execute([$id, (int)$session['userId']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->rollBack();
                Response::error('Fingerprint device not found.', 404);
                return;
            }
            $pdo->prepare('DELETE FROM passkey_credentials WHERE id = ?')->execute([$id]);
            Auth::logAudit((int)$session['userId'], 'PASSKEY_REMOVE', 'Auth', $id,
                "Fingerprint device removed: {$row['device_name']}", $request->getClientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Passkey removal failed: ' . $e->getMessage());
            Response::error('Could not remove the fingerprint device. Please try again.', 500);
            return;
        }
        Response::success(null, 'Fingerprint device removed. Password login still works.');
    }

    // ---- login (public, usernameless) --------------------------------

    /** POST /api/auth/passkey/login/options */
    public function loginOptions(Request $request, array $params = []): void
    {
        if (!$this->rateLimit($request, 'login-options', 30)) {
            Response::error('Too many requests. Please try again shortly.', 429);
            return;
        }
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        [$rpId] = $this->rpIdAndOrigin();
        if ($rpId === '') {
            Response::error('Fingerprint login is unavailable on this host.', 409);
            return;
        }
        // No allowCredentials: discoverable credential on the device
        // picks the account. Whether any credential exists is not
        // revealed here.
        $challenge = $this->issueChallenge($pdo, 'login', null);
        Response::success([
            'challenge' => $challenge,
            'rpId' => $rpId,
            'timeout' => 60000,
            'userVerification' => 'required',
        ]);
    }

    /** POST /api/auth/passkey/login/verify */
    public function loginVerify(Request $request, array $params = []): void
    {
        $ip = $request->getClientIp();
        if (!$this->rateLimit($request, 'login-verify', 20)) {
            Response::error('Too many fingerprint attempts. Please try again shortly.', 429);
            return;
        }
        $pdo = Database::getConnection();
        if (!$this->tablesReady($pdo)) {
            Response::error(self::NOT_READY, 409);
            return;
        }
        [$rpId, $origin] = $this->rpIdAndOrigin();

        try {
            $credentialId = (string)$request->stringBody('credential_id', '');
            if ($credentialId === '' || strlen($credentialId) > 512) {
                throw new \InvalidArgumentException('Credential id missing');
            }
            $clientDataJson = WebAuthn::base64UrlDecode((string)$request->stringBody('client_data_json', ''));
            $authenticatorData = WebAuthn::base64UrlDecode((string)$request->stringBody('authenticator_data', ''));
            $signature = WebAuthn::base64UrlDecode((string)$request->stringBody('signature', ''));
            $userHandle = (string)$request->stringBody('user_handle', '');
            $clientData = json_decode($clientDataJson, true);
            $challenge = is_array($clientData) ? (string)($clientData['challenge'] ?? '') : '';

            // Single-use challenge first, burned in autocommit: any
            // failure after this still consumes it, so assertions
            // cannot be replayed or probed against one challenge.
            $this->consumeChallenge($pdo, 'login', $challenge);
            $pdo->beginTransaction();
            WebAuthn::verifyClientData($clientDataJson, 'webauthn.get', $challenge, $origin);

            $stmt = $pdo->prepare(
                'SELECT c.id, c.user_id, c.public_key_pem, c.sign_count, c.device_name,
                        u.name, u.username, u.email, u.status, u.branch_id, r.name AS role_name
                 FROM passkey_credentials c
                 INNER JOIN users u ON u.id = c.user_id
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE c.credential_id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$credentialId]);
            $credential = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$credential) {
                throw new \InvalidArgumentException('Unknown credential');
            }
            // ADMIN only, even if a credential row somehow exists
            // for another role (role changed after registration).
            if (strtoupper((string)$credential['role_name']) !== 'ADMIN'
                || $credential['status'] !== 'active') {
                // B-03: demotion/deactivation revokes passkeys and
                // sessions, it does not merely pause them -- a
                // later re-promotion/reactivation must not
                // resurrect a fingerprint registered before it.
                // Commit the purge, then refuse.
                $pdo->prepare('DELETE FROM passkey_credentials WHERE user_id = ?')
                    ->execute([(int)$credential['user_id']]);
                $pdo->prepare('DELETE FROM passkey_challenges WHERE user_id = ?')
                    ->execute([(int)$credential['user_id']]);
                Auth::revokeAllSessions((int)$credential['user_id']);
                $pdo->commit();
                Response::error('Fingerprint login is available for the administrator account only.', 403);
                return;
            }
            // The discoverable credential must claim the same user
            // it was registered for.
            if ($userHandle !== '') {
                $handleUserId = WebAuthn::base64UrlDecode($userHandle);
                if (!hash_equals((string)(int)$credential['user_id'], $handleUserId)) {
                    throw new \InvalidArgumentException('User handle mismatch');
                }
            }
            $newSignCount = WebAuthn::verifyAssertion(
                $authenticatorData,
                $clientDataJson,
                $signature,
                (string)$credential['public_key_pem'],
                $rpId,
                (int)$credential['sign_count']
            );

            $branchId = (int)($credential['branch_id'] ?? 0);
            $branchStmt = $pdo->prepare('SELECT id, name, code, status FROM branches WHERE id = ?');
            $branchStmt->execute([$branchId]);
            $branch = $branchStmt->fetch(PDO::FETCH_ASSOC);
            if (!$branch || $branch['status'] !== 'ACTIVE') {
                $pdo->rollBack();
                Response::error('Your assigned branch is inactive. Please contact the administrator.', 403);
                return;
            }

            $pdo->prepare(
                'UPDATE passkey_credentials SET sign_count = ?, last_used_at = NOW() WHERE id = ?'
            )->execute([$newSignCount, (int)$credential['id']]);
            $token = Auth::createSession(
                (int)$credential['user_id'],
                $branchId,
                $ip,
                $_SERVER['HTTP_USER_AGENT'] ?? null
            );
            Auth::logAudit((int)$credential['user_id'], 'PASSKEY_LOGIN', 'Auth',
                (int)$credential['id'],
                "Admin logged in with fingerprint ({$credential['device_name']}) via branch {$branch['name']}",
                $ip);
            $pdo->commit();
        } catch (\InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Passkey login refused: ' . $e->getMessage());
            try {
                $pdo->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, 0)')
                    ->execute(['passkey', $ip]);
            } catch (\Throwable $ignored) {
                // Attempt bookkeeping must not mask the refusal.
            }
            Response::error('Fingerprint login could not be verified. Please try again or use your password.', 401);
            return;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Passkey login failed: ' . $e->getMessage());
            Response::error('Fingerprint login failed. Please use your password.', 500);
            return;
        }

        Response::success([
            'token' => $token,
            'user' => [
                'id' => (int)$credential['user_id'],
                'username' => $credential['username'],
                'name' => $credential['name'],
                'email' => $credential['email'],
                'role' => 'ADMIN',
                'branch_id' => $branchId,
                'branch_name' => $branch['name'],
                'branch_code' => $branch['code'],
                'limits' => Policy::limitsFor(['role' => 'ADMIN']),
            ],
        ], 'Login successful. Welcome back!');
    }
}
