<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Env.php';

/**
 * Time-based one-time passwords (RFC 6238: HMAC-SHA1, 30-second steps, six
 * digits — what Google Authenticator, Microsoft Authenticator, Authy and
 * 1Password all speak) plus one-time recovery codes.
 *
 * Opt-in: off for every account until its owner switches it on from Account
 * security, and they may switch it off again. Nobody is made to enroll at
 * sign-in unless TWO_FACTOR_REQUIRED_ROLES in core/.env names their role —
 * see isRequiredFor().
 *
 * The secret is stored encrypted (AES-256-GCM, key APP_ENC_KEY in core/.env)
 * so a database dump or backup file on its own does not hand out working
 * second factors. Lose that key and every enrolled user has to be reset from
 * Permissions & Roles, so it is backed up with the rest of the server's
 * configuration, not in the database it protects.
 */
final class TwoFactor
{
    public const ISSUER = 'ATL Console';

    private const DIGITS = 6;
    private const PERIOD = 30;
    /** Steps either side of now that are accepted — covers phone clock drift. */
    private const WINDOW = 1;
    private const RECOVERY_CODE_COUNT = 10;
    /** No 0/O, 1/I/L: codes are read off paper and typed back. */
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * Whether a role must have 2FA — which means being made to set it up at
     * sign-in, and not being allowed to switch it off.
     *
     * No role, by default: 2FA stays off until the user turns it on. To make
     * it mandatory for some roles, list them in core/.env:
     *
     *     TWO_FACTOR_REQUIRED_ROLES=admin,developer
     */
    public static function isRequiredFor(string $role): bool
    {
        // The Security page's "Require 2FA for admin and developer" switch
        // (2026-12-07, 5_priv_security_settings.require_2fa_staff), on top of
        // whatever core/.env lists.
        if (in_array(strtolower($role), ['admin', 'developer'], true)) {
            try {
                require_once __DIR__ . '/../../core/SecuritySettings.php';
                if (SecuritySettings::get('require_2fa_staff') === '1') {
                    return true;
                }
            } catch (\Throwable $e) {
            }
        }
        $raw = (string) Env::get('TWO_FACTOR_REQUIRED_ROLES', '');
        if (trim($raw) === '' || $role === '') {
            return false;
        }
        $roles = array_map('trim', explode(',', strtolower($raw)));
        return in_array(strtolower($role), $roles, true);
    }

    /**
     * Whether this account must have 2FA: its role is listed in
     * TWO_FACTOR_REQUIRED_ROLES, or an admin has switched it on for this
     * user specifically (`totp_required`, set from Permissions & Roles).
     */
    public static function isRequiredForUser(int $userId, string $role): bool
    {
        if (self::isRequiredFor($role)) {
            return true;
        }
        try {
            $stmt = self::pdo()->prepare('SELECT `totp_required` FROM `5_priv_users` WHERE `id` = :id');
            $stmt->execute(['id' => $userId]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (\Throwable $e) {
            // Column not migrated yet: no per-user requirement exists.
            return false;
        }
    }

    /** Admin switch: require (or stop requiring) 2FA for one account. */
    public static function setRequired(int $userId, bool $required): void
    {
        self::pdo()->prepare('UPDATE `5_priv_users` SET `totp_required` = :r WHERE `id` = :id')
            ->execute(['r' => $required ? 1 : 0, 'id' => $userId]);
    }

    public static function isEnabled(int $userId): bool
    {
        try {
            $stmt = self::pdo()->prepare('SELECT `totp_enabled_at` FROM `5_priv_users` WHERE `id` = :id');
            $stmt->execute(['id' => $userId]);
            $v = $stmt->fetchColumn();
            return $v !== false && $v !== null;
        } catch (\Throwable $e) {
            // Unmigrated database: 2FA does not exist yet, so nobody has it on.
            return false;
        }
    }

    /** True when the server can store secrets at all (APP_ENC_KEY is set). */
    public static function isConfigured(): bool
    {
        try {
            self::key();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ---- enrollment ------------------------------------------------------

    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function otpauthUri(string $username, string $secret): string
    {
        $label = rawurlencode(self::ISSUER . ':' . $username);
        return 'otpauth://totp/' . $label . '?secret=' . $secret
            . '&issuer=' . rawurlencode(self::ISSUER)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /**
     * Turns 2FA on once the user has proved their app produces the right
     * code for $secret. Returns the new recovery codes (plain, shown once) or
     * null if the code did not match.
     *
     * @return array<int, string>|null
     */
    public static function enable(int $userId, string $secret, string $code): ?array
    {
        $step = self::matchingStep($secret, $code, null);
        if ($step === null) {
            return null;
        }

        self::pdo()->prepare(
            'UPDATE `5_priv_users` SET `totp_secret` = :s, `totp_enabled_at` = NOW(), `totp_last_step` = :step WHERE `id` = :id'
        )->execute(['s' => self::encrypt($secret), 'step' => $step, 'id' => $userId]);

        return self::regenerateRecoveryCodes($userId);
    }

    /** Off, secret and recovery codes gone. Used by self-disable and admin reset. */
    public static function disable(int $userId): void
    {
        $pdo = self::pdo();
        $pdo->prepare(
            'UPDATE `5_priv_users` SET `totp_secret` = NULL, `totp_enabled_at` = NULL, `totp_last_step` = NULL WHERE `id` = :id'
        )->execute(['id' => $userId]);
        $pdo->prepare('DELETE FROM `5_priv_user_recovery_codes` WHERE `user_id` = :id')->execute(['id' => $userId]);
    }

    /**
     * Replaces every recovery code (used or not) with a fresh set.
     *
     * @return array<int, string> the plain codes, formatted XXXXX-XXXXX
     */
    public static function regenerateRecoveryCodes(int $userId): array
    {
        $codes = [];
        $alphabetLen = strlen(self::RECOVERY_ALPHABET);
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= self::RECOVERY_ALPHABET[random_int(0, $alphabetLen - 1)];
            }
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }

        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM `5_priv_user_recovery_codes` WHERE `user_id` = :id')->execute(['id' => $userId]);
            $ins = $pdo->prepare('INSERT INTO `5_priv_user_recovery_codes` (`user_id`, `code_hash`) VALUES (:id, :h)');
            foreach ($codes as $c) {
                $ins->execute(['id' => $userId, 'h' => password_hash(self::normalizeRecovery($c), PASSWORD_DEFAULT)]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $codes;
    }

    public static function recoveryCodesLeft(int $userId): int
    {
        try {
            $stmt = self::pdo()->prepare(
                'SELECT COUNT(*) FROM `5_priv_user_recovery_codes` WHERE `user_id` = :id AND `used_at` IS NULL'
            );
            $stmt->execute(['id' => $userId]);
            return (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ---- verification ----------------------------------------------------

    /**
     * Checks a code typed at sign-in (or to confirm a sensitive change).
     * Six digits are tried as an authenticator code; anything else as a
     * recovery code, which is used up if it matches.
     *
     * @return string|false 'totp', 'recovery', or false
     */
    public static function verify(int $userId, string $input)
    {
        $input = trim($input);
        $digits = preg_replace('/\s+/', '', $input);

        if (preg_match('/^\d{' . self::DIGITS . '}$/', (string) $digits)) {
            return self::verifyTotp($userId, (string) $digits) ? 'totp' : false;
        }

        return self::useRecoveryCode($userId, $input) ? 'recovery' : false;
    }

    private static function verifyTotp(int $userId, string $code): bool
    {
        $stmt = self::pdo()->prepare(
            'SELECT `totp_secret`, `totp_last_step` FROM `5_priv_users` WHERE `id` = :id AND `totp_enabled_at` IS NOT NULL'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || empty($row['totp_secret'])) {
            return false;
        }

        $secret = self::decrypt((string) $row['totp_secret']);
        if ($secret === null) {
            error_log("TwoFactor: cannot decrypt the secret for user {$userId} — has APP_ENC_KEY changed?");
            return false;
        }

        $last = $row['totp_last_step'] !== null ? (int) $row['totp_last_step'] : null;
        $step = self::matchingStep($secret, $code, $last);
        if ($step === null) {
            return false;
        }

        // Claimed atomically: of two requests racing with the same code, only
        // one moves last_step forward, so a code is good exactly once.
        $upd = self::pdo()->prepare(
            'UPDATE `5_priv_users` SET `totp_last_step` = :step
             WHERE `id` = :id AND (`totp_last_step` IS NULL OR `totp_last_step` < :step2)'
        );
        $upd->execute(['step' => $step, 'step2' => $step, 'id' => $userId]);

        return $upd->rowCount() === 1;
    }

    private static function useRecoveryCode(int $userId, string $input): bool
    {
        $norm = self::normalizeRecovery($input);
        if (strlen($norm) !== 10) {
            return false;
        }

        $stmt = self::pdo()->prepare(
            'SELECT `id`, `code_hash` FROM `5_priv_user_recovery_codes` WHERE `user_id` = :id AND `used_at` IS NULL'
        );
        $stmt->execute(['id' => $userId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (password_verify($norm, (string) $row['code_hash'])) {
                $upd = self::pdo()->prepare(
                    'UPDATE `5_priv_user_recovery_codes` SET `used_at` = NOW() WHERE `id` = :id AND `used_at` IS NULL'
                );
                $upd->execute(['id' => (int) $row['id']]);
                return $upd->rowCount() === 1;
            }
        }

        return false;
    }

    /** The step $code is valid for, within the window and after $afterStep, or null. */
    private static function matchingStep(string $secret, string $code, ?int $afterStep): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', (string) $code)) {
            return null;
        }

        $now = intdiv(time(), self::PERIOD);
        for ($s = $now - self::WINDOW; $s <= $now + self::WINDOW; $s++) {
            if ($afterStep !== null && $s <= $afterStep) {
                continue;
            }
            if (hash_equals(self::codeAt($secret, $s), (string) $code)) {
                return $s;
            }
        }

        return null;
    }

    public static function codeAt(string $secretBase32, int $step): string
    {
        $key = self::base32Decode($secretBase32);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $bin = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function normalizeRecovery(string $s): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
    }

    // ---- secret storage --------------------------------------------------

    private static function key(): string
    {
        $raw = (string) Env::get('APP_ENC_KEY', '');
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('APP_ENC_KEY in core/.env must be 32 random bytes, base64-encoded.');
        }
        return $key;
    }

    private static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new RuntimeException('Could not encrypt the 2FA secret.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    private static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $bin = base64_decode(substr($stored, 3), true);
        if ($bin === false || strlen($bin) < 29) {
            return null;
        }
        try {
            $plain = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
        } catch (\Throwable $e) {
            return null;
        }
        return $plain === false ? null : $plain;
    }

    // ---- base32 (RFC 4648, what otpauth:// secrets are written in) --------

    private static function base32Encode(string $bin): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    private static function base32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
