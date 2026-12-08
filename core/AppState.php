<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * The few facts ATL must remember between requests that are not records:
 * the last file check's result, when the schema check or an alert last ran,
 * which build of the console files the server holds. In the database
 * (`5_priv_app_state`), one row per key.
 *
 * Until 2026-12-07 these were small files in storage/cache and the server's
 * temp folder. Nothing is saved in a cache any more (user, 2026-12-07:
 * "nothing should save in cache"); this table replaces those files.
 */
final class AppState
{
    public const TABLE = '5_priv_app_state';

    private static bool $ready = false;

    private static function pdo(): PDO
    {
        $pdo = Database::connection()->pdo;
        if (!self::$ready) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                    `k` VARCHAR(100) NOT NULL PRIMARY KEY,
                    `v` MEDIUMTEXT NOT NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            self::$ready = true;
        }
        return $pdo;
    }

    /** The value under $key, or null when there is none (or the database cannot be read). */
    public static function get(string $key): ?string
    {
        try {
            $stmt = self::pdo()->prepare('SELECT `v` FROM `' . self::TABLE . '` WHERE `k` = :k');
            $stmt->execute(['k' => $key]);
            $v = $stmt->fetchColumn();
            return $v === false ? null : (string) $v;
        } catch (\Throwable $e) {
            error_log('AppState::get - ' . $e->getMessage());
            return null;
        }
    }

    /**
     * True when $key holds exactly $value and was set less than $seconds
     * ago. Used by the table checks (IncompleteVin, Mayt, PlugDetailsTable,
     * PlugMaster) to note "this table is up to date" and look again at most
     * once in $seconds. False when the database cannot be read, so the check
     * simply runs.
     */
    public static function fresh(string $key, string $value, int $seconds): bool
    {
        try {
            $stmt = self::pdo()->prepare(
                'SELECT 1 FROM `' . self::TABLE . '`
                  WHERE `k` = :k AND `v` = :v AND `updated_at` > DATE_SUB(NOW(), INTERVAL ' . max(0, $seconds) . ' SECOND)'
            );
            $stmt->execute(['k' => $key, 'v' => $value]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $e) {
            error_log('AppState::fresh - ' . $e->getMessage());
            return false;
        }
    }

    public static function put(string $key, string $value): void
    {
        try {
            self::pdo()->prepare(
                'INSERT INTO `' . self::TABLE . '` (`k`, `v`, `updated_at`) VALUES (:k, :v, NOW())
                 ON DUPLICATE KEY UPDATE `v` = VALUES(`v`), `updated_at` = NOW()'
            )->execute(['k' => $key, 'v' => $value]);
        } catch (\Throwable $e) {
            error_log('AppState::put - ' . $e->getMessage());
        }
    }

    /**
     * Sets $key to $value; true when it held something else (or nothing)
     * before. One request wins when several set the same new value at once.
     * False when the database cannot be reached.
     */
    public static function change(string $key, string $value): bool
    {
        try {
            $pdo = self::pdo();
            $ins = $pdo->prepare('INSERT IGNORE INTO `' . self::TABLE . '` (`k`, `v`, `updated_at`) VALUES (:k, :v, NOW())');
            $ins->execute(['k' => $key, 'v' => $value]);
            if ($ins->rowCount() === 1) {
                return true;
            }
            $upd = $pdo->prepare('UPDATE `' . self::TABLE . '` SET `v` = :v, `updated_at` = NOW() WHERE `k` = :k AND `v` <> :v2');
            $upd->execute(['k' => $key, 'v' => $value, 'v2' => $value]);
            return $upd->rowCount() === 1;
        } catch (\Throwable $e) {
            error_log('AppState::change - ' . $e->getMessage());
            return false;
        }
    }

    /**
     * True, and the time noted, when $key was last claimed more than $seconds
     * ago or never; false otherwise. One request wins when several ask at
     * once. False when the database cannot be reached.
     */
    public static function claim(string $key, int $seconds): bool
    {
        try {
            $pdo = self::pdo();
            $ins = $pdo->prepare('INSERT IGNORE INTO `' . self::TABLE . '` (`k`, `v`, `updated_at`) VALUES (:k, \'\', NOW())');
            $ins->execute(['k' => $key]);
            if ($ins->rowCount() === 1) {
                return true;
            }
            $upd = $pdo->prepare(
                'UPDATE `' . self::TABLE . '` SET `updated_at` = NOW()
                  WHERE `k` = :k AND `updated_at` <= DATE_SUB(NOW(), INTERVAL ' . max(0, $seconds) . ' SECOND)'
            );
            $upd->execute(['k' => $key]);
            return $upd->rowCount() === 1;
        } catch (\Throwable $e) {
            error_log('AppState::claim - ' . $e->getMessage());
            return false;
        }
    }
}
