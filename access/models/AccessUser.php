<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Debug.php';
require_once __DIR__ . '/PasswordHistory.php';

use Medoo\Medoo;

/**
 * Admin-console user management — listing, role changes, password resets.
 * Deliberately separate from models/User.php, which stays scoped to login.
 *
 * Backed by `5_priv_users` (renamed from `priv_users`). Leading-digit-named,
 * so Medoo's own query builder can't address it (it errors with "Incorrect
 * table name"); every query here goes through raw PDO instead.
 */
final class AccessUser
{
    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * Every account except developer ones. developer is the system's own
     * maintainer/vendor role — unconditionally full access, never shown or
     * editable from the client-facing Users panel this feeds, so an admin
     * (itself now an ordinary, restrictable role — see
     * access/models/Permission.php) can't see it, block it, reset its
     * password, or otherwise touch it from here. The mutating endpoints in
     * AccessPermissionController additionally refuse any action against a
     * developer-role target directly, so this exclusion isn't the only
     * thing standing between an admin and a developer account — see e.g.
     * setRole()/setUserStatus()/resetPassword()/updateUser() there.
     *
     * $includeDevelopers is for a developer viewer: those endpoints already
     * let a developer act on developer accounts, so the list shows them too.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Every account, for the Permissions & Roles list.
     *
     * Only the columns this database actually has are read: a database
     * imported from an older copy may not have the later ones yet (status,
     * the 2FA columns — access/migration.sql adds them), and one missing
     * column used to fail the whole query, so the page showed "Server
     * error." instead of the users. A missing column reads as its default
     * here, and is named in the error log (and in the response's `debug`
     * with APP_DEBUG=1) so it can be added.
     */
    public static function all(bool $includeDevelopers = false): array
    {
        try {
            $pdo = self::pdo();
            // Determine the exact table name present in the database (handles 5_priv_users or fallback priv_users, case-insensitive)
            $table = '5_priv_users';
            $check = $pdo->query("SHOW TABLES LIKE '5_priv_users'")->fetchColumn();
            if ($check === false) {
                $checkAlt = $pdo->query("SHOW TABLES LIKE 'priv_users'")->fetchColumn();
                if ($checkAlt !== false) {
                    $table = 'priv_users';
                }
            }

            $have = array_map('strtolower', $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $has = static fn(string $c): bool => in_array(strtolower($c), $have, true);
            $missing = [];
            $col = static function (string $c, string $default) use ($has, &$missing): string {
                if ($has($c)) {
                    return "`{$c}`";
                }
                $missing[] = $c;
                return "{$default} AS `{$c}`";
            };
            $select = [
                '`id`', '`username`', '`role`',
                $col('fullname', "''"),
                $col('status', "'active'"),
                $col('created_at', 'NULL'),
                $has('totp_enabled_at') ? '(`totp_enabled_at` IS NOT NULL) AS `totp_enabled`' : '0 AS `totp_enabled`',
                $col('totp_required', '0'),
            ];
            if (!$has('totp_enabled_at')) {
                $missing[] = 'totp_enabled_at';
            }
            if ($missing !== []) {
                Debug::record(__METHOD__, new \RuntimeException(
                    "{$table} is missing column(s): " . implode(', ', $missing) . ' — run access/migration.sql on this database to add them.'
                ));
            }
            $stmt = $pdo->prepare(
                'SELECT ' . implode(', ', $select) . " FROM `{$table}`"
                . ($includeDevelopers ? '' : ' WHERE `role` <> :role') . ' ORDER BY `username` ASC'
            );
            $stmt->execute($includeDevelopers ? [] : ['role' => 'developer']);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    public static function find(int $id): ?array
    {
        $stmt = self::pdo()->prepare('SELECT `id`, `fullname`, `username`, `role`, `status` FROM `5_priv_users` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function setStatus(int $id, string $status): bool
    {
        $stmt = self::pdo()->prepare('UPDATE `5_priv_users` SET `status` = :status WHERE `id` = :id');
        $stmt->execute(['status' => $status, 'id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public static function updateRole(int $id, string $role): bool
    {
        $stmt = self::pdo()->prepare('UPDATE `5_priv_users` SET `role` = :role WHERE `id` = :id');
        $stmt->execute(['role' => $role, 'id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * The one place a password is ever replaced, so it is also the one place
     * the outgoing hash is kept for PasswordHistory — every caller (self
     * service, admin reset) gets reuse protection without remembering to.
     */
    public static function updatePassword(int $id, string $newPasswordHash): bool
    {
        $old = self::pdo()->prepare('SELECT `password` FROM `5_priv_users` WHERE `id` = :id');
        $old->execute(['id' => $id]);
        $oldHash = $old->fetchColumn();
        if ($oldHash !== false) {
            PasswordHistory::record($id, (string) $oldHash);
        }

        $stmt = self::pdo()->prepare('UPDATE `5_priv_users` SET `password` = :password WHERE `id` = :id');
        $stmt->execute(['password' => $newPasswordHash, 'id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /** Whether what the account holds is a real password hash of $plain, not $plain itself. */
    public static function passwordIsHashed(int $id, string $plain): bool
    {
        $stmt = self::pdo()->prepare('SELECT `password` FROM `5_priv_users` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);
        $stored = (string) $stmt->fetchColumn();
        return $stored !== $plain && password_get_info($stored)['algoName'] !== 'unknown' && password_verify($plain, $stored);
    }

    public static function usernameTaken(string $username, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM `5_priv_users` WHERE `username` = :username';
        $params = ['username' => $username];
        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :excludeId';
            $params['excludeId'] = $excludeId;
        }
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public static function updateProfile(int $id, string $fullname, string $username): bool
    {
        $stmt = self::pdo()->prepare('UPDATE `5_priv_users` SET `fullname` = :fullname, `username` = :username WHERE `id` = :id');
        $stmt->execute(['fullname' => $fullname, 'username' => $username, 'id' => $id]);
        return $stmt->rowCount() >= 0;
    }

    /** @return int the new user's id */
    public static function create(string $fullname, string $username, string $passwordHash, string $role): int
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO `5_priv_users` (`fullname`, `username`, `password`, `role`) VALUES (:fullname, :username, :password, :role)'
        );
        $stmt->execute([
            'fullname' => $fullname,
            'username' => $username,
            'password' => $passwordHash,
            'role'     => $role,
        ]);

        return (int) $pdo->lastInsertId();
    }
}
