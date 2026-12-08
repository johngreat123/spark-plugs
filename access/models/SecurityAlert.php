<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * Live alerts for the events an admin should hear about as they happen, not
 * read about later: privileged sign-ins, refused privilege escalation, bulk
 * data leaving the system, credentials being reissued.
 *
 * Rides the existing SSE bus as its own event type, `security_alert`.
 * EventStreamController only delivers that type to sessions that can see the
 * Activity Log, and both consoles listen for it — so an admin gets the toast
 * whichever console they have open. The durable record is the activity log
 * row each call site already writes (or, for refused attempts, the one
 * denied() writes here); SSE events themselves are pruned after two hours.
 */
final class SecurityAlert
{
    /** Failed sign-ins from one IP, within the window, that trigger an alert. */
    private const FAILED_LOGIN_THRESHOLD = 5;
    private const FAILED_LOGIN_WINDOW_MINUTES = 10;

    /**
     * @param array<string, mixed> $payload
     */
    public static function raise(string $title, string $message, array $payload = []): void
    {
        // Lets the client skip the toast for the person who caused it.
        $payload['actor'] = $_SESSION['user']['username'] ?? null;
        EventBroadcaster::publish('security_alert', $title, $message, $payload);
    }

    /**
     * A request for something only a higher role may do, refused. Worth an
     * alert even when refused: the UI never offers these (developer accounts
     * are hidden from admins, and your own role and status controls are
     * disabled), so reaching the server with one means the request was
     * crafted by hand.
     *
     * @param array<string, mixed> $details
     */
    public static function denied(string $attempt, ?int $targetId = null, array $details = []): void
    {
        ActivityLog::record(
            'escalation_denied',
            '5_priv_users',
            $targetId !== null ? (string) $targetId : null,
            $details + ['attempt' => $attempt]
        );

        $who = (string) ($_SESSION['user']['username'] ?? 'An unknown user');
        self::raise(
            'Privilege Escalation Blocked',
            "{$who} tried to {$attempt}. The request was refused.",
            ['action' => 'escalation_denied', 'target_id' => $targetId]
        );
    }

    /**
     * Must run BEFORE this sign-in's own login_success row is written, or
     * every IP would already look familiar.
     *
     * @param array<string, mixed> $user
     */
    public static function onLogin(array $user, string $door): void
    {
        $role = (string) ($user['role'] ?? '');
        if ($role !== 'developer' && $role !== 'admin') {
            return;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $newIp = $ip !== '' && !self::hasSignedInFrom((int) $user['id'], $ip);
        $where = $door === 'access' ? 'the admin console' : 'the workflow console';
        $name = (string) ($user['username'] ?? '');

        // developer bypasses the permission matrix entirely, so every one of
        // its sign-ins is worth knowing about. admin is only unusual from
        // somewhere it has never signed in from before.
        if ($role === 'developer') {
            self::raise(
                'Developer Sign-in',
                "{$name} signed in with developer access to {$where} from {$ip}"
                    . ($newIp ? ' — the first sign-in from this address.' : '.'),
                ['action' => 'login_success', 'user_id' => (int) $user['id'], 'new_ip' => $newIp]
            );
        } elseif ($newIp) {
            self::raise(
                'Admin Sign-in From New Address',
                "{$name} signed in to {$where} from {$ip}, an address this account has not used before.",
                ['action' => 'login_success', 'user_id' => (int) $user['id'], 'new_ip' => true]
            );
        }
    }

    /**
     * Must run AFTER this attempt's own login_failed row is written.
     * Counted per IP rather than per username, so spraying one password
     * across many usernames is caught as well as hammering one account.
     */
    public static function onFailedLogin(string $username): void
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return;
        }

        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT COUNT(*) FROM `5_priv_admin_activity_log`
                 WHERE `action` = :action AND `ip_address` = :ip
                   AND `created_at` >= DATE_SUB(NOW(), INTERVAL ' . self::FAILED_LOGIN_WINDOW_MINUTES . ' MINUTE)'
            );
            $stmt->execute(['action' => 'login_failed', 'ip' => $ip]);
            $n = (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return;
        }

        // Every Nth failure, not every one after N, so a sustained attack is
        // visible without burying the admin in one toast per attempt.
        if ($n >= self::FAILED_LOGIN_THRESHOLD && $n % self::FAILED_LOGIN_THRESHOLD === 0) {
            self::raise(
                'Repeated Failed Sign-ins',
                "{$n} failed sign-in attempts from {$ip} in the last " . self::FAILED_LOGIN_WINDOW_MINUTES
                    . " minutes (latest username tried: \"{$username}\").",
                ['action' => 'login_failed', 'ip' => $ip, 'count' => $n]
            );
        }
    }

    private static function hasSignedInFrom(int $userId, string $ip): bool
    {
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT 1 FROM `5_priv_admin_activity_log`
                 WHERE `action` = :action AND `user_id` = :user_id AND `ip_address` = :ip LIMIT 1'
            );
            $stmt->execute(['action' => 'login_success', 'user_id' => $userId, 'ip' => $ip]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $e) {
            // Unknown is treated as known: a false "new address" alert on every
            // sign-in would teach admins to ignore the real ones.
            return true;
        }
    }
}
