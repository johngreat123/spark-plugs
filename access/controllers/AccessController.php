<?php

declare(strict_types=1);

require_once __DIR__ . '/../../models/User.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../models/TableRegistry.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/AccessUser.php';
require_once __DIR__ . '/../models/SchemaHealthCheck.php';
require_once __DIR__ . '/../models/AccountSecurity.php';
require_once __DIR__ . '/../models/SecurityAlert.php';
require_once __DIR__ . '/../models/PasswordPolicy.php';
require_once __DIR__ . '/../models/SessionRegistry.php';
require_once __DIR__ . '/../models/SignIn.php';
require_once __DIR__ . '/../../controllers/AuthController.php';

/**
 * The admin console's own door: /access/login and /access. Genuinely
 * distinct page and route from the regular /login and /dashboard, but both
 * doors call the exact same User::verifyCredentials() — one verification
 * path, two doors.
 */
final class AccessController
{
    private User $userModel;

    public function __construct()
    {
        $this->userModel = new User();
    }

    public function showLogin(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/access/console');
        }

        $error = AuthController::noticeFromQuery();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            [$error, $next] = $this->attemptLogin();

            if ($error === null) {
                // SignIn decides: /login/verify for a second factor, the
                // workflow console for anything the account still owes (a
                // new password, a 2FA enrollment), otherwise the console.
                AuthController::showSignedIn($next);
            }
        }

        $csrfToken = AccessCsrf::token();

        require __DIR__ . '/../views/login.php';
    }

    public function dashboard(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/access/login');
        }

        $fresh = AccessUser::find((int) $_SESSION['user']['id']);
        if ($fresh === null || ($fresh['status'] ?? 'active') === 'blocked') {
            $this->destroySession();
            $this->redirect('/access/login?blocked=1');
        }
        $_SESSION['user']['role'] = $fresh['role'];

        $security = AccountSecurity::checkSession((int) $_SESSION['user']['id'], (string) $fresh['role']);
        if ($security['revoked']) {
            $this->destroySession();
            $this->redirect('/access/login?signedout=1');
        }
        // Settled in the workflow console, where those dialogs live.
        if ($security['must_change_password'] || $security['must_enroll_totp']) {
            $this->redirect('/dashboard');
        }

        $user = $_SESSION['user'];
        // The session's settings come from /access/config.js, which the page
        // loads (consoleConfigScript()); the token is made here so it exists
        // before that request.
        AccessCsrf::token();

        require __DIR__ . '/../views/console.php';
    }

    /**
     * /access/config.js — the admin console's settings for this session
     * (access/views/config.js.php), loaded by access/views/console.php with
     * <script src> rather than written into the page (user, 2026-11-26).
     * The same checks as dashboard().
     */
    public function consoleConfigScript(): void
    {
        require_once __DIR__ . '/../../core/PageScript.php';
        PageScript::begin();
        if (!$this->isAuthenticated()) {
            PageScript::redirect('/access/login');
        }
        $fresh = AccessUser::find((int) $_SESSION['user']['id']);
        if ($fresh === null || ($fresh['status'] ?? 'active') === 'blocked') {
            $this->destroySession();
            PageScript::redirect('/access/login?blocked=1');
        }
        $_SESSION['user']['role'] = $fresh['role'];
        $security = AccountSecurity::checkSession((int) $_SESSION['user']['id'], (string) $fresh['role']);
        if ($security['revoked']) {
            $this->destroySession();
            PageScript::redirect('/access/login?signedout=1');
        }
        if ($security['must_change_password'] || $security['must_enroll_totp']) {
            PageScript::redirect('/dashboard');
        }

        $user = $_SESSION['user'];
        $csrfToken = AccessCsrf::token();
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';

        require __DIR__ . '/../views/config.js.php';
        exit;
    }

    public function logout(): void
    {
        SessionRegistry::endCurrent('logout');
        $this->destroySession();
        $this->redirect('/access/login');
    }

    /**
     * /api/access/boot — the tab list is filtered through Permission BEFORE
     * serialization, so a tab the role can't see is never present in the
     * response body. This is the actual mechanism, not client-side hiding.
     */
    public function boot(): void
    {
        $user = AccessGuard::requireApiAuth();
        $role = (string) ($user['role'] ?? '');
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        self::maybeRunSchemaHealthCheck();

        // Backup (2026-12-09) is not a menu item of its own any more: its
        // pages are sub-tabs of the Interface Manager (below).
        $staticTabs = ['activity_log', 'permissions'];
        $candidates = Permission::adminTabCandidates();
        $permitted = Permission::permittedTabs($role, $candidates, $userId);
        $permittedSet = array_flip($permitted);

        $tabs = [];
        foreach ($staticTabs as $key) {
            if (isset($permittedSet[$key])) {
                $tabs[] = ['key' => $key, 'label' => self::labelFor($key), 'kind' => 'static'];
            }
        }
        // Notifications: shown to whoever may send them (the "Send
        // notifications" switch in Permissions & Roles) - no row of its own.
        if (AccessNotificationController::allowed($user)) {
            $tabs[] = ['key' => AccessNotificationController::TAB, 'label' => 'Notifications', 'kind' => 'static'];
        }
        // Security (2026-12-07): app_feature:security_monitor.
        if (AccessSecurityController::allowed($user)) {
            $tabs[] = ['key' => AccessSecurityController::TAB, 'label' => 'Security', 'kind' => 'static'];
        }
        // Interface Manager (2026-12-09): app_feature:interface_manager.
        // Its sub-tabs: Interfaces (app_feature:interface_manager), and Backup
        // Manager, Scheduler Manager and Monitoring (the `backup` permission).
        $sections = [];
        if (AccessInterfaceController::allowed($user)) {
            $sections[] = 'interfaces';
        }
        if (isset($permittedSet['backup'])) {
            array_push($sections, 'backup', 'scheduler', 'monitor');
        }
        if ($sections !== []) {
            $tabs[] = ['key' => AccessInterfaceController::TAB, 'label' => 'Interface Manager', 'kind' => 'static', 'sections' => $sections];
        }
        foreach (TableRegistry::listTables() as $t) {
            $key = 'db_table:' . $t['name'];
            if (isset($permittedSet[$key])) {
                $tabs[] = [
                    'key'   => $key,
                    'label' => self::tableDisplayName($t['name']),
                    'kind'  => 'table',
                    'meta'  => $t,
                ];
            }
        }

        $this->json([
            'success' => true,
            'user'    => [
                'fullname' => $user['fullname'] ?? '',
                'username' => $user['username'] ?? '',
                'role'     => $role,
            ],
            'csrf_token' => AccessCsrf::token(),
            'tabs'       => $tabs,
        ]);
    }

    private static function labelFor(string $key): string
    {
        return match ($key) {
            'activity_log' => 'Activity Log',
            'permissions'  => 'Permissions & Roles',
            'backup'       => 'Backup',
            default        => $key,
        };
    }

    /**
     * Cosmetic only — the actual table (and its tab_key) is whatever
     * `lower_case_table_names=1` forced it to on this server (see
     * TableRegistry's class doc-comment); the real SQL/API calls always use
     * that lowercase name. This just restores the mixed-case spelling the
     * table was renamed to, for display in the admin dashboard only.
     */
    /**
     * Runs SchemaHealthCheck at most once an hour, triggered by any admin
     * loading the dashboard — no cron needed, which matters since this app
     * is meant to run on shared hosting where a cron job isn't always
     * available. The throttle is a row in 5_priv_app_state (AppState).
     */
    private static function maybeRunSchemaHealthCheck(): void
    {
        // When it last ran is kept in the database (AppState), not in a file
        // in storage/cache (2026-12-07).
        require_once __DIR__ . '/../../core/AppState.php';
        if (!AppState::claim('schema_health_last_run', 3600)) {
            return;
        }

        SchemaHealthCheck::runAndLog();
    }

    private static function tableDisplayName(string $name): string
    {
        static $map = [
            // 1v_enginelayouts is lowercase on the live database (user, 2026-12-07).
            '3v_vehiclemodels'   => '3V_vehiclemodels',
            '1v_vehiclefueltypes' => '1V_vehiclefueltypes',
            'oems'               => 'OEMS',
        ];
        return $map[strtolower($name)] ?? $name;
    }

    /** @return array{0: string|null, 1: string} error, and where to go on success */
    private function attemptLogin(): array
    {
        $submittedToken = (string) ($_POST['csrf_token'] ?? '');

        if (!AccessCsrf::verify($submittedToken)) {
            return ['Your session expired. Please try again.', ''];
        }

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        $refused = SignIn::screen($username, $password, 'access');
        if ($refused !== null) {
            return [$refused, ''];
        }

        $result = $this->userModel->verifyCredentials($username, $password);
        SignIn::counted($result['user'] !== null, $username, $password, 'access');

        if ($result['user'] !== null && AccountSecurity::tempPasswordExpired((int) $result['user']['id'], (string) $result['user']['username'])) {
            return [SignIn::TEMP_EXPIRED, ''];
        }

        if ($result['user'] === null) {
            if ($username !== '' && $password !== '') {
                ActivityLog::record('login_failed', '5_priv_users', null, ['username' => $username, 'door' => 'access', 'ua' => AuthController::userAgent()]);
                SecurityAlert::onFailedLogin($username);
            }
            return [$result['error'], ''];
        }

        // Same path the main door takes — see SignIn.
        return [null, SignIn::afterPassword($result['user'], 'access')];
    }

    private function isAuthenticated(): bool
    {
        return isset($_SESSION['user']);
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

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }

    private function redirect(string $path): void
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        header('Location: ' . $base . $path);
        exit;
    }
}
