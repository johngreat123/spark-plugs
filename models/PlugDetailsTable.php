<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/SchemaCache.php';
require_once __DIR__ . '/../core/AppState.php';

/**
 * `plugdetails`, the plug lines by VIN, VFAM and OEM number - `Famline` until
 * 2026-11-24 (user: "Rename the Famline table to plugdetails"). Not
 * `5_plugdetails`, the older plug details by OEM number.
 *
 * A server still holding the table as Famline (either spelling) has it renamed
 * here, its rows, ids and indexes kept, and the permission rows of its
 * admin-console tab follow it. Until then it is read under its former name
 * (TablePdo::FORMER_NAMES). Checked once an hour.
 */
final class PlugDetailsTable
{
    public const NAME = 'plugdetails';
    /** Former names, lower case; the second held the table while an earlier rename ran. */
    private const FORMER = ['famline', 'atl_famline_renaming'];
    private const CACHE_KEY = 'plugdetails-table';

    private static bool $checked = false;

    public static function ensure(\PDO $pdo): void
    {
        // RENAME TABLE commits: never from inside someone's transaction.
        if (self::$checked || $pdo->inTransaction()) {
            return;
        }
        self::$checked = true;
        $signature = self::NAME . '-1';
        if (AppState::fresh('table_check:' . self::CACHE_KEY, $signature, 3600)) {
            return;
        }
        try {
            // First: the console keys the tab by the new name even while the table has its former one.
            self::movePermissions($pdo, '5_priv_admin_permissions', 'role');
            self::movePermissions($pdo, '5_priv_admin_user_permissions', 'user_id');
            self::rename($pdo);
            AppState::put('table_check:' . self::CACHE_KEY, $signature);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /**
     * The table names go unquoted: TablePdo would turn a quoted `plugdetails`
     * back into the former name. Nothing is ever dropped: an empty
     * `plugdetails` beside a Famline holding the rows is set aside.
     */
    private static function rename(\PDO $pdo): void
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND LOWER(TABLE_NAME) IN (?, ?, ?)'
        );
        $stmt->execute([self::NAME, ...self::FORMER]);
        $current = null;
        $former = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $rows = (int) $pdo->query('SELECT COUNT(*) FROM ' . $name)->fetchColumn();
            if (strtolower((string) $name) === self::NAME) {
                $current = ['name' => (string) $name, 'rows' => $rows];
            } else {
                $former[(string) $name] = $rows;
            }
        }
        if ($former === []) {
            return;
        }
        arsort($former);
        $from = (string) array_key_first($former);
        if ($current !== null) {
            if ($current['rows'] > 0 || $former[$from] === 0) {
                return; // the app's own table; an old copy an import made is left alone
            }
            $pdo->exec('RENAME TABLE ' . $current['name'] . ' TO atl_plugdetails_empty_' . date('Ymd_His'));
        }
        $pdo->exec('RENAME TABLE ' . $from . ' TO ' . self::NAME);
        if (method_exists($pdo, 'forgetTables')) {
            $pdo->forgetTables();
        }
        SchemaCache::forget('search-indexes');
    }

    /** Who may open the table's admin-console tab, kept under its new name. */
    private static function movePermissions(\PDO $pdo, string $table, string $who): void
    {
        $pdo->exec("UPDATE IGNORE `{$table}` SET `tab_key` = 'db_table:" . self::NAME . "' WHERE LOWER(`tab_key`) = 'db_table:famline'");
        // A row under the new name was already there: it stands, the old one goes.
        $pdo->exec("DELETE o FROM `{$table}` o JOIN `{$table}` n ON n.`{$who}` = o.`{$who}` AND n.`tab_key` = 'db_table:" . self::NAME . "'
            WHERE LOWER(o.`tab_key`) = 'db_table:famline'");
    }
}
