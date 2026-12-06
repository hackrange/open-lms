<?php
/**
 * Password hashing and symmetric encryption at rest.
 *
 * Author: Tim Rice
 *
 * Passwords: Argon2id, or bcrypt where unavailable. Secrets at rest:
 * AES-256-CBC with an HMAC checked before decryption.
 */

declare(strict_types=1);

namespace Lms;

final class Encryption
{
    private static function key(): string
    {
        $raw = (string) Config::get('encryption.key', '');
        // The key is stored base64; fall back to raw bytes if not decodable.
        $decoded = base64_decode($raw, true);
        $key = $decoded !== false ? $decoded : $raw;
        // OpenSSL would silently pad or truncate a wrong-length key.
        if (strlen($key) !== 32) {
            throw new \RuntimeException('Encryption key must decode to exactly 32 bytes for AES-256; check the encryption.key setting.');
        }
        return $key;
    }

    /** A 32-byte key for one named purpose, derived from the master key. */
    public static function subkey(string $purpose): string
    {
        return hash_hmac('sha256', 'lms-subkey|' . $purpose, self::key(), true);
    }

    // --------------------------------------------------------------- passwords
    public static function hashPassword(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 2,
            ]);
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        // Keep these cost parameters in step with hashPassword().
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 2,
            ]);
        }
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    // -------------------------------------------------------------- encryption
    public static function encrypt(string $plaintext): string
    {
        $cipher = (string) Config::get('encryption.cipher', 'AES-256-CBC');
        $key    = self::key();
        $ivLen  = openssl_cipher_iv_length($cipher) ?: 16;
        $iv     = random_bytes($ivLen);

        $ciphertext = openssl_encrypt($plaintext, $cipher, $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        $mac = hash_hmac((string) Config::get('encryption.digest', 'sha256'), $iv . $ciphertext, $key, true);

        // Format: base64( iv | mac | ciphertext )
        return base64_encode($iv . $mac . $ciphertext);
    }

    public static function decrypt(string $payload): ?string
    {
        $cipher = (string) Config::get('encryption.cipher', 'AES-256-CBC');
        $digest = (string) Config::get('encryption.digest', 'sha256');
        $key    = self::key();

        $raw = base64_decode($payload, true);
        if ($raw === false) {
            return null;
        }
        $ivLen  = openssl_cipher_iv_length($cipher) ?: 16;
        $macLen = strlen(hash($digest, '', true));
        if (strlen($raw) < $ivLen + $macLen) {
            return null;
        }

        $iv         = substr($raw, 0, $ivLen);
        $mac        = substr($raw, $ivLen, $macLen);
        $ciphertext = substr($raw, $ivLen + $macLen);

        $expected = hash_hmac($digest, $iv . $ciphertext, $key, true);
        if (!hash_equals($expected, $mac)) {
            return null;   // tampered or wrong key
        }

        $plaintext = openssl_decrypt($ciphertext, $cipher, $key, OPENSSL_RAW_DATA, $iv);
        return $plaintext === false ? null : $plaintext;
    }
}
