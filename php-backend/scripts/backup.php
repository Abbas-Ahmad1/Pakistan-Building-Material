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
 * D-03: the same run also archives php-backend/uploads/ -- public
 * product images AND the private uploads/proofs/ proof pictures --
 * to <name>-<timestamp>-uploads.zip with the same encryption,
 * HMAC, checksum, 0600 permissions and 14-day pruning as the dump,
 * because the database alone cannot restore files it references.
 * If the uploads archive cannot be created the whole backup fails
 * and no partial backup is kept. Restore: decrypt/verify both
 * files, import the .sql, and unzip the uploads archive into
 * php-backend/uploads/ (proofs/ back to 0700, proof files 0600).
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
 * that was written; it is NOT encryption. Never commit a dump (or
 * its sidecars) to git, and keep the off-server copy encrypted.
 *
 * Encryption (SEC-04): set BACKUP_ENCRYPTION_PASSPHRASE (alias
 * BACKUP_PASSPHRASE) in the environment/.env -- a long random value
 * stored SEPARATELY from the backups (password manager; see the
 * runbook note in DEPLOYMENT_CPANEL.md) -- and each dump is
 * encrypted with OpenSSL AES-256-CBC + PBKDF2 to <dump>.sql.enc,
 * then authenticated encrypt-then-MAC: <dump>.sql.enc.hmac holds
 * HMAC-SHA256 over the ciphertext with an HKDF-derived key, so a
 * tampered .enc is detected BEFORE decryption (CBC alone has no
 * integrity). The plain dump is deleted. Restore with:
 *   BACKUP_ENCRYPTION_PASSPHRASE=... php backup.php --verify <dump>.sql.enc
 *   BACKUP_ENCRYPTION_PASSPHRASE=... openssl enc -d -aes-256-cbc \
 *     -pbkdf2 -iter 200000 -in <dump>.sql.enc -out <dump>.sql \
 *     -pass env:BACKUP_ENCRYPTION_PASSPHRASE
 * In production (APP_ENV unset or not local/development/dev/test)
 * the passphrase is REQUIRED: without it the script refuses to
 * write a plain dump, unless BACKUP_ALLOW_PLAINTEXT=1 is set as an
 * explicit, deliberate opt-out (it then warns loudly on every run).
 * Outside production a plain dump is allowed with the same warning.
 * Losing the passphrase loses the backups.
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
    // Encrypt-then-MAC (SEC-04): an encrypted dump carries a .hmac
    // sidecar. Verify it before anyone decrypts; that needs the
    // passphrase in the environment (either variable name). A
    // missing/wrong passphrase or a tampered ciphertext fails here.
    $hmacFile = $dumpFile . '.hmac';
    if (is_file($hmacFile)) {
        $verifyPassphrase = getenv('BACKUP_ENCRYPTION_PASSPHRASE') ?: getenv('BACKUP_PASSPHRASE');
        if (!is_string($verifyPassphrase) || $verifyPassphrase === '') {
            fwrite(STDERR, "Verify FAILED: {$dumpFile} is authenticated (has a .hmac sidecar) but no passphrase is set.\n");
            fwrite(STDERR, "Re-run with BACKUP_ENCRYPTION_PASSPHRASE set in the environment.\n");
            exit(1);
        }
        $expectedHmac = strtolower((string)(preg_split('/\s+/', trim((string)file_get_contents($hmacFile)))[0] ?? ''));
        $macKey = hash_hkdf('sha256', $verifyPassphrase, 32, 'pos-backup-hmac-v1');
        $actualHmac = $macKey === false ? false : hash_hmac_file('sha256', $dumpFile, $macKey);
        if (!preg_match('/^[0-9a-f]{64}$/', $expectedHmac)
            || $actualHmac === false
            || !hash_equals($expectedHmac, strtolower($actualHmac))) {
            fwrite(STDERR, "Verify FAILED: HMAC mismatch for {$dumpFile}.\n");
            fwrite(STDERR, "The encrypted dump was tampered with, corrupted, or the passphrase is wrong. Do NOT decrypt/restore it.\n");
            exit(1);
        }
        echo "Verify OK: {$dumpFile} HMAC matches (ciphertext untampered).\n";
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

// SEC-04 passphrase resolution + production gate, BEFORE any dump is
// written: production never silently produces a plain dump.
$backupPassphrase = getenv('BACKUP_ENCRYPTION_PASSPHRASE');
$backupPassphraseAlias = getenv('BACKUP_PASSPHRASE');
if (is_string($backupPassphrase) && $backupPassphrase !== ''
    && is_string($backupPassphraseAlias) && $backupPassphraseAlias !== ''
    && !hash_equals($backupPassphrase, $backupPassphraseAlias)) {
    fwrite(STDERR, "BACKUP_ENCRYPTION_PASSPHRASE and BACKUP_PASSPHRASE are both set but differ. Set only one.\n");
    exit(1);
}
if (!is_string($backupPassphrase) || $backupPassphrase === '') {
    $backupPassphrase = is_string($backupPassphraseAlias) ? $backupPassphraseAlias : '';
}
if ($backupPassphrase !== '') {
    if (strlen($backupPassphrase) < 16) {
        fwrite(STDERR, "Backup passphrase is too short (minimum 16 characters). Backup aborted; no dump written.\n");
        exit(1);
    }
    // Canonical name for the openssl child process (-pass env:...).
    putenv('BACKUP_ENCRYPTION_PASSPHRASE=' . $backupPassphrase);
}
$appEnv = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
$isProduction = !in_array($appEnv, ['local', 'development', 'dev', 'test'], true);
$allowPlaintext = getenv('BACKUP_ALLOW_PLAINTEXT') === '1';
if ($backupPassphrase === '' && $isProduction && !$allowPlaintext) {
    fwrite(STDERR, "Backup REFUSED: no backup passphrase is set in production.\n");
    fwrite(STDERR, "Set BACKUP_ENCRYPTION_PASSPHRASE (16+ chars, stored separately from the backups, e.g. in a password manager) so dumps are encrypted,\n");
    fwrite(STDERR, "or set BACKUP_ALLOW_PLAINTEXT=1 only as a deliberate opt-out for plain-SQL dumps in encrypted storage.\n");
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

$backupStamp = date('Ymd-His');
$file = $realOutDir . '/' . $name . '-' . $backupStamp . '.sql';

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

// D-03 uploads archive (product images + private proof pictures).
// Created before encryption so it gets exactly the same
// protection as the dump; a failure removes the dump too, so a
// database-only backup is never mistaken for a complete one.
$uploadsDir = $backendDir . '/uploads';
$uploadsFile = $realOutDir . '/' . $name . '-' . $backupStamp . '-uploads.zip';
$uploadsCount = 0;
$uploadsError = null;
// Restrictive umask again: the zip holds proof pictures and must
// never be briefly world-readable before its chmod below.
$previousUmask = umask(0077);
if (!class_exists('ZipArchive')) {
    $uploadsError = 'PHP ZipArchive extension is unavailable';
} else {
    $zip = new ZipArchive();
    if ($zip->open($uploadsFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $uploadsError = 'cannot create ' . $uploadsFile;
    } else {
        $zip->addFromString('BACKUP-CONTENTS.txt',
            "Contents of php-backend/uploads/ at backup time.\n"
            . "Restore into php-backend/uploads/ (proofs/ directory 0700, proof files 0600).\n");
        $zip->addEmptyDir('proofs');
        if (is_dir($uploadsDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uploadsDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $entry) {
                $path = $entry->getPathname();
                $relative = str_replace('\\', '/', substr($path, strlen($uploadsDir) + 1));
                if ($entry->isLink()) {
                    continue; // never follow links out of uploads/
                }
                if ($entry->isDir()) {
                    $zip->addEmptyDir($relative);
                    continue;
                }
                if (!$entry->isFile()
                    || str_starts_with($entry->getFilename(), '.tmp_')) {
                    continue; // in-flight upload temp files
                }
                if (!$zip->addFile($path, $relative)) {
                    $uploadsError = 'cannot add ' . $relative;
                    break;
                }
                $uploadsCount++;
            }
        }
        if (!$zip->close()) {
            $uploadsError = $uploadsError ?? 'cannot finish ' . $uploadsFile;
        }
    }
}
if ($uploadsError !== null || !is_file($uploadsFile) || filesize($uploadsFile) === 0) {
    if (is_file($uploadsFile)) {
        @unlink($uploadsFile);
    }
    @unlink($file);
    fwrite(STDERR, "Backup FAILED: uploads/proofs archive could not be created ({$uploadsError}). No backup kept; check the zip extension and disk space.\n");
    exit(1);
}
@chmod($uploadsFile, 0600);
umask($previousUmask);
echo "Uploads backup written: {$uploadsFile} ({$uploadsCount} file(s), " . filesize($uploadsFile) . " bytes)\n";

// Encryption at rest (required in production, see gate above). The
// passphrase travels via the environment (openssl -pass env:...),
// never on the command line. Dump and uploads archive (D-03) get
// identical treatment; if either fails, no backup is kept.
$encrypted = false;
$backupFiles = [$file, $uploadsFile];
if ($backupPassphrase !== '') {
    $previousUmask = umask(0077); // .enc/.hmac never briefly readable
    $encryptedFiles = [];
    foreach ($backupFiles as $plainFile) {
        $encFile = $plainFile . '.enc';
        $encCmd = sprintf(
            'openssl enc -aes-256-cbc -salt -pbkdf2 -iter 200000 -in %s -out %s -pass env:BACKUP_ENCRYPTION_PASSPHRASE',
            escapeshellarg($plainFile),
            escapeshellarg($encFile)
        );
        exec($encCmd, $encOutput, $encExit);
        if ($encExit !== 0 || !is_file($encFile) || filesize($encFile) === 0) {
            // Encryption was requested: never fall back to leaving
            // a plain file the operator believes is encrypted.
            foreach (array_merge($backupFiles, $encryptedFiles) as $cleanup) {
                @unlink($cleanup);
                @unlink($cleanup . '.enc');
                @unlink($cleanup . '.enc.hmac');
            }
            fwrite(STDERR, "Backup encryption FAILED (openssl exit {$encExit}). Plain files removed; no backup kept. Check openssl is installed.\n");
            exit(1);
        }
        @chmod($encFile, 0600);
        // Encrypt-then-MAC: HMAC-SHA256 over the ciphertext with
        // an HKDF-derived key (separate from the openssl PBKDF2
        // key), so tampering is detected before decryption.
        // --verify checks it.
        $macKey = hash_hkdf('sha256', $backupPassphrase, 32, 'pos-backup-hmac-v1');
        $hmac = $macKey === false ? false : hash_hmac_file('sha256', $encFile, $macKey);
        $hmacFile = $encFile . '.hmac';
        if ($hmac === false
            || file_put_contents($hmacFile, $hmac . '  ' . basename($encFile) . "\n", LOCK_EX) === false) {
            foreach (array_merge($backupFiles, $encryptedFiles) as $cleanup) {
                @unlink($cleanup);
                @unlink($cleanup . '.enc');
                @unlink($cleanup . '.enc.hmac');
            }
            @unlink($encFile);
            @unlink($hmacFile);
            fwrite(STDERR, "Backup authentication FAILED (HMAC sidecar). No backup kept; check disk space/permissions and re-run.\n");
            exit(1);
        }
        @chmod($hmacFile, 0600);
        @unlink($plainFile);
        $encryptedFiles[] = $encFile;
        echo "Backup encrypted: {$encFile} (" . filesize($encFile) . " bytes, AES-256-CBC/PBKDF2 + HMAC-SHA256)\n";
    }
    $backupFiles = $encryptedFiles;
    $file = $backupFiles[0];
    $uploadsFile = $backupFiles[1];
    $encrypted = true;
    umask($previousUmask);
    echo "Keep the backup passphrase stored separately from the backups; without it these files cannot be restored.\n";
}

// SHA-256 sidecars in sha256sum format ("<hash>  <basename>"), so
// both `backup.php --verify <file>` and `sha256sum -c <file>.sha256`
// (run in the backup directory) can prove dump and uploads archive
// intact before a restore. This detects corruption/tampering; it
// does not encrypt the files.
$sidecars = [];
foreach ($backupFiles as $backupFile) {
    $checksum = hash_file('sha256', $backupFile);
    $sidecar = $backupFile . '.sha256';
    if ($checksum === false
        || file_put_contents($sidecar, $checksum . '  ' . basename($backupFile) . "\n", LOCK_EX) === false) {
        // Keep the files (they may still be usable) but fail
        // loudly so cron mail/monitoring notices the backup
        // cannot be verified.
        fwrite(STDERR, "Backup written but checksum sidecar FAILED: {$sidecar}\n");
        fwrite(STDERR, "Do not treat this backup as verified; check disk space/permissions and re-run.\n");
        exit(1);
    }
    @chmod($sidecar, 0600);
    $sidecars[] = $sidecar;
    echo "Checksum written: {$sidecar} (sha256 {$checksum})\n";
}
$sidecar = $sidecars[0];

// Prune this database's dumps older than 14 days (only files this
// script's naming pattern produces; nothing else in the directory).
// Each pruned dump's checksum sidecar goes with it, and orphaned
// sidecars of the same pattern older than the cutoff are removed too.
$cutoff = time() - 14 * 86400;
$pruned = 0;
foreach (scandir($realOutDir) ?: [] as $entry) {
    if (!str_starts_with($entry, $name . '-')
        || !(str_ends_with($entry, '.sql') || str_ends_with($entry, '.sql.sha256')
            || str_ends_with($entry, '.sql.enc') || str_ends_with($entry, '.sql.enc.sha256')
            || str_ends_with($entry, '.sql.enc.hmac')
            || str_ends_with($entry, '-uploads.zip') || str_ends_with($entry, '-uploads.zip.sha256')
            || str_ends_with($entry, '-uploads.zip.enc') || str_ends_with($entry, '-uploads.zip.enc.sha256')
            || str_ends_with($entry, '-uploads.zip.enc.hmac'))) {
        continue;
    }
    $oldFile = $realOutDir . '/' . $entry;
    if (in_array($oldFile, $backupFiles, true) || in_array($oldFile, $sidecars, true)
        || !is_file($oldFile) || is_link($oldFile)) {
        continue;
    }
    $mtime = filemtime($oldFile);
    if ($mtime !== false && $mtime < $cutoff && @unlink($oldFile)) {
        if (str_ends_with($entry, '.sql') || str_ends_with($entry, '.sql.enc')) {
            $pruned++;
        }
        if (str_ends_with($entry, '.sql') || str_ends_with($entry, '.sql.enc')
            || str_ends_with($entry, '-uploads.zip') || str_ends_with($entry, '-uploads.zip.enc')) {
            @unlink($oldFile . '.sha256');
            @unlink($oldFile . '.hmac');
        }
    }
}
if ($pruned > 0) {
    echo "Pruned {$pruned} backup(s) older than 14 days.\n";
}
if (!$encrypted) {
    echo "WARNING: this backup is PLAIN SQL + PLAIN uploads zip (not encrypted) and contains full business data including proof pictures.\n";
    echo "Keep it only in access-controlled/encrypted storage. In production this needs the explicit BACKUP_ALLOW_PLAINTEXT=1 opt-out; prefer BACKUP_ENCRYPTION_PASSPHRASE (16+ chars) for encrypted dumps.\n";
}
echo "Keep daily backups for at least 14 days, copy one off-server weekly, and test restore monthly into a disposable database.\n";
