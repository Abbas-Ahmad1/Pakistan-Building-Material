<?php
declare(strict_types=1);

namespace App\Core;

class Response
{
    /**
     * Keys that must never leave the API, wherever a SELECT * row is
     * returned (MEDIUM batch: idempotency keys/hashes and quotation
     * source_ip leaked through list/detail responses). Stripped here,
     * centrally, so no controller can leak them by accident. The
     * client generates idempotency keys itself and never needs them
     * echoed back; password hashes are never a response field.
     */
    private const SENSITIVE_KEYS = [
        'idempotency_key' => true,
        'idempotency_request_hash' => true,
        'source_ip' => true,
        'password_hash' => true,
        // SEC-03: keyed CNIC lookup hash (migration 031) is a
        // server-side index value, never an API field.
        'receiver_cnic_hash' => true,
        // Generated uniqueness markers (migration 023), not API fields.
        'main_marker' => true,
        'open_cashier_id' => true,
        // Hawala proof picture storage name (migration 047): the
        // file is served only by the ADMIN-only proof endpoint,
        // keyed by request/order id, never by filename.
        'proof_filename' => true,
        // B-08: generated uniqueness markers / canonical lookup
        // columns (migrations 017/025) are server-side index
        // values, never API fields, wherever a SELECT * row is
        // returned (paint returns, customers).
        'active_card_number' => true,
        'phone_canonical' => true,
    ];

    private static function stripSensitive(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && isset(self::SENSITIVE_KEYS[$key])) {
                continue;
            }
            $out[$key] = self::stripSensitive($value);
        }
        return $out;
    }

    private static function sendSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        // API JSON is never a document to render, frame or cache:
        // responses carry khata balances and session data.
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Content-Security-Policy: default-src \'none\'; sandbox');
        header('Cache-Control: no-store');
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        if ($isHttps) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    /**
     * Send JSON response
     */
    public static function json(mixed $data, int $status = 200): void
    {
        $encoded = json_encode(
            self::stripSensitive($data),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($encoded === false) {
            // Never emit an empty 200 body for unencodable data
            // (INF/NAN amounts, recursion): that reads as success
            // with no payload on the client.
            error_log('Response JSON encoding failed: ' . json_last_error_msg());
            $status = 500;
            $encoded = '{"success":false,"message":"An unexpected server error occurred. Please try again."}';
        }
        http_response_code($status);
        self::sendSecurityHeaders();
        header('Content-Type: application/json; charset=utf-8');
        echo $encoded;
        exit;
    }

    /**
     * Send successful response
     */
    public static function success(mixed $data = null, string $message = '', int $status = 200, array $extra = []): void
    {
        $payload = [
            'success' => true,
        ];

        if ($message !== '') {
            $payload['message'] = $message;
        }

        if ($data !== null) {
            $payload['data'] = $data;
        }

        foreach ($extra as $key => $val) {
            $payload[$key] = $val;
        }

        self::json($payload, $status);
    }

    /**
     * Send error response
     */
    public static function error(string $message, int $status = 400, mixed $data = null): void
    {
        $payload = [
            'success' => false,
            'message' => $message,
        ];

        if ($data !== null) {
            $payload['data'] = $data;
        }

        self::json($payload, $status);
    }
}
