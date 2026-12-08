<?php

declare(strict_types=1);

require_once __DIR__ . '/../access/models/Permission.php';
require_once __DIR__ . '/../access/models/AccessUser.php';
require_once __DIR__ . '/../access/models/AccountSecurity.php';
require_once __DIR__ . '/../access/models/AccessCsrf.php';

/**
 * The main workflow console's own version of access/models/AccessGuard.php —
 * same shape, same JSON-401/403-never-a-silent-grant contract, for the
 * VIN/Trim controllers instead of the admin console's.
 *
 * Closes a gap that sat undocumented-to-the-operator but flagged in the
 * developer guide's own "Open items" for a long time: none of
 * VinLookupController's or TrimController's methods checked for a session at
 * all, so every one of them — including save/update/delete/duplicate — was
 * reachable by an anonymous request with nothing more than the URL and a
 * JSON body.
 */
final class AppGuard
{
    /** @var array{id: int, result: array<string, mixed>}|null this request's account check */
    private static ?array $checked = null;

    /** Set by index.php for the data APIs — see releaseSessionAfterAuth(). */
    private static bool $releaseSession = false;

    /**
     * PHP holds a lock on the session file for the whole of a request, so
     * one browser's requests run one at a time: a tab that asks for six
     * lists at once waited for each in turn. The data APIs (VIN, trim,
     * prefixes, catego, activity) write nothing to the session after the
     * account check, so for them the lock is let go as soon as that check
     * has passed and the rest runs side by side. Sign-in, sign-out, the
     * account endpoints and the admin console keep the lock as before.
     */
    public static function releaseSessionAfterAuth(): void
    {
        self::$releaseSession = true;
    }

    /** Set by index.php for the data APIs — see requireCsrfHeader(). */
    private static bool $csrfOnWrite = false;

    /**
     * The data APIs (save, update, delete, import...) read form-encoded
     * $_POST as well as JSON, so without a token a page on any same-site
     * origin — another app under this localhost, a sibling subdomain, which
     * SameSite=Lax lets through — could post a form at /api/vin/delete with
     * the operator's cookie attached. Every write must now carry the
     * session's CSRF token in an X-CSRF-Token header: a plain form cannot
     * set a header, and a cross-origin script cannot send one without a
     * CORS preflight this app never answers. The console adds the header to
     * every write it sends (see csrfFetch in workflow-console.js).
     */
    public static function requireCsrfOnWrite(): void
    {
        self::$csrfOnWrite = true;
    }

    /**
     * Re-checks the account on every call, not only on a full page load —
     * the workflow console is a single page that rarely reloads, so a block,
     * a forced sign-out or an admin-issued temporary password has to take
     * effect on the next API call, not the next refresh.
     *
     * The two flags are for the few endpoints a session that still owes
     * something may reach: replacing a temporary password
     * ($allowPendingPasswordChange), and setting up a required 2FA
     * ($allowPendingEnrollment). Password first: enrollment endpoints stay
     * shut until an admin-chosen password has been replaced.
     *
     * @return array<string, mixed> the session user row
     */
    public static function requireAuth(bool $allowPendingPasswordChange = false, bool $allowPendingEnrollment = false): array
    {
        if (!isset($_SESSION['user'])) {
            self::deny(401, 'Not signed in.');
        }

        $userId = (int) ($_SESSION['user']['id'] ?? 0);

        // The account and session checks run once per request. A controller
        // that authenticates in its constructor and again in a section check
        // used to repeat both lookups; the second call now reuses the answer
        // (only the flag checks below depend on the caller).
        $account = self::checkAccount($userId);
        if ($account['state'] === 'blocked') {
            $_SESSION = [];
            self::deny(401, 'Your session is no longer valid. Please sign in again.');
        }
        if ($account['state'] === 'revoked') {
            $_SESSION = [];
            self::deny(401, 'You were signed out of this session. Please sign in again.');
        }
        $security = $account['security'];
        if ($security['must_change_password'] && !$allowPendingPasswordChange) {
            self::deny(403, 'Set a new password before continuing.', ['mustChangePassword' => true]);
        }
        if ($security['must_enroll_totp'] && !$allowPendingEnrollment) {
            self::deny(403, 'Set up two-factor authentication before continuing.', ['mustEnrollTotp' => true]);
        }

        if (self::$csrfOnWrite && !in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD', 'OPTIONS'], true)) {
            if (!AccessCsrf::verify((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                self::deny(403, 'Your session expired. Please refresh the page and try again.');
            }
        }

        // $_SESSION stays readable after this; only writes stop being saved.
        if (self::$releaseSession && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $_SESSION['user'];
    }

    /**
     * The one account-and-session check, shared by every API call (above)
     * and every dashboard page load (AuthController::dashboard), which only
     * differ in how they refuse: JSON here, a redirect there. Refreshes the
     * session's role from the database.
     *
     * state: 'ok', 'blocked' (account gone or blocked) or 'revoked'
     * (this session was ended elsewhere). security: AccountSecurity's flags.
     *
     * @return array{state: string, security: array<string, bool>}
     */
    public static function checkAccount(int $userId): array
    {
        if (self::$checked !== null && self::$checked['id'] === $userId) {
            return self::$checked['result'];
        }

        $fresh = AccessUser::find($userId);
        if ($fresh === null || ($fresh['status'] ?? 'active') === 'blocked') {
            $result = ['state' => 'blocked', 'security' => []];
        } else {
            $_SESSION['user']['role'] = $fresh['role'];
            $security = AccountSecurity::checkSession($userId, (string) $fresh['role']);
            $result = ['state' => $security['revoked'] ? 'revoked' : 'ok', 'security' => $security];
        }

        self::$checked = ['id' => $userId, 'result' => $result];
        return $result;
    }

    /** @return array<string, mixed> the session user row */
    public static function requireSection(string $tabKey): array
    {
        $user = self::requireAuth();
        $role = (string) ($user['role'] ?? '');
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        if (!Permission::can($role, $tabKey, $userId)) {
            self::deny(403, 'You do not have access to this section.');
        }

        return $user;
    }

    /**
     * Any one of several sections will do.
     *
     * For a field that two different screens both legitimately own. The three
     * years on `3v_supplementary` are the case: Trim refuses to price a record
     * that has none and sends the operator to Supplementary to give it some, so
     * the write is reached from both sides. Requiring the trim section alone
     * would lock a supplementary-only user out of editing their own record;
     * requiring the supplementary section alone would mean the shortcut Trim
     * offers is not available to the people who most need it.
     *
     * @param array<int, string> $tabKeys
     * @return array<string, mixed> the session user row
     */
    public static function requireAnySection(array $tabKeys): array
    {
        $user = self::requireAuth();
        $role = (string) ($user['role'] ?? '');
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        foreach ($tabKeys as $tabKey) {
            if (Permission::can($role, $tabKey, $userId)) {
                return $user;
            }
        }

        self::deny(403, 'You do not have access to this section.');
    }

    /**
     * The main console's tabs, as the admin console's Permissions & Roles
     * switches them: each module's own, app_tab:<module>:<tab> (the keys
     * Permission::APP_TAB_KEYS lists, named in Permission::APP_MODULES, and
     * handed to the console by dashboard.php). Report only reads, so no
     * write needs it. The console hides a tab the role does not have; this
     * refuses its writes as well, so a hidden tab cannot be reached by
     * calling its endpoint.
     *
     * Every tab of a module that writes — a Report-only role can write
     * nothing there.
     */
    public const WRITE_TABS = [
        'supplementary' => ['supplementary:create', 'supplementary:edit', 'supplementary:duplicate'],
        'plugmaster'    => ['plugmaster:create', 'plugmaster:edit', 'plugmaster:duplicate'],
        'prefix'        => ['prefix:create', 'prefix:edit', 'prefix:duplicate'],
        'mayt'          => ['mayt:create', 'mayt:edit', 'mayt:duplicate'],
        'trim'          => ['trim:create', 'trim:rows', 'trim:edit', 'trim:msrp'],
        // Report changes the ticks (user, 2026-11-17), so both tabs write.
        'incomplete'    => ['incomplete:input', 'incomplete:report'],
        // plugdetails and Apref (2026-11-20): Create adds rows, Edit changes them.
        'famline'       => ['famline:create', 'famline:edit', 'famline:duplicate'],
        'apref'         => ['apref:create', 'apref:edit'],
    ];

    /**
     * Any one of these tabs will do — for an endpoint more than one tab uses
     * (Create's later steps and Edit both update a record, say).
     *
     * @param array<int, string> $tabs '<module>:<tab>' ('supplementary:edit', 'trim:msrp', ...)
     * @return array<string, mixed> the session user row
     */
    public static function requireAnyTab(array $tabs): array
    {
        $user = self::requireAuth();
        $role = (string) ($user['role'] ?? '');
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        foreach ($tabs as $tab) {
            if (Permission::can($role, 'app_tab:' . $tab, $userId)) {
                return $user;
            }
        }

        $names = array_map(static function (string $t): string {
            [$module, $id] = array_pad(explode(':', $t, 2), 2, '');
            $named = Permission::APP_MODULES[$module] ?? null;
            return $named !== null ? $named[0] . ' → ' . ($named[1][$id][0] ?? $id) : $t;
        }, $tabs);
        self::deny(403, 'Your access does not include ' . implode(' or ', $names) . ' — ask an administrator to allow it.');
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
