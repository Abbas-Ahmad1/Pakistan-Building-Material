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
// NOTE: this sets the PHP timezone only. MySQL NOW()/CURRENT_TIMESTAMP
// use the database session timezone, which Database::getConnection()
// must also pin (SET time_zone = '+05:00') for full parity.
$appTimezone = getenv('APP_TIMEZONE') ?: 'Asia/Karachi';
if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
    $appTimezone = 'Asia/Karachi';
}
date_default_timezone_set($appTimezone);

$corsOriginsRaw = getenv('CORS_ORIGINS');
$allowedOrigins = $corsOriginsRaw
    ? array_values(array_filter(array_map('trim', explode(',', $corsOriginsRaw)), static fn ($o) => $o !== '' && $o !== '*'))
    : ['http://localhost:3000', 'http://127.0.0.1:3000', 'http://localhost:5173'];

return [
    'app_name'        => 'Hardware Store POS & ERP',
    'timezone'        => $appTimezone,
    'session_lifetime'=> (int)(getenv('SESSION_LIFETIME') ?: 86400), // 24 hours in seconds
    'migration_key'   => getenv('MIGRATION_KEY') ?: null, // No default: unset disables web migration access
    'upload_dir'      => __DIR__ . '/../uploads',
    'upload_url'      => '/uploads',
    'cors' => [
        'allowed_origins' => $allowedOrigins,
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin'],
        'max_age'         => 86400,
    ],
];
