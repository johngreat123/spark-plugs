<?php

declare(strict_types=1);

require_once __DIR__ . '/Permission.php';
require_once __DIR__ . '/AccessUser.php';
require_once __DIR__ . '/AccountSecurity.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/SecurityAlert.php';
require_once __DIR__ . '/../../core/Env.php';

/**
 * The one line every new admin-console API method starts with. Degrades
 * safely by design: no session -> 401, no permission -> 403 — never a
 * silent grant, and never an HTML error page for a JSON endpoint.
 */
final class AccessGuard
{
    /**
     * @return array<string, mixed> the session user row
     */
    public static function requireApiAuth(): array
    {
        if (!isset($_SESSION['user'])) {
            self::deny(401, 'Not signed in.');
        }

        // Re-checked on every API call, not just on a full page load of
        // /access/console — AuthController::dashboard() already does this
        // for the main app, but until now this admin console's own JSON
        // endpoints trusted whatever role/status was written into the
        // session at login and never looked again. A user blocked, or
        // demoted, mid-session kept every bit of API access their stale
        // session carried until they happened to reload the page — which
        // the SPA here almost never does.
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        $fresh = AccessUser::find($userId);
        if ($fresh === null || ($fresh['status'] ?? 'active') === 'blocked') {
            $_SESSION = [];
            self::deny(401, 'Your session is no longer valid. Please sign in again.');
        }
        $_SESSION['user']['role'] = $fresh['role'];
        $_SESSION['user']['fullname'] = $fresh['fullname'];

        $security = AccountSecurity::checkSession($userId, (string) $fresh['role']);
        if ($security['revoked']) {
            $_SESSION = [];
            self::deny(401, 'You were signed out of this session. Please sign in again.');
        }
        // Replacing a temporary password and setting up 2FA happen in the
        // workflow console (AccountController); nothing here is reachable
        // until both are done.
        if ($security['must_change_password']) {
            self::deny(403, 'Set a new password in the workflow console before using the admin console.');
        }
        if ($security['must_enroll_totp']) {
            self::deny(403, 'Set up two-factor authentication in the workflow console before using the admin console.');
        }

        return $_SESSION['user'];
    }

    /** @return array<string, mixed> the session user row */
    public static function requireTab(string $tabKey): array
    {
        $user = self::requireApiAuth();
        $role = (string) ($user['role'] ?? '');
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        if (!Permission::can($role, $tabKey, $userId)) {
            self::deny(403, 'You do not have access to this section.');
        }

        return $user;
    }

    /**
     * Optional network restriction on the admin console, from
     * ACCESS_IP_ALLOWLIST in core/.env: a comma-separated list of addresses
     * and CIDR ranges, IPv4 or IPv6, e.g.
     *
     *     ACCESS_IP_ALLOWLIST=127.0.0.1,::1,192.168.1.0/24
     *
     * Unset or empty means no restriction, which is how every existing
     * install keeps working until someone opts in. An entry that does not
     * parse is ignored rather than widening anything, and a list whose
     * every entry is malformed denies everyone — a typo must fail closed.
     *
     * Applied per route (index.php calls this for /access and /api/access/*),
     * not per login door: the session is shared, so someone who signed in at
     * the workflow console from outside the list still cannot reach an admin
     * endpoint with it.
     *
     * REMOTE_ADDR only. X-Forwarded-For is set by the client unless a trusted
     * proxy rewrites it, and trusting it would let anyone claim an allowed
     * address.
     */
    public static function enforceIpAllowlist(bool $jsonResponse): void
    {
        $raw = trim((string) Env::get('ACCESS_IP_ALLOWLIST', ''));
        if ($raw === '') {
            return;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        foreach (explode(',', $raw) as $entry) {
            if (self::ipMatches($ip, trim($entry))) {
                return;
            }
        }

        self::recordIpDenial($ip);

        if ($jsonResponse) {
            self::deny(403, 'The admin console is not available from this network.');
        }

        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body style="font-family:sans-serif;padding:40px;text-align:center;">'
            . '<h2>403 — Not available from this network</h2>'
            . '<p>The admin console only accepts connections from approved addresses.</p></body></html>';
        exit;
    }

    private static function ipMatches(string $ip, string $entry): bool
    {
        if ($ip === '' || $entry === '') {
            return false;
        }

        $bits = null;
        if (str_contains($entry, '/')) {
            [$entry, $mask] = explode('/', $entry, 2);
            if (!ctype_digit($mask)) {
                return false;
            }
            $bits = (int) $mask;
        }

        $a = @inet_pton($ip);
        $b = @inet_pton($entry);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }

        $total = strlen($a) * 8;
        $bits = $bits ?? $total;
        if ($bits < 0 || $bits > $total) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if (substr($a, 0, $fullBytes) !== substr($b, 0, $fullBytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$fullBytes]) & $mask) === (ord($b[$fullBytes]) & $mask);
    }

    /**
     * Logged and alerted once per address per ten minutes: a scanner walking
     * every /api/access/* path would otherwise write a log row and raise a
     * toast per request.
     */
    private static function recordIpDenial(string $ip): void
    {
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT 1 FROM `5_priv_admin_activity_log`
                 WHERE `action` = :action AND `ip_address` = :ip
                   AND `created_at` >= DATE_SUB(NOW(), INTERVAL 10 MINUTE) LIMIT 1'
            );
            $stmt->execute(['action' => 'access_ip_denied', 'ip' => $ip]);
            if ($stmt->fetchColumn() !== false) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        ActivityLog::record('access_ip_denied', null, null, ['path' => $path]);

        $who = isset($_SESSION['user']['username']) ? " (signed in as {$_SESSION['user']['username']})" : '';
        SecurityAlert::raise(
            'Admin Console Blocked By Network',
            "A request to the admin console from {$ip}{$who} was refused — the address is not on the allowlist.",
            ['action' => 'access_ip_denied', 'ip' => $ip]
        );
    }

    /** @param array<string, mixed> $extra */
    private static function deny(int $status, string $message, array $extra = []): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message] + $extra);
        exit;
    }
}
