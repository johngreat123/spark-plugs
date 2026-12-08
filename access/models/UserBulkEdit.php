<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Debug.php';

/**
 * Edit all: several existing users changed in one go from the Users sheet.
 *
 * Every row answers to the rules of the single-user actions in
 * AccessPermissionController (updateUser, setRole, setUserStatus,
 * resetPassword), so the sheet is not a way around them: developer accounts
 * stay invisible to anyone else, nobody changes their own role, status or
 * password here, and only a developer hands out the developer role.
 *
 * A password typed here is hashed and kept nowhere else: it is not stored in a
 * draft, not logged, and never sent back. Its `password_reset` log row is what
 * makes the account replace it at next sign-in (see AccountSecurity).
 *
 * A row is all or nothing, and one row's problem does not stop the others.
 */
final class UserBulkEdit
{
    /** Rows one save may write: each password costs a bcrypt hash, so the sheet sends batches. */
    public const MAX_SAVE = 40;
    /** Rows one check may read. */
    public const MAX_CHECK = 500;

    private const FULLNAME_MAX = 100;
    private const USERNAME_MAX = 50;
    private const STATUSES = ['active', 'blocked'];
    /** What the sheet shows of a user: the row's `was` holds these as they were opened. */
    private const FIELDS = ['fullname', 'username', 'role', 'status'];

    /**
     * What each row would change, and what is wrong with it. Writes nothing.
     *
     * @param array<int, mixed> $rows
     * @param array<string, mixed> $current the signed-in user
     * @return list<array{id: int, problem: ?string, changes: array<string, string>, password: string, target: ?array<string, mixed>}>
     */
    public static function check(array $rows, array $current): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($rows) as $row) {
            $row = is_array($row) ? $row : [];
            $id = (int) ($row['id'] ?? 0);
            $target = $id > 0 ? AccessUser::find($id) : null;
            $text = static fn (string $k): string => is_string($row[$k] ?? null) ? trim($row[$k]) : '';
            $was = is_array($row['was'] ?? null) ? $row['was'] : [];
            $password = is_string($row['password'] ?? null) ? $row['password'] : '';

            $problem = null;
            $changes = [];
            if ($target === null) {
                $problem = 'This user no longer exists.';
            } elseif ((string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
                // As in the single-user actions: indistinguishable from no such user.
                SecurityAlert::denied('act on a developer account (' . __FUNCTION__ . ')', $id);
                $target = null;
                $problem = 'This user no longer exists.';
            } else {
                foreach (self::FIELDS as $f) {
                    if ($text($f) !== (string) $target[$f]) {
                        $changes[$f] = $text($f);
                    }
                }
                $problem = self::staleProblem($target, $was)
                    ?? self::fieldProblem($target, $changes, $password, $current, $text('username'), $seen);
            }
            if ($target !== null) {
                $seen[mb_strtolower($text('username'))] = true;
            }
            $out[] = ['id' => $id, 'problem' => $problem, 'changes' => $changes, 'password' => $password, 'target' => $target];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<mixed> $was
     */
    private static function staleProblem(array $target, array $was): ?string
    {
        foreach (self::FIELDS as $f) {
            if (!is_string($was[$f] ?? null) || $was[$f] !== (string) $target[$f]) {
                return 'Someone else changed this user while you were editing. Close this sheet and open it again.';
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, string> $changes
     * @param array<string, mixed> $current
     * @param array<string, bool> $seen usernames of the rows before this one, lowercase
     */
    private static function fieldProblem(array $target, array $changes, string $password, array $current, string $username, array $seen): ?string
    {
        $id = (int) $target['id'];
        $self = $id === (int) $current['id'];

        if (isset($changes['fullname'])) {
            $problem = self::fullnameProblem($changes['fullname']);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (isset($changes['username'])) {
            $problem = self::usernameProblem($username, $id, $seen);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (isset($changes['role'])) {
            $role = $changes['role'];
            if ($self) {
                SecurityAlert::denied('change their own role to "' . $role . '"', $id);
                return 'You cannot change your own role. Ask another admin.';
            }
            $problem = self::roleProblem($role, $current, 'grant developer access to ' . $target['username'], $id);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (isset($changes['status'])) {
            if ($self) {
                return 'You cannot block your own account. Ask another admin.';
            }
            if (!in_array($changes['status'], self::STATUSES, true)) {
                return 'Status must be active or blocked.';
            }
        }
        if ($password !== '') {
            if ($self) {
                return 'Change your own password from Account security in the workflow console.';
            }
            return PasswordPolicy::check($password, $username, $id);
        }
        return null;
    }

    public static function fullnameProblem(string $fullname): ?string
    {
        if ($fullname === '') {
            return 'Full name is missing.';
        }
        return mb_strlen($fullname) > self::FULLNAME_MAX ? 'Full name is longer than ' . self::FULLNAME_MAX . ' characters.' : null;
    }

    /**
     * @param int|null $id the user who keeps this name, or null for a new one
     * @param array<string, bool> $seen usernames of the rows before this one, lowercase
     */
    public static function usernameProblem(string $username, ?int $id, array $seen): ?string
    {
        if ($username === '') {
            return 'Username is missing.';
        }
        if (preg_match('/\s/u', $username)) {
            return 'A username cannot have spaces.';
        }
        if (mb_strlen($username) > self::USERNAME_MAX) {
            return 'Username is longer than ' . self::USERNAME_MAX . ' characters.';
        }
        if (isset($seen[mb_strtolower($username)])) {
            return "Another row here has the username \"{$username}\".";
        }
        return AccessUser::usernameTaken($username, $id) ? "Username \"{$username}\" is already taken." : null;
    }

    /**
     * @param array<string, mixed> $current the signed-in user
     * @param string $attempt what the alert says they tried, if it is refused
     */
    public static function roleProblem(string $role, array $current, string $attempt, ?int $id = null): ?string
    {
        if (!Role::exists($role)) {
            return "Unknown role \"{$role}\".";
        }
        if ($role === 'developer' && (string) $current['role'] !== 'developer') {
            SecurityAlert::denied($attempt, $id);
            return 'Only a developer account can grant developer access.';
        }
        return null;
    }

    /**
     * Writes the rows check() passed, each in its own transaction.
     *
     * @param list<array{id: int, problem: ?string, changes: array<string, string>, password: string, target: ?array<string, mixed>}> $checked
     * @param array<string, mixed> $current the signed-in user
     * @return list<array<string, mixed>> per row: id, problem, saved, and the user as it now is
     */
    public static function save(array $checked, array $current): array
    {
        $out = [];
        $done = ['users' => [], 'passwords' => 0, 'roles' => 0, 'blocked' => 0, 'alert' => false];
        foreach ($checked as $row) {
            $id = $row['id'];
            $target = $row['target'];
            $changes = $row['changes'];
            $hasPassword = $row['password'] !== '';
            if ($row['problem'] !== null || $target === null || ($changes === [] && !$hasPassword)) {
                $out[] = ['id' => $id, 'problem' => $row['problem'], 'saved' => false];
                continue;
            }
            try {
                self::write($id, $target, $changes, $row['password']);
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
                $out[] = ['id' => $id, 'problem' => 'This user could not be saved. Nothing in this row was changed.', 'saved' => false];
                continue;
            }
            self::record($id, $target, $changes, $hasPassword, $done);
            $out[] = ['id' => $id, 'problem' => null, 'saved' => true, 'user' => AccessUser::find($id)];
        }
        self::announce($current, $done);
        return $out;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, string> $changes
     */
    private static function write(int $id, array $target, array $changes, string $password): void
    {
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null;
        $pdo = Database::connection()->pdo;
        $pdo->beginTransaction();
        try {
            if (isset($changes['fullname']) || isset($changes['username'])) {
                AccessUser::updateProfile($id, $changes['fullname'] ?? (string) $target['fullname'], $changes['username'] ?? (string) $target['username']);
            }
            if (isset($changes['role'])) {
                AccessUser::updateRole($id, $changes['role']);
            }
            if (isset($changes['status'])) {
                AccessUser::setStatus($id, $changes['status']);
            }
            if ($hash !== null) {
                AccessUser::updatePassword($id, $hash);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The log rows the single-user actions write, and the sessions they end.
     * `password_reset` is also what forces a new password at next sign-in. The
     * password itself is never logged.
     *
     * @param array<string, mixed> $target
     * @param array<string, string> $changes
     * @param array<string, mixed> $done
     */
    private static function record(int $id, array $target, array $changes, bool $hasPassword, array &$done): void
    {
        $key = (string) $id;
        $done['users'][] = $id;
        if (isset($changes['fullname']) || isset($changes['username'])) {
            ActivityLog::record('user_update', '5_priv_users', $key, [
                'from_username' => $target['username'], 'to_username' => $changes['username'] ?? $target['username'],
                'from_fullname' => $target['fullname'], 'to_fullname' => $changes['fullname'] ?? $target['fullname'],
            ]);
        }
        if (isset($changes['role'])) {
            ActivityLog::record('role_change', '5_priv_users', $key, ['from' => $target['role'], 'to' => $changes['role']]);
            $done['roles']++;
            $done['alert'] = $done['alert'] || self::isPrivileged((string) $target['role']) || self::isPrivileged($changes['role']);
        }
        if (isset($changes['status'])) {
            $blocked = $changes['status'] === 'blocked';
            ActivityLog::record($blocked ? 'user_block' : 'user_unblock', '5_priv_users', $key, ['username' => $target['username']]);
            $done['blocked'] += $blocked ? 1 : 0;
        }
        if ($hasPassword) {
            ActivityLog::record('password_reset', '5_priv_users', $key, ['username' => $changes['username'] ?? $target['username']]);
            $done['passwords']++;
            $done['alert'] = true;
        }
        if ($hasPassword || ($changes['status'] ?? '') === 'blocked') {
            SessionRegistry::revokeAll($id, $hasPassword ? 'password_reset' : 'blocked', false);
        }
    }

    /**
     * One notice for the batch; the log above has a row for each change.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $done
     */
    private static function announce(array $current, array $done): void
    {
        $count = count($done['users']);
        if ($count === 0) {
            return;
        }
        $message = "{$current['username']} edited {$count} user" . ($count === 1 ? '' : 's') . ' with Edit all'
            . ($done['passwords'] ? ", setting {$done['passwords']} password" . ($done['passwords'] === 1 ? '' : 's') : '')
            . ($done['roles'] ? ", changing {$done['roles']} role" . ($done['roles'] === 1 ? '' : 's') : '')
            . ($done['blocked'] ? ", blocking {$done['blocked']}" : '') . '.';
        $payload = ['action' => 'users_edit', 'user_ids' => $done['users']];
        if ($done['alert']) {
            SecurityAlert::raise('Users Edited By Admin', $message, $payload);
        } else {
            EventBroadcaster::publish('admin_activity', 'Users Edited', $message, $payload);
        }
    }

    private static function isPrivileged(string $role): bool
    {
        return $role === 'admin' || $role === 'developer';
    }
}
