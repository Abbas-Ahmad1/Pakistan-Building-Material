<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal WebAuthn (passkey) verification for ADMIN fingerprint login.
 *
 * No external dependencies (shared hosting has no composer install):
 *  - CBOR decoding for attestationObject / COSE public keys
 *  - COSE EC2 (ES256) and RSA (RS256) keys converted to PEM
 *  - Assertion signature verification via openssl
 *
 * Deliberately narrow scope, fail-closed everywhere:
 *  - attestation format "none" only (platform authenticators)
 *  - user verification (fingerprint/PIN on device) REQUIRED
 *  - RP ID hash, origin, challenge and ceremony type all checked
 *  - sign-count clone detection when the authenticator reports one
 *
 * Anything malformed throws InvalidArgumentException; callers turn
 * that into a generic 401/422 without leaking which check failed.
 */
class WebAuthn
{
    /** Flags in authenticatorData. */
    private const FLAG_UP = 0x01; // user present
    private const FLAG_UV = 0x04; // user verified (fingerprint)
    private const FLAG_AT = 0x40; // attested credential data present

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        if ($value === '' || strlen($value) > 8192
            || !preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value)) {
            throw new \InvalidArgumentException('Invalid base64url value');
        }
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder === 1) {
            throw new \InvalidArgumentException('Invalid base64url length');
        }
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid base64url value');
        }
        return $decoded;
    }

    /**
     * Verify clientDataJSON against the expected ceremony, challenge
     * and origin. Returns the raw JSON bytes (for the signature hash).
     */
    public static function verifyClientData(
        string $clientDataJson,
        string $expectedType,
        string $expectedChallengeB64Url,
        string $expectedOrigin
    ): string {
        if (strlen($clientDataJson) > 4096) {
            throw new \InvalidArgumentException('clientDataJSON too large');
        }
        $data = json_decode($clientDataJson, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('clientDataJSON is not JSON');
        }
        if (($data['type'] ?? null) !== $expectedType) {
            throw new \InvalidArgumentException('Wrong ceremony type');
        }
        $challenge = $data['challenge'] ?? null;
        if (!is_string($challenge) || !hash_equals($expectedChallengeB64Url, $challenge)) {
            throw new \InvalidArgumentException('Challenge mismatch');
        }
        $origin = $data['origin'] ?? null;
        if (!is_string($origin) || !hash_equals($expectedOrigin, $origin)) {
            throw new \InvalidArgumentException('Origin mismatch');
        }
        if (($data['crossOrigin'] ?? false) === true) {
            throw new \InvalidArgumentException('Cross-origin ceremony refused');
        }
        return $clientDataJson;
    }

    /**
     * Parse authenticatorData. Returns flags, sign count and, for
     * registration, the attested credential id + COSE public key map.
     *
     * @return array{flags:int, sign_count:int, credential_id:?string, cose_key:?array}
     */
    public static function parseAuthenticatorData(string $authData, string $rpId, bool $expectAttested): array
    {
        // rpIdHash(32) + flags(1) + signCount(4) minimum.
        if (strlen($authData) < 37 || strlen($authData) > 4096) {
            throw new \InvalidArgumentException('authenticatorData length invalid');
        }
        $rpIdHash = substr($authData, 0, 32);
        if (!hash_equals(hash('sha256', $rpId, true), $rpIdHash)) {
            throw new \InvalidArgumentException('RP ID hash mismatch');
        }
        $flags = ord($authData[32]);
        if (($flags & self::FLAG_UP) === 0) {
            throw new \InvalidArgumentException('User presence not confirmed');
        }
        // Fingerprint login means the device must have verified the
        // user (biometric or device PIN), not just touched a sensor.
        if (($flags & self::FLAG_UV) === 0) {
            throw new \InvalidArgumentException('User verification not confirmed');
        }
        $signCount = unpack('N', substr($authData, 33, 4))[1];

        $credentialId = null;
        $coseKey = null;
        if (($flags & self::FLAG_AT) !== 0) {
            // AAGUID(16) + credentialIdLength(2) + credentialId + COSE key.
            if (strlen($authData) < 55) {
                throw new \InvalidArgumentException('Attested data truncated');
            }
            $credIdLength = unpack('n', substr($authData, 53, 2))[1];
            // D-08: credential_id is stored base64url in a
            // VARCHAR(512); 384 raw bytes encode to exactly 512
            // chars. Anything longer could never be stored or
            // matched at login (which already rejects >512), so
            // refuse it here instead of a truncated/500 insert.
            if ($credIdLength < 1 || $credIdLength > 384
                || strlen($authData) < 55 + $credIdLength) {
                throw new \InvalidArgumentException('Credential id length invalid');
            }
            $credentialId = substr($authData, 55, $credIdLength);
            $coseBytes = substr($authData, 55 + $credIdLength);
            $offset = 0;
            $coseKey = self::cborDecode($coseBytes, $offset);
            if (!is_array($coseKey)) {
                throw new \InvalidArgumentException('COSE key is not a map');
            }
            // Extension data after the COSE key is allowed by spec;
            // trailing garbage that is not valid CBOR is not checked
            // further because nothing here trusts it.
        } elseif ($expectAttested) {
            throw new \InvalidArgumentException('Attested credential data missing');
        }

        return [
            'flags' => $flags,
            'sign_count' => $signCount,
            'credential_id' => $credentialId,
            'cose_key' => $coseKey,
        ];
    }

    /**
     * Verify a registration attestationObject (fmt "none" only).
     *
     * @return array{credential_id:string, public_key_pem:string, sign_count:int}
     */
    public static function verifyRegistration(string $attestationObject, string $rpId): array
    {
        if (strlen($attestationObject) > 16384) {
            throw new \InvalidArgumentException('attestationObject too large');
        }
        $offset = 0;
        $attestation = self::cborDecode($attestationObject, $offset);
        if (!is_array($attestation)) {
            throw new \InvalidArgumentException('attestationObject is not a map');
        }
        // Only "none": platform passkeys do not need attestation
        // chains, and accepting packed/fido-u2f without verifying
        // their statements would be worse than refusing them.
        if (($attestation['fmt'] ?? null) !== 'none') {
            throw new \InvalidArgumentException('Only attestation format none is accepted');
        }
        $authData = $attestation['authData'] ?? null;
        if (!is_string($authData)) {
            throw new \InvalidArgumentException('authData missing');
        }
        $parsed = self::parseAuthenticatorData($authData, $rpId, true);
        if ($parsed['credential_id'] === null || $parsed['cose_key'] === null) {
            throw new \InvalidArgumentException('Attested credential missing');
        }
        return [
            'credential_id' => $parsed['credential_id'],
            'public_key_pem' => self::coseKeyToPem($parsed['cose_key']),
            'sign_count' => $parsed['sign_count'],
        ];
    }

    /**
     * Verify an assertion signature. Returns the new sign count.
     * Throws on any mismatch, including a sign count that goes
     * backwards (cloned authenticator signal) when counts are used.
     */
    public static function verifyAssertion(
        string $authenticatorData,
        string $clientDataJson,
        string $signature,
        string $publicKeyPem,
        string $rpId,
        int $storedSignCount
    ): int {
        $parsed = self::parseAuthenticatorData($authenticatorData, $rpId, false);
        $signed = $authenticatorData . hash('sha256', $clientDataJson, true);
        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            throw new \InvalidArgumentException('Stored public key unreadable');
        }
        $result = openssl_verify($signed, $signature, $key, OPENSSL_ALGO_SHA256);
        if ($result !== 1) {
            throw new \InvalidArgumentException('Signature verification failed');
        }
        $signCount = $parsed['sign_count'];
        // Many platform passkeys always report 0; only enforce the
        // clone check when either side actually counts.
        if (($signCount !== 0 || $storedSignCount !== 0) && $signCount <= $storedSignCount) {
            throw new \InvalidArgumentException('Sign count did not increase');
        }
        return $signCount;
    }

    /**
     * Convert a COSE_Key map (ES256 EC2 or RS256 RSA) to a PEM
     * SubjectPublicKeyInfo that openssl can verify against.
     */
    public static function coseKeyToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;

        if ($kty === 2 && $alg === -7) {
            // EC2 / ES256 / P-256.
            if (($cose[-1] ?? null) !== 1) {
                throw new \InvalidArgumentException('Only P-256 EC keys are accepted');
            }
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new \InvalidArgumentException('EC coordinates invalid');
            }
            $point = "\x04" . $x . $y;
            $algorithm = self::derSequence(
                self::derOid('1.2.840.10045.2.1')      // id-ecPublicKey
                . self::derOid('1.2.840.10045.3.1.7')  // prime256v1
            );
            $spki = self::derSequence($algorithm . self::derBitString($point));
        } elseif ($kty === 3 && $alg === -257) {
            // RSA / RS256.
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (!is_string($n) || !is_string($e)
                || strlen($n) < 256 || strlen($n) > 512
                || strlen($e) < 1 || strlen($e) > 8) {
                throw new \InvalidArgumentException('RSA parameters invalid');
            }
            $rsaPublicKey = self::derSequence(self::derInteger($n) . self::derInteger($e));
            $algorithm = self::derSequence(
                self::derOid('1.2.840.113549.1.1.1') . "\x05\x00" // rsaEncryption + NULL
            );
            $spki = self::derSequence($algorithm . self::derBitString($rsaPublicKey));
        } else {
            throw new \InvalidArgumentException('Unsupported COSE key type or algorithm');
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new \InvalidArgumentException('Public key could not be constructed');
        }
        return $pem;
    }

    // ---- DER helpers -------------------------------------------------

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xFF) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derTlv(int $tag, string $value): string
    {
        return chr($tag) . self::derLength(strlen($value)) . $value;
    }

    private static function derSequence(string $value): string
    {
        return self::derTlv(0x30, $value);
    }

    private static function derBitString(string $value): string
    {
        return self::derTlv(0x03, "\x00" . $value);
    }

    private static function derInteger(string $bigEndian): string
    {
        $value = ltrim($bigEndian, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }
        return self::derTlv(0x02, $value);
    }

    private static function derOid(string $oid): string
    {
        $parts = array_map('intval', explode('.', $oid));
        $bytes = chr($parts[0] * 40 + $parts[1]);
        foreach (array_slice($parts, 2) as $part) {
            $encoded = chr($part & 0x7F);
            $part >>= 7;
            while ($part > 0) {
                $encoded = chr(0x80 | ($part & 0x7F)) . $encoded;
                $part >>= 7;
            }
            $bytes .= $encoded;
        }
        return self::derTlv(0x06, $bytes);
    }

    // ---- CBOR decoder ------------------------------------------------
    // Definite-length items only (what browsers/authenticators emit
    // for attestation). Indefinite lengths, tags and floats are
    // refused rather than guessed at.

    public static function cborDecode(string $bytes, int &$offset, int $depth = 0): mixed
    {
        if ($depth > 8 || $offset >= strlen($bytes)) {
            throw new \InvalidArgumentException('CBOR truncated or too deep');
        }
        $initial = ord($bytes[$offset]);
        $offset++;
        $major = $initial >> 5;
        $info = $initial & 0x1F;
        $argument = self::cborArgument($bytes, $offset, $info);

        switch ($major) {
            case 0: // unsigned int
                return $argument;
            case 1: // negative int
                return -1 - $argument;
            case 2: // byte string
            case 3: // text string
                if ($argument > 16384 || $offset + $argument > strlen($bytes)) {
                    throw new \InvalidArgumentException('CBOR string truncated');
                }
                $value = substr($bytes, $offset, $argument);
                $offset += $argument;
                return $value;
            case 4: // array
                if ($argument > 256) {
                    throw new \InvalidArgumentException('CBOR array too large');
                }
                $items = [];
                for ($i = 0; $i < $argument; $i++) {
                    $items[] = self::cborDecode($bytes, $offset, $depth + 1);
                }
                return $items;
            case 5: // map
                if ($argument > 256) {
                    throw new \InvalidArgumentException('CBOR map too large');
                }
                $map = [];
                for ($i = 0; $i < $argument; $i++) {
                    $key = self::cborDecode($bytes, $offset, $depth + 1);
                    if (!is_int($key) && !is_string($key)) {
                        throw new \InvalidArgumentException('CBOR map key type unsupported');
                    }
                    $map[$key] = self::cborDecode($bytes, $offset, $depth + 1);
                }
                return $map;
            case 7: // simple values
                if ($info === 20) {
                    return false;
                }
                if ($info === 21) {
                    return true;
                }
                if ($info === 22) {
                    return null;
                }
                throw new \InvalidArgumentException('CBOR simple value unsupported');
            default:
                throw new \InvalidArgumentException('CBOR major type unsupported');
        }
    }

    private static function cborArgument(string $bytes, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $lengths = [24 => 1, 25 => 2, 26 => 4, 27 => 8];
        if (!isset($lengths[$info])) {
            // 28-30 reserved, 31 indefinite: refuse both.
            throw new \InvalidArgumentException('CBOR length form unsupported');
        }
        $length = $lengths[$info];
        if ($offset + $length > strlen($bytes)) {
            throw new \InvalidArgumentException('CBOR argument truncated');
        }
        $value = 0;
        for ($i = 0; $i < $length; $i++) {
            $value = ($value << 8) | ord($bytes[$offset + $i]);
        }
        $offset += $length;
        if ($value < 0) {
            throw new \InvalidArgumentException('CBOR argument overflow');
        }
        return $value;
    }
}
