<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * The security guards' settings (2026-12-07, doc/SECURITY_HARDENING_PROMPT):
 * each guard's mode and its numbers, in `5_priv_security_settings` (one row
 * per key). `5_priv_app_settings` is a single row with fixed columns
 * (maintenance mode), so these have a table of their own.
 *
 * Modes:
 *   off      the guard does nothing;
 *   monitor  it logs what it would have blocked (5_priv_security_events),
 *            blocks nothing - the default, to watch for false positives;
 *   enforce  it blocks.
 *
 * Read from the database once per request (ThreatGuard runs before
 * routing). Not kept in a cache file (removed 2026-12-07).
 */
final class SecuritySettings
{
    public const TABLE = '5_priv_security_settings';

    public const MODES = ['off', 'monitor', 'enforce'];

    /**
     * Guards with a mode. key => [label, what it does].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const GUARDS = [
        'login_throttle'   => ['Login throttling', 'Blocks an address for 15 minutes after 5 failed sign-ins (or 2FA codes) in 15 minutes, and a username after 10 from any address. Trusted addresses are never blocked.'],
        'session_guard'    => ['Session timeouts', 'Signs a staff session out after it is idle, any session once it is too old, and one whose browser changes.'],
        'step_up'          => ['Re-authentication', 'Asks for the password or a 2FA code again before backups, exports, permission, user and settings changes.'],
        'threat_guard'     => ['Bot and scanner blocking', 'Trap URLs, rate limits, scanner User-Agents, bot signals and IP bans.'],
        'csp'              => ['Content Security Policy', 'Monitor sends it report-only; enforce makes the browser refuse what it does not allow.'],
        'temp_password'    => ['Temporary password expiry', 'A password set by an admin (new account, upload, reset) stops working after 72 hours unless it was changed.'],
    ];

    /** Every key and its default. @var array<string, string> */
    public const DEFAULTS = [
        // Enforce from the start (user, 2026-12-07: "15 wrong logins ... none
        // were blocked"); every other guard starts in monitor.
        'login_throttle'      => 'enforce',
        'session_guard'       => 'monitor',
        'step_up'             => 'monitor',
        'threat_guard'        => 'monitor',
        'csp'                 => 'monitor',
        'temp_password'       => 'monitor',
        // 2FA for admin and developer: off until switched on (it makes every
        // such account set up 2FA at its next sign-in).
        'require_2fa_staff'   => '0',
        // 30 days, as long as the session itself (core/SessionFiles.php; user,
        // 2026-12-10: signed in users must stay signed in). Were 15 and 8.
        'idle_minutes'        => '43200',
        'absolute_hours'      => '720',
        'bind_user_agent'     => '1',
        'bind_ip_prefix'      => '0',
        'ban_hours'           => '24',
        'rate_per_minute'     => '1200',
        'login_per_minute'    => '20',
        'notfound_per_5min'   => '40',
        'rejected_per_10min'  => '15',
        'event_retention_days' => '90',
        'temp_password_hours' => '72',
    ];

    /** This request's copy only; read from the database once per request (no cache file since 2026-12-07). */
    private static ?array $cache = null;

    public static function ensureTable(): void
    {
        Database::connection()->pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `setting_key` VARCHAR(64) NOT NULL PRIMARY KEY,
                `setting_value` VARCHAR(255) NOT NULL,
                `updated_by` VARCHAR(100) NULL,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /** @return array<string, string> every key, stored value or default */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $out = self::DEFAULTS;
        try {
            self::ensureTable();
            foreach (Database::connection()->pdo->query('SELECT `setting_key`, `setting_value` FROM `' . self::TABLE . '`') as $r) {
                if (array_key_exists((string) $r['setting_key'], self::DEFAULTS)) {
                    $out[(string) $r['setting_key']] = (string) $r['setting_value'];
                }
            }
        } catch (\Throwable $e) {
            // Unreadable: the defaults (monitor everywhere) - never a lock-out.
            error_log('SecuritySettings::all - ' . $e->getMessage());
        }
        return self::$cache = $out;
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? (self::DEFAULTS[$key] ?? '');
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    /** off | monitor | enforce */
    public static function mode(string $guard): string
    {
        $m = self::get($guard);
        return in_array($m, self::MODES, true) ? $m : 'monitor';
    }

    public static function enforcing(string $guard): bool
    {
        return self::mode($guard) === 'enforce';
    }

    public static function active(string $guard): bool
    {
        return self::mode($guard) !== 'off';
    }

    /**
     * Saves the keys given, each checked against its kind.
     *
     * @param array<string, mixed> $values
     * @return array<string, array{0: string, 1: string}> key => [before, after] of what changed
     */
    public static function save(array $values, string $by): array
    {
        $current = self::all();
        $changed = [];
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, self::DEFAULTS)) {
                throw new InvalidArgumentException('Unknown setting: ' . $key);
            }
            $value = trim((string) $value);
            if (isset(self::GUARDS[$key])) {
                if (!in_array($value, self::MODES, true)) {
                    throw new InvalidArgumentException($key . ' must be off, monitor or enforce.');
                }
            } elseif (in_array($key, ['require_2fa_staff', 'bind_user_agent', 'bind_ip_prefix'], true)) {
                if (!in_array($value, ['0', '1'], true)) {
                    throw new InvalidArgumentException($key . ' must be 0 or 1.');
                }
            } else {
                [$min, $max] = self::RANGES[$key] ?? [1, 100000];
                if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
                    throw new InvalidArgumentException("{$key} must be a whole number from {$min} to {$max}.");
                }
                $value = (string) (int) $value;
            }
            if (($current[$key] ?? '') !== $value) {
                $changed[$key] = [(string) ($current[$key] ?? ''), $value];
            }
        }
        if ($changed === []) {
            return [];
        }
        self::ensureTable();
        $stmt = Database::connection()->pdo->prepare(
            'INSERT INTO `' . self::TABLE . '` (`setting_key`, `setting_value`, `updated_by`) VALUES (:k, :v, :b)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_by` = VALUES(`updated_by`)'
        );
        foreach ($changed as $key => [, $after]) {
            $stmt->execute(['k' => $key, 'v' => $after, 'b' => mb_substr($by, 0, 100)]);
        }
        self::forget();
        return $changed;
    }

    /** @var array<string, array{0: int, 1: int}> */
    public const RANGES = [
        'idle_minutes'         => [5, 43200],
        'absolute_hours'       => [1, 720],
        'ban_hours'            => [1, 720],
        'rate_per_minute'      => [60, 100000],
        'login_per_minute'     => [5, 1000],
        'notfound_per_5min'    => [10, 10000],
        'rejected_per_10min'   => [3, 1000],
        'event_retention_days' => [7, 3650],
        'temp_password_hours'  => [1, 720],
    ];

    public static function forget(): void
    {
        self::$cache = null;
    }
}
