<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Shared idempotency rules (re-audit major 12).
 *
 * Every keyed endpoint stores a SHA-256 hash of the canonical request
 * (scope + acting user/branch + body without the key itself) next to
 * the key. A retry with the same key AND the same request replays the
 * original result; the same key with a DIFFERENT request is a 409, so
 * a reused/copied key can never silently return another operation's
 * result or mask a changed amount. Rows created before migration 020
 * have a NULL hash: their request cannot be verified, so a key reuse
 * against them is also a 409 (safe: no duplicate is created).
 *
 * Endpoints whose resource table already carries idempotency_key
 * (sales, sales_returns, purchases, purchase_returns, expenses,
 * quotations) gained an idempotency_request_hash column in migration
 * 020. Endpoints without a single resource row (drawer expense,
 * branch transfer, inventory adjustment, sale delivery) use the
 * generic idempotency_records table: claim() inserts the record
 * inside the operation's transaction, complete() stores the response
 * payload before commit, and a replay returns that payload verbatim
 * with idempotent_replay=true added.
 */
class Idempotency
{
    /**
     * Parse the Idempotency-Key header / idempotency_key body field.
     * Both present must match. Returns null when no key was sent;
     * malformed keys abort with 422 (Response::error exits).
     */
    public static function parseKey(Request $request): ?string
    {
        $headerKey = $request->header('idempotency-key');
        $bodyKey = $request->body('idempotency_key');
        if ($bodyKey !== null && !is_string($bodyKey)) {
            Response::error('Idempotency-Key must be text of at most 128 characters.', 422);
        }
        if ($headerKey !== null && $bodyKey !== null
            && trim($headerKey) !== trim((string)$bodyKey)) {
            Response::error('Idempotency-Key header and idempotency_key field do not match.', 422);
        }
        $key = trim((string)($headerKey ?? $bodyKey ?? ''));
        if ($key === '') {
            return null;
        }
        if (strlen($key) > 128 || preg_match('/\s/', $key)) {
            Response::error('Idempotency-Key must be text of at most 128 characters.', 422);
        }
        return $key;
    }

    /**
     * BE-14: parseKey + mandatory. Money-moving POSTs whose frontend
     * already sends a stable key require it, so a keyless retry can
     * never duplicate the movement. $what names the operation in the
     * (English) error, e.g. 'record an expense'.
     */
    public static function requireKey(Request $request, string $what): string
    {
        $key = self::parseKey($request);
        if ($key === null) {
            Response::error("Idempotency-Key header is required to {$what}.", 422);
        }
        return $key;
    }

    /**
     * Canonical request hash. $context carries the scope and the
     * identity the request acts as (user/branch/resource id); $body is
     * the request body with idempotency_key removed by the caller or
     * here. Key order and int/float spelling (100 vs 100.0) do not
     * change the hash; any value change does.
     */
    public static function requestHash(array $context, mixed $body): string
    {
        if (is_array($body)) {
            unset($body['idempotency_key']);
        }
        $canonical = self::canonicalize(['context' => $context, 'body' => $body]);
        $encoded = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            // Non-finite floats (JSON 1e999) or invalid UTF-8 used
            // to hash the empty string, so different requests could
            // collide on one idempotency hash. Fall back to a
            // deterministic export that keeps them distinct.
            $encoded = var_export($canonical, true);
        }
        return hash('sha256', $encoded);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::canonicalize($v);
            }
            if (!$isList) {
                ksort($out);
            }
            return $out;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return is_nan($value) ? 'NaN' : ($value > 0 ? 'INF' : '-INF');
            }
            // 100.0 and 100 are the same request; keep real fractions.
            return floor($value) === $value && abs($value) < 1e15
                ? (int)$value
                : round($value, 6);
        }
        if (is_string($value) && is_numeric(trim($value))
            && preg_match('/^-?\d+(\.\d+)?$/', trim($value))) {
            // Form-encoded retries send numbers as strings.
            $num = (float)trim($value);
            return floor($num) === $num && abs($num) < 1e15 ? (int)$num : round($num, 6);
        }
        return $value;
    }

    /**
     * Abort with 409 when a stored hash does not match this request
     * (including a NULL pre-020 hash that cannot be verified).
     */
    public static function assertHashMatches(mixed $storedHash, string $requestHash): void
    {
        if (!is_string($storedHash) || !hash_equals($storedHash, $requestHash)) {
            Response::error(
                'Idempotency-Key has already been used with a different request. '
                . 'Use a new key for a new operation.',
                409
            );
        }
    }

    public static function isUniqueViolation(\Throwable $e): bool
    {
        if ((string)$e->getCode() === '23000') {
            return true;
        }
        return $e instanceof \PDOException
            && isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062;
    }

    /**
     * Generic-table replay lookup. Returns the stored record row, or
     * null when the key is unused in this scope. Hash mismatch (or a
     * record whose operation never completed) aborts with 409.
     */
    public static function findRecord(PDO $pdo, string $scope, string $key, string $requestHash): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT id, request_hash, resource_type, resource_id, response_json
             FROM idempotency_records WHERE scope = ? AND idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$scope, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        self::assertHashMatches($row['request_hash'] ?? null, $requestHash);
        return $row;
    }

    /**
     * Replay a generic record: sends the stored response payload with
     * idempotent_replay=true and exits. Call only when findRecord()
     * returned a row.
     */
    public static function replayRecord(array $record, string $message): void
    {
        $payload = json_decode((string)($record['response_json'] ?? ''), true);
        if (!is_array($payload)) {
            // Claimed but never completed (should not happen: claim and
            // completion commit together). Never guess a result.
            Response::error(
                'Idempotency-Key has already been used; the original result cannot be replayed. '
                . 'Check the register before retrying with a new key.',
                409
            );
        }
        $payload['idempotent_replay'] = true;
        Response::success($payload, $message, 200);
    }

    /**
     * Claim a key inside the caller's transaction. A concurrent
     * duplicate blocks on the unique index and then fails with a
     * unique violation; the caller rolls back and replays via
     * findRecord()/replayRecord().
     */
    public static function claim(PDO $pdo, string $scope, string $key, string $requestHash, ?int $userId): int
    {
        $pdo->prepare(
            'INSERT INTO idempotency_records (scope, idempotency_key, request_hash, user_id)
             VALUES (?, ?, ?, ?)'
        )->execute([$scope, $key, $requestHash, $userId]);
        return (int)$pdo->lastInsertId();
    }

    /** Store the result payload on a claimed record, before commit. */
    public static function complete(PDO $pdo, int $recordId, string $resourceType, ?int $resourceId, array $payload): void
    {
        $payload['idempotent_replay'] = false;
        $pdo->prepare(
            'UPDATE idempotency_records
             SET resource_type = ?, resource_id = ?, response_json = ?
             WHERE id = ?'
        )->execute([
            $resourceType,
            $resourceId,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $recordId,
        ]);
    }
}
