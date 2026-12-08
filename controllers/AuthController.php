<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../access/models/AccessUser.php';
require_once __DIR__ . '/../access/models/Permission.php';
require_once __DIR__ . '/../access/models/AccessCsrf.php';
require_once __DIR__ . '/../access/models/AccountSecurity.php';
require_once __DIR__ . '/../access/models/SecurityAlert.php';
require_once __DIR__ . '/../access/models/PasswordPolicy.php';
require_once __DIR__ . '/../access/models/SessionRegistry.php';
require_once __DIR__ . '/../access/models/SignIn.php';
require_once __DIR__ . '/../access/models/TwoFactor.php';
require_once __DIR__ . '/../access/models/LoginThrottle.php';
require_once __DIR__ . '/../core/ThreatGuard.php';
require_once __DIR__ . '/../models/AppGuard.php';

/**
 * Authentication flow: login form, credential verification, the second-factor
 * step, session lifecycle and the protected dashboard gate.
 */
final class AuthController
{
    /** Wrong codes, within one password entry, before a live alert on a privileged account. */
    private const MFA_ALERT_AFTER = 3;

    private User $userModel;

    public function __construct()
    {
        $this->userModel = new User();
    }

    public function showLogin(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/dashboard');
        }

        $error = self::noticeFromQuery();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            [$error, $next] = $this->attemptLogin();

            if ($error === null) {
                self::showSignedIn($next);
            }
        }

        $csrfToken = $this->csrfToken();

        require __DIR__ . '/../views/login.php';
    }

    /**
     * The messages a redirect to either login page can carry. Shared with
     * AccessController so both doors say the same thing.
     */
    public static function noticeFromQuery(): ?string
    {
        if (($_GET['blocked'] ?? '') === '1') {
            return 'Your account has been blocked. Contact the administrator.';
        }
        if (($_GET['signedout'] ?? '') === '1') {
            return 'You were signed out of this session. Please sign in again.';
        }
        if (($_GET['mfa'] ?? '') === 'failed') {
            return 'Too many incorrect codes. Enter your password again to get a new attempt.';
        }
        if (($_GET['mfa'] ?? '') === 'expired') {
            return 'That sign-in took too long. Enter your password again.';
        }
        return null;
    }

    /**
     * /login/verify — the second step for an account with 2FA on, for both
     * doors. Only reachable with a pending marker from SignIn::afterPassword(),
     * i.e. straight after a correct password.
     */
    public function verifySecondFactor(): void
    {
        $pending = SignIn::pending();
        if ($pending === null) {
            $this->redirect(SignIn::restartPath() . '?mfa=expired');
        }

        $door = (string) $pending['door'];
        $error = null;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!$this->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
                $error = 'Your session expired. Please try again.';
            } else {
                $error = $this->attemptSecondFactor($pending, (string) ($_POST['code'] ?? ''));
            }
        }

        $csrfToken = $this->csrfToken();
        $cancelPath = SignIn::loginPathFor($door);

        require __DIR__ . '/../views/verify.php';
    }

    /**
     * Redirects on success or on running out of attempts; returns the error to
     * show otherwise.
     *
     * @param array{user_id:int, door:string, expires:int, attempts:int} $pending
     */
    private function attemptSecondFactor(array $pending, string $code): string
    {
        $userId = (int) $pending['user_id'];
        $door = (string) $pending['door'];

        // Re-read: the account may have been blocked, or had 2FA reset,
        // between the password and the code.
        $user = AccessUser::find($userId);
        if ($user === null || ($user['status'] ?? 'active') === 'blocked') {
            unset($_SESSION['mfa_pending']);
            $this->redirect(SignIn::loginPathFor($door) . '?blocked=1');
        }
        if (!TwoFactor::isEnabled($userId)) {
            // Reset by an admin in the meantime: the password was right, and
            // the account now has no second factor to ask for.
            self::showSignedIn(SignIn::complete($user, $door));
        }

        if (trim($code) === '') {
            return 'Enter the 6-digit code from your authenticator app.';
        }

        // Codes are throttled like passwords (2026-12-07): five wrong codes
        // per password entry was the only limit, and the password could be
        // entered again and again.
        $wait = LoginThrottle::before((string) $user['username'], 'mfa', $door);
        if ($wait !== null) {
            return $wait;
        }

        $method = TwoFactor::verify($userId, $code);
        LoginThrottle::after($method !== false, (string) $user['username'], 'mfa', $door);

        if ($method === false) {
            $attempts = (int) $pending['attempts'] + 1;
            $_SESSION['mfa_pending']['attempts'] = $attempts;

            ActivityLog::record('mfa_failed', '5_priv_users', (string) $userId, [
                'username' => $user['username'], 'door' => $door, 'attempt' => $attempts, 'ua' => SignIn::userAgent(),
            ]);

            // The password was correct and the code keeps being wrong: on a
            // privileged account, that is what a stolen password looks like.
            if ($attempts === self::MFA_ALERT_AFTER && in_array((string) $user['role'], ['admin', 'developer'], true)) {
                SecurityAlert::raise(
                    'Correct Password, Failing 2FA',
                    "Someone entered {$user['username']}'s correct password from " . ($_SERVER['REMOTE_ADDR'] ?? 'an unknown address')
                        . " but has failed the 2FA code {$attempts} times. The password may be compromised.",
                    ['action' => 'mfa_failed', 'user_id' => $userId]
                );
            }

            if ($attempts >= SignIn::MAX_CODE_ATTEMPTS) {
                unset($_SESSION['mfa_pending']);
                $this->redirect(SignIn::loginPathFor($door) . '?mfa=failed');
            }

            return 'That code is not right. Check your authenticator app and try again.';
        }

        $next = SignIn::complete($user, $door, ['mfa' => $method]);

        if ($method === 'recovery') {
            $left = TwoFactor::recoveryCodesLeft($userId);
            SecurityAlert::raise(
                'Recovery Code Used',
                "{$user['username']} signed in with a 2FA recovery code instead of their authenticator ({$left} left).",
                ['action' => 'mfa_recovery_used', 'user_id' => $userId, 'left' => $left]
            );
        }

        self::showSignedIn($next);
    }

    /**
     * Where a sign-in goes once it is accepted, for both doors. A finished
     * sign-in gets a moment of "Signed in successfully" (views/signed-in.php)
     * before the browser moves on to $next; a password that only leads on to
     * the 2FA code goes straight there, since nobody is signed in yet.
     */
    public static function showSignedIn(string $next): void
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        if (!isset($_SESSION['user']) || $next === '/login/verify') {
            header('Location: ' . $base . $next);
            exit;
        }

        // The answer to a POST: never kept, so Back can't show it again.
        header('Cache-Control: no-store');
        $name = (string) ($_SESSION['user']['fullname'] ?: $_SESSION['user']['username']);
        require __DIR__ . '/../views/signed-in.php';
        exit;
    }

    public function dashboard(): void
    {
        $this->requireAuth();

        // Re-checked on every load, not just at login — a block or role
        // change should take effect for an already-open session, not only
        // for the next one. The same check every API call makes
        // (AppGuard::checkAccount), answered with a redirect instead of JSON.
        $account = AppGuard::checkAccount((int) $_SESSION['user']['id']);
        if ($account['state'] === 'blocked') {
            $this->destroySession();
            $this->redirect('/login?blocked=1');
        }
        // Ended from somewhere else: a remote sign-out, a password change or
        // reset, a block.
        if ($account['state'] === 'revoked') {
            $this->destroySession();
            $this->redirect('/login?signedout=1');
        }
        $user = $_SESSION['user'];

        // The session's settings come from /app-config.js, which the page
        // loads (consoleConfigScript()); the token is made here so it exists
        // before that request.
        AccessCsrf::token();

        require __DIR__ . '/../views/dashboard.php';
    }

    /**
     * /app-config.js — the workflow console's settings for this session
     * (views/app-config.js.php), loaded by views/dashboard.php with
     * <script src> rather than written into the page (user, 2026-11-26).
     * The same checks as dashboard(): a page whose session has ended is sent
     * to the sign-in page.
     */
    public function consoleConfigScript(): void
    {
        require_once __DIR__ . '/../core/PageScript.php';
        require_once __DIR__ . '/../core/AppBuild.php';
        PageScript::begin();
        if (!$this->isAuthenticated()) {
            PageScript::redirect('/login');
        }
        $account = AppGuard::checkAccount((int) $_SESSION['user']['id']);
        if ($account['state'] === 'blocked') {
            $this->destroySession();
            PageScript::redirect('/login?blocked=1');
        }
        if ($account['state'] === 'revoked') {
            $this->destroySession();
            PageScript::redirect('/login?signedout=1');
        }
        $security = $account['security'];
        // Locked behind a dialog until settled — every API call the page
        // could make is refused by AppGuard in the meantime. The password
        // first, then 2FA enrollment.
        $mustChangePassword = !empty($security['must_change_password']);
        $mustEnrollTotp = !empty($security['must_enroll_totp']);
        // This user's own password rules where the admin set some, else the general ones.
        $passwordHint = (string) PasswordPolicy::hint((int) $_SESSION['user']['id']);
        $passwordMinLength = (int) PasswordPolicy::minLength((int) $_SESSION['user']['id']);

        $user = $_SESSION['user'];
        $permittedAppTabs = Permission::permittedTabs($user['role'], Permission::APP_TAB_KEYS, (int) $user['id']);
        // Account Security, Reset Password (kept / due / opened for a time), notifications.
        $accountFeatures = AccountSecurity::features($user);

        // Set by signing in, and read once: the first console load after it.
        $freshLogin = !empty($_SESSION['fresh_login']);
        unset($_SESSION['fresh_login']);

        $csrfToken = AccessCsrf::token();
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        $appBuild = (string) AppBuild::current()['id'];

        require __DIR__ . '/../views/app-config.js.php';
        exit;
    }

    public function logout(): void
    {
        // Closed in the device list too, not left looking signed in.
        SessionRegistry::endCurrent('logout');
        $this->destroySession();
        $this->redirect('/login');
    }

    private function destroySession(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
    }

    /** @return array{0: string|null, 1: string} error, and where to go on success */
    private function attemptLogin(): array
    {
        $submittedToken = (string) ($_POST['csrf_token'] ?? '');

        if (!$this->verifyCsrfToken($submittedToken)) {
            return ['Your session expired. Please try again.', ''];
        }

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        // Bots and throttling first (2026-12-07): SignIn::screen().
        $refused = SignIn::screen($username, $password, 'main');
        if ($refused !== null) {
            return [$refused, ''];
        }

        $result = $this->userModel->verifyCredentials($username, $password);
        SignIn::counted($result['user'] !== null, $username, $password, 'main');

        if ($result['user'] === null) {
            if ($username !== '' && $password !== '') {
                ActivityLog::record('login_failed', '5_priv_users', null, ['username' => $username, 'door' => 'main', 'ua' => SignIn::userAgent()]);
                SecurityAlert::onFailedLogin($username);
            }
            return [$result['error'], ''];
        }
        if (AccountSecurity::tempPasswordExpired((int) $result['user']['id'], (string) $result['user']['username'])) {
            return [SignIn::TEMP_EXPIRED, ''];
        }

        return [null, SignIn::afterPassword($result['user'], 'main')];
    }

    /** Kept for callers from before SignIn existed. */
    public static function userAgent(): string
    {
        return SignIn::userAgent();
    }

    private function isAuthenticated(): bool
    {
        return isset($_SESSION['user']);
    }

    private function requireAuth(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }
    }

    private function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    private function verifyCsrfToken(string $token): bool
    {
        return $token !== '' && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }

    private function redirect(string $path): void
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        header('Location: ' . $base . $path);
        exit;
    }
}
