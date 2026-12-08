<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';

use Medoo\Medoo;

/**
 * The `5_priv_roles` table (renamed from `priv_roles`) — the source of truth
 * for valid user roles. Leading-digit-named, so Medoo's own query builder
 * can't address it (it errors with "Incorrect table name"); every query here
 * goes through raw PDO instead.
 */
final class Role
{
    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    public static function exists(string $name): bool
    {
        if ($name === '') {
            return false;
        }

        $stmt = self::pdo()->prepare('SELECT COUNT(*) FROM `5_priv_roles` WHERE `name` = :name');
        $stmt->execute(['name' => $name]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $stmt = self::pdo()->query('SELECT `id`, `name`, `description` FROM `5_priv_roles` ORDER BY `name` ASC');
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return array<int, string> */
    /**
     * The role names. Without a 5_priv_roles table (an older database — see
     * access/migration.sql) the roles the accounts hold stand in, so the
     * Permissions & Roles page still loads; the cause goes to the error log.
     */
    public static function names(): array
    {
        try {
            return array_map(static fn(array $r): string => (string) $r['name'], self::all());
        } catch (\Throwable $e) {
            require_once __DIR__ . '/../../core/Debug.php';
            Debug::record(__METHOD__ . ' (5_priv_roles unreadable — run access/migration.sql)', $e);
            $stmt = self::pdo()->query('SELECT DISTINCT `role` FROM `5_priv_users` ORDER BY `role` ASC');
            return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        }
    }
}
