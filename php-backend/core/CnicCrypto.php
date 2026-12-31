<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * CNIC encryption at rest (SEC-03, migration 031).
 *
 * Hawala receiver CNICs are identity documents, not business data:
 * they must not sit in the database (and therefore in every plain
 * backup dump) as readable text. When CNIC_ENCRYPTION_KEY is set in
 * php-backend/.env, every new CNIC write is stored as
 *
 *     enc:v1:<base64( 12-byte IV | 16-byte GCM tag | ciphertext )>
 *
 * using AES-256-GCM with a fresh random IV per value, and a keyed
 * HMAC-SHA256 of the digits is stored alongside it in
 * receiver_cnic_hash so an exact-CNIC lookup stays possible without
 * decrypting (or indexing) the plaintext. The masked display the API
 * has always returned (35202-*******-1 for cashiers, full for ADMIN)
 * is unchanged: decryption happens server-side before masking.
 *
 * Key format: exactly 32 bytes, given as 64 hex characters or as
 * base64 (44 characters). Generate one with:
 *     php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
 * or: openssl rand -base64 32
 *
 * Fail-closed (M-05b, Abbas decision 2026-12-31):
 *  - Key UNSET: CNIC writes are REFUSED with a clear error, unless
 *    the operator explicitly sets ALLOW_PLAINTEXT_CNIC=1 in
 *    php-backend/.env (local/demo opt-out only, never production).
 *    Plaintext storage is no longer the silent default.
 *  - Legacy plaintext rows are always readable, key or no key, so
 *    turning encryption on never locks out history. Run
 *    scripts/encrypt-cnic.php to encrypt those rows in place.
 *  - Key set but INVALID (not 32 bytes hex/base64): CNIC writes
 *    fail closed with an error instead of silently storing
 *    plaintext the operator believed was encrypted.
 *  - Encrypted row but key missing/wrong/changed: the value is
 *    unrecoverable by design. Reads surface a masked placeholder,
 *    never the ciphertext; losing the key loses every encrypted
 *    CNIC permanently, so the key must be backed up separately
 *    from the database backups (password manager), like the backup
 *    passphrase. Rotating the key requires re-encrypting with the
 *    old key still available -- there is no rotation tool yet.
 */
class CnicCrypto
{
    /** Stored-value prefix marking an encrypted CNIC (format v1). */
    public const PREFIX = 'enc:v1:';

    private const CIPHER = 'aes-256-gcm';
    private const AAD = 'hawala-receiver-cnic-v1';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /**
     * Parsed key bytes, or null when unset/invalid. The raw env
     * value is re-read on every call (cheap) so CLI scripts and
     * tests can change it without stale static state.
     */
    private static function keyBytes(): ?string
    {
        $raw = getenv('CNIC_ENCRYPTION_KEY');
        if ($raw === false) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        // 64 hex characters = 32 bytes.
        if (preg_match('/^[0-9a-fA-F]{64}$/', $raw) === 1) {
            $bytes = hex2bin($raw);
            return $bytes !== false && strlen($bytes) === 32 ? $bytes : null;
        }
        // Base64 (standard or URL-safe, padding optional) = 32 bytes.
        $normalized = strtr($raw, '-_', '+/');
        $remainder = strlen($normalized) % 4;
        if ($remainder !== 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }
        $bytes = base64_decode($normalized, true);
        return $bytes !== false && strlen($bytes) === 32 ? $bytes : null;
    }

    /** True when CNIC_ENCRYPTION_KEY is present in the environment. */
    public static function keyConfigured(): bool
    {
        $raw = getenv('CNIC_ENCRYPTION_KEY');
        return $raw !== false && trim($raw) !== '';
    }

    /** True when a usable 32-byte key is configured. */
    public static function encryptionEnabled(): bool
    {
        return self::keyBytes() !== null;
    }

    /**
     * Explicit plaintext opt-out for local/demo installs only.
     * ALLOW_PLAINTEXT_CNIC=1 (or true/yes) in php-backend/.env.
     * Never set this in production: CNICs then sit readable in the
     * database and every backup dump.
     */
    public static function plaintextAllowed(): bool
    {
        $raw = getenv('ALLOW_PLAINTEXT_CNIC');
        if ($raw === false) {
            return false;
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes'], true);
    }

    /**
     * Operator-facing problem with the key configuration, or null
     * when encryption is on. Without a key, CNIC writes are refused
     * (fail-closed, M-05b) unless ALLOW_PLAINTEXT_CNIC=1 was set
     * explicitly for a local/demo install.
     */
    public static function configurationWarning(): ?string
    {
        if (self::keyConfigured() && !self::encryptionEnabled()) {
            return 'CNIC_ENCRYPTION_KEY is set but is not a 32-byte key '
                . '(64 hex characters or base64). CNIC writes are refused '
                . 'until it is fixed; see DEPLOYMENT_CPANEL.md (SEC-03).';
        }
        if (!self::keyConfigured()) {
            if (self::plaintextAllowed()) {
                return 'ALLOW_PLAINTEXT_CNIC=1 is set: hawala receiver CNICs '
                    . 'are stored in PLAINTEXT (local/demo opt-out only, never '
                    . 'production). Set CNIC_ENCRYPTION_KEY and remove the '
                    . 'opt-out before real use. See DEPLOYMENT_CPANEL.md.';
            }
            return 'CNIC_ENCRYPTION_KEY is not set: CNIC writes are refused '
                . '(fail-closed, M-05b) so identity numbers never sit in '
                . 'plaintext. Set a 32-byte key in php-backend/.env and back '
                . 'it up separately -- losing it makes encrypted CNICs '
                . 'unrecoverable. Local/demo only: ALLOW_PLAINTEXT_CNIC=1 '
                . 'explicitly opts out. See DEPLOYMENT_CPANEL.md.';
        }
        return null;
    }

    /** Whether a stored value is in encrypted (enc:v1:) format. */
    public static function isEncrypted(?string $stored): bool
    {
        return $stored !== null && str_starts_with($stored, self::PREFIX);
    }

    /**
     * Value to store for a normalized plaintext CNIC
     * (#####-#######-#), or null for no CNIC. Throws when no key is
     * configured (fail-closed, M-05b) unless ALLOW_PLAINTEXT_CNIC=1
     * was set explicitly for local/demo; also throws when a key is
     * configured but unusable, so a typo'd key can never silently
     * downgrade storage to plaintext.
     */
    public static function encryptForStorage(?string $plainCnic): ?string
    {
        if ($plainCnic === null || $plainCnic === '') {
            return null;
        }
        if (!self::keyConfigured()) {
            if (self::plaintextAllowed()) {
                return $plainCnic;
            }
            throw new RuntimeException(
                'CNIC_ENCRYPTION_KEY is not set on this server, so the CNIC '
                . 'cannot be stored safely and was not recorded. Set the key '
                . 'in php-backend/.env first (local/demo only: '
                . 'ALLOW_PLAINTEXT_CNIC=1 explicitly opts out).'
            );
        }
        $key = self::keyBytes();
        if ($key === null) {
            throw new RuntimeException(
                'CNIC_ENCRYPTION_KEY is set but is not a valid 32-byte key '
                . '(64 hex characters or base64). Refusing to store the CNIC '
                . 'in plaintext; fix the key in php-backend/.env first.'
            );
        }
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plainCnic,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::AAD,
            self::TAG_BYTES
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('CNIC encryption failed (openssl). Refusing to store it in plaintext.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Plaintext CNIC for a stored value: legacy plaintext passes
     * through unchanged; enc:v1: values are decrypted. Throws when
     * an encrypted value cannot be read (key missing, wrong, or the
     * value was tampered with) so callers can show a masked
     * placeholder / clear error instead of ciphertext or a guess.
     */
    public static function decryptFromStorage(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        if (!self::isEncrypted($stored)) {
            return $stored;
        }
        $key = self::keyBytes();
        if ($key === null) {
            throw new RuntimeException(
                'A stored CNIC is encrypted but CNIC_ENCRYPTION_KEY is '
                . 'missing or invalid, so it cannot be read.'
            );
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            throw new RuntimeException('A stored encrypted CNIC is malformed and cannot be read.');
        }
        $iv = substr($raw, 0, self::IV_BYTES);
        $tag = substr($raw, self::IV_BYTES, self::TAG_BYTES);
        $ciphertext = substr($raw, self::IV_BYTES + self::TAG_BYTES);
        $plain = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::AAD
        );
        if ($plain === false) {
            throw new RuntimeException(
                'A stored CNIC could not be decrypted (wrong '
                . 'CNIC_ENCRYPTION_KEY or corrupted value).'
            );
        }
        return $plain;
    }

    /**
     * Keyed lookup hash for receiver_cnic_hash: HMAC-SHA256 over
     * the 13 digits, domain-separated from the encryption use of
     * the same key. Null when there is no CNIC or no usable key
     * (a hash without the key would be a plain SHA-256 of a
     * 13-digit number, which is brute-forceable and must never be
     * stored). Throws on a configured-but-invalid key, matching
     * encryptForStorage().
     */
    public static function lookupHash(?string $plainCnic): ?string
    {
        if ($plainCnic === null || $plainCnic === '') {
            return null;
        }
        if (!self::keyConfigured()) {
            return null;
        }
        $key = self::keyBytes();
        if ($key === null) {
            throw new RuntimeException(
                'CNIC_ENCRYPTION_KEY is set but is not a valid 32-byte key '
                . '(64 hex characters or base64).'
            );
        }
        $digits = preg_replace('/\D+/', '', $plainCnic) ?? '';
        return hash_hmac('sha256', 'cnic-lookup:v1:' . $digits, $key);
    }
}
