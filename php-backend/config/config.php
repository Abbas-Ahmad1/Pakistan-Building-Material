<?php
declare(strict_types=1);

/**
 * Global Application Configuration
 */

// Batch 2 audit item 40: the timezone was only a config value and was
// never applied, so PHP date()/time() formatting (session expiry, report
// dates) used the server default (often UTC on cPanel) instead of shop
// time. Apply it here: index.php loads this file before routing, and
// Auth::createSession() loads it before computing expires_at, so every
// request runs in Asia/Karachi unless APP_TIMEZONE overrides it with a
// valid zone. An invalid APP_TIMEZONE falls back instead of warning.
// NOTE: Database::getConnection() pins the MySQL session timezone to
// the same zone's offset, so NOW()/CURRENT_TIMESTAMP and PHP date()
// (expense today, quotation valid_until) always agree.
$appTimezone = getenv('APP_TIMEZONE') ?: 'Asia/Karachi';
if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
    $appTimezone = 'Asia/Karachi';
}
date_default_timezone_set($appTimezone);

$corsOriginsRaw = getenv('CORS_ORIGINS');
// Production-safe default: localhost dev origins are allowed only
// when APP_ENV explicitly says local/development/dev. Unset APP_ENV
// is treated as production (same-origin requests still work; a
// separate frontend origin must be named in CORS_ORIGINS).
$appEnv = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
$isLocalEnv = in_array($appEnv, ['local', 'development', 'dev'], true);
$allowedOrigins = $corsOriginsRaw
    ? array_values(array_filter(array_map('trim', explode(',', $corsOriginsRaw)), static fn ($o) => $o !== '' && $o !== '*'))
    : ($isLocalEnv
        ? ['http://localhost:3000', 'http://127.0.0.1:3000', 'http://localhost:5173']
        : []);

// Uploaded files live in php-backend/uploads/. On the cPanel layout
// (frontend in public_html/, backend in public_html/php-backend/) they
// are served at /php-backend/uploads/<file>, NOT /uploads/<file> (that
// path hits the SPA). Derive the URL prefix from the entry script's
// own path so both layouts work: /php-backend/index.php ->
// /php-backend/uploads, a docroot-is-backend dev server /index.php ->
// /uploads. UPLOAD_URL in .env overrides (e.g. a CDN or a backend
// mounted under a different path); no trailing slash needed.
$uploadUrl = getenv('UPLOAD_URL') ?: null;
if (!$uploadUrl) {
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($scriptName === '') {
        // CLI (migrations/backup): no request path; use the deployed
        // cPanel layout as the documented default.
        $uploadUrl = '/php-backend/uploads';
    } else {
        $scriptDir = rtrim(dirname($scriptName), '/');
        $uploadUrl = ($scriptDir === '' || $scriptDir === '.')
            ? '/uploads'
            : $scriptDir . '/uploads';
    }
}

return [
    'app_name'        => 'Hardware Store POS & ERP',
    'timezone'        => $appTimezone,
    'session_lifetime'=> (int)(getenv('SESSION_LIFETIME') ?: 86400), // 24 hours in seconds
    'migration_key'   => getenv('MIGRATION_KEY') ?: null, // No default: unset disables web migration access
    'upload_dir'      => __DIR__ . '/../uploads',
    'upload_url'      => rtrim($uploadUrl, '/'),
    'cors' => [
        'allowed_origins' => $allowedOrigins,
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin'],
        'max_age'         => 86400,
    ],
];
