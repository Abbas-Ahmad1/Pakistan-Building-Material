<?php
declare(strict_types=1);

/**
 * CLI-only database backup (Stage F, hardened Batch 3).
 *
 * Usage (server shell / cPanel cron, never via web):
 *   php php-backend/scripts/backup.php [output-directory]
 *   php php-backend/scripts/backup.php --verify <dump.sql> [dump.sql.sha256]
 *
 * Reads DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS from the environment or
 * php-backend/.env, runs mysqldump, and writes a timestamped .sql file
 * plus a SHA-256 checksum sidecar (<dump>.sql.sha256, in the standard
 * "<hash>  <basename>" format, so `sha256sum -c` also works on it).
 * The dump contains full business data, so:
 *  - the default directory is OUTSIDE the web root (~/backups when the
 *    backend lives in public_html/php-backend; BACKUP_DIR env or the
 *    argument overrides it),
 *  - a directory inside the web root (public_html, the backend folder
 *    itself, DOCUMENT_ROOT) is refused outright,
 *  - the directory is 0700 and each dump and sidecar 0600,
 *  - dumps of this database (with their sidecars) older than 14 days
 *    in that directory are pruned after a successful backup.
 *
 * --verify recomputes a dump's SHA-256 and compares it with its
 * sidecar (exit 0 = intact, 1 = missing/mismatched). It needs no
 * database credentials. Verify before every restore, and test
 * restores monthly into a disposable/scratch database -- see
 * DEPLOYMENT_CPANEL.md step 9. A checksum proves the file is the one
 * that was written; it is NOT encryption. Dumps are plain SQL unless
 * BACKUP_ENCRYPTION_PASSPHRASE is set (see below): keep the
 * off-server copy in encrypted storage, never commit a dump (or
 * its sidecar) to git.
 *
 * Optional encryption (MEDIUM batch): set BACKUP_ENCRYPTION_PASSPHRASE
 * in the environment/.env (long random value, stored separately from
 * the backups) and each dump is encrypted with OpenSSL AES-256-CBC +
 * PBKDF2 to <dump>.sql.enc; the plain dump is deleted. Restore with:
 *   BACKUP_ENCRYPTION_PASSPHRASE=... openssl enc -d -aes-256-cbc \
 *     -pbkdf2 -iter 200000 -in <dump>.sql.enc -out <dump>.sql \
 *     -pass env:BACKUP_ENCRYPTION_PASSPHRASE
 * Verify the .sql.enc against its sidecar before decrypting.
 * Without the passphrase the dump is PLAIN SQL and the script says so
 * on every run; losing the passphrase loses the backups.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Forbidden: backup is CLI only.\n";
    exit(1);
}

// --verify / --help run before any .env or database handling: checking
// a dump's checksum must work on a machine with no DB credentials
// (e.g. wherever the off-server copy is kept).
$firstArg = $argv[1] ?? null;
if ($firstArg === '--help' || $firstArg === '-h') {
    echo "Usage:\n";
    echo "  php backup.php [output-directory]          write a backup + .sha256 sidecar\n";
    echo "  php backup.php --verify <dump.sql[.enc]> [sidecar.sha256]\n";
    echo "                                             check a dump against its checksum\n";
    exit(0);
}
if ($firstArg === '--verify') {
    $dumpFile = $argv[2] ?? '';
    $sidecarFile = $argv[3] ?? ($dumpFile !== '' ? $dumpFile . '.sha256' : '');
    if ($dumpFile === '' || !is_file($dumpFile) || filesize($dumpFile) === 0) {
        fwrite(STDERR, "Verify FAILED: dump file missing or empty: {$dumpFile}\n");
        exit(1);
    }
    if (!is_file($sidecarFile)) {
        fwrite(STDERR, "Verify FAILED: checksum sidecar not found: {$sidecarFile}\n");
        fwrite(STDERR, "A dump without its .sha256 sidecar cannot be proven intact; do not restore it unverified.\n");
        exit(1);
    }
    $sidecar = trim((string)file_get_contents($sidecarFile));
    $expected = strtolower((string)(preg_split('/\s+/', $sidecar)[0] ?? ''));
    if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
        fwrite(STDERR, "Verify FAILED: sidecar does not contain a SHA-256 hash: {$sidecarFile}\n");
        exit(1);
    }
    $actual = hash_file('sha256', $dumpFile);
    if ($actual === false || !hash_equals($expected, strtolower($actual))) {
        fwrite(STDERR, "Verify FAILED: checksum mismatch for {$dumpFile}\n");
        fwrite(STDERR, "  sidecar: {$expected}\n  actual:  " . ($actual ?: '(unreadable)') . "\n");
        fwrite(STDERR, "The dump is corrupted or was modified. Do NOT restore it; use another backup.\n");
        exit(1);
    }
    echo "Verify OK: {$dumpFile} matches its SHA-256 sidecar (" . filesize($dumpFile) . " bytes).\n";
    echo "Next: test-restore into a disposable/scratch database (never straight over live) -- DEPLOYMENT_CPANEL.md step 9.\n";
    exit(0);
}
if ($firstArg !== null && str_starts_with($firstArg, '--')) {
    fwrite(STDERR, "Unknown option: {$firstArg} (try --help)\n");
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

$appTimezone = getenv('APP_TIMEZONE') ?: 'Asia/Karachi';
if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
    $appTimezone = 'Asia/Karachi';
}
date_default_timezone_set($appTimezone);

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: '';
$user = getenv('DB_USER') ?: '';
$pass = getenv('DB_PASS');
if ($name === '' || $user === '' || $pass === false) {
    fwrite(STDERR, "DB_NAME, DB_USER and DB_PASS must be set (environment or php-backend/.env).\n");
    exit(1);
}

// Default outside the web root: backend is <home>/public_html/php-backend,
// so two levels up is the account home and ~/backups is not web-served.
$outDir = $argv[1] ?? (getenv('BACKUP_DIR') ?: dirname(dirname($backendDir)) . '/backups');
$createdDir = false;
if (!is_dir($outDir)) {
    if (!mkdir($outDir, 0700, true)) {
        fwrite(STDERR, "Cannot create backup directory: {$outDir}\n");
        exit(1);
    }
    $createdDir = true;
}
$realOutDir = realpath($outDir);
if ($realOutDir === false) {
    fwrite(STDERR, "Cannot resolve backup directory: {$outDir}\n");
    exit(1);
}

// Refuse any directory inside the web root: dumps must never be
// downloadable. Covers the backend folder itself, a public_html /
// www / htdocs / public parent, DOCUMENT_ROOT, and any path with a
// public_html segment.
$webRoots = [$backendDir];
$parentDir = dirname($backendDir);
if (in_array(basename($parentDir), ['public_html', 'www', 'htdocs', 'public', 'html'], true)) {
    $webRoots[] = $parentDir;
}
$documentRoot = getenv('DOCUMENT_ROOT');
if ($documentRoot) {
    $webRoots[] = $documentRoot;
}
$normalizedOut = str_replace('\\', '/', $realOutDir);
$insideWebRoot = str_contains($normalizedOut . '/', '/public_html/');
foreach ($webRoots as $webRoot) {
    $realWebRoot = realpath($webRoot);
    if ($realWebRoot === false) {
        continue;
    }
    $normalizedRoot = rtrim(str_replace('\\', '/', $realWebRoot), '/');
    if ($normalizedOut === $normalizedRoot || str_starts_with($normalizedOut, $normalizedRoot . '/')) {
        $insideWebRoot = true;
        break;
    }
}
if ($insideWebRoot) {
    if ($createdDir) {
        @rmdir($realOutDir);
    }
    fwrite(STDERR, "Refusing to write backups inside the web root: {$realOutDir}\n");
    fwrite(STDERR, "Use a directory outside public_html, e.g. ~/backups.\n");
    exit(1);
}
@chmod($realOutDir, 0700);

$file = $realOutDir . '/' . $name . '-' . date('Ymd-His') . '.sql';

// Restrictive umask so the dump is never briefly world-readable.
$previousUmask = umask(0077);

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
umask($previousUmask);

if ($exitCode !== 0 || !is_file($file) || filesize($file) === 0) {
    // Remove the partial/empty file so it is never mistaken for a backup.
    if (is_file($file)) {
        @unlink($file);
    }
    fwrite(STDERR, "Backup FAILED (mysqldump exit {$exitCode}). Check credentials and that mysqldump is installed.\n");
    exit(1);
}
@chmod($file, 0600);
echo "Backup written: {$file} (" . filesize($file) . " bytes)\n";

// Optional encryption at rest. The passphrase travels via the
// environment (openssl -pass env:...), never on the command line.
$backupPassphrase = getenv('BACKUP_ENCRYPTION_PASSPHRASE');
$encrypted = false;
if (is_string($backupPassphrase) && $backupPassphrase !== '') {
    if (strlen($backupPassphrase) < 16) {
        fwrite(STDERR, "BACKUP_ENCRYPTION_PASSPHRASE is too short (minimum 16 characters). Backup aborted; plain dump removed.\n");
        @unlink($file);
        exit(1);
    }
    $encFile = $file . '.enc';
    $encCmd = sprintf(
        'openssl enc -aes-256-cbc -salt -pbkdf2 -iter 200000 -in %s -out %s -pass env:BACKUP_ENCRYPTION_PASSPHRASE',
        escapeshellarg($file),
        escapeshellarg($encFile)
    );
    exec($encCmd, $encOutput, $encExit);
    if ($encExit !== 0 || !is_file($encFile) || filesize($encFile) === 0) {
        // Encryption was requested: never fall back to leaving a
        // plain dump the operator believes is encrypted.
        if (is_file($encFile)) {
            @unlink($encFile);
        }
        @unlink($file);
        fwrite(STDERR, "Backup encryption FAILED (openssl exit {$encExit}). Plain dump removed; no backup kept. Check openssl is installed.\n");
        exit(1);
    }
    @chmod($encFile, 0600);
    @unlink($file);
    $file = $encFile;
    $encrypted = true;
    echo "Backup encrypted: {$file} (" . filesize($file) . " bytes, AES-256-CBC/PBKDF2)\n";
    echo "Keep BACKUP_ENCRYPTION_PASSPHRASE stored separately from the backups; without it this dump cannot be restored.\n";
}

// SHA-256 sidecar in sha256sum format ("<hash>  <basename>"), so both
// `backup.php --verify <dump>` and `sha256sum -c <dump>.sha256` (run
// in the backup directory) can prove the dump is intact before a
// restore. This detects corruption/tampering; it does not encrypt
// the dump, which stays plain SQL.
$checksum = hash_file('sha256', $file);
$sidecar = $file . '.sha256';
if ($checksum === false
    || file_put_contents($sidecar, $checksum . '  ' . basename($file) . "\n", LOCK_EX) === false) {
    // Keep the dump (it may still be usable) but fail loudly so cron
    // mail/monitoring notices the backup cannot be verified.
    fwrite(STDERR, "Backup written but checksum sidecar FAILED: {$sidecar}\n");
    fwrite(STDERR, "Do not treat this backup as verified; check disk space/permissions and re-run.\n");
    exit(1);
}
@chmod($sidecar, 0600);
echo "Checksum written: {$sidecar} (sha256 {$checksum})\n";

// Prune this database's dumps older than 14 days (only files this
// script's naming pattern produces; nothing else in the directory).
// Each pruned dump's checksum sidecar goes with it, and orphaned
// sidecars of the same pattern older than the cutoff are removed too.
$cutoff = time() - 14 * 86400;
$pruned = 0;
foreach (scandir($realOutDir) ?: [] as $entry) {
    if (!str_starts_with($entry, $name . '-')
        || !(str_ends_with($entry, '.sql') || str_ends_with($entry, '.sql.sha256')
            || str_ends_with($entry, '.sql.enc') || str_ends_with($entry, '.sql.enc.sha256'))) {
        continue;
    }
    $oldFile = $realOutDir . '/' . $entry;
    if ($oldFile === $file || $oldFile === $sidecar || !is_file($oldFile) || is_link($oldFile)) {
        continue;
    }
    $mtime = filemtime($oldFile);
    if ($mtime !== false && $mtime < $cutoff && @unlink($oldFile)) {
        if (str_ends_with($entry, '.sql') || str_ends_with($entry, '.sql.enc')) {
            $pruned++;
            @unlink($oldFile . '.sha256');
        }
    }
}
if ($pruned > 0) {
    echo "Pruned {$pruned} backup(s) older than 14 days.\n";
}
if (!$encrypted) {
    echo "WARNING: this backup is PLAIN SQL (not encrypted) and contains full business data.\n";
    echo "Keep it only in access-controlled/encrypted storage, or set BACKUP_ENCRYPTION_PASSPHRASE (16+ chars) in .env for AES-256 encrypted dumps.\n";
}
echo "Keep daily backups for at least 14 days, copy one off-server weekly, and test restore monthly into a disposable database.\n";
