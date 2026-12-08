<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/SecuritySettings.php';

/**
 * The security log (2026-12-07): failed and throttled sign-ins, trap URLs,
 * bans, rejected input, bot scores, step-up failures, settings changes and
 * file integrity - what the admin console's Security page lists.
 *
 * One row per kind of event, address and minute: a scanner hitting 300 trap
 * URLs in a minute is one row with `hits` 300, not 300 rows. high and
 * critical events also raise the live security toast (SecurityAlert, the
 * existing SSE bus), and critical ones go to the optional webhook.
 *
 * Never logged: passwords, 2FA codes, tokens, cookies, .env values, request
 * bodies (sanitize()).
 */
final class SecurityEvent
{
    public const TABLE = '5_priv_security_events';

    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];

    /** Kept past the retention period: the record of what was banned and what changed on disk. */
    private const KEEP_TYPES = ['ip_banned', 'ip_unbanned', 'integrity_changed', 'integrity_baseline', 'security_settings'];

    private static bool $ensured = false;

    public static function ensureTable(): void
    {
        if (self::$ensured) {
            return;
        }
        Database::connection()->pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `type` VARCHAR(48) NOT NULL,
                `severity` VARCHAR(10) NOT NULL DEFAULT \'low\',
                `outcome` VARCHAR(16) NOT NULL DEFAULT \'logged\' COMMENT \'logged | would_block | blocked | challenged\',
                `ip` VARCHAR(45) NULL,
                `username` VARCHAR(100) NULL,
                `user_id` INT NULL,
                `route` VARCHAR(255) NULL,
                `user_agent` VARCHAR(255) NULL,
                `score` SMALLINT NOT NULL DEFAULT 0,
                `hits` INT UNSIGNED NOT NULL DEFAULT 1,
                `details` TEXT NULL,
                KEY `created` (`created_at`),
                KEY `ip_created` (`ip`, `created_at`),
                KEY `type_created` (`type`, `created_at`),
                KEY `user_created` (`username`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        self::$ensured = true;
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function record(
        string $type,
        string $severity = 'low',
        array $details = [],
        string $outcome = 'logged',
        int $score = 0,
        ?string $username = null,
        ?string $ip = null
    ): void {
        try {
            self::ensureTable();
            $pdo = Database::connection()->pdo;
            $severity = in_array($severity, self::SEVERITIES, true) ? $severity : 'low';
            $ip = $ip ?? (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $user = $_SESSION['user'] ?? null;
            $username = $username ?? (is_array($user) ? (string) ($user['username'] ?? '') : null);
            $route = mb_substr((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), 0, 255);

            // The same kind of event from the same address within a minute
            // is counted on the row it already has.
            $upd = $pdo->prepare(
                'UPDATE `' . self::TABLE . '` SET `hits` = `hits` + 1, `last_at` = NOW(), `score` = GREATEST(`score`, :score),
                        `outcome` = IF(:outcome = \'blocked\', \'blocked\', `outcome`)
                  WHERE `type` = :type AND `ip` <=> :ip AND `username` <=> :u AND `last_at` >= DATE_SUB(NOW(), INTERVAL 60 SECOND)
                  ORDER BY `id` DESC LIMIT 1'
            );
            $upd->execute(['score' => $score, 'outcome' => $outcome, 'type' => $type, 'ip' => $ip ?: null, 'u' => $username ?: null]);
            if ($upd->rowCount() > 0) {
                return;
            }

            $ins = $pdo->prepare(
                'INSERT INTO `' . self::TABLE . '` (`type`, `severity`, `outcome`, `ip`, `username`, `user_id`, `route`, `user_agent`, `score`, `details`)
                 VALUES (:type, :sev, :outcome, :ip, :u, :uid, :route, :ua, :score, :details)'
            );
            $ins->execute([
                'type'    => mb_substr($type, 0, 48),
                'sev'     => $severity,
                'outcome' => $outcome,
                'ip'      => $ip ?: null,
                'u'       => $username ? mb_substr($username, 0, 100) : null,
                'uid'     => is_array($user) && isset($user['id']) ? (int) $user['id'] : null,
                'route'   => $route ?: null,
                'ua'      => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
                'score'   => max(0, min(1000, $score)),
                'details' => $details === [] ? null : json_encode(self::sanitize($details), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            // The new row, as the Security page's log shows it.
            // The database's clock, as for every row the page loads.
            $id = (int) $pdo->lastInsertId();
            $at = (string) $pdo->query('SELECT `created_at` FROM `' . self::TABLE . '` WHERE `id` = ' . $id)->fetchColumn();
            $row = [
                'id' => $id, 'created_at' => $at, 'last_at' => $at,
                'type' => $type, 'label' => self::title($type), 'severity' => $severity, 'outcome' => $outcome,
                'ip' => $ip ?: null, 'username' => $username ?: null, 'route' => $route ?: null,
                'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
                'score' => max(0, min(1000, $score)), 'hits' => 1, 'details' => $details === [] ? null : self::sanitize($details),
            ];
            self::announce($type, $severity, $outcome, $ip, (string) $username, $details, $row);

            if (random_int(1, 200) === 1) {
                self::prune();
            }
        } catch (\Throwable $e) {
            // The log failing must never take the request down with it.
            error_log('SecurityEvent::record - ' . $e->getMessage());
        }
    }

    /**
     * Drops anything that looks like a secret, and cuts long values.
     *
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    public static function sanitize(array $details): array
    {
        $out = [];
        foreach ($details as $k => $v) {
            if (preg_match('/pass|secret|token|code|cookie|csrf|otp|totp|key|session|auth/i', (string) $k) && !in_array((string) $k, ['status_code', 'keys'], true)) {
                $out[$k] = '[removed]';
                continue;
            }
            if (is_array($v)) {
                $out[$k] = self::sanitize($v);
            } elseif (is_string($v)) {
                $out[$k] = mb_substr($v, 0, 300);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** Old rows past the retention period (Security page setting); bans and integrity records stay. */
    public static function prune(): int
    {
        try {
            self::ensureTable();
            $days = max(7, SecuritySettings::int('event_retention_days'));
            $keep = implode(',', array_map(static fn ($t) => "'" . $t . "'", self::KEEP_TYPES));
            return (int) Database::connection()->pdo->exec(
                'DELETE FROM `' . self::TABLE . '` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY) AND `type` NOT IN (' . $keep . ')'
            );
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @param array<string, mixed> $details */
    private static function announce(string $type, string $severity, string $outcome, string $ip, string $username, array $details, array $row = []): void
    {
        require_once __DIR__ . '/EventBroadcaster.php';
        // The Security page adds the row live (admins only: not a public SSE type).
        EventBroadcaster::publish('security_event', self::title($type), $severity, ['event' => $row]);

        if ($severity !== 'high' && $severity !== 'critical') {
            return;
        }
        $title = self::title($type);
        $what = $outcome === 'blocked' ? ' Blocked.' : ($outcome === 'would_block' ? ' (Monitor mode: not blocked.)' : '');
        $msg = $title . ' from ' . ($ip !== '' ? $ip : 'an unknown address')
            . ($username !== '' ? ' (user ' . $username . ')' : '')
            . (isset($details['path']) ? ' - ' . (string) $details['path'] : '') . '.' . $what;
        require_once __DIR__ . '/../access/models/SecurityAlert.php';
        SecurityAlert::raise($title, $msg, ['action' => 'security_' . $type, 'ip' => $ip, 'severity' => $severity]);

        if ($severity === 'critical') {
            self::webhook($title, $msg, $type);
        }
    }

    public static function title(string $type): string
    {
        return [
            'login_failed'        => 'Failed sign-in',
            'login_throttled'     => 'Sign-in throttled',
            'account_locked'      => 'Account locked',
            'mfa_failed'          => 'Wrong 2FA code',
            'honeypot_route'      => 'Trap URL requested',
            'honeypot_field'      => 'Bot filled the hidden field',
            'ip_banned'           => 'IP banned',
            'ip_unbanned'         => 'IP unbanned',
            'banned_request'      => 'Request from a banned IP',
            'rate_limited'        => 'Rate limit reached',
            'scanner_ua'          => 'Scanner or script User-Agent',
            'bot_signals'         => 'Automated browser signals',
            'header_mismatch'     => 'Browser headers do not match',
            'input_rejected'      => 'Input rejected',
            'not_found_burst'     => 'Burst of 404s',
            'stepup_failed'       => 'Re-authentication failed',
            'stepup_required'     => 'Re-authentication required',
            'session_expired'     => 'Session timed out',
            'session_hijack'      => 'Session used from another browser',
            'temp_password_expired' => 'Temporary password expired',
            'security_settings'   => 'Security settings changed',
            'integrity_changed'   => 'Files changed on the server',
            'integrity_baseline'  => 'File baseline accepted',
            'csp_violation'       => 'Content Security Policy report',
            'debug_forced_off'    => 'APP_DEBUG ignored on a live host',
            'sse_limit'           => 'Too many live streams',
            'pow_failed'          => 'Browser check failed',
        ][$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * Critical events, outside the app: off unless core/.env has
     * ALERT_WEBHOOK_URL (a Slack / Teams / Discord-style JSON webhook) or
     * ALERT_TELEGRAM_BOT_TOKEN + ALERT_TELEGRAM_CHAT_ID. One message per kind
     * of event every 10 minutes. Carries the title, address and time only.
     */
    private static function webhook(string $title, string $msg, string $type): void
    {
        $url = trim((string) Env::get('ALERT_WEBHOOK_URL', ''));
        $tgToken = trim((string) Env::get('ALERT_TELEGRAM_BOT_TOKEN', ''));
        $tgChat = trim((string) Env::get('ALERT_TELEGRAM_CHAT_ID', ''));
        if ($url === '' && ($tgToken === '' || $tgChat === '')) {
            return;
        }
        // One per kind every 10 minutes, noted in the database (no stamp file
        // since 2026-12-07).
        require_once __DIR__ . '/AppState.php';
        if (!AppState::claim('alert_' . preg_replace('/[^a-z_]/', '', $type), 600)) {
            return;
        }
        $text = '[ATL security] ' . $msg . ' ' . date('Y-m-d H:i:s');
        $send = static function (string $to, array $body): void {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST', 'timeout' => 3, 'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode($body),
            ]]);
            @file_get_contents($to, false, $ctx);
        };
        if ($url !== '' && preg_match('#^https://#i', $url)) {
            $send($url, ['text' => $text, 'content' => $text]);
        }
        if ($tgToken !== '' && $tgChat !== '' && preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/', $tgToken)) {
            $send('https://api.telegram.org/bot' . $tgToken . '/sendMessage', ['chat_id' => $tgChat, 'text' => $text]);
        }
    }
}
