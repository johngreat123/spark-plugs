<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../access/models/AccessCsrf.php';
require_once __DIR__ . '/../access/models/AccessUser.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../access/models/AccountSecurity.php';
require_once __DIR__ . '/../access/models/PasswordPolicy.php';
require_once __DIR__ . '/../access/models/PasswordHistory.php';
require_once __DIR__ . '/../access/models/SessionRegistry.php';
require_once __DIR__ . '/../access/models/TwoFactor.php';
require_once __DIR__ . '/../access/models/SecurityAlert.php';
require_once __DIR__ . '/../access/models/UserBulkEdit.php';
require_once __DIR__ . '/../access/models/Permission.php';
require_once __DIR__ . '/../access/models/LoginThrottle.php';
require_once __DIR__ . '/../core/InputPolicy.php';

/**
 * Self-service account actions for the main workflow console — the signed-in
 * user acting on their own account, as opposed to access/controllers/
 * AccessPermissionController's admin-acts-on-someone-else flows (a different
 * door, a different actor).
 *
 * Password, signed-in devices, and two-factor authentication.
 */
final class AccountController
{
    /** How long a generated-but-unconfirmed 2FA secret stays usable. */
    private const SETUP_TTL = 600;

    // ---- password -------------------------------------------------------

    public function changePassword(): void
    {
        // Reachable while a temporary password or a 2FA enrollment is still
        // owed — replacing the password is the first thing owed.
        $user = AppGuard::requireAuth(true, true);
        $input = $this->requireCsrf();

        // Open when a new password is owed, when Reset Password is this
        // user's to keep (Permissions), or while an admin has opened it for
        // a time (user, 2026-12-03) - not otherwise.
        if (!AccountSecurity::mayChangePassword($user)) {
            $this->json(['success' => false, 'message' => 'Changing your password is not open for your account right now. Ask an administrator to open it for you.'], 403);
        }

        $current = (string) ($input['current_password'] ?? '');
        $new = (string) ($input['new_password'] ?? '');

        if ($current === '' || $new === '') {
            $this->json(['success' => false, 'message' => 'Enter your current password and a new one.'], 400);
        }

        $problem = PasswordPolicy::check($new, (string) $user['username'], (int) $user['id']);
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 400);
        }

        $userModel = new User();
        $row = $userModel->findByUsername((string) $user['username']);

        // Checked against the row fetched fresh here, not the session copy —
        // the session never carries a password hash to begin with.
        if (!$this->currentPasswordOk($row, (string) $user['username'], $current)) {
            $this->json(['success' => false, 'message' => 'Current password is incorrect.'], 403);
        }

        if (password_verify($new, $row['password'])) {
            $this->json(['success' => false, 'message' => 'New password must be different from the current one.'], 400);
        }

        // As many previous passwords as the admin's Password Policy says for this user (0 = none).
        $depth = PasswordPolicy::historyDepth((int) $user['id']);
        if ($depth > 0 && PasswordHistory::usedRecently((int) $user['id'], $new, $depth)) {
            $this->json([
                'success' => false,
                'message' => 'You have used that password recently. Choose one you have not used for your last '
                    . ($depth === 1 ? 'password.' : $depth . ' passwords.'),
            ], 400);
        }

        // updatePassword() moves the outgoing hash into PasswordHistory.
        AccessUser::updatePassword((int) $user['id'], password_hash($new, PASSWORD_DEFAULT));

        // Also what clears a pending "must change password" — see AccountSecurity.
        ActivityLog::record('password_change', '5_priv_users', (string) $user['id'], ['door' => 'main']);
        AccountSecurity::forget((int) $user['id']);

        // A new password ends every other session on the account: if the old
        // one was known to someone else, so was their way in. This one stays.
        $ended = SessionRegistry::revokeAll((int) $user['id'], 'password_change', true);

        $this->json([
            'success' => true,
            'message' => 'Your password has been updated.'
                . ($ended > 0 ? ' ' . $ended . ' other session' . ($ended === 1 ? ' was' : 's were') . ' signed out.' : ''),
        ]);
    }

    // ---- profile ------------------------------------------------------------

    /**
     * The signed-in user's own full name and username (user, 2026-11-20: "a
     * user logged in to the dashboard can change profile and change
     * password" - the admin console's account menu). The same rules as Add
     * users and Edit all (UserBulkEdit); a new username is a new sign-in
     * name, so it needs the current password. The session takes the new
     * names at once.
     */
    public function updateProfile(): void
    {
        $user = AppGuard::requireAuth();
        $input = $this->requireCsrf();
        $id = (int) $user['id'];
        $fullname = trim((string) ($input['fullname'] ?? ''));
        $username = trim((string) ($input['username'] ?? ''));

        $row = AccessUser::find($id);
        if ($row === null) {
            $this->json(['success' => false, 'message' => 'Your account could not be found. Sign in again.'], 404);
        }
        $problem = UserBulkEdit::fullnameProblem($fullname)
            ?? ($username === (string) $row['username'] ? null : UserBulkEdit::usernameProblem($username, $id, []));
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 400);
        }
        $renamed = $username !== (string) $row['username'];
        if ($fullname === (string) $row['fullname'] && !$renamed) {
            $this->json(['success' => true, 'changed' => false, 'message' => 'Your profile already reads that way.', 'user' => $row]);
        }
        if ($renamed) {
            $full = (new User())->findByUsername((string) $row['username']);
            $current = (string) ($input['current_password'] ?? '');
            if ($current === '' || !$this->currentPasswordOk($full, (string) $row['username'], $current)) {
                $this->json(['success' => false, 'message' => 'Enter your current password to change your username.', 'need_password' => true], 403);
            }
        }

        AccessUser::updateProfile($id, $fullname, $username);
        $_SESSION['user']['fullname'] = $fullname;
        $_SESSION['user']['username'] = $username;
        ActivityLog::record('profile_update', '5_priv_users', (string) $id, [
            'by' => 'self',
            'from_username' => $row['username'], 'to_username' => $username,
            'from_fullname' => $row['fullname'], 'to_fullname' => $fullname,
        ]);
        $this->json([
            'success' => true, 'changed' => true,
            'message' => $renamed ? 'Profile saved. Sign in with ' . $username . ' from now on.' : 'Profile saved.',
            'user' => AccessUser::find($id),
        ]);
    }

    // ---- signed-in devices ------------------------------------------------

    /** Every live session on the caller's account, the calling one marked. */
    public function sessions(): void
    {
        $user = AppGuard::requireAuth();
        $this->requireSecurity($user);
        $this->json(['success' => true, 'sessions' => SessionRegistry::listActive((int) $user['id'])]);
    }

    /** Ends one of the caller's own sessions — a device they don't recognise, or left signed in. */
    public function revokeSession(): void
    {
        $user = AppGuard::requireAuth();
        $this->requireSecurity($user);
        $input = $this->requireCsrf();

        $id = (int) ($input['session_id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'A session is required.'], 400);
        }
        if ($id === SessionRegistry::currentId()) {
            $this->json(['success' => false, 'message' => 'That is this session. Use Sign out to end it.'], 400);
        }

        if (!SessionRegistry::revokeOne((int) $user['id'], $id, 'self')) {
            $this->json(['success' => false, 'message' => 'That session has already ended.'], 404);
        }

        ActivityLog::record('sessions_revoked', '5_priv_users', (string) $user['id'], ['scope' => 'one', 'session_id' => $id, 'by' => 'self']);

        $this->json(['success' => true, 'message' => 'That device has been signed out.']);
    }

    /** "Sign out everywhere else" — every session on the account but this one. */
    public function revokeOtherSessions(): void
    {
        $user = AppGuard::requireAuth();
        $this->requireSecurity($user);
        $this->requireCsrf();

        $n = AccountSecurity::revokeSessions((int) $user['id'], true, 'self', ['scope' => 'others', 'by' => 'self']);

        $this->json([
            'success' => true,
            'message' => $n > 0
                ? $n . ' other session' . ($n === 1 ? ' was' : 's were') . ' signed out.'
                : 'You have no other active sessions.',
        ]);
    }

    // ---- two-factor authentication --------------------------------------

    public function twoFactorStatus(): void
    {
        $user = AppGuard::requireAuth(false, true);
        $this->requireSecurity($user, true);
        $id = (int) $user['id'];
        $enabled = TwoFactor::isEnabled($id);

        $this->json([
            'success'        => true,
            'enabled'        => $enabled,
            'required'       => TwoFactor::isRequiredForUser($id, (string) $user['role']),
            'recovery_left'  => $enabled ? TwoFactor::recoveryCodesLeft($id) : 0,
            'configured'     => TwoFactor::isConfigured(),
        ]);
    }

    /**
     * Step one of enrollment: a fresh secret, held in this session only until
     * the user proves their app reads it (enable()). Nothing is stored on the
     * account yet, so an abandoned setup leaves nothing behind.
     */
    public function twoFactorSetup(): void
    {
        $user = AppGuard::requireAuth(false, true);
        $this->requireSecurity($user, true);
        $this->requireCsrf();

        if (!TwoFactor::isConfigured()) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is not configured on this server (APP_ENC_KEY). Contact the administrator.'], 503);
        }
        if (TwoFactor::isEnabled((int) $user['id'])) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is already on for your account.'], 409);
        }

        $secret = TwoFactor::newSecret();
        $_SESSION['totp_setup'] = ['secret' => $secret, 'expires' => time() + self::SETUP_TTL];

        $this->json([
            'success' => true,
            'secret'  => $secret,
            'uri'     => TwoFactor::otpauthUri((string) $user['username'], $secret),
            'issuer'  => TwoFactor::ISSUER,
        ]);
    }

    /** Step two: the code the app shows, proving it has the secret. */
    public function twoFactorEnable(): void
    {
        $user = AppGuard::requireAuth(false, true);
        $this->requireSecurity($user, true);
        $input = $this->requireCsrf();
        $id = (int) $user['id'];

        $setup = $_SESSION['totp_setup'] ?? null;
        if (!is_array($setup) || (int) ($setup['expires'] ?? 0) < time()) {
            unset($_SESSION['totp_setup']);
            $this->json(['success' => false, 'message' => 'That setup has expired. Start again to get a new code to scan.'], 410);
        }
        if (TwoFactor::isEnabled($id)) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is already on for your account.'], 409);
        }

        $codes = TwoFactor::enable($id, (string) $setup['secret'], (string) ($input['code'] ?? ''));
        if ($codes === null) {
            $this->json(['success' => false, 'message' => 'That code does not match. Check the time on your phone is set automatically, then try the newest code.'], 400);
        }

        unset($_SESSION['totp_setup']);
        ActivityLog::record('mfa_enabled', '5_priv_users', (string) $id, ['username' => $user['username']]);

        $this->json([
            'success'        => true,
            'message'        => 'Two-factor authentication is on.',
            'recovery_codes' => $codes,
        ]);
    }

    /** A fresh set of recovery codes; the old ones stop working. Needs a current code. */
    public function twoFactorRecoveryCodes(): void
    {
        $user = AppGuard::requireAuth();
        $this->requireSecurity($user);
        $input = $this->requireCsrf();
        $id = (int) $user['id'];

        if (!TwoFactor::isEnabled($id)) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is not on.'], 400);
        }
        if (TwoFactor::verify($id, (string) ($input['code'] ?? '')) === false) {
            $this->json(['success' => false, 'message' => 'That code is not right.'], 403);
        }

        $codes = TwoFactor::regenerateRecoveryCodes($id);
        ActivityLog::record('mfa_recovery_regenerated', '5_priv_users', (string) $id, ['username' => $user['username']]);

        $this->json(['success' => true, 'recovery_codes' => $codes]);
    }

    /**
     * Off — the Account security switch. Needs the account password, so a
     * session left open on someone's desk is not enough to strip the second
     * factor off, but not a code: turning it off is the owner's choice and
     * must work even when the phone is not to hand.
     */
    public function twoFactorDisable(): void
    {
        $user = AppGuard::requireAuth();
        $this->requireSecurity($user);
        $input = $this->requireCsrf();
        $id = (int) $user['id'];

        if (TwoFactor::isRequiredForUser($id, (string) $user['role'])) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is required for your account and cannot be turned off. Ask an administrator.'], 403);
        }
        if (!TwoFactor::isEnabled($id)) {
            $this->json(['success' => false, 'message' => 'Two-factor authentication is already off.'], 400);
        }

        $row = (new User())->findByUsername((string) $user['username']);
        if (!$this->currentPasswordOk($row, (string) $user['username'], (string) ($input['password'] ?? ''))) {
            $this->json(['success' => false, 'message' => 'Password is incorrect.'], 403);
        }

        TwoFactor::disable($id);
        ActivityLog::record('mfa_disabled', '5_priv_users', (string) $id, ['username' => $user['username'], 'by' => 'self']);
        SecurityAlert::raise(
            '2FA Turned Off',
            "{$user['username']} turned off two-factor authentication on their account.",
            ['action' => 'mfa_disabled', 'user_id' => $id]
        );

        $this->json(['success' => true, 'message' => 'Two-factor authentication is off.']);
    }

    // ---- what this account's console shows ---------------------------------

    /**
     * The account tools this user has now (AccountSecurity::features()) -
     * read again by the console when a notification says something changed,
     * e.g. an admin opened password changes for a time.
     */
    public function features(): void
    {
        $user = AppGuard::requireAuth(true, true);
        $this->json(['success' => true, 'features' => AccountSecurity::features($user)]);
    }

    /**
     * A value the browser refused before sending (js/input-policy.js), for
     * the log: field, reason and where - never the value. At most 30 a
     * session, so the log cannot be flooded through it.
     */
    public function inputRejected(): void
    {
        AppGuard::requireAuth(true, true);
        $input = $this->requireCsrf();
        $n = (int) ($_SESSION['input_rejected_n'] ?? 0);
        if ($n < 30) {
            $_SESSION['input_rejected_n'] = $n + 1;
            InputPolicy::log(
                (string) ($input['where'] ?? ''),
                (string) ($input['field'] ?? ''),
                (string) ($input['reason'] ?? ''),
                'browser'
            );
        }
        $this->json(['success' => true]);
    }

    // ---- plumbing --------------------------------------------------------

    /**
     * Account Security (sessions, 2FA) is a permission (app_feature:security,
     * user 2026-12-03). $enrolling: also open while a required 2FA is still
     * to be set up, whatever the permission says - that setup is the way in.
     *
     * @param array<string, mixed> $user
     */
    private function requireSecurity(array $user, bool $enrolling = false): void
    {
        $id = (int) $user['id'];
        if (Permission::can((string) $user['role'], 'app_feature:security', $id)) {
            return;
        }
        if ($enrolling && TwoFactor::isRequiredForUser($id, (string) $user['role']) && !TwoFactor::isEnabled($id)) {
            return;
        }
        $this->json(['success' => false, 'message' => 'Account security is not available for your account. Ask an administrator.'], 403);
    }

    /**
     * The signed-in user's current password, checked through the login
     * throttle (2026-12-07): a stolen session cannot use these forms to guess
     * it - 429 once blocked, a failure counted and answered a second later.
     *
     * @param array<string, mixed>|null $row the user's row, password included
     */
    private function currentPasswordOk(?array $row, string $username, string $password): bool
    {
        $wait = LoginThrottle::before($username, 'password', 'account');
        if ($wait !== null) {
            $this->json(['success' => false, 'message' => $wait, 'throttled' => true], 429);
        }
        $ok = $row !== null && $password !== '' && password_verify($password, (string) $row['password']);
        LoginThrottle::after($ok, $username, 'password', 'account');
        return $ok;
    }

    /** @return array<string, mixed> the request body, CSRF-checked */
    private function requireCsrf(): array
    {
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        return $input;
    }

    /** @return array<string, mixed> */
    private function readInput(): array
    {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $_POST;
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
