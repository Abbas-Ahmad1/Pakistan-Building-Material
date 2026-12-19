<?php
declare(strict_types=1);

/**
 * Database Configuration for MySQL 8+
 * Compatible with cPanel, Hostinger, GoDaddy, VPS and Local environments.
 *
 * In production (APP_ENV=production) DB_NAME, DB_USER and DB_PASS must be
 * set explicitly; there is no silent root/empty-password fallback.
 * Local development defaults remain for convenience only.
 */

$appEnv = getenv('APP_ENV') ?: 'development';
$isProduction = $appEnv === 'production';

$dbName = getenv('DB_NAME') ?: ($isProduction ? '' : 'hardware_store_db');
$dbUser = getenv('DB_USER') ?: ($isProduction ? '' : 'root');
$dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : ($isProduction ? null : '');

if ($isProduction && ($dbName === '' || $dbUser === '' || $dbPass === null || $dbPass === '')) {
    throw new RuntimeException('Database environment variables DB_NAME, DB_USER and DB_PASS must be configured in production.');
}

return [
    'host'     => getenv('DB_HOST') ?: '127.0.0.1',
    'port'     => (int)(getenv('DB_PORT') ?: 3306),
    'database' => $dbName,
    'username' => $dbUser,
    'password' => $dbPass,
    'charset'  => 'utf8mb4',
    'collation'=> 'utf8mb4_unicode_ci',
    'options'  => [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ],
];
