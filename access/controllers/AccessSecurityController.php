<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/StepUp.php';
require_once __DIR__ . '/../models/TwoFactor.php';
require_once __DIR__ . '/../models/IntegrityCheck.php';
require_once __DIR__ . '/../models/BackupCrypt.php';
require_once __DIR__ . '/../models/LoginThrottle.php';
require_once __DIR__ . '/../models/PasswordPolicy.php';
require_once __DIR__ . '/../../core/SecuritySettings.php';
require_once __DIR__ . '/../../core/SecurityEvent.php';
require_once __DIR__ . '/../../core/SecurityHeaders.php';
require_once __DIR__ . '/../../core/ThreatGuard.php';
require_once __DIR__ . '/../../core/Env.php';

/**
 * The admin console's Security page (2026-12-07), behind its own permission
 * app_feature:security_monitor (Permissions & Roles, "Account &
 * notifications"; admins start with it, developers always have it).
 *
 *   overview            counters, top addresses and usernames, the guards'
 *                       modes, the server's posture checks, file integrity
 *   events              the security log, filtered
 *   events-export       the same as CSV
 *   bans / ban / unban  bans, and the trusted addresses never banned
 *   trust / untrust
 *   settings            each guard's mode and numbers (GET / POST)
 *   integrity-run       check the files now
 *   integrity-baseline  accept the files on disk as the new manifest
 *   recommend-policy    the suggested password rules for admin and developer accounts
 *   stepup / stepup-status   re-authentication (any signed-in admin-console user)
 *
 * Every change is re-authenticated (StepUp::ROUTES), logged in the activity
 * log and in the security log.
 */
final class AccessSecurityController
{
    public const TAB = 'security';
    public const PERMISSION = 'app_feature:security_monitor';

    public static function allowed(array $user): bool
    {
        return Permission::can((string) ($user['role'] ?? ''), self::PERMISSION, isset($user['id']) ? (int) $user['id'] : null);
    }

    public function handle(string $action): void
    {
        switch ($action) {
            case 'stepup-status':
                $this->stepupStatus();
                return;
            case 'stepup':
                $this->stepup();
                return;
        }
        $user = $this->requireMonitor();
        match ($action) {
            'overview'           => $this->overview(),
            'events'             => $this->events(),
            'events-export'      => $this->eventsExport($user),
            'bans'               => $this->bans(),
            'ban'                => $this->ban($user),
            'unban'              => $this->unban($user),
            'trust'              => $this->trust($user),
            'untrust'            => $this->untrust($user),
            'settings'           => $this->settings($user),
            'integrity-run'      => $this->integrityRun(),
            'integrity-baseline' => $this->integrityBaseline($user),
            'recommend-policy'   => $this->recommendPolicy($user),
            default              => $this->json(['success' => false, 'message' => 'Not found.'], 404),
        };
    }

    // ---- re-authentication ----------------------------------------------

    private function stepupStatus(): void
    {
        $user = AccessGuard::requireApiAuth();
        $this->json([
            'success'      => true,
            'mode'         => SecuritySettings::mode('step_up'),
            'fresh'        => StepUp::fresh(),
            'seconds_left' => StepUp::secondsLeft(),
            'totp'         => TwoFactor::isEnabled((int) $user['id']),
        ]);
    }

    private function stepup(): void
    {
        AccessGuard::requireApiAuth();
        $input = $this->requirePost();
        $err = StepUp::confirm((string) ($input['password'] ?? ''), preg_replace('/\s+/', '', (string) ($input['code'] ?? '')) ?? '');
        if ($err !== null) {
            $this->json(['success' => false, 'message' => $err], 401);
        }
        ActivityLog::record('stepup_confirmed', null, null, ['ttl' => StepUp::TTL]);
        $this->json(['success' => true, 'seconds_left' => StepUp::secondsLeft()]);
    }

    // ---- overview --------------------------------------------------------

    private function overview(): void
    {
        $pdo = Database::connection()->pdo;
        SecurityEvent::ensureTable();
        ThreatGuard::ensureTables();
        LoginThrottle::ensureTable();
        $one = static function (string $sql, array $p = []) use ($pdo): int {
            $s = $pdo->prepare($sql);
            $s->execute($p);
            return (int) $s->fetchColumn();
        };
        $t = '`' . SecurityEvent::TABLE . '`';
        $counters = [
            'blocked_today'   => $one("SELECT COALESCE(SUM(`hits`),0) FROM {$t} WHERE `outcome` = 'blocked' AND `last_at` >= CURDATE()"),
            'would_block_today' => $one("SELECT COALESCE(SUM(`hits`),0) FROM {$t} WHERE `outcome` = 'would_block' AND `last_at` >= CURDATE()"),
            // From the security log (90 days): 5_login_attempt keeps failures a day at most.
            'failed_logins_today' => $one("SELECT COALESCE(SUM(`hits`),0) FROM {$t} WHERE `type` IN ('login_failed','mfa_failed') AND `last_at` >= CURDATE()"),
            'scanners_today'  => $one("SELECT COUNT(DISTINCT `ip`) FROM {$t} WHERE `type` IN ('scanner_ua','honeypot_route','honeypot_field','not_found_burst','bot_signals','pow_failed') AND `last_at` >= CURDATE()"),
            'active_bans'     => $one('SELECT COUNT(*) FROM `' . ThreatGuard::BANS . '` WHERE `lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())'),
            'events_24h'      => $one("SELECT COALESCE(SUM(`hits`),0) FROM {$t} WHERE `last_at` >= DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'high_24h'        => $one("SELECT COUNT(*) FROM {$t} WHERE `severity` IN ('high','critical') AND `last_at` >= DATE_SUB(NOW(), INTERVAL 1 DAY)"),
        ];
        $top = function (string $col, int $days) use ($pdo, $t): array {
            $s = $pdo->query("SELECT `{$col}` AS v, SUM(`hits`) AS n, MAX(`last_at`) AS last, MAX(`score`) AS score,
                                     SUM(`outcome` = 'blocked') AS blocked
                                FROM {$t} WHERE `{$col}` IS NOT NULL AND `{$col}` <> '' AND `last_at` >= DATE_SUB(NOW(), INTERVAL {$days} DAY)
                                     AND `type` NOT IN ('stepup_required','security_settings','integrity_baseline','csp_violation')
                               GROUP BY `{$col}` ORDER BY n DESC LIMIT 10");
            return $s->fetchAll(\PDO::FETCH_ASSOC);
        };
        $targeted = static function (int $days) use ($pdo, $t): array {
            return $pdo->query("SELECT `username` AS v, SUM(`hits`) AS n, COUNT(DISTINCT `ip`) AS ips, MAX(`last_at`) AS last
                                  FROM {$t} WHERE `type` IN ('login_failed','mfa_failed') AND `username` IS NOT NULL AND `username` <> ''
                                   AND `last_at` >= DATE_SUB(NOW(), INTERVAL {$days} DAY)
                                 GROUP BY `username` ORDER BY n DESC LIMIT 10")->fetchAll(\PDO::FETCH_ASSOC);
        };
        $byType = $pdo->query("SELECT `type`, SUM(`hits`) AS n FROM {$t} WHERE `last_at` >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY `type` ORDER BY n DESC")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($byType as &$r) {
            $r['label'] = SecurityEvent::title((string) $r['type']);
        }
        unset($r);

        $this->json([
            'success'   => true,
            'counters'  => $counters,
            'top_ips'   => ['24h' => $top('ip', 1), '7d' => $top('ip', 7)],
            'top_users' => ['24h' => $targeted(1), '7d' => $targeted(7)],
            'by_type'   => $byType,
            'guards'    => $this->guards(),
            'settings'  => SecuritySettings::all(),
            'ranges'    => SecuritySettings::RANGES,
            'posture'   => $this->posture(),
            'integrity' => IntegrityCheck::status() + ['manifest_present' => IntegrityCheck::manifest() !== null],
            'my_ip'     => ThreatGuard::ip(),
            'types'     => $this->typeList(),
        ]);
    }

    /** @return list<array{key: string, label: string, desc: string, mode: string}> */
    private function guards(): array
    {
        $out = [];
        foreach (SecuritySettings::GUARDS as $k => [$label, $desc]) {
            $out[] = ['key' => $k, 'label' => $label, 'desc' => $desc, 'mode' => SecuritySettings::mode($k)];
        }
        return $out;
    }

    /** @return array<string, string> type => label */
    private function typeList(): array
    {
        $types = ['login_failed', 'login_throttled', 'account_locked', 'mfa_failed', 'honeypot_route', 'honeypot_field', 'ip_banned', 'ip_unbanned',
            'banned_request', 'rate_limited', 'scanner_ua', 'header_mismatch', 'bot_signals', 'pow_failed', 'input_rejected', 'not_found_burst',
            'stepup_required', 'stepup_failed', 'session_expired', 'session_hijack', 'temp_password_expired', 'security_settings',
            'integrity_changed', 'integrity_baseline', 'csp_violation', 'debug_forced_off', 'sse_limit'];
        $out = [];
        foreach ($types as $t) {
            $out[$t] = SecurityEvent::title($t);
        }
        return $out;
    }

    /**
     * What the server looks like from here: each check ok / warn / bad, with
     * what to do. Never a secret's value.
     *
     * @return list<array{key: string, label: string, state: string, detail: string}>
     */
    private function posture(): array
    {
        $live = !SecurityHeaders::isLocal();
        $out = [];
        $add = static function (string $key, string $label, string $state, string $detail) use (&$out): void {
            $out[] = ['key' => $key, 'label' => $label, 'state' => $state, 'detail' => $detail];
        };

        $envPath = Env::path();
        if (Env::insideApp()) {
            $add('env_location', '.env location', $live ? 'bad' : 'warn',
                'core/.env is inside the site folder. Move it to atl_private/.env one folder above the site (or set ATL_ENV_FILE) - see DOCUMENTATION.md, Security.');
        } else {
            $add('env_location', '.env location', 'ok', 'Outside the web root.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && is_file($envPath)) {
            $perm = fileperms($envPath) & 0777;
            $add('env_perms', '.env permissions', ($perm & 0007) ? 'bad' : (($perm & 0070) ? 'warn' : 'ok'),
                sprintf('%o', $perm) . (($perm & 0007) ? ' - readable by every account on the server: chmod 600.' : (($perm & 0070) ? ' - group-readable: 600 is better.' : '.')));
        }

        $debugSet = in_array(strtolower(trim((string) Env::get('APP_DEBUG', '0'))), ['1', 'true', 'on', 'yes'], true);
        $add('debug', 'APP_DEBUG', $debugSet ? ($live ? 'warn' : 'ok') : 'ok',
            $debugSet ? ($live ? 'Set to 1 but ignored on this live host. Set APP_DEBUG=0.' : 'On (this PC only).') : 'Off.');
        $add('display_errors', 'PHP errors shown in pages', ($live && ini_get('display_errors') && ini_get('display_errors') !== '0') ? 'warn' : 'ok',
            $live ? 'display_errors is switched off by index.php on every request; .user.ini sets it for the host too.' : 'This PC.');

        $add('https', 'HTTPS', SecurityHeaders::isHttps() ? 'ok' : ($live ? 'bad' : 'warn'),
            SecurityHeaders::isHttps() ? 'This page came over HTTPS; HSTS and Secure cookies are on.' : 'Not HTTPS: cookies are not marked Secure and HSTS is not sent.');

        $allow = trim((string) Env::get('ACCESS_IP_ALLOWLIST', ''));
        $add('ip_allowlist', 'Admin console IP allowlist', $allow !== '' ? 'ok' : ($live ? 'bad' : 'warn'),
            $allow !== '' ? count(array_filter(explode(',', $allow))) . ' address(es) or range(s).' : 'Not set: /access is reachable from anywhere. Set ACCESS_IP_ALLOWLIST in .env.');

        try {
            $staff = Database::connection()->pdo->query(
                "SELECT `id`, `role`, (`totp_secret` IS NOT NULL AND `totp_secret` <> '') AS on2fa FROM `5_priv_users` WHERE `role` IN ('admin','developer') AND `status` <> 'blocked'"
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $staff = [];
        }
        $without = count(array_filter($staff, static fn ($r) => !(int) $r['on2fa']));
        $required = TwoFactor::isRequiredFor('admin') && TwoFactor::isRequiredFor('developer');
        $add('staff_2fa', '2FA for admin and developer', $without === 0 && $required ? 'ok' : ($required ? 'warn' : 'bad'),
            ($required ? 'Required. ' : 'Not required (switch below). ') . $without . ' of ' . count($staff) . ' admin/developer accounts have no 2FA yet.');
        $devs = count(array_filter($staff, static fn ($r) => $r['role'] === 'developer'));
        $add('developers', 'Developer accounts', $devs <= 1 ? 'ok' : 'warn', $devs . ' active. Developers bypass every permission check; keep as few as possible.');

        $add('backup_enc', 'Backups encrypted', BackupCrypt::enabled() ? 'ok' : 'warn',
            BackupCrypt::enabled() ? 'BACKUP_ENC_KEY is set: new backups are sealed (.enc).' : 'BACKUP_ENC_KEY not set: backups are stored as plain .sql / .xlsx.');
        $bdir = trim((string) Env::get('BACKUP_DIR', ''));
        $add('backup_dir', 'Backup folder', $bdir !== '' ? 'ok' : 'warn',
            $bdir !== '' ? 'BACKUP_DIR (outside the site folder).' : 'storage/backups (refused by Apache; BACKUP_DIR outside the site is better).');
        $add('storage_htaccess', 'storage/ locked', is_file(__DIR__ . '/../../storage/.htaccess') ? 'ok' : 'bad',
            is_file(__DIR__ . '/../../storage/.htaccess') ? 'storage/.htaccess refuses every request and runs no PHP.' : 'storage/.htaccess is missing.');

        $integ = IntegrityCheck::status();
        $at = isset($integ['checked_at']) ? strtotime((string) $integ['checked_at']) : 0;
        $add('integrity', 'File integrity', !$at ? 'warn' : (!empty($integ['ok']) ? ($integ['via'] === 'cron' && time() - $at < 3600 ? 'ok' : 'warn') : 'bad'),
            !$at ? 'Never checked. Add the cron line (DOCUMENTATION.md, Security) or press Check now.'
                : (!empty($integ['ok']) ? 'No changes at ' . $integ['checked_at'] . ($integ['via'] === 'cron' ? ' (cron).' : ' (by hand; the cron has not run in the last hour).')
                    : 'Findings at ' . $integ['checked_at'] . (empty($integ['manifest']) ? ': no deploy-manifest.json.' : '.')));

        $monitorOnly = array_keys(array_filter(SecuritySettings::GUARDS, static fn ($v, $k) => SecuritySettings::mode($k) !== 'enforce', ARRAY_FILTER_USE_BOTH));
        $add('guards', 'Guards enforcing', $monitorOnly === [] ? 'ok' : 'warn',
            $monitorOnly === [] ? 'Every guard is enforcing.' : count($monitorOnly) . ' of ' . count(SecuritySettings::GUARDS) . ' guards only monitor or are off. Switch them to enforce once the log shows no false positives.');

        // Folders in the site folder that are not ATL's (live, 2026-12-07:
        // another site's app/). Refused by the root .htaccess, but dead code
        // on the server all the same.
        $siteRoot = IntegrityCheck::root();
        $foreign = [];
        foreach ((array) @scandir($siteRoot) as $name) {
            $name = (string) $name;
            if ($name === '' || $name[0] === '.' || !is_dir($siteRoot . '/' . $name)) {
                continue;
            }
            if (!in_array($name, IntegrityCheck::OWN_DIRS, true) && !in_array($name, ['doc', 'database', 'scripts', 'node_modules', 'cgi-bin', 'well-known'], true)) {
                $foreign[] = $name . '/';
            }
        }
        if ($foreign !== []) {
            $add('foreign_dirs', 'Other code in the site folder', 'warn',
                implode(', ', array_slice($foreign, 0, 8)) . (count($foreign) > 8 ? ' and ' . (count($foreign) - 8) . ' more' : '')
                . ' - not part of ATL. Every request into it is refused, but delete it if nothing needs it (cPanel > File Manager).');
        }

        $hasAgGrid = is_file(__DIR__ . '/../../lib/ag-grid-community.min.js');
        if ($hasAgGrid) {
            $add('unused_lib', 'Unused libraries', 'warn', 'lib/ag-grid-community.min.js is still on the server.');
        }
        return $out;
    }

    // ---- the log ---------------------------------------------------------

    /** @return array{0: string, 1: array<string, mixed>} */
    private function filters(): array
    {
        $w = ['1=1'];
        $p = [];
        $type = (string) ($_GET['type'] ?? '');
        if ($type !== '' && preg_match('/^[a-z_]{2,48}$/', $type)) {
            $w[] = '`type` = :type';
            $p['type'] = $type;
        }
        $sev = (string) ($_GET['severity'] ?? '');
        if (in_array($sev, SecurityEvent::SEVERITIES, true)) {
            $w[] = '`severity` = :sev';
            $p['sev'] = $sev;
        }
        $outcome = (string) ($_GET['outcome'] ?? '');
        if (in_array($outcome, ['logged', 'would_block', 'blocked', 'challenged'], true)) {
            $w[] = '`outcome` = :outcome';
            $p['outcome'] = $outcome;
        }
        $ip = trim((string) ($_GET['ip'] ?? ''));
        if ($ip !== '') {
            $w[] = '`ip` LIKE :ip';
            $p['ip'] = str_replace(['%', '_'], ['\%', '\_'], $ip) . '%';
        }
        $u = trim((string) ($_GET['user'] ?? ''));
        if ($u !== '') {
            $w[] = '`username` LIKE :u';
            $p['u'] = '%' . str_replace(['%', '_'], ['\%', '\_'], $u) . '%';
        }
        $from = (string) ($_GET['from'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $w[] = '`last_at` >= :from';
            $p['from'] = $from . ' 00:00:00';
        }
        $to = (string) ($_GET['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $w[] = '`created_at` <= :to';
            $p['to'] = $to . ' 23:59:59';
        }
        return [implode(' AND ', $w), $p];
    }

    private function events(): void
    {
        SecurityEvent::ensureTable();
        [$where, $p] = $this->filters();
        $limit = max(10, min(1000, (int) ($_GET['limit'] ?? 300)));
        $stmt = Database::connection()->pdo->prepare(
            'SELECT `id`, `created_at`, `last_at`, `type`, `severity`, `outcome`, `ip`, `username`, `route`, `user_agent`, `score`, `hits`, `details`
               FROM `' . SecurityEvent::TABLE . "` WHERE {$where} ORDER BY `last_at` DESC, `id` DESC LIMIT {$limit}"
        );
        $stmt->execute($p);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['label'] = SecurityEvent::title((string) $r['type']);
            $r['details'] = $r['details'] !== null ? json_decode((string) $r['details'], true) : null;
        }
        unset($r);
        $this->json(['success' => true, 'events' => $rows]);
    }

    private function eventsExport(array $user): void
    {
        SecurityEvent::ensureTable();
        [$where, $p] = $this->filters();
        $stmt = Database::connection()->pdo->prepare(
            'SELECT `id`, `created_at`, `last_at`, `type`, `severity`, `outcome`, `ip`, `username`, `route`, `user_agent`, `score`, `hits`, `details`
               FROM `' . SecurityEvent::TABLE . "` WHERE {$where} ORDER BY `last_at` DESC, `id` DESC LIMIT 20000"
        );
        $stmt->execute($p);
        ActivityLog::record('security_events_export', SecurityEvent::TABLE, null, ['filters' => array_intersect_key($_GET, array_flip(['type', 'severity', 'outcome', 'ip', 'user', 'from', 'to']))]);
        require_once __DIR__ . '/../models/SecurityAlert.php';
        SecurityAlert::raise('Security Log Exported', ($user['username'] ?? '') . ' exported the security log.', ['action' => 'security_events_export']);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="security_events_' . date('Ymd_His') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'First seen', 'Last seen', 'Event', 'Type', 'Severity', 'Outcome', 'IP', 'User', 'Path', 'User-Agent', 'Score', 'Hits', 'Details'], ',', '"', '');
        while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $row = [$r['id'], $r['created_at'], $r['last_at'], SecurityEvent::title((string) $r['type']), $r['type'], $r['severity'], $r['outcome'],
                $r['ip'], $r['username'], $r['route'], $r['user_agent'], $r['score'], $r['hits'], (string) $r['details']];
            // A cell starting = + - @ is a formula to Excel: written as text.
            $row = array_map(static fn ($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v, $row);
            fputcsv($out, $row, ',', '"', '');
        }
        exit;
    }

    // ---- bans and trusted addresses --------------------------------------

    private function bans(): void
    {
        ThreatGuard::ensureTables();
        $pdo = Database::connection()->pdo;
        $active = $pdo->query('SELECT `id`, `ip`, `reason`, `score`, `created_at`, `expires_at`, `created_by`, `hits` FROM `' . ThreatGuard::BANS . '`
                                WHERE `lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW()) ORDER BY `created_at` DESC LIMIT 500')->fetchAll(\PDO::FETCH_ASSOC);
        $past = $pdo->query('SELECT `id`, `ip`, `reason`, `created_at`, `expires_at`, `created_by`, `hits`, `lifted_at`, `lifted_by` FROM `' . ThreatGuard::BANS . '`
                              WHERE NOT (`lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())) ORDER BY `created_at` DESC LIMIT 50')->fetchAll(\PDO::FETCH_ASSOC);
        $trusted = $pdo->query('SELECT `id`, `ip`, `note`, `created_by`, `created_at` FROM `' . ThreatGuard::TRUSTED . '` ORDER BY `created_at` DESC')->fetchAll(\PDO::FETCH_ASSOC);
        $env = array_values(array_filter(array_map('trim', explode(',', (string) Env::get('SECURITY_TRUSTED_IPS', '')))));
        $this->json(['success' => true, 'active' => $active, 'past' => $past, 'trusted' => $trusted, 'trusted_env' => $env, 'my_ip' => ThreatGuard::ip()]);
    }

    private function ban(array $user): void
    {
        $in = $this->requirePost();
        $ip = trim((string) ($in['ip'] ?? ''));
        $hours = (int) ($in['hours'] ?? 24);
        $reason = trim((string) ($in['reason'] ?? '')) ?: 'Banned by hand';
        if (@inet_pton($ip) === false) {
            $this->json(['success' => false, 'message' => 'Enter one IP address (no ranges).'], 422);
        }
        if ($ip === ThreatGuard::ip()) {
            $this->json(['success' => false, 'message' => 'That is the address you are using now; banning it would lock you out.'], 422);
        }
        if (ThreatGuard::isTrusted($ip)) {
            $this->json(['success' => false, 'message' => 'That address is trusted. Remove it from the trusted list first.'], 422);
        }
        if ($hours < 0 || $hours > 8760) {
            $this->json(['success' => false, 'message' => 'Hours: 0 (until lifted) to 8760.'], 422);
        }
        $ok = ThreatGuard::ban($ip, mb_substr($reason, 0, 200), 100, (string) $user['username'], $hours);
        ActivityLog::record('ip_ban', ThreatGuard::BANS, null, ['ip' => $ip, 'hours' => $hours, 'reason' => $reason]);
        $this->json(['success' => $ok, 'message' => $ok ? "{$ip} banned." : 'The ban could not be saved.']);
    }

    private function unban(array $user): void
    {
        $in = $this->requirePost();
        $ip = trim((string) ($in['ip'] ?? ''));
        if (@inet_pton($ip) === false) {
            $this->json(['success' => false, 'message' => 'Not an IP address.'], 422);
        }
        $n = ThreatGuard::unban($ip, (string) $user['username']);
        ActivityLog::record('ip_unban', ThreatGuard::BANS, null, ['ip' => $ip, 'lifted' => $n]);
        $this->json(['success' => true, 'message' => $n > 0 ? "{$ip} unbanned." : "{$ip} had no active ban."]);
    }

    private function trust(array $user): void
    {
        $in = $this->requirePost();
        $ip = trim((string) ($in['ip'] ?? ''));
        $note = trim((string) ($in['note'] ?? ''));
        if (!ThreatGuard::validEntry($ip)) {
            $this->json(['success' => false, 'message' => 'Enter an IP address or a CIDR range (e.g. 203.0.113.0/24).'], 422);
        }
        ThreatGuard::trust($ip, $note, (string) $user['username']);
        // A trusted address with an active ban is let in at once.
        if (!str_contains($ip, '/')) {
            ThreatGuard::unban($ip, (string) $user['username']);
        }
        ActivityLog::record('ip_trust', ThreatGuard::TRUSTED, null, ['ip' => $ip, 'note' => $note]);
        SecurityEvent::record('security_settings', 'medium', ['trusted_added' => $ip, 'note' => $note]);
        $this->json(['success' => true, 'message' => "{$ip} is trusted: never scored, limited or banned."]);
    }

    private function untrust(array $user): void
    {
        $in = $this->requirePost();
        $ip = trim((string) ($in['ip'] ?? ''));
        $n = ThreatGuard::untrust($ip);
        ActivityLog::record('ip_untrust', ThreatGuard::TRUSTED, null, ['ip' => $ip]);
        SecurityEvent::record('security_settings', 'medium', ['trusted_removed' => $ip]);
        $this->json(['success' => true, 'message' => $n > 0 ? "{$ip} removed from the trusted list." : 'Not on the list.']);
    }

    // ---- settings --------------------------------------------------------

    private function settings(array $user): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(['success' => true, 'settings' => SecuritySettings::all(), 'guards' => $this->guards(), 'ranges' => SecuritySettings::RANGES]);
        }
        $in = $this->requirePost();
        $values = is_array($in['values'] ?? null) ? $in['values'] : [];
        try {
            $changed = SecuritySettings::save($values, (string) $user['username']);
        } catch (\InvalidArgumentException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        if ($changed !== []) {
            $readable = [];
            foreach ($changed as $k => [$a, $b]) {
                $readable[$k] = $a . ' -> ' . $b;
            }
            ActivityLog::record('security_settings', SecuritySettings::TABLE, null, ['changed' => $readable]);
            // Loosening a guard is the change an attacker with a stolen session makes.
            $loosened = array_filter($changed, static fn ($v, $k) => isset(SecuritySettings::GUARDS[$k]) && array_search($v[1], SecuritySettings::MODES, true) < array_search($v[0], SecuritySettings::MODES, true), ARRAY_FILTER_USE_BOTH);
            SecurityEvent::record('security_settings', $loosened !== [] || isset($changed['require_2fa_staff']) ? 'high' : 'medium', ['changed' => $readable]);
        }
        $this->json(['success' => true, 'changed' => array_keys($changed), 'settings' => SecuritySettings::all(), 'guards' => $this->guards()]);
    }

    // ---- integrity -------------------------------------------------------

    private function integrityRun(): void
    {
        $this->requirePost();
        $this->json(['success' => true, 'integrity' => IntegrityCheck::run('manual') + ['manifest_present' => IntegrityCheck::manifest() !== null]]);
    }

    private function integrityBaseline(array $user): void
    {
        $this->requirePost();
        try {
            $n = IntegrityCheck::writeBaseline((string) $user['username']);
        } catch (\Throwable $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
        ActivityLog::record('integrity_baseline', null, null, ['files' => $n]);
        $status = IntegrityCheck::run('manual');
        $this->json(['success' => true, 'message' => "Baseline saved: {$n} files.", 'integrity' => $status + ['manifest_present' => true]]);
    }

    // ---- password rules for staff ----------------------------------------

    /**
     * The suggested rules for admin and developer accounts: 12 characters at
     * least, not a common password, not the username. Applied as each
     * account's own rules (PasswordPolicy::saveForUser), so customers keep
     * the general policy. Takes effect at the next password each chooses.
     */
    private function recommendPolicy(array $user): void
    {
        $this->requirePost();
        $rules = ['min_length' => 12, 'no_username' => true, 'no_common' => true];
        $rows = Database::connection()->pdo->query("SELECT `id`, `username` FROM `5_priv_users` WHERE `role` IN ('admin','developer')")->fetchAll(\PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($rows as $r) {
            $current = PasswordPolicy::rules((int) $r['id']);
            $merged = array_merge($current, [
                'min_length'  => max(12, (int) ($current['min_length'] ?? 1)),
                'no_username' => true,
                'no_common'   => true,
            ]);
            if ($merged != $current) {
                PasswordPolicy::saveForUser((int) $r['id'], (string) $r['username'], $merged);
                $n++;
            }
        }
        SecurityEvent::record('security_settings', 'medium', ['staff_password_rules' => $rules, 'accounts' => $n]);
        $this->json(['success' => true, 'message' => $n > 0 ? "Applied to {$n} admin / developer account(s); each meets them at their next password change." : 'Every admin and developer account already has these rules.']);
    }

    // ---- the browser's reports -------------------------------------------

    /** POST /api/security/csp-report: the browser's CSP report. Only the directive and the blocked origin are kept. */
    public static function cspReport(): void
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 16384);
        $d = json_decode($raw, true);
        $r = is_array($d) ? ($d['csp-report'] ?? ($d[0]['body'] ?? $d)) : null;
        if (is_array($r) && SecuritySettings::mode('csp') !== 'off') {
            $blocked = (string) ($r['blocked-uri'] ?? $r['blockedURL'] ?? '');
            $origin = preg_match('#^https?://[^/]+#i', $blocked, $m) ? $m[0] : preg_replace('/[^a-z-]/i', '', $blocked);
            $doc = (string) ($r['document-uri'] ?? $r['documentURL'] ?? '');
            SecurityEvent::record('csp_violation', 'low', [
                'directive' => preg_replace('/[^a-z-]/i', '', (string) ($r['effective-directive'] ?? $r['violated-directive'] ?? $r['effectiveDirective'] ?? '')),
                'blocked'   => mb_substr((string) $origin, 0, 120),
                'page'      => mb_substr((string) parse_url($doc, PHP_URL_PATH), 0, 160),
                'line'      => (int) ($r['line-number'] ?? $r['lineNumber'] ?? 0),
                'source'    => mb_substr((string) parse_url((string) ($r['source-file'] ?? $r['sourceFile'] ?? ''), PHP_URL_PATH), 0, 160),
            ]);
        }
        http_response_code(204);
        exit;
    }

    /** POST /api/security/beacon: the console's browser signals (js/env-check.js). */
    public static function beacon(): void
    {
        if (!isset($_SESSION['user']) || !AccessCsrf::verify((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            http_response_code(204);
            exit;
        }
        $d = json_decode((string) file_get_contents('php://input', false, null, 0, 2048), true);
        $parts = [];
        foreach (['wd', 'cdc', 'ph', 'hl', 'lg', 'ow', 'ev'] as $k) {
            if (is_array($d) && isset($d[$k]) && is_int($d[$k])) {
                $parts[] = $k . '=' . max(0, min(99999, $d[$k]));
            }
        }
        ThreatGuard::beacon(implode(';', $parts));
        http_response_code(204);
        exit;
    }

    // ---- plumbing --------------------------------------------------------

    /** @return array<string, mixed> */
    private function requireMonitor(): array
    {
        $user = AccessGuard::requireApiAuth();
        if (!self::allowed($user)) {
            $this->json(['success' => false, 'message' => 'The Security page is not allowed for your account.'], 403);
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function requirePost(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(['success' => false, 'message' => 'Method not allowed.'], 405);
        }
        $raw = (string) file_get_contents('php://input');
        $in = json_decode($raw, true);
        $in = is_array($in) ? $in : $_POST;
        if (!AccessCsrf::verifyInput($in)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        return $in;
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
