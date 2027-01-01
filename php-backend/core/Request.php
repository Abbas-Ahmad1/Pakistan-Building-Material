<?php
declare(strict_types=1);

namespace App\Core;

class Request
{
    private array $queryParams;
    private array $bodyParams;
    private array $headers;
    private bool $jsonInvalid = false;
    private bool $bodyTooLarge = false;

    /** JSON bodies are small form payloads; uploads are multipart. */
    private const MAX_JSON_BYTES = 1048576;

    public function __construct()
    {
        $this->queryParams = $_GET;
        $this->headers = $this->extractHeaders();
        $this->bodyParams = $this->extractBody();
    }

    /**
     * Get query parameter or all query parameters
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->queryParams;
        }
        return $this->queryParams[$key] ?? $default;
    }

    /**
     * Get body field or all body parameters
     */
    public function body(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->bodyParams;
        }
        return $this->bodyParams[$key] ?? $default;
    }

    /**
     * Replace the parsed body. Used by the public Hawala form
     * when the submit is multipart (optional proof picture): the
     * form fields travel as one JSON `payload` field next to the
     * file, and the controller swaps them in so every existing
     * body()/InputValidation read sees the same shape as the
     * plain JSON submit.
     */
    public function setBodyParams(array $params): void
    {
        $this->bodyParams = $params;
    }

    /** True when a JSON body was sent but could not be parsed. */
    public function hasInvalidJson(): bool
    {
        return $this->jsonInvalid;
    }

    /** True when the JSON body exceeded the size cap. */
    public function isBodyTooLarge(): bool
    {
        return $this->bodyTooLarge;
    }

    /**
     * Body field as text, or null when it is present but not a
     * scalar (array/object/bool). Prevents (string) casts of arrays
     * turning into the literal "Array" with a PHP warning, which
     * used to reach validation and the database as real input.
     */
    public function stringBody(string $key, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $this->bodyParams)) {
            return $default;
        }
        $value = $this->bodyParams[$key];
        if ($value === null) {
            return $default;
        }
        if (is_float($value) && !is_finite($value)) {
            // JSON 1e999 decodes to INF; (string)INF is the literal
            // "INF", which must never reach validation as real input
            // (B-06 cast guard, same rule as InputValidation).
            return null;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string)$value;
        }
        return null;
    }

    /**
     * Get all input parameters combined (query + body)
     */
    public function all(): array
    {
        return array_merge($this->queryParams, $this->bodyParams);
    }

    /**
     * Get specific header value
     */
    public function header(string $name, ?string $default = null): ?string
    {
        $normalized = strtolower($name);
        return $this->headers[$normalized] ?? $default;
    }

    /**
     * Extract Bearer token with full cPanel/Apache fallback support
     */
    public function getBearerToken(): ?string
    {
        $auth = $this->header('authorization');

        if (!$auth) {
            // Check Apache / cPanel server environment variables
            if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
                $auth = $_SERVER['HTTP_AUTHORIZATION'];
            } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
            }
        }

        if ($auth && preg_match('/Bearer\s+(\S+)/i', $auth, $matches)) {
            return $matches[1];
        }

        // Tokens are accepted only via the Authorization header, never in
        // the URL (URLs are logged and shared).
        return null;
    }

    /**
     * Get real client IP address
     */
    public function getClientIp(): string
    {
        // Only REMOTE_ADDR is trusted. Forwarded headers are client-spoofable
        // unless a known proxy strips them, so they are ignored for audit
        // logs and login rate limiting.
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }

    /**
     * Extract normalized headers
     */
    private function extractHeaders(): array
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            $raw = getallheaders();
            if ($raw !== false) {
                foreach ($raw as $key => $val) {
                    $headers[strtolower((string)$key)] = (string)$val;
                }
            }
        }

        foreach ($_SERVER as $key => $val) {
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                if (!isset($headers[$headerName])) {
                    $headers[$headerName] = (string)$val;
                }
            }
        }

        if (!empty($_SERVER['CONTENT_TYPE']) && !isset($headers['content-type'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        return $headers;
    }

    /**
     * Parse raw request body (JSON or multipart/form-data)
     */
    private function extractBody(): array
    {
        $contentType = $this->header('content-type', '');

        if (str_contains($contentType, 'application/json')) {
            $declared = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($declared > self::MAX_JSON_BYTES) {
                $this->bodyTooLarge = true;
                return [];
            }
            $rawInput = file_get_contents('php://input');
            if ($rawInput !== false && strlen($rawInput) > self::MAX_JSON_BYTES) {
                $this->bodyTooLarge = true;
                return [];
            }
            if (!empty($rawInput)) {
                $data = json_decode($rawInput, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                    return $data;
                }
                // Malformed JSON used to become an empty body, so the
                // caller reported misleading "field required" errors.
                // Router turns this flag into an honest 422.
                $this->jsonInvalid = true;
            }
            return [];
        }

        return $_POST;
    }
}
