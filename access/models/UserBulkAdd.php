<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Debug.php';
require_once __DIR__ . '/UserBulkEdit.php';

/**
 * Add users: new accounts from the sheet behind the Add User button.
 *
 * A password here is the one PasswordPolicy allows, because it guards a live
 * account until its owner replaces it. It is hashed before it is stored, and
 * the stored value is read back and proved to be a working hash of it before
 * the account is kept. It is logged nowhere and never sent back. The account's
 * `user_create` log row makes it choose its own at first sign-in (see
 * AccountSecurity), since the admin who typed one should not go on knowing it.
 *
 * Each row is all or nothing, and one row's problem does not stop the others.
 */
final class UserBulkAdd
{
    /** Rows one save may write: each password costs a bcrypt hash, so the sheet sends batches. */
    public const MAX_SAVE = 40;
    /** Rows one check may read. */
    public const MAX_CHECK = 500;

    /**
     * What is wrong with each row. Writes nothing. `id` is the sheet's own
     * number for the row, handed back so it can find it.
     *
     * @param array<int, mixed> $rows
     * @param array<string, mixed> $current the signed-in user
     * @return list<array{id: int, problem: ?string, fullname: string, username: string, role: string, password: string}>
     */
    public static function check(array $rows, array $current): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($rows) as $row) {
            $row = is_array($row) ? $row : [];
            $text = static fn (string $k): string => is_string($row[$k] ?? null) ? trim($row[$k]) : '';
            $username = $text('username');
            $role = strtolower($text('role'));
            $password = is_string($row['password'] ?? null) ? $row['password'] : '';

            $problem = UserBulkEdit::fullnameProblem($text('fullname'))
                ?? UserBulkEdit::usernameProblem($username, null, $seen)
                ?? ($role === '' ? 'Role is missing.' : UserBulkEdit::roleProblem($role, $current, 'give the account ' . $username))
                ?? ($password === '' ? 'Password is missing.' : PasswordPolicy::check($password, $username));

            $seen[mb_strtolower($username)] = true;
            $out[] = ['id' => (int) ($row['id'] ?? 0), 'problem' => $problem, 'fullname' => $text('fullname'),
                'username' => $username, 'role' => $role, 'password' => $password];
        }
        return $out;
    }

    /**
     * Creates the rows check() passed, each in its own transaction.
     *
     * @param list<array{id: int, problem: ?string, fullname: string, username: string, role: string, password: string}> $checked
     * @param array<string, mixed> $current the signed-in user
     * @return list<array<string, mixed>> per row: id, problem, saved, hashed, and the user as stored
     */
    public static function save(array $checked, array $current): array
    {
        $out = [];
        $names = [];
        $privileged = false;
        foreach ($checked as $row) {
            if ($row['problem'] !== null) {
                $out[] = ['id' => $row['id'], 'problem' => $row['problem'], 'saved' => false];
                continue;
            }
            try {
                $newId = self::create($row);
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
                $out[] = ['id' => $row['id'], 'problem' => 'This user could not be added. Nothing was saved for this row.', 'saved' => false];
                continue;
            }
            ActivityLog::record('user_create', '5_priv_users', (string) $newId, ['username' => $row['username'], 'role' => $row['role']]);
            $names[] = "{$row['username']} ({$row['role']})";
            $privileged = $privileged || $row['role'] === 'admin' || $row['role'] === 'developer';
            $out[] = ['id' => $row['id'], 'problem' => null, 'saved' => true, 'hashed' => true, 'user' => AccessUser::find($newId)];
        }
        self::announce($current, $names, $privileged);
        return $out;
    }

    /**
     * @param array{fullname: string, username: string, role: string, password: string} $row
     * @return int the new user's id
     */
    private static function create(array $row): int
    {
        $hash = password_hash($row['password'], PASSWORD_DEFAULT);
        $pdo = Database::connection()->pdo;
        $pdo->beginTransaction();
        try {
            $id = AccessUser::create($row['fullname'], $row['username'], $hash, $row['role']);
            // Nothing is kept unless what reached the table is a real hash of it.
            if (!AccessUser::passwordIsHashed($id, $row['password'])) {
                throw new \RuntimeException('The stored password is not a hash of the one typed.');
            }
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * One notice for the batch; the log has a row for each account.
     *
     * @param array<string, mixed> $current
     * @param list<string> $names
     */
    private static function announce(array $current, array $names, bool $privileged): void
    {
        if ($names === []) {
            return;
        }
        $message = "{$current['username']} added " . implode(', ', $names) . '.';
        $payload = ['action' => 'user_create', 'count' => count($names)];
        if ($privileged) {
            SecurityAlert::raise('Privileged Account Created', $message, $payload);
        } else {
            EventBroadcaster::publish('admin_activity', 'User Created', $message, $payload);
        }
    }
}
