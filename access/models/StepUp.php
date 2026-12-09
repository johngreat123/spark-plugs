<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/SecuritySettings.php';
require_once __DIR__ . '/../../core/SecurityEvent.php';
require_once __DIR__ . '/../../models/User.php';
require_once __DIR__ . '/TwoFactor.php';
require_once __DIR__ . '/LoginThrottle.php';

/**
 * Re-authentication before sensitive admin actions (2026-12-07). The
 * password, or a 2FA code, is asked for again and is good for 5 minutes.
 *
 * index.php calls guard() for every route in ROUTES before the controller
 * runs. Without a fresh confirmation the answer is 401 with
 * `stepup_required: true`; access/js/access-api.js then asks for the
 * password, posts it to /api/access/security/stepup and repeats the request.
 *
 * Mode `step_up`: monitor logs the actions that would have asked, enforce
 * asks. Wrong passwords here count in the login throttle like any other.
 */
final class StepUp
{
    public const TTL = 300;

    /**
     * Route => the methods it applies to ('*' every method).
     *
     * @var array<string, string>
     */
    public const ROUTES = [
        // Backups
        '/api/access/backup/run'             => 'POST',
        '/api/access/backup/start'           => 'POST',
        '/api/access/backup/delete'          => 'POST',
        '/api/access/backup/download'        => '*',
        '/api/access/backup/schedule-save'   => 'POST',
        '/api/access/backup/schedule-delete' => 'POST',
        '/api/access/backup/restore-upload'  => 'POST',
        '/api/access/backup/restore-inspect' => 'POST',
        '/api/access/backup/restore'         => 'POST',
        '/api/access/backup/restore-undo'    => 'POST',
        '/api/access/backup/restore-purge'   => 'POST',
        // Exports
        '/api/access/tables/export-csv'      => '*',
        '/api/access/activity/export'        => '*',
        '/api/access/security/events-export' => '*',
        // Table monitor writes
        '/api/access/tables/add-row'         => 'POST',
        '/api/access/tables/update-row'      => 'POST',
        '/api/access/tables/delete-row'      => 'POST',
        // Users, permissions and roles
        '/api/access/permissions/users-import'   => 'POST',
        '/api/access/permissions/users-add'      => 'POST',
        '/api/access/permissions/users-edit'     => 'POST',
        '/api/access/permissions/update-user'    => 'POST',
        '/api/access/permissions/set-user-status' => 'POST',
        '/api/access/permissions/require-password-change' => 'POST',
        '/api/access/permissions/password-window' => 'POST',
        '/api/access/permissions/update'         => 'POST',
        '/api/access/permissions/clear-user-override' => 'POST',
        '/api/access/permissions/save-user'      => 'POST',
        '/api/access/permissions/set-role'       => 'POST',
        '/api/access/permissions/reset-password' => 'POST',
        '/api/access/permissions/revoke-sessions' => 'POST',
        '/api/access/permissions/set-2fa'        => 'POST',
        // Settings, the security ones included
        '/api/access/settings/update'            => 'POST',
        '/api/access/settings/password-policy'   => 'POST',
        '/api/access/security/settings'          => 'POST',
        '/api/access/security/ban'               => 'POST',
        '/api/access/security/unban'             => 'POST',
        '/api/access/security/trust'             => 'POST',
        '/api/access/security/untrust'           => 'POST',
        '/api/access/security/integrity-baseline' => 'POST',
        '/api/access/security/recommend-policy'  => 'POST',
        // Interface Manager (2026-12-09): every change, and a backup's download.
        '/api/access/interfaces/save-mapping'    => 'POST',
        '/api/access/interfaces/backup'          => 'POST',
        '/api/access/interfaces/download'        => '*',
        '/api/access/interfaces/submit'          => 'POST',
        '/api/access/interfaces/process'         => 'POST',
        '/api/access/interfaces/cancel'          => 'POST',
        '/api/access/interfaces/undo'            => 'POST',
        '/api/access/interfaces/purge'           => 'POST',
        '/api/access/interfaces/restore-upload'  => 'POST',
        '/api/access/interfaces/restore'         => 'POST',
    ];

    /** A dry run sent with ?dry=1 / {"dry": true} only checks rows; it changes nothing. */
    private static function isDryRun(): bool
    {
        if (!empty($_GET['dry'])) {
            return true;
        }
        $raw = (string) file_get_contents('php://input');
        if ($raw !== '' && $raw[0] === '{') {
            $d = json_decode($raw, true);
            return is_array($d) && !empty($d['dry']);
        }
        return !empty($_POST['dry']);
    }

    public static function needed(string $route): bool
    {
        $m = self::ROUTES[$route] ?? null;
        if ($m === null) {
            return false;
        }
        return $m === '*' || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === $m;
    }

    public static function fresh(): bool
    {
        return (int) ($_SESSION['stepup_until'] ?? 0) > time();
    }

    public static function secondsLeft(): int
    {
        return max(0, (int) ($_SESSION['stepup_until'] ?? 0) - time());
    }

    /** From index.php, before routing. Signed-out requests are left to the controller's own 401. */
    public static function guard(string $route): void
    {
        if (!self::needed($route) || !isset($_SESSION['user']) || self::isDryRun()) {
            return;
        }
        $mode = SecuritySettings::mode('step_up');
        if ($mode === 'off' || self::fresh()) {
            return;
        }
        $enforce = $mode === 'enforce';
        SecurityEvent::record('stepup_required', 'low', ['path' => $route], $enforce ? 'blocked' : 'would_block');
        if (!$enforce) {
            return;
        }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'success'         => false,
            'stepup_required' => true,
            'totp'            => TwoFactor::isEnabled((int) $_SESSION['user']['id']),
            'message'         => 'Confirm it is you: enter your password (or a 2FA code) again.',
        ]);
        exit;
    }

    /**
     * Checks the password or code. Returns an error message, or null when
     * accepted (and the session is good for TTL seconds).
     */
    public static function confirm(string $password, string $code): ?string
    {
        $user = $_SESSION['user'] ?? null;
        if (!is_array($user)) {
            return 'Not signed in.';
        }
        $username = (string) $user['username'];
        $id = (int) $user['id'];

        $kind = $code !== '' ? 'mfa' : 'password';
        $wait = LoginThrottle::before($username, $kind, 'stepup');
        if ($wait !== null) {
            return $wait;
        }

        $ok = false;
        if ($code !== '') {
            $ok = TwoFactor::isEnabled($id) && TwoFactor::verify($id, $code) !== false;
        } elseif ($password !== '') {
            $row = (new User())->findByUsername($username);
            $ok = $row !== null && (int) $row['id'] === $id && password_verify($password, (string) $row['password']);
        }
        LoginThrottle::after($ok, $username, $kind, 'stepup');

        if (!$ok) {
            SecurityEvent::record('stepup_failed', 'medium', ['with' => $kind], 'blocked', 30, $username);
            return $code !== '' ? 'That code is not right.' : 'That password is not right.';
        }
        $_SESSION['stepup_until'] = time() + self::TTL;
        return null;
    }
}
