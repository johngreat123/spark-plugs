<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/SessionRegistry.php';
require_once __DIR__ . '/TwoFactor.php';

/**
 * Everything the guards ask about the signed-in account beyond "who is it
 * and what may they see":
 *
 *   revoked                this session was ended elsewhere
 *                          (SessionRegistry — a remote sign-out, a password
 *                          change or reset, a block)
 *   must_change_password   the account holds a password an admin chose
 *   must_enroll_totp       2FA is required (role setting, or an admin
 *                          switched it on for this user) and none is set up
 *
 * "Must change password" is read out of `5_priv_admin_activity_log`, which
 * already records every event that decides it against the account it
 * happened to (`record_id`):
 *
 *   password_reset    an admin issued a temporary password   -> must change
 *   user_create       an admin chose the first password      -> must change
 *   password_change_required
 *                     an admin asked for a new password, of
 *                     one user or of everyone (user, 2026-11-18;
 *                     the password itself is unchanged)      -> must change
 *   password_change   the user chose their own password      -> cleared
 *
 * The log is append-only from the application (the admin table editor
 * refuses writes to it), which is what makes it safe to read state from. The
 * one weakness is that ActivityLog::record() never fails the action it is
 * attached to: if the log insert itself fails, a reset still happens but is
 * not enforced as "must change".
 */
final class AccountSecurity
{
    private const TABLE = '5_priv_users';

    /** Events where someone other than the user set the password, or asked for a new one. */
    private const ADMIN_SET_PASSWORD = ['password_reset', 'user_create', 'password_change_required'];

    /** An admin's "require a password change" (one user, or everyone). */
    public const CHANGE_REQUIRED = 'password_change_required';

    /** @var array<int, bool> */
    private static array $mustChangeCache = [];

    /**
     * The database's clock, not PHP's — this server's PHP and MySQL disagree
     * about the timezone, and anything shown next to a created_at has to be
     * on the same clock as it.
     */
    public static function dbNow(): int
    {
        try {
            return (int) Database::connection()->pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        } catch (\Throwable $e) {
            return time();
        }
    }

    /** Called once a login is complete, by SignIn::complete(). */
    public static function markSignedIn(string $door): void
    {
        $_SESSION['auth_at'] = self::dbNow();
        $_SESSION['auth_ip'] = $_SERVER['REMOTE_ADDR'] ?? null;
        // Session timeouts and binding (2026-12-07, sessionGuard()).
        $_SESSION['sg_started'] = time();
        $_SESSION['sg_last'] = time();
        $_SESSION['sg_ua'] = self::uaHash();
        $_SESSION['sg_net'] = self::netPrefix((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        SessionRegistry::register((int) $_SESSION['user']['id'], $door);
    }

    /**
     * Idle and absolute timeouts, and the browser the session was signed in
     * from (2026-12-07). Returns why the session must end, or null.
     *
     * Mode `session_guard`: enforce ends the session (the guards treat it as
     * revoked: "You were signed out"); monitor logs it once per session.
     * The live stream and the browser beacon do not count as activity, so a
     * tab left open still times out.
     */
    public static function sessionGuard(): ?string
    {
        require_once __DIR__ . '/../../core/SecuritySettings.php';
        $mode = SecuritySettings::mode('session_guard');
        if ($mode === 'off' || session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $now = time();
        // Signed in before this existed: the clock starts now.
        $_SESSION['sg_started'] ??= $now;
        $_SESSION['sg_last'] ??= $now;
        $_SESSION['sg_ua'] ??= self::uaHash();
        $_SESSION['sg_net'] ??= self::netPrefix((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        $why = null;
        $idle = max(5, SecuritySettings::int('idle_minutes')) * 60;
        $absolute = max(1, SecuritySettings::int('absolute_hours')) * 3600;
        // The idle timeout is for staff (admin, developer) - the accounts
        // that can change users and settings. Every account has the
        // absolute limit.
        $staff = in_array((string) ($_SESSION['user']['role'] ?? ''), ['admin', 'developer'], true);
        if ($staff && $now - (int) $_SESSION['sg_last'] > $idle) {
            $why = 'idle';
        } elseif ($now - (int) $_SESSION['sg_started'] > $absolute) {
            $why = 'absolute';
        } elseif (SecuritySettings::get('bind_user_agent') === '1' && !hash_equals((string) $_SESSION['sg_ua'], self::uaHash())) {
            $why = 'browser_changed';
        } elseif (SecuritySettings::get('bind_ip_prefix') === '1'
            && (string) $_SESSION['sg_net'] !== self::netPrefix((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            $why = 'network_changed';
        }

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $passive = (bool) preg_match('#/api/(events/stream|sse|security/beacon)$#', $path);
        if ($why === null) {
            if (!$passive) {
                $_SESSION['sg_last'] = $now;
            }
            return null;
        }

        require_once __DIR__ . '/../../core/SecurityEvent.php';
        $enforce = $mode === 'enforce';
        $reported = (array) ($_SESSION['sg_reported'] ?? []);
        if ($enforce || !in_array($why, $reported, true)) {
            $hijack = $why === 'browser_changed' || $why === 'network_changed';
            SecurityEvent::record($hijack ? 'session_hijack' : 'session_expired', $hijack ? 'high' : 'low',
                ['why' => $why], $enforce ? 'blocked' : 'would_block', $hijack ? 70 : 0);
            $reported[] = $why;
            $_SESSION['sg_reported'] = $reported;
        }
        if (!$enforce) {
            if (!$passive) {
                $_SESSION['sg_last'] = $now;
            }
            return null;
        }
        try {
            SessionRegistry::endCurrent('timeout');
        } catch (\Throwable $e) {
        }
        return $why;
    }

    private static function uaHash(): string
    {
        return hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /** The /24 of an IPv4 address, the /48 of an IPv6 one. */
    private static function netPrefix(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        return bin2hex(substr($bin, 0, strlen($bin) === 4 ? 3 : 6));
    }

    /**
     * A password an admin set (new account, upload, reset) that has not been
     * replaced within temp_password_hours (72 by default). Mode
     * `temp_password`: enforce refuses the sign-in, monitor logs it.
     * Returns true when the sign-in must be refused.
     */
    public static function tempPasswordExpired(int $userId, string $username): bool
    {
        require_once __DIR__ . '/../../core/SecuritySettings.php';
        $mode = SecuritySettings::mode('temp_password');
        if ($mode === 'off') {
            return false;
        }
        try {
            $actions = array_merge(self::ADMIN_SET_PASSWORD, ['password_change']);
            $marks = implode(', ', array_fill(0, count($actions), '?'));
            $stmt = Database::connection()->pdo->prepare(
                "SELECT `action`, TIMESTAMPDIFF(SECOND, `created_at`, NOW()) AS age FROM `5_priv_admin_activity_log`
                 WHERE `table_name` = ? AND `record_id` = ? AND `action` IN ({$marks})
                 ORDER BY `id` DESC LIMIT 1"
            );
            $stmt->execute(array_merge([self::TABLE, (string) $userId], $actions));
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return false;
        }
        // Only a password someone else chose expires; "please change yours"
        // (password_change_required) leaves the user's own password in place.
        if (!$row || !in_array((string) $row['action'], ['password_reset', 'user_create'], true)) {
            return false;
        }
        $hours = max(1, SecuritySettings::int('temp_password_hours'));
        if ((int) $row['age'] <= $hours * 3600) {
            return false;
        }
        require_once __DIR__ . '/../../core/SecurityEvent.php';
        $enforce = $mode === 'enforce';
        SecurityEvent::record('temp_password_expired', 'medium', ['hours' => $hours], $enforce ? 'blocked' : 'would_block', 0, $username);
        return $enforce;
    }

    public static function mustChangePassword(int $userId): bool
    {
        if (isset(self::$mustChangeCache[$userId])) {
            return self::$mustChangeCache[$userId];
        }

        $must = false;
        try {
            $actions = array_merge(self::ADMIN_SET_PASSWORD, ['password_change']);
            $marks = implode(', ', array_fill(0, count($actions), '?'));

            // Newest first: the latest password event is the one in force.
            $stmt = Database::connection()->pdo->prepare(
                "SELECT `action` FROM `5_priv_admin_activity_log`
                 WHERE `table_name` = ? AND `record_id` = ? AND `action` IN ({$marks})
                 ORDER BY `id` DESC LIMIT 1"
            );
            $stmt->execute(array_merge([self::TABLE, (string) $userId], $actions));
            $latest = $stmt->fetchColumn();
            $must = $latest !== false && in_array((string) $latest, self::ADMIN_SET_PASSWORD, true);
        } catch (\Throwable $e) {
            // Fails open: a guard that locked everyone out whenever the log
            // table was unreachable would be an outage, not a control.
            error_log('AccountSecurity::mustChangePassword — ' . $e->getMessage());
        }

        return self::$mustChangeCache[$userId] = $must;
    }

    /**
     * mustChangePassword() for many accounts in one query - the admin's user
     * list. Ids not in the answer need no change.
     *
     * @param list<int> $userIds
     * @return array<int, bool> id => must change
     */
    public static function mustChangeMany(array $userIds): array
    {
        $out = [];
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
        if ($userIds === []) {
            return $out;
        }
        try {
            $actions = array_merge(self::ADMIN_SET_PASSWORD, ['password_change']);
            $acts = implode(', ', array_fill(0, count($actions), '?'));
            $ids = implode(', ', array_fill(0, count($userIds), '?'));
            // Each account's newest password event.
            $stmt = Database::connection()->pdo->prepare(
                "SELECT l.`record_id`, l.`action` FROM `5_priv_admin_activity_log` l
                 JOIN (SELECT `record_id`, MAX(`id`) AS `m` FROM `5_priv_admin_activity_log`
                       WHERE `table_name` = ? AND `action` IN ({$acts}) AND `record_id` IN ({$ids})
                       GROUP BY `record_id`) x ON x.`m` = l.`id`"
            );
            $stmt->execute(array_merge([self::TABLE], $actions, array_map('strval', $userIds)));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['record_id']] = in_array((string) $r['action'], self::ADMIN_SET_PASSWORD, true);
            }
        } catch (\Throwable $e) {
            error_log('AccountSecurity::mustChangeMany — ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * The check every guard runs for the signed-in session.
     *
     * @return array{revoked: bool, must_change_password: bool, must_enroll_totp: bool}
     */
    public static function checkSession(int $userId, string $role): array
    {
        if (!isset($_SESSION['auth_at'])) {
            $_SESSION['auth_at'] = self::dbNow();
        }

        return [
            'revoked'              => self::sessionGuard() !== null || SessionRegistry::isRevoked($userId),
            'must_change_password' => self::mustChangePassword($userId),
            'must_enroll_totp'     => TwoFactor::isRequiredForUser($userId, $role) && !TwoFactor::isEnabled($userId),
        ];
    }

    /**
     * Ends sessions on an account and records that it happened. With
     * $keepCurrent the calling session survives ("sign out my other devices").
     *
     * @param array<string, mixed> $details
     * @return int sessions ended
     */
    public static function revokeSessions(int $userId, bool $keepCurrent, string $reason, array $details = []): int
    {
        $n = SessionRegistry::revokeAll($userId, $reason, $keepCurrent);
        ActivityLog::record('sessions_revoked', self::TABLE, (string) $userId, $details + ['reason' => $reason, 'ended' => $n]);
        return $n;
    }

    /** Forget cached answers after the caller changed the facts (a password change). */
    public static function forget(int $userId): void
    {
        unset(self::$mustChangeCache[$userId]);
    }

    // ---- the password window (user, 2026-12-03) ---------------------------
    //
    // "When done it won't show again unless admin permits, and add a time
    // period, 30 mins, 40 mins": an admin opens Reset Password for one user
    // for so many minutes. It closes when the time is up, when the admin
    // closes it, or when the user has changed their password - whichever is
    // first. Read, like "must change password", from the activity log: the
    // newest of these events for the account decides.

    public const WINDOW_OPEN = 'password_window_open';
    public const WINDOW_CLOSED = 'password_window_closed';
    private const WINDOW_EVENTS = [self::WINDOW_OPEN, self::WINDOW_CLOSED, 'password_change'];

    /** Shortest and longest window an admin may open, in minutes. */
    public const WINDOW_MIN = 5;
    public const WINDOW_MAX = 240;

    /**
     * The open window on an account: seconds left, when it ends (database
     * clock), its length and who opened it; null when none is open.
     *
     * @return array{left: int, until: int, minutes: int, by: string}|null
     */
    public static function passwordWindow(int $userId): ?array
    {
        return self::passwordWindows([$userId])[$userId] ?? null;
    }

    /**
     * passwordWindow() for many accounts in one query (the admin's user list).
     *
     * @param list<int> $userIds
     * @return array<int, array{left: int, until: int, minutes: int, by: string}>
     */
    public static function passwordWindows(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
        if ($userIds === []) {
            return [];
        }
        $out = [];
        try {
            $acts = implode(', ', array_fill(0, count(self::WINDOW_EVENTS), '?'));
            $ids = implode(', ', array_fill(0, count($userIds), '?'));
            $stmt = Database::connection()->pdo->prepare(
                "SELECT l.`record_id`, l.`action`, l.`details` FROM `5_priv_admin_activity_log` l
                 JOIN (SELECT `record_id`, MAX(`id`) AS `m` FROM `5_priv_admin_activity_log`
                       WHERE `table_name` = ? AND `action` IN ({$acts}) AND `record_id` IN ({$ids})
                       GROUP BY `record_id`) x ON x.`m` = l.`id`"
            );
            $stmt->execute(array_merge([self::TABLE], self::WINDOW_EVENTS, array_map('strval', $userIds)));
            $now = null;
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                if ((string) $r['action'] !== self::WINDOW_OPEN) {
                    continue;
                }
                $d = json_decode((string) $r['details'], true);
                $until = is_array($d) ? (int) ($d['until'] ?? 0) : 0;
                $now ??= self::dbNow();
                if ($until > $now) {
                    $out[(int) $r['record_id']] = [
                        'left' => $until - $now, 'until' => $until,
                        'minutes' => (int) ($d['minutes'] ?? 0), 'by' => (string) ($d['by'] ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Fails closed: no window is open when it cannot be read.
            error_log('AccountSecurity::passwordWindows — ' . $e->getMessage());
        }
        return $out;
    }

    /** Opens the window for $minutes (clamped to WINDOW_MIN..WINDOW_MAX); returns when it ends. */
    public static function openPasswordWindow(int $userId, int $minutes, string $by): int
    {
        $minutes = max(self::WINDOW_MIN, min(self::WINDOW_MAX, $minutes));
        $until = self::dbNow() + $minutes * 60;
        ActivityLog::record(self::WINDOW_OPEN, self::TABLE, (string) $userId, ['minutes' => $minutes, 'until' => $until, 'by' => $by]);
        return $until;
    }

    public static function closePasswordWindow(int $userId, string $by): void
    {
        ActivityLog::record(self::WINDOW_CLOSED, self::TABLE, (string) $userId, ['by' => $by]);
    }

    /**
     * What the workflow console shows of the account tools for this user
     * (app-config.js and /api/account/features):
     *   security         the Account Security icon and window
     *   password         Reset Password is theirs to keep (permission)
     *   password_due     a new password is owed (first sign-in, reset, asked)
     *   password_window  seconds left of a window an admin opened (0: none)
     *   notify_send      may send notifications
     *
     * @param array<string, mixed> $user the session user
     * @return array<string, mixed>
     */
    public static function features(array $user): array
    {
        require_once __DIR__ . '/Permission.php';
        $id = (int) ($user['id'] ?? 0);
        $role = (string) ($user['role'] ?? '');
        $window = self::passwordWindow($id);
        return [
            'security'        => Permission::can($role, 'app_feature:security', $id),
            'password'        => Permission::can($role, 'app_feature:password', $id),
            'password_due'    => self::mustChangePassword($id),
            'password_window' => $window['left'] ?? 0,
            'notify_send'     => Permission::can($role, 'app_feature:notify_send', $id),
        ];
    }

    /** May this user change their own password right now? */
    public static function mayChangePassword(array $user): bool
    {
        $f = self::features($user);
        return $f['password_due'] || $f['password'] || $f['password_window'] > 0;
    }
}
