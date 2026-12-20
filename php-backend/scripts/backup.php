<?php
declare(strict_types=1);

/**
 * CLI-only database backup (Stage F).
 *
 * Usage (server shell / cPanel cron, never via web):
 *   php php-backend/scripts/backup.php [output-directory]
 *
 * Reads DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS from the environment or
 * php-backend/.env, runs mysqldump, and writes a timestamped .sql file.
 * The dump contains full business data: store it outside public_html,
 * never commit it to git, and test restores into a disposable database.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Forbidden: backup is CLI only.\n";
    exit(1);
}

$backendDir = dirname(__DIR__);
$envFile = $backendDir . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        if (getenv($key) === false) {
            putenv($key . '=' . trim($value, " \t\"'"));
        }
    }
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: '';
$user = getenv('DB_USER') ?: '';
$pass = getenv('DB_PASS');
if ($name === '' || $user === '' || $pass === false) {
    fwrite(STDERR, "DB_NAME, DB_USER and DB_PASS must be set (environment or php-backend/.env).\n");
    exit(1);
}

$outDir = $argv[1] ?? ($backendDir . '/backups');
if (!is_dir($outDir) && !mkdir($outDir, 0700, true)) {
    fwrite(STDERR, "Cannot create backup directory: {$outDir}\n");
    exit(1);
}
$file = rtrim($outDir, '/\\') . '/' . $name . '-' . date('Ymd-His') . '.sql';

// Password via MYSQL_PWD so it never appears in the process list.
putenv('MYSQL_PWD=' . $pass);
$cmd = sprintf(
    'mysqldump --single-transaction --routines --triggers -h %s -P %s -u %s %s > %s',
    escapeshellarg($host),
    escapeshellarg((string)$port),
    escapeshellarg($user),
    escapeshellarg($name),
    escapeshellarg($file)
);
exec($cmd, $output, $exitCode);
putenv('MYSQL_PWD');

if ($exitCode !== 0 || !is_file($file) || filesize($file) === 0) {
    fwrite(STDERR, "Backup FAILED (mysqldump exit {$exitCode}). Check credentials and that mysqldump is installed.\n");
    exit(1);
}
echo "Backup written: {$file} (" . filesize($file) . " bytes)\n";
echo "Keep daily backups for at least 14 days, copy one off-server weekly, and test restore monthly into a disposable database.\n";
