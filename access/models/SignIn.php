<?php

declare(strict_types=1);

require_once __DIR__ . '/AccountSecurity.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/SecurityAlert.php';
require_once __DIR__ . '/TwoFactor.php';

/**
 * What happens after a password is accepted, for both doors (/login and
 * /access/login). It used to be copied into each controller; with a second
 * factor in between it has to be one path, or the two doors drift apart and
 * one of them quietly skips 2FA.
 *
 * With 2FA on, a correct password does not sign anyone in. It leaves a
 * short-lived `mfa_pending` marker in the session — no `user` key, so every
 * guard still treats the session as anonymous — and the sign-in finishes at
 * /login/verify.
 */
final class SignIn
{
    /** Seconds a correct password stays good for while the code is typed. */
    public const PENDING_TTL = 300;

    /** Wrong codes allowed per password entry before starting over. */
    public const MAX_CODE_ATTEMPTS = 5;

    public const TEMP_EXPIRED = 'Your temporary password has expired. Ask an administrator to reset it.';

    /**
     * Before a password is checked, for both doors (2026-12-07): the sign-in
     * form's bot checks (ThreatGuard::checkForm) and the login throttle.
     * Returns the message to show instead of checking it, or null.
     */
    public static function screen(string $username, string $password, string $door): ?string
    {
        require_once __DIR__ . '/../../core/ThreatGuard.php';
        require_once __DIR__ . '/LoginThrottle.php';
        if ($username === '' || $password === '') {
            return null; // the "enter both" message, nothing counted
        }
        $form = ThreatGuard::checkForm($door);
        if ($form['block']) {
            return 'Sign-in could not be completed. Reload the page and try again.';
        }
        return LoginThrottle::before($username, 'password', $door);
    }

    /** After the check: counted by the login throttle. */
    public static function counted(bool $ok, string $username, string $password, string $door): void
    {
        if ($username === '' || $password === '') {
            return;
        }
        require_once __DIR__ . '/LoginThrottle.php';
        LoginThrottle::after($ok, $username, 'password', $door);
    }

    /**
     * @param array<string, mixed> $user the row User::verifyCredentials() accepted
     * @return string the path to redirect to
     */
    public static function afterPassword(array $user, string $door): string
    {
        if (TwoFactor::isEnabled((int) $user['id'])) {
            session_regenerate_id(true);
            unset($_SESSION['user']);
            $_SESSION['mfa_pending'] = [
                'user_id'  => (int) $user['id'],
                'door'     => $door,
                'expires'  => time() + self::PENDING_TTL,
                'attempts' => 0,
            ];
            return '/login/verify';
        }

        return self::complete($user, $door);
    }

    /** The door of a marker pending() just threw away as expired, if any. */
    private static ?string $expiredDoor = null;

    /** @return array{user_id:int, door:string, expires:int, attempts:int}|null */
    public static function pending(): ?array
    {
        $p = $_SESSION['mfa_pending'] ?? null;
        if (!is_array($p) || (int) ($p['expires'] ?? 0) < time()) {
            self::$expiredDoor = is_array($p) ? (string) ($p['door'] ?? '') : null;
            unset($_SESSION['mfa_pending']);
            return null;
        }
        return $p;
    }

    /**
     * Where to start over once pending() has returned null: the login page
     * of the door the sign-in began at, so an admin-console sign-in that
     * took too long goes back to /access/login, not the workflow login.
     */
    public static function restartPath(): string
    {
        return self::loginPathFor((string) self::$expiredDoor);
    }

    /**
     * Signs the user in for real.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $logDetails added to the login_success row
     * @return string the path to redirect to
     */
    public static function complete(array $user, string $door, array $logDetails = []): string
    {
        unset($_SESSION['mfa_pending']);
        session_regenerate_id(true);

        $_SESSION['user'] = [
            'id'       => $user['id'],
            'fullname' => $user['fullname'],
            'username' => $user['username'],
            'role'     => $user['role'],
        ];

        // Read once by AuthController::dashboard() — the very next /dashboard
        // load opens on the home screen instead of restoring whatever screen
        // a previous session under this username left in sessionStorage.
        if ($door === 'main') {
            $_SESSION['fresh_login'] = true;
        }

        AccountSecurity::markSignedIn($door);

        // Before the login_success row below, which it reads to decide
        // whether this is an address the account has used before.
        SecurityAlert::onLogin($user, $door);

        ActivityLog::record('login_success', '5_priv_users', (string) $user['id'], [
            'door' => $door,
            'ua'   => self::userAgent(),
        ] + $logDetails);

        return self::landing((int) $user['id'], (string) $user['role'], $door);
    }

    /**
     * Where a signed-in session belongs. Anything the account still owes —
     * a new password, a 2FA enrollment — is settled in the workflow console,
     * whichever door was used.
     */
    public static function landing(int $userId, string $role, string $door): string
    {
        $s = AccountSecurity::checkSession($userId, $role);
        if ($s['must_change_password'] || $s['must_enroll_totp']) {
            return '/dashboard';
        }
        return $door === 'access' ? '/access/console' : '/dashboard';
    }

    public static function loginPathFor(string $door): string
    {
        return $door === 'access' ? '/access/login' : '/login';
    }

    /** Kept with each sign-in so "where am I signed in from" has a device to show. */
    public static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }
}
