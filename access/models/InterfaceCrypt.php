<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Env.php';

/**
 * Encryption for the Interface Manager's stored data (2026-12-09): which
 * tables, files and folders each interface maps, the backups' details, a
 * scheduled cleanup's ZIP password. A database dump on its own shows none of
 * them.
 *
 * Key: IFACE_ENC_KEY in core/.env (32 random bytes, base64) when set, else
 * one derived from APP_ENC_KEY with HKDF (its own label, so it is never the
 * key 2FA secrets use). AES-256-GCM, a fresh 12-byte IV per value; the
 * stored form is "i1:" + base64(iv . tag . ciphertext).
 *
 * lookup(): a keyed hash (HMAC-SHA256, another derived key) of a value, so
 * a mapping can be found and kept unique without storing it readable.
 */
final class InterfaceCrypt
{
    private static ?string $root = null;

    /** True when a key is available (IFACE_ENC_KEY or APP_ENC_KEY). */
    public static function ready(): bool
    {
        try {
            self::root();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function root(): string
    {
        if (self::$root !== null) {
            return self::$root;
        }
        foreach (['IFACE_ENC_KEY', 'APP_ENC_KEY'] as $name) {
            $raw = base64_decode(trim((string) Env::get($name, '')), true);
            if ($raw !== false && strlen($raw) === 32) {
                return self::$root = $raw;
            }
        }
        throw new RuntimeException('Set IFACE_ENC_KEY (or APP_ENC_KEY) in core/.env: 32 random bytes, base64-encoded.');
    }

    private static function subKey(string $label): string
    {
        return hash_hkdf('sha256', self::root(), 32, 'atl-iface-' . $label);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::subKey('data'), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new RuntimeException('Could not encrypt the value.');
        }
        return 'i1:' . base64_encode($iv . $tag . $ct);
    }

    /** The plain value, or null when it cannot be opened (another key, or changed). */
    public static function decrypt(?string $stored): ?string
    {
        if ($stored === null || !str_starts_with($stored, 'i1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        try {
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::subKey('data'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        } catch (\Throwable $e) {
            return null;
        }
        return $plain === false ? null : $plain;
    }

    /** An array stored encrypted as JSON. */
    public static function encryptJson(array $value): string
    {
        return self::encrypt((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<mixed> the array, or [] when it cannot be opened */
    public static function decryptJson(?string $stored): array
    {
        $plain = self::decrypt($stored);
        $v = $plain === null ? null : json_decode($plain, true);
        return is_array($v) ? $v : [];
    }

    /** A keyed hash of $value: equal values, equal hashes; unreadable. */
    public static function lookup(string $value): string
    {
        return hash_hmac('sha256', $value, self::subKey('lookup'));
    }
}
