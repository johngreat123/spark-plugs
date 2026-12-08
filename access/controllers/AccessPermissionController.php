<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/AccessUser.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/AppSettings.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';
require_once __DIR__ . '/../models/SecurityAlert.php';
require_once __DIR__ . '/../models/AccountSecurity.php';
require_once __DIR__ . '/../models/PasswordPolicy.php';
require_once __DIR__ . '/../models/SessionRegistry.php';
require_once __DIR__ . '/../models/TwoFactor.php';
require_once __DIR__ . '/../models/UserUpload.php';
require_once __DIR__ . '/../models/UserBulkEdit.php';
require_once __DIR__ . '/../models/UserBulkAdd.php';

/**
 * Permissions & Roles tab — developer always has it (the code-level bypass —
 * see access/models/Permission.php), admin has it by default via a seeded
 * 'permissions' row (editable/revocable like any other), customer has none.
 * Assign/revoke tab access per role, change a user's role, and
 * admin-initiated password resets all live here as sub-actions of the one
 * gated tab — every mutating action here additionally refuses to touch a
 * developer-role account unless the actor is one themselves (see e.g.
 * setRole()), since developer must stay both invisible to and untouchable
 * by an ordinary admin.
 */
final class AccessPermissionController
{
    public function list(): void
    {
        AccessGuard::requireTab('permissions');

        $response = [
            'success' => true,
            'roles'   => Role::all(),
            'matrix'  => Permission::matrix(),
            // The main console's own tab/section order, so the matrix lists
            // those rows the way the console shows them rather than A-Z.
            'app_key_order' => Permission::APP_TAB_KEYS,
        ];

        // A specific user's own override rows, only when the Permissions UI
        // has switched its scope to that user — the frontend diffs these
        // against the role matrix above to show inherited vs overridden.
        $userId = (int) ($_GET['user_id'] ?? 0);
        if ($userId > 0) {
            $response['user_overrides'] = Permission::userOverrides($userId);
        }

        $this->json($response);
    }

    public function users(): void
    {
        $current = AccessGuard::requireTab('permissions');

        // Each with whether a new password is owed (reset, new account, or
        // an admin's "require a change") - shown on its row.
        $users = AccessUser::all((string) $current['role'] === 'developer');
        $ids = array_map(static fn (array $u): int => (int) $u['id'], $users);
        $owed = AccountSecurity::mustChangeMany($ids);
        // And whether Reset Password is open for them for a time: seconds left.
        $windows = AccountSecurity::passwordWindows($ids);
        foreach ($users as &$u) {
            $u['must_change'] = !empty($owed[(int) $u['id']]);
            $u['password_window'] = $windows[(int) $u['id']]['left'] ?? 0;
        }
        unset($u);

        $this->json([
            'success' => true,
            'users'   => $users,
            'roles'   => Role::names(),
        ]);
    }

    public function update(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $tabKey = trim((string) ($input['tab_key'] ?? ''));
        $allowed = (bool) ($input['allowed'] ?? false);
        $targetUserId = (int) ($input['user_id'] ?? 0);

        if ($tabKey === '') {
            $this->json(['success' => false, 'message' => 'A tab is required.'], 400);
        }

        // A user-scoped edit writes an override row for one specific account
        // instead of the role's own row — same tab_key, same allowed flag,
        // just aimed at 5_priv_admin_user_permissions via Permission::setUserAllowed().
        if ($targetUserId > 0) {
            $target = AccessUser::find($targetUserId);
            if ($target === null) {
                $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
            }
            if ((string) $target['role'] === 'developer') {
                // The user-scope picker never lists developer accounts, so an
                // override aimed at one was not sent from the screen.
                if ((string) $current['role'] !== 'developer') {
                    SecurityAlert::denied('set a permission override on a developer account', $targetUserId, ['tab_key' => $tabKey]);
                }
                $this->json(['success' => false, 'message' => 'Developer access cannot be restricted — it is a code-level bypass.'], 400);
            }

            Permission::setUserAllowed($targetUserId, $tabKey, $allowed);

            ActivityLog::record('permission_override_update', '5_priv_admin_user_permissions', (string) $targetUserId, [
                'user_id' => $targetUserId, 'tab_key' => $tabKey, 'allowed' => $allowed,
            ]);

            EventBroadcaster::publish(
                'admin_activity',
                'Permission Override Updated',
                "{$current['username']} " . ($allowed ? 'granted' : 'revoked') . " \"{$tabKey}\" for {$target['username']} specifically.",
                ['action' => 'permission_override_update', 'user_id' => $targetUserId, 'tab_key' => $tabKey, 'allowed' => $allowed]
            );

            $this->json(['success' => true, 'message' => "Override updated for {$target['username']}."]);
        }

        $role = trim((string) ($input['role'] ?? ''));

        if ($role === '') {
            $this->json(['success' => false, 'message' => 'Role and tab are required.'], 400);
        }

        if (!Role::exists($role)) {
            $this->json(['success' => false, 'message' => "Unknown role \"{$role}\"."], 400);
        }

        if ($role === 'developer') {
            $this->json(['success' => false, 'message' => 'Developer access cannot be restricted — it is a code-level bypass.'], 400);
        }

        Permission::setAllowed($role, $tabKey, $allowed);

        ActivityLog::record('permission_update', '5_priv_admin_permissions', null, [
            'role' => $role, 'tab_key' => $tabKey, 'allowed' => $allowed,
        ]);

        EventBroadcaster::publish(
            'admin_activity',
            'Permission Updated',
            "{$current['username']} " . ($allowed ? 'granted' : 'revoked') . " \"{$tabKey}\" for role \"{$role}\".",
            ['action' => 'permission_update', 'role' => $role, 'tab_key' => $tabKey, 'allowed' => $allowed]
        );

        $this->json(['success' => true, 'message' => 'Permission updated.']);
    }

    /**
     * The "specific user" popup's Submit: every change to one user's tabs at
     * once. changes: [{tab_key, mode: allow | deny | inherit}] — inherit
     * removes the override, so the user follows the role again. Every key
     * must be one the matrix lists; all are saved, or none.
     */
    public function saveUser(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetUserId = (int) ($input['user_id'] ?? 0);
        $target = $targetUserId > 0 ? AccessUser::find($targetUserId) : null;
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        if ((string) $target['role'] === 'developer') {
            if ((string) $current['role'] !== 'developer') {
                SecurityAlert::denied('set permission overrides on a developer account', $targetUserId, []);
            }
            $this->json(['success' => false, 'message' => 'Developer access cannot be restricted — it is a code-level bypass.'], 400);
        }

        $valid = Permission::validKeyMap();
        $changes = [];
        foreach (is_array($input['changes'] ?? null) ? $input['changes'] : [] as $c) {
            $key = trim((string) ($c['tab_key'] ?? ''));
            $mode = (string) ($c['mode'] ?? '');
            if (!isset($valid[strtolower($key)]) || !in_array($mode, ['allow', 'deny', 'inherit'], true)) {
                $this->json(['success' => false, 'message' => "\"{$key}\" is not a tab that can be set."], 400);
            }
            $changes[strtolower($key)] = ['tab_key' => $valid[strtolower($key)], 'mode' => $mode];
        }
        if ($changes === []) {
            $this->json(['success' => true, 'message' => 'Nothing to save.', 'saved' => 0]);
        }

        Permission::saveUserOverrides($targetUserId, array_values($changes));

        $counts = array_count_values(array_column($changes, 'mode'));
        ActivityLog::record('permission_override_batch', '5_priv_admin_user_permissions', (string) $targetUserId, [
            'user_id' => $targetUserId, 'changes' => array_values($changes),
        ]);
        EventBroadcaster::publish(
            'admin_activity',
            'Permission Overrides Saved',
            "{$current['username']} changed " . count($changes) . " tab" . (count($changes) === 1 ? '' : 's') . " for {$target['username']}"
                . ' (granted ' . ($counts['allow'] ?? 0) . ', revoked ' . ($counts['deny'] ?? 0) . ', back to role ' . ($counts['inherit'] ?? 0) . ').',
            ['action' => 'permission_override_batch', 'user_id' => $targetUserId]
        );

        $this->json(['success' => true, 'message' => "Saved for {$target['username']}.", 'saved' => count($changes)]);
    }

    /** Reverts one (user_id, tab_key) cell back to "inherit from role" — deletes the override row. */
    public function clearUserOverride(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetUserId = (int) ($input['user_id'] ?? 0);
        $tabKey = trim((string) ($input['tab_key'] ?? ''));

        if ($targetUserId <= 0 || $tabKey === '') {
            $this->json(['success' => false, 'message' => 'A user and a tab are required.'], 400);
        }

        $target = AccessUser::find($targetUserId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        Permission::clearUserOverride($targetUserId, $tabKey);

        ActivityLog::record('permission_override_cleared', '5_priv_admin_user_permissions', (string) $targetUserId, [
            'user_id' => $targetUserId, 'tab_key' => $tabKey,
        ]);

        EventBroadcaster::publish(
            'admin_activity',
            'Permission Override Cleared',
            "{$current['username']} reverted \"{$tabKey}\" for {$target['username']} back to their role default.",
            ['action' => 'permission_override_cleared', 'user_id' => $targetUserId, 'tab_key' => $tabKey]
        );

        $this->json(['success' => true, 'message' => "Reverted to role default for {$target['username']}."]);
    }

    public function setRole(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetId = (int) ($input['user_id'] ?? 0);
        $newRole = trim((string) ($input['role'] ?? ''));

        if ($targetId <= 0 || $newRole === '') {
            $this->json(['success' => false, 'message' => 'A user and a role are required.'], 400);
        }

        // Unconditional, first check: an admin can never change their own
        // role through this endpoint — full stop, no same-value exception.
        if ($targetId === (int) $current['id']) {
            SecurityAlert::denied('change their own role to "' . $newRole . '"', $targetId);
            $this->json(['success' => false, 'message' => 'You cannot change your own role. Ask another admin.'], 403);
        }

        if (!Role::exists($newRole)) {
            $this->json(['success' => false, 'message' => "Unknown role \"{$newRole}\"."], 400);
        }

        $target = AccessUser::find($targetId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        // developer accounts are invisible to and untouchable by anyone but
        // another developer — see AccessUser::all()'s own note. A 404 here
        // (rather than a 403) keeps a non-developer actor from being able to
        // tell a developer account apart from one that simply doesn't exist.
        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        // The reverse direction: granting developer access is exactly as
        // sensitive as the account itself, so only an existing developer
        // may hand it out.
        if ($newRole === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('grant developer access to ' . $target['username'], $targetId);
            $this->json(['success' => false, 'message' => 'Only a developer account can grant developer access.'], 403);
        }

        $oldRole = (string) $target['role'];
        AccessUser::updateRole($targetId, $newRole);

        ActivityLog::record('role_change', '5_priv_users', (string) $targetId, ['from' => $oldRole, 'to' => $newRole]);

        // Into or out of a privileged role is a security event; anything else
        // is ordinary admin activity.
        $message = "{$current['username']} changed {$target['username']}'s role from \"{$oldRole}\" to \"{$newRole}\".";
        $payload = ['action' => 'role_change', 'user_id' => $targetId, 'from' => $oldRole, 'to' => $newRole];
        if (self::isPrivileged($oldRole) || self::isPrivileged($newRole)) {
            SecurityAlert::raise('Privileged Role Changed', $message, $payload);
        } else {
            EventBroadcaster::publish('admin_activity', 'Role Changed', $message, $payload);
        }

        $this->json(['success' => true, 'message' => "Role updated to \"{$newRole}\"."]);
    }

    public function setUserStatus(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetId = (int) ($input['user_id'] ?? 0);
        $status = trim((string) ($input['status'] ?? ''));

        if ($targetId <= 0 || !in_array($status, ['active', 'blocked'], true)) {
            $this->json(['success' => false, 'message' => 'A user and a valid status are required.'], 400);
        }

        if ($targetId === (int) $current['id']) {
            $this->json(['success' => false, 'message' => 'You cannot block your own account. Ask another admin.'], 403);
        }

        $target = AccessUser::find($targetId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        AccessUser::setStatus($targetId, $status);

        // The guards refuse a blocked account's sessions anyway; ending them
        // here as well keeps the device list telling the truth.
        if ($status === 'blocked') {
            SessionRegistry::revokeAll($targetId, 'blocked', false);
        }

        ActivityLog::record($status === 'blocked' ? 'user_block' : 'user_unblock', '5_priv_users', (string) $targetId, ['username' => $target['username']]);

        EventBroadcaster::publish(
            'admin_activity',
            $status === 'blocked' ? 'User Blocked' : 'User Unblocked',
            "{$current['username']} " . ($status === 'blocked' ? 'blocked' : 'unblocked') . " {$target['username']}.",
            ['action' => 'user_' . $status, 'user_id' => $targetId]
        );

        $this->json(['success' => true, 'message' => $status === 'blocked' ? "{$target['username']} is now blocked." : "{$target['username']} can sign in again."]);
    }

    public function getSettings(): void
    {
        $current = AccessGuard::requireTab('permissions');

        // Users with password rules of their own (only accounts this admin sees).
        $visible = [];
        foreach (AccessUser::all((string) $current['role'] === 'developer') as $u) {
            $visible[(int) $u['id']] = true;
        }
        $own = [];
        foreach (PasswordPolicy::ownRulesAll() as $id => $rules) {
            if (isset($visible[$id])) {
                $own[(string) $id] = ['rules' => $rules, 'hint' => PasswordPolicy::describe($rules)];
            }
        }

        $this->json([
            'success'             => true,
            'maintenance_mode'    => AppSettings::isMaintenanceMode(),
            'maintenance_message' => AppSettings::maintenanceMessage(),
            // Password Policy (user, 2026-11-18): the rules in force, what
            // users read under the box, and the ranges the admin can set.
            'password_policy'     => PasswordPolicy::rules(),
            'password_hint'       => PasswordPolicy::hint(),
            'password_limits'     => [
                'length_min' => PasswordPolicy::LENGTH_FLOOR, 'length_max' => PasswordPolicy::LENGTH_CEIL,
                'history_max' => PasswordPolicy::HISTORY_CEIL,
            ],
            // user id => { rules, hint }: these users' own rules replace the general ones.
            'password_policy_users' => (object) $own,
        ]);
    }

    /**
     * Password Policy (user, 2026-11-18): the admin sets the rules every new
     * password must meet - length, the character kinds required, the
     * username, common passwords, reuse. Applies to the next password chosen;
     * passwords already set stay as they are (Require a change asks for new ones).
     */
    public function savePasswordPolicy(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        if ((int) ($input['user_id'] ?? 0) > 0) {
            $this->savePasswordPolicyForUser($current, $input);
        }
        $before = PasswordPolicy::rules();
        $rules = PasswordPolicy::save(is_array($input['rules'] ?? null) ? $input['rules'] : []);
        if ($rules === null) {
            $this->json(['success' => false, 'message' => 'The password policy could not be saved. Try again.'], 500);
        }
        if ($rules !== $before) {
            EventBroadcaster::publish(
                'admin_activity',
                'Password Policy Changed',
                "{$current['username']} changed the password policy: " . PasswordPolicy::hint(),
                ['action' => PasswordPolicy::LOG_ACTION]
            );
        }
        $this->json([
            'success' => true,
            'message' => 'Password policy saved. New passwords must now meet it.',
            'password_policy' => $rules,
            'password_hint' => PasswordPolicy::hint(),
        ]);
    }

    /**
     * Password rules for one user (user, 2026-11-18): rules of their own,
     * which replace the general policy for that user only; or, with `clear`,
     * back on the general policy. Their password stays as it is until they
     * next choose one (Require change asks for that).
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $input
     */
    private function savePasswordPolicyForUser(array $current, array $input): void
    {
        $target = AccessUser::find((int) $input['user_id']);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        $id = (int) $target['id'];
        $name = (string) $target['username'];
        $clear = !empty($input['clear']);
        $before = PasswordPolicy::ownRules($id);
        $after = $clear ? null : PasswordPolicy::clean(is_array($input['rules'] ?? null) ? $input['rules'] : []);
        if ($before !== $after && !PasswordPolicy::saveForUser($id, $name, $after)) {
            $this->json(['success' => false, 'message' => "The password rules for {$name} could not be saved. Try again."], 500);
        }
        if ($before !== $after) {
            EventBroadcaster::publish(
                'admin_activity',
                'Password Policy Changed',
                $clear ? "{$current['username']} put {$name} back on the general password policy."
                    : "{$current['username']} set password rules for {$name}: " . PasswordPolicy::describe($after),
                ['action' => PasswordPolicy::USER_ACTION, 'user_id' => $id]
            );
        }
        $this->json([
            'success' => true,
            'message' => $clear ? "{$name} follows the general password policy again."
                : "Password rules saved for {$name}. Their next new password must meet them.",
            'user_id' => $id,
            'own' => $after,
            'password_hint' => PasswordPolicy::hint($id),
        ]);
    }

    /**
     * Require a password change (user, 2026-11-18): of one user (user_id), or
     * of everyone (all) - every account this admin can see, their own aside.
     * The password stays as it is; at their next page or sign-in they must
     * choose a new one, under the Password Policy, before going on (the same
     * gate as after a reset - AccountSecurity). Accounts already owing one are
     * left as they are.
     */
    public function requirePasswordChange(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $isDev = (string) $current['role'] === 'developer';
        $selfId = (int) $current['id'];

        if (!empty($input['all'])) {
            $targets = array_values(array_filter(
                AccessUser::all($isDev),
                static fn (array $u): bool => (int) $u['id'] !== $selfId
            ));
            $scope = 'all';
        } else {
            $targetId = (int) ($input['user_id'] ?? 0);
            if ($targetId <= 0) {
                $this->json(['success' => false, 'message' => 'A user is required.'], 400);
            }
            if ($targetId === $selfId) {
                $this->json(['success' => false, 'message' => 'Change your own password from Account security in the workflow console.'], 400);
            }
            $target = AccessUser::find($targetId);
            if ($target === null) {
                $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
            }
            if ((string) $target['role'] === 'developer' && !$isDev) {
                SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
                $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
            }
            $targets = [$target];
            $scope = 'one';
        }

        $owed = AccountSecurity::mustChangeMany(array_map(static fn (array $u): int => (int) $u['id'], $targets));
        $asked = [];
        $already = 0;
        foreach ($targets as $u) {
            $id = (int) $u['id'];
            if (!empty($owed[$id])) {
                $already++;
                continue;
            }
            ActivityLog::record(AccountSecurity::CHANGE_REQUIRED, '5_priv_users', (string) $id, [
                'username' => $u['username'], 'scope' => $scope, 'by' => $current['username'],
            ]);
            AccountSecurity::forget($id);
            $asked[] = (string) $u['username'];
        }

        if ($asked !== []) {
            SecurityAlert::raise(
                'Password Change Required',
                $scope === 'all'
                    ? "{$current['username']} required a new password of everyone (" . count($asked) . ' account' . (count($asked) === 1 ? '' : 's') . ').'
                    : "{$current['username']} required a new password of {$asked[0]}.",
                ['action' => AccountSecurity::CHANGE_REQUIRED, 'scope' => $scope, 'count' => count($asked)]
            );
        }

        $n = count($asked);
        if ($scope === 'one') {
            $message = $n ? "{$asked[0]} must choose a new password at their next page or sign-in."
                : "{$targets[0]['username']} already has to choose a new password.";
        } else {
            $message = $n . ' account' . ($n === 1 ? '' : 's') . ' must choose a new password at their next page or sign-in'
                . ($already ? '; ' . $already . ' already had to' : '') . '. Yours is not included.';
        }
        $this->json(['success' => true, 'message' => $message, 'required' => $n, 'already' => $already]);
    }

    /**
     * Opens Reset Password for one user for so many minutes (user,
     * 2026-12-03: "won't show again unless admin permits, and add a time
     * period, 30 mins, 40 mins"), or closes it ({close: true}). The user is
     * told by a notification, and their console shows the icon at once. It
     * closes by itself when the time is up or once they have changed it.
     */
    public function passwordWindow(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $targetId = (int) ($input['user_id'] ?? 0);
        $target = $targetId > 0 ? AccessUser::find($targetId) : null;
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', $targetId);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        if ($targetId === (int) $current['id']) {
            $this->json(['success' => false, 'message' => 'Change your own password from your account menu.'], 400);
        }

        require_once __DIR__ . '/../../models/Notification.php';
        require_once __DIR__ . '/../../controllers/NotificationController.php';
        $name = (string) $target['username'];
        $by = (string) $current['username'];

        if (!empty($input['close'])) {
            if (AccountSecurity::passwordWindow($targetId) === null) {
                $this->json(['success' => true, 'message' => "Password changes were not open for {$name}.", 'password_window' => 0]);
            }
            AccountSecurity::closePasswordWindow($targetId, $by);
            $nid = Notification::send((int) $current['id'], $by, $targetId, 'Password change closed',
                'Changing your password is no longer open for your account.', 'system');
            NotificationController::announce($nid, $targetId, $by);
            $this->json(['success' => true, 'message' => "Password changes are closed for {$name}.", 'password_window' => 0]);
        }

        $minutes = (int) ($input['minutes'] ?? 0);
        if ($minutes < AccountSecurity::WINDOW_MIN || $minutes > AccountSecurity::WINDOW_MAX) {
            $this->json(['success' => false, 'message' => 'Choose between ' . AccountSecurity::WINDOW_MIN . ' and ' . AccountSecurity::WINDOW_MAX . ' minutes.'], 400);
        }
        AccountSecurity::openPasswordWindow($targetId, $minutes, $by);
        $left = AccountSecurity::passwordWindow($targetId)['left'] ?? $minutes * 60;
        $nid = Notification::send((int) $current['id'], $by, $targetId, 'You can change your password',
            "{$by} has opened password changes for your account for {$minutes} minutes. Use the lock icon at the top of the console.", 'system');
        NotificationController::announce($nid, $targetId, $by);
        SecurityAlert::raise('Password Change Opened', "{$by} opened password changes for {$name} for {$minutes} minutes.",
            ['action' => AccountSecurity::WINDOW_OPEN, 'user_id' => $targetId]);

        $this->json(['success' => true, 'message' => "{$name} can change their password for the next {$minutes} minutes.", 'password_window' => $left]);
    }

    public function updateSettings(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $enabled = (bool) ($input['maintenance_mode'] ?? false);
        $message = trim((string) ($input['maintenance_message'] ?? ''));

        AppSettings::setMaintenanceMode($enabled, $message);

        ActivityLog::record('maintenance_mode_' . ($enabled ? 'on' : 'off'), null, null, ['message' => $message]);

        EventBroadcaster::publish(
            'admin_activity',
            $enabled ? 'Maintenance Mode Enabled' : 'Maintenance Mode Disabled',
            "{$current['username']} turned maintenance mode " . ($enabled ? 'on' : 'off') . '.',
            ['action' => 'maintenance_mode', 'enabled' => $enabled]
        );

        $this->json(['success' => true, 'message' => $enabled ? 'Maintenance mode enabled.' : 'Maintenance mode disabled.']);
    }

    /** Upload Users: the blank .xlsx. */
    public function usersTemplate(): void
    {
        AccessGuard::requireTab('permissions');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="users_template.xlsx"');
        header('X-Content-Type-Options: nosniff');
        echo UserUpload::templateXlsx();
        exit;
    }

    /** Upload Users: the current admin and the request's input, CSRF checked. */
    private function uploadRequest(): array
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        return [$current, (int) $current['id'], $input];
    }

    /** Upload Users: the files waiting to be added. */
    public function usersDrafts(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $this->json(['success' => true, 'drafts' => UserUpload::drafts((int) $current['id'])]);
    }

    /** Upload Users: one waiting file, its rows checked. */
    public function usersOpen(): void
    {
        $current = AccessGuard::requireTab('permissions');
        try {
            $this->json(['success' => true, 'draft' => UserUpload::view(UserUpload::load((int) $current['id'], (string) ($_GET['id'] ?? '')))]);
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    /** Upload Users: keeps a file as a draft, a new one or in place of `replace`. */
    public function usersUpload(): void
    {
        [, $userId, $input] = $this->uploadRequest();

        $bytes = base64_decode((string) ($input['data'] ?? ''), true);
        if ($bytes === false || $bytes === '') {
            $this->json(['success' => false, 'message' => 'This file could not be read.'], 400);
        }
        if (strlen($bytes) > UserUpload::MAX_BYTES) {
            $this->json(['success' => false, 'message' => 'This file is larger than 2 MB.'], 400);
        }

        $path = tempnam(sys_get_temp_dir(), 'usr');
        try {
            file_put_contents($path, $bytes);
            $draft = UserUpload::keep($userId, $path, (string) ($input['name'] ?? ''), strlen($bytes), (string) ($input['replace'] ?? ''));
        } catch (\RuntimeException $e) {
            @unlink($path);
            $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            @unlink($path);
            error_log('Upload Users: ' . $e->getMessage());
            $this->json(['success' => false, 'message' => 'This file could not be read. Save it as .xlsx and try again.'], 400);
        }
        @unlink($path);
        $this->json(['success' => true, 'draft' => $draft]);
    }

    /** Upload Users: the sheet's rows as they now stand, checked again. */
    public function usersSave(): void
    {
        [, $userId, $input] = $this->uploadRequest();
        try {
            $rows = is_array($input['rows'] ?? null) ? $input['rows'] : [];
            $this->json(['success' => true, 'draft' => UserUpload::change($userId, (string) ($input['id'] ?? ''), $rows)]);
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /** Upload Users: takes a waiting file away. */
    public function usersClear(): void
    {
        [, $userId, $input] = $this->uploadRequest();
        try {
            UserUpload::clear($userId, (string) ($input['id'] ?? ''));
            $this->json(['success' => true]);
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * Upload Users: adds the draft's next batch of ready rows and takes them
     * out of it, so a stopped upload picks up where it was and the rows with a
     * problem stay to be fixed. Each account gets its own random temporary
     * password (UserUpload::tempPassword), sent back once for the sign-in
     * PDFs, and its `user_create` row makes it replace that password at first
     * sign-in (see AccountSecurity).
     */
    public function usersImport(): void
    {
        [$current, $userId, $input] = $this->uploadRequest();
        try {
            $draft = UserUpload::load($userId, (string) ($input['id'] ?? ''));
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
        @set_time_limit(120);

        $names = [];
        $admins = 0;
        $done = [];
        // Each account's own temporary password, returned once for the
        // sign-in PDFs and never stored in plain.
        $credentials = [];
        foreach (UserUpload::check($draft['rows']) as $i => $row) {
            if ($row['problem'] !== null) {
                continue;
            }
            if (count($done) >= UserUpload::BATCH) {
                break;
            }
            try {
                $temp = UserUpload::tempPassword();
                $id = AccessUser::create(
                    $row['fullname'],
                    $row['username'],
                    password_hash($temp, PASSWORD_DEFAULT),
                    $row['role']
                );
                $credentials[] = ['fullname' => $row['fullname'], 'username' => $row['username'], 'role' => $row['role'], 'password' => $temp];
                ActivityLog::record('user_create', '5_priv_users', (string) $id, [
                    'username' => $row['username'], 'role' => $row['role'], 'source' => 'upload',
                ]);
                $done[$i] = true;
                $names[] = $row['username'];
                $admins += self::isPrivileged($row['role']) ? 1 : 0;
            } catch (\Throwable $e) {
                error_log('Upload Users: ' . $e->getMessage());
            }
        }
        if ($names === []) {
            $this->json(['success' => false, 'message' => 'No user could be saved. Check the rows and try again.'], 400);
        }

        $draft['rows'] = array_values(array_diff_key($draft['rows'], $done));
        if ($draft['rows'] === []) {
            UserUpload::clear($userId, (string) $draft['id']);
        } else {
            UserUpload::store($userId, $draft);
        }

        $count = count($names);
        $message = "{$current['username']} uploaded {$count} user" . ($count === 1 ? '' : 's')
            . ($admins > 0 ? ", {$admins} of them admin" : '') . ': ' . implode(', ', $names) . '.';
        $payload = ['action' => 'user_upload', 'count' => $count];
        if ($admins > 0) {
            SecurityAlert::raise('Privileged Accounts Uploaded', $message, $payload);
        } else {
            EventBroadcaster::publish('admin_activity', 'Users Uploaded', $message, $payload);
        }

        header('Cache-Control: no-store');
        $this->json(['success' => true, 'added' => $count, 'credentials' => $credentials, 'rows' => UserUpload::check($draft['rows'])]);
    }

    /**
     * Edit all: checks the rows sent (`dry`), or saves those that pass. A row
     * that fails comes back with its reason and changes nothing. See UserBulkEdit.
     */
    public function usersEdit(): void
    {
        [$current, $rows, $dry] = $this->sheetRequest(UserBulkEdit::MAX_CHECK, UserBulkEdit::MAX_SAVE);
        $checked = UserBulkEdit::check($rows, $current);
        if ($dry) {
            $this->sheetChecked($checked);
        }
        $this->json(['success' => true, 'results' => UserBulkEdit::save($checked, $current)]);
    }

    /** Add users: the same two steps, for new accounts. See UserBulkAdd. */
    public function usersAdd(): void
    {
        [$current, $rows, $dry] = $this->sheetRequest(UserBulkAdd::MAX_CHECK, UserBulkAdd::MAX_SAVE);
        $checked = UserBulkAdd::check($rows, $current);
        if ($dry) {
            $this->sheetChecked($checked);
        }
        $this->json(['success' => true, 'results' => UserBulkAdd::save($checked, $current)]);
    }

    /**
     * The access, session and size checks a sheet's request shares.
     *
     * @return array{0: array<string, mixed>, 1: array<int, mixed>, 2: bool} [$current, $rows, $dry]
     */
    private function sheetRequest(int $maxCheck, int $maxSave): array
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $rows = $input['rows'] ?? null;
        $dry = !empty($input['dry']);
        if (!is_array($rows) || $rows === []) {
            $this->json(['success' => false, 'message' => 'There are no rows to save.'], 400);
        }
        if (count($rows) > ($dry ? $maxCheck : $maxSave)) {
            $this->json(['success' => false, 'message' => 'Too many rows at once.'], 400);
        }
        return [$current, $rows, $dry];
    }

    /** @param list<array<string, mixed>> $checked */
    private function sheetChecked(array $checked): void
    {
        $this->json(['success' => true, 'results' => array_map(
            static fn (array $r): array => ['id' => $r['id'], 'problem' => $r['problem']],
            $checked
        )]);
    }

    public function updateUser(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetId = (int) ($input['user_id'] ?? 0);
        $fullname = trim((string) ($input['fullname'] ?? ''));
        $username = trim((string) ($input['username'] ?? ''));

        if ($targetId <= 0 || $fullname === '' || $username === '') {
            $this->json(['success' => false, 'message' => 'Full name and username are required.'], 400);
        }

        $target = AccessUser::find($targetId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        if (AccessUser::usernameTaken($username, $targetId)) {
            $this->json(['success' => false, 'message' => "Username \"{$username}\" is already taken."], 409);
        }

        AccessUser::updateProfile($targetId, $fullname, $username);

        ActivityLog::record('user_update', '5_priv_users', (string) $targetId, [
            'from_username' => $target['username'], 'to_username' => $username,
            'from_fullname' => $target['fullname'], 'to_fullname' => $fullname,
        ]);

        EventBroadcaster::publish(
            'admin_activity',
            'User Updated',
            "{$current['username']} updated {$target['username']}'s profile.",
            ['action' => 'user_update', 'user_id' => $targetId]
        );

        $this->json(['success' => true, 'message' => 'User updated.']);
    }

    public function resetPassword(): void
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetId = (int) ($input['user_id'] ?? 0);
        if ($targetId <= 0) {
            $this->json(['success' => false, 'message' => 'A user is required.'], 400);
        }

        $target = AccessUser::find($targetId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        $tempPassword = bin2hex(random_bytes(8));
        $hash = password_hash($tempPassword, PASSWORD_DEFAULT);
        AccessUser::updatePassword($targetId, $hash);

        // Whoever was signed in on the old password — the owner, or whoever
        // the reset is meant to lock out — is signed out now.
        SessionRegistry::revokeAll($targetId, 'password_reset', false);

        // Plaintext temp password never logged — only that a reset happened.
        // This row is also what makes the account replace the temporary
        // password at next sign-in, and what signs out every session it
        // currently has — see AccountSecurity.
        ActivityLog::record('password_reset', '5_priv_users', (string) $targetId, ['username' => $target['username']]);

        // An admin who resets a password holds working credentials for that
        // account until its owner signs in again — worth a live alert.
        SecurityAlert::raise(
            'Password Reset By Admin',
            "{$current['username']} reset the password for {$target['username']}. Their sessions were signed out and a new password is required at next sign-in.",
            ['action' => 'password_reset', 'user_id' => $targetId]
        );

        $this->json([
            'success'       => true,
            'message'       => "Password reset for {$target['username']}.",
            'temp_password' => $tempPassword,
        ]);
    }

    /**
     * The user a session or 2FA action is aimed at, after the checks every
     * such action shares: a real account, not the caller's own (that is
     * self-service, in the workflow console), and not a developer account
     * unless the caller is one. Exits with the refusal otherwise.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>} [$current, $target, $input]
     */
    private function sessionActionTarget(bool $write): array
    {
        $current = AccessGuard::requireTab('permissions');
        $input = $write ? $this->readInput() : $_GET;

        if ($write && !AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $targetId = (int) ($input['user_id'] ?? 0);
        if ($targetId <= 0) {
            $this->json(['success' => false, 'message' => 'A user is required.'], 400);
        }
        if ($targetId === (int) $current['id']) {
            $this->json(['success' => false, 'message' => 'Manage your own sessions and 2FA from Account security in the workflow console.'], 400);
        }

        $target = AccessUser::find($targetId);
        if ($target === null) {
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }
        if ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied('act on a developer account (' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] . ')', (int) $target['id']);
            $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
        }

        return [$current, $target, $input];
    }

    /** Where a user is signed in right now — device, address, last activity. */
    public function userSessions(): void
    {
        [, $target] = $this->sessionActionTarget(false);

        $this->json([
            'success'      => true,
            'sessions'     => SessionRegistry::listActive((int) $target['id']),
            'totp_enabled' => TwoFactor::isEnabled((int) $target['id']),
        ]);
    }

    /**
     * Force sign-out: one session (`session_id`), or every session the
     * account has. For a lost laptop, a departing staff member, or a session
     * that should not exist. Blocking also stops future sign-ins; this does not.
     */
    public function revokeSessions(): void
    {
        [$current, $target, $input] = $this->sessionActionTarget(true);
        $targetId = (int) $target['id'];
        $sessionId = (int) ($input['session_id'] ?? 0);

        if ($sessionId > 0) {
            if (!SessionRegistry::revokeOne($targetId, $sessionId, 'admin')) {
                $this->json(['success' => false, 'message' => 'That session has already ended.'], 404);
            }
            ActivityLog::record('sessions_revoked', '5_priv_users', (string) $targetId, [
                'scope' => 'one', 'session_id' => $sessionId, 'by' => 'admin', 'username' => $target['username'],
            ]);
            $what = 'one of their sessions';
            $message = "One of {$target['username']}'s sessions has been signed out.";
        } else {
            AccountSecurity::revokeSessions($targetId, false, 'admin', ['scope' => 'all', 'by' => 'admin', 'username' => $target['username']]);
            $what = 'every session';
            $message = "{$target['username']} has been signed out everywhere.";
        }

        SecurityAlert::raise(
            'Sessions Force-Ended',
            "{$current['username']} signed {$target['username']} out of {$what}.",
            ['action' => 'sessions_revoked', 'user_id' => $targetId]
        );

        $this->json(['success' => true, 'message' => $message]);
    }

    /**
     * The 2FA switch on a user's row in Permissions & Roles.
     *
     * On: the account must use 2FA (`totp_required`). If they have not set it
     * up, they are taken straight to the setup screen on their next page load
     * or sign-in, and cannot skip it; once set up, they cannot switch it off
     * themselves. An admin cannot scan the user's phone for them, so "on"
     * from here is a requirement, not an enrollment.
     *
     * Off: the requirement is cleared and, if they have 2FA set up, it is
     * removed — secret, recovery codes and all — and they are signed out
     * everywhere. This is also the lost-phone path. It stays off until they
     * switch it back on from Account security (unless TWO_FACTOR_REQUIRED_ROLES
     * names their role).
     *
     * Both directions are alerted, and the caller's own account is refused
     * (sessionActionTarget) — self-service lives in Account security, where
     * turning it off needs the password.
     */
    public function setTwoFactor(): void
    {
        [$current, $target, $input] = $this->sessionActionTarget(true);
        $targetId = (int) $target['id'];
        $on = (bool) ($input['enabled'] ?? false);
        $name = (string) $target['username'];

        if ($on) {
            TwoFactor::setRequired($targetId, true);
            $enrolled = TwoFactor::isEnabled($targetId);

            ActivityLog::record('mfa_required_on', '5_priv_users', (string) $targetId, ['username' => $name, 'by' => 'admin']);
            SecurityAlert::raise(
                '2FA Switched On By Admin',
                "{$current['username']} switched two-factor authentication on for {$name}."
                    . ($enrolled ? ' It is already set up and can no longer be switched off by them.' : ' They will set it up at their next page load.'),
                ['action' => 'mfa_required_on', 'user_id' => $targetId]
            );

            $this->json([
                'success' => true,
                'message' => $enrolled
                    ? "Two-factor authentication is on for {$name} and locked on."
                    : "{$name} will be asked to set up two-factor authentication at their next page load.",
            ]);
        }

        $wasEnrolled = TwoFactor::isEnabled($targetId);
        TwoFactor::setRequired($targetId, false);

        if ($wasEnrolled) {
            TwoFactor::disable($targetId);
            SessionRegistry::revokeAll($targetId, 'mfa_reset', false);
        }

        ActivityLog::record('mfa_reset', '5_priv_users', (string) $targetId, [
            'username' => $name, 'by' => 'admin', 'was_enrolled' => $wasEnrolled,
        ]);
        SecurityAlert::raise(
            '2FA Switched Off By Admin',
            "{$current['username']} switched two-factor authentication off for {$name}"
                . ($wasEnrolled ? ' and signed them out.' : '.')
                . (TwoFactor::isRequiredFor((string) $target['role']) ? ' Their role still requires it, so they will set it up again at next sign-in.' : ''),
            ['action' => 'mfa_reset', 'user_id' => $targetId]
        );

        $this->json([
            'success' => true,
            'message' => "Two-factor authentication is off for {$name}" . ($wasEnrolled ? ', and they have been signed out.' : '.'),
        ]);
    }

    private static function isPrivileged(string $role): bool
    {
        return $role === 'admin' || $role === 'developer';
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
        require_once __DIR__ . '/../../core/Debug.php';
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        // With APP_DEBUG=1, any database problem recorded during the request
        // (a missing column, say) rides along as `debug` for the console.
        echo json_encode(Debug::attach($data));
        exit;
    }
}
