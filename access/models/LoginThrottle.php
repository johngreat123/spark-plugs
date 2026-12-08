<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/SecuritySettings.php';
require_once __DIR__ . '/../../core/SecurityEvent.php';
require_once __DIR__ . '/../../core/ThreatGuard.php';

/**
 * Brute-force protection for every place a password or 2FA code is checked
 * (user, 2026-12-07: "15 wrong logins in quick succession and none were
 * blocked"): /login, /access/login, /login/verify (2FA codes), the
 * re-authentication prompt (StepUp) and the account page's current-password
 * checks. Reusable on any other form: call before() first, then after().
 *
 *   $msg = LoginThrottle::before($username, 'password', 'reset');
 *   if ($msg !== null) { ...show $msg (the status is already 429)... }
 *   $ok = ...check the password...;
 *   LoginThrottle::after($ok, $username, 'password', 'reset');
 *
 * Rules, each over the last 15 minutes, for 15 minutes from the failure that
 * reached the limit:
 *   - an IP address: 5 failed attempts (any usernames) block it;
 *   - a username:   10 failed attempts (any addresses) block it.
 * The block is checked BEFORE the password, so a blocked attacker cannot go on
 * testing passwords, the right one included. Attempts refused by the block
 * are not counted (the password was never checked).
 *
 * Only failures are stored, in `5_login_attempt`. A success deletes the
 * failures of that address and that username. Rows older than 24 hours are
 * deleted on about one call in 50. Passwords and 2FA codes are counted apart
 * (`kind`), so a wrong code does not use up the password's attempts.
 *
 * Mode `login_throttle` (admin console, Security page): enforce (the
 * default) blocks; monitor only logs the block it would have made; off does
 * nothing. Trusted addresses (Security page, or SECURITY_TRUSTED_IPS in .env)
 * are never blocked - an office whose staff share one address can be added
 * there. The address is ThreatGuard::clientIp() (Cloudflare only when
 * BEHIND_CLOUDFLARE=1 in .env).
 */
final class LoginThrottle
{
    public const TABLE = '5_login_attempt';

    /** Failures within this many minutes count. */
    public const WINDOW_MIN = 15;
    /** And block for this many minutes. */
    public const LOCK_MIN = 15;
    /** Failed attempts from one address (any usernames) before it is blocked. */
    public const IP_AFTER = 5;
    /** Failed attempts on one username (any addresses) before it is blocked. */
    public const USER_AFTER = 10;

    /** Shown when blocked ("Too many" is what tests look for). */
    public const MESSAGE = 'Too many login attempts. Please try again in 15 minutes.';

    private const KEEP_HOURS = 24;
    private const CLEANUP_ONE_IN = 50;
    private const FAIL_DELAY_SECONDS = 1;

    private static bool $ensured = false;
    private static bool $blocked = false;

    public static function ensureTable(): void
    {
        if (self::$ensured) {
            return;
        }
        Database::connection()->pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `ip` VARCHAR(45) NOT NULL,
                `username` VARCHAR(100) NOT NULL DEFAULT \'\',
                `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `kind` VARCHAR(10) NOT NULL DEFAULT \'password\' COMMENT \'password | mfa\',
                `door` VARCHAR(10) NOT NULL DEFAULT \'main\' COMMENT \'main | access | stepup | account\',
                KEY `idx_ip_time` (`ip`, `attempted_at`),
                KEY `idx_user_time` (`username`, `attempted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        self::$ensured = true;
    }

    /**
     * Before a password (or code) is checked. Returns the message to show
     * instead of checking it - with the response already set to 429 - or
     * null to go on.
     */
    public static function before(string $username, string $kind = 'password', string $door = 'main'): ?string
    {
        $mode = SecuritySettings::mode('login_throttle');
        if ($mode === 'off') {
            return null;
        }
        $ip = ThreatGuard::clientIp();
        if (ThreatGuard::isTrusted($ip)) {
            return null;
        }
        try {
            [$wait, $why] = self::wait($ip, self::norm($username), $kind);
        } catch (\Throwable $e) {
            // The table unreadable: never a lock-out of everyone.
            error_log('LoginThrottle::before - ' . $e->getMessage());
            return null;
        }
        if ($wait <= 0) {
            return null;
        }
        $enforce = $mode === 'enforce';
        SecurityEvent::record(
            $why === 'account' ? 'account_locked' : 'login_throttled',
            $why === 'account' ? 'high' : 'medium',
            ['kind' => $kind, 'door' => $door, 'by' => $why, 'wait_seconds' => $wait],
            $enforce ? 'blocked' : 'would_block',
            60,
            self::norm($username) ?: null
        );
        if (!$enforce) {
            return null;
        }
        self::$blocked = true;
        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: ' . $wait);
        }
        return self::message($wait);
    }

    /** Whether before() blocked this request. */
    public static function blocked(): bool
    {
        return self::$blocked;
    }

    /**
     * After the check. A failure is stored and answered a second later (so a
     * script gets one guess a second at most); a success clears the failures
     * of this address and this username.
     */
    public static function after(bool $ok, string $username, string $kind = 'password', string $door = 'main'): void
    {
        if (SecuritySettings::mode('login_throttle') !== 'off') {
            $ok ? self::clear(ThreatGuard::clientIp(), $username, $kind) : self::record($username, $kind, $door);
        }
        if (!$ok) {
            sleep(self::FAIL_DELAY_SECONDS);
        }
    }

    /** A success: the failures of this address and of this username are forgotten. */
    public static function clear(string $ip, string $username, string $kind = 'password'): void
    {
        $username = self::norm($username);
        try {
            self::ensureTable();
            Database::connection()->pdo->prepare(
                'DELETE FROM `' . self::TABLE . '` WHERE `kind` = :k AND (`ip` = :ip OR (`username` <> \'\' AND `username` = :u))'
            )->execute(['k' => $kind, 'ip' => $ip, 'u' => $username]);
        } catch (\Throwable $e) {
            error_log('LoginThrottle::clear - ' . $e->getMessage());
        }
    }

    private static function record(string $username, string $kind, string $door): void
    {
        $ip = ThreatGuard::clientIp();
        $username = self::norm($username);
        try {
            self::ensureTable();
            $pdo = Database::connection()->pdo;
            $pdo->prepare(
                'INSERT INTO `' . self::TABLE . '` (`ip`, `username`, `kind`, `door`) VALUES (:ip, :u, :k, :d)'
            )->execute(['ip' => $ip, 'u' => $username, 'k' => $kind, 'd' => mb_substr($door, 0, 10)]);
            SecurityEvent::record($kind === 'mfa' ? 'mfa_failed' : 'login_failed', 'low', ['door' => $door], 'logged', 10, $username ?: null);
            if ($username !== '' && self::count('`username` = :u', ['u' => $username], $kind) === self::USER_AFTER) {
                SecurityEvent::record('account_locked', 'high', ['kind' => $kind, 'door' => $door, 'failures' => self::USER_AFTER, 'minutes' => self::LOCK_MIN],
                    SecuritySettings::enforcing('login_throttle') ? 'blocked' : 'would_block', 70, $username);
            }
            if (random_int(1, self::CLEANUP_ONE_IN) === 1) {
                self::cleanup();
            }
        } catch (\Throwable $e) {
            error_log('LoginThrottle::record - ' . $e->getMessage());
        }
    }

    /** Rows older than 24 hours deleted (also: php scripts/cleanup-login-attempts.php). */
    public static function cleanup(): int
    {
        self::ensureTable();
        return (int) Database::connection()->pdo->exec(
            'DELETE FROM `' . self::TABLE . '` WHERE `attempted_at` < DATE_SUB(NOW(), INTERVAL ' . self::KEEP_HOURS . ' HOUR)'
        );
    }

    /**
     * Seconds the block has left, and why (address | account); [0, ''] when
     * not blocked. A block runs LOCK_MIN minutes from the latest failure,
     * when that failure and the ones before it within WINDOW_MIN minutes
     * reach the limit. Times are the database's own (no clock skew).
     *
     * @return array{0: int, 1: string}
     */
    public static function wait(string $ip, string $username, string $kind): array
    {
        self::ensureTable();
        $checks = [['address', '`ip` = :ip', ['ip' => $ip], self::IP_AFTER]];
        if ($username !== '') {
            $checks[] = ['account', '`username` = :u', ['u' => $username], self::USER_AFTER];
        }
        $pdo = Database::connection()->pdo;
        $best = [0, ''];
        foreach ($checks as [$why, $where, $params, $limit]) {
            $last = $pdo->prepare(
                'SELECT MAX(`attempted_at`) AS last_at, TIMESTAMPDIFF(SECOND, MAX(`attempted_at`), NOW()) AS ago FROM `' . self::TABLE . '`
                  WHERE ' . $where . ' AND `kind` = :k AND `attempted_at` > DATE_SUB(NOW(), INTERVAL ' . self::LOCK_MIN . ' MINUTE)'
            );
            $last->execute($params + ['k' => $kind]);
            $row = $last->fetch(\PDO::FETCH_ASSOC);
            if (!$row || $row['last_at'] === null) {
                continue;
            }
            $n = $pdo->prepare(
                'SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE ' . $where . ' AND `kind` = :k
                    AND `attempted_at` > DATE_SUB(:last1, INTERVAL ' . self::WINDOW_MIN . ' MINUTE) AND `attempted_at` <= :last2'
            );
            $n->execute($params + ['k' => $kind, 'last1' => $row['last_at'], 'last2' => $row['last_at']]);
            if ((int) $n->fetchColumn() < $limit) {
                continue;
            }
            $left = self::LOCK_MIN * 60 - (int) $row['ago'];
            if ($left > $best[0]) {
                $best = [$left, $why];
            }
        }
        return $best;
    }

    /** "Too many login attempts. Please try again in 15 minutes." (or fewer, as the block runs out). */
    public static function message(int $wait): string
    {
        $mins = max(1, (int) ceil($wait / 60));
        if ($mins >= self::LOCK_MIN) {
            return self::MESSAGE;
        }
        return 'Too many login attempts. Please try again in ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . '.';
    }

    /** @param array<string, string> $params */
    private static function count(string $where, array $params, string $kind): int
    {
        $stmt = Database::connection()->pdo->prepare(
            'SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE ' . $where . ' AND `kind` = :k AND `attempted_at` > DATE_SUB(NOW(), INTERVAL ' . self::WINDOW_MIN . ' MINUTE)'
        );
        $stmt->execute($params + ['k' => $kind]);
        return (int) $stmt->fetchColumn();
    }

    private static function norm(string $username): string
    {
        return mb_strtolower(mb_substr(trim($username), 0, 100));
    }
}
