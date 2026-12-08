<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * Schema drift / health scanner for the admin console.
 *
 * Three bug classes have hit this app in the same shape more than once:
 *  1. A table gets renamed but a `db_table:<name>` permission tab_key is
 *     left pointing at the old name, silently hiding an admin tab.
 *  2. A `transactdate`/`transactiondate` column that's supposed to be
 *     app-stamped TEXT drifts back to a DATETIME with a DB-level
 *     DEFAULT CURRENT_TIMESTAMP — e.g. after a raw .sql dump is
 *     re-imported on a new host instead of migrated column by column.
 *  3. `lower_case_table_names` differs between this dev server and
 *     wherever the app gets deployed, so a mixed-case RENAME TABLE that
 *     got silently lowercased here keeps its literal casing there.
 *
 * This class only detects and reports — it never alters the schema
 * itself, since an automated "fix" to a live table is a worse failure
 * mode than a loud, human-reviewed warning. Everything is read fresh
 * from information_schema on every run; nothing here is cached.
 */
final class SchemaHealthCheck
{
    /**
     * Tables the app cannot function without. Checked for existence only
     * (case-insensitively) — a deliberately short, explicit list, not an
     * attempt to enumerate the whole schema.
     */
    private const REQUIRED_TABLES = [
        '3v_supplementary', 'vehicleprices', '1v_enginelayouts', '1v_vehiclefueltypes',
        '3v_vehiclemodels', '5_engine', '5_vdetails', '5_m_countries', '5_vehiclebodytype',
        'category', 'catrela', 'currencies',
        '5_priv_users', '5_priv_admin_permissions', '5_priv_admin_activity_log',
    ];

    /** Column names treated as app-stamped submission timestamps app-wide. */
    private const TIMESTAMP_COLUMNS = ['transactdate', 'transactiondate'];

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    public static function run(): array
    {
        return array_merge(
            self::checkRequiredTables(),
            self::checkStaleTabKeys(),
            self::checkTimestampColumns(),
            self::checkCaseFolding()
        );
    }

    /**
     * Runs the check and records every issue found into the existing
     * activity log (visible in the admin console's Activity Log tab) and
     * into the PHP error log (visible from the hosting panel even before
     * anyone signs into the admin console). Returns what it found so a
     * caller — the boot-time throttle, or a manual re-run — can also
     * surface it immediately.
     *
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    public static function runAndLog(): array
    {
        $issues = self::run();

        foreach ($issues as $issue) {
            error_log(sprintf(
                '[SchemaHealthCheck] %s: %s%s -- %s',
                strtoupper($issue['severity']),
                $issue['table'],
                $issue['column'] !== null ? '.' . $issue['column'] : '',
                $issue['issue']
            ));
        }

        if ($issues !== []) {
            ActivityLog::record('schema_health_issue', null, null, [
                'count'  => count($issues),
                'issues' => $issues,
            ]);
        }

        return $issues;
    }

    /**
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    private static function checkRequiredTables(): array
    {
        $stmt = self::pdo()->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        );
        $stmt->execute();
        $existing = array_flip(array_map(
            static fn($n): string => strtolower((string) $n),
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        ));

        $issues = [];
        foreach (self::REQUIRED_TABLES as $table) {
            if (!isset($existing[strtolower($table)])) {
                // Still under a former name (TablePdo::FORMER_NAMES): the app
                // reads it there, but the rename has not been run here.
                $former = array_values(array_filter(TablePdo::FORMER_NAMES[strtolower($table)] ?? [], static fn (string $old): bool => isset($existing[$old])));
                if ($former !== []) {
                    $issues[] = [
                        'severity' => 'warning',
                        'table'    => $table,
                        'column'   => null,
                        'issue'    => "Found under its former name {$former[0]} — the app reads it there. Run database/atl_table_names_20261112.sql to rename it.",
                    ];
                    continue;
                }
                $issues[] = [
                    'severity' => 'critical',
                    'table'    => $table,
                    'column'   => null,
                    'issue'    => 'Table not found — the app expects this to exist. Renamed, dropped, or not yet imported on this host?',
                ];
            }
        }
        return $issues;
    }

    /**
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    private static function checkStaleTabKeys(): array
    {
        $pdo = self::pdo();

        // Reads permission rows directly rather than through
        // Permission::permittedTabs() — a stale key must be found even if
        // nothing currently grants it to anyone.
        $stmt = $pdo->query("SELECT DISTINCT tab_key FROM `5_priv_admin_permissions` WHERE tab_key LIKE 'db_table:%'");
        $tabKeys = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

        $tableStmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME = :t"
        );

        $issues = [];
        foreach ($tabKeys as $key) {
            $name = substr((string) $key, strlen('db_table:'));
            if ($name === '') {
                continue;
            }
            // Exact-case match on purpose: this is the same comparison
            // Permission.php/TableRegistry.php make at runtime, so it
            // reproduces the real "is this tab reachable" answer rather
            // than a looser one that would miss the bug class entirely.
            // The table the tab reaches: its own capitals, or a former name
            // (TablePdo::realTable()), as Permission and TableRegistry now do.
            $pdo2 = self::pdo();
            $tableStmt->execute(['t' => $pdo2 instanceof TablePdo ? ($pdo2->realTable($name) ?? $name) : $name]);
            if ($tableStmt->fetchColumn() === false) {
                $issues[] = [
                    'severity' => 'critical',
                    'table'    => $name,
                    'column'   => null,
                    'issue'    => "Permission tab_key 'db_table:{$name}' has no matching table (exact-case match) — that admin dashboard tab is silently unreachable. Usually means a table was renamed without updating this tab_key.",
                ];
            }
        }
        return $issues;
    }

    /**
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    private static function checkTimestampColumns(): array
    {
        $placeholders = implode(',', array_fill(0, count(self::TIMESTAMP_COLUMNS), '?'));
        $stmt = self::pdo()->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ({$placeholders})"
        );
        $stmt->execute(self::TIMESTAMP_COLUMNS);

        // Only this app's own tables. The live database is shared with other
        // systems (vendors, avvs_*, 1P_*, …) whose timestamp columns are
        // theirs to define — reporting them buried the real findings under
        // ~90 warnings about tables this app never writes.
        $own = array_flip(self::REQUIRED_TABLES);

        $issues = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = (string) $row['TABLE_NAME'];
            $lower = strtolower($table);
            if (!isset($own[$lower]) && !str_starts_with($lower, '5_priv_')) {
                continue;
            }
            $column = (string) $row['COLUMN_NAME'];
            $type = strtolower((string) $row['DATA_TYPE']);
            $default = $row['COLUMN_DEFAULT'];
            $nullable = $row['IS_NULLABLE'] === 'YES';

            if (!in_array($type, ['text', 'varchar', 'char', 'mediumtext', 'longtext'], true)) {
                $issues[] = [
                    'severity' => 'warning',
                    'table'    => $table,
                    'column'   => $column,
                    'issue'    => "Type is {$type}, expected TEXT — a DATETIME/TIMESTAMP column here can silently auto-fill via a DB default instead of the app's own submit-time stamp.",
                ];
            }
            if ($default !== null) {
                $issues[] = [
                    'severity' => 'warning',
                    'table'    => $table,
                    'column'   => $column,
                    'issue'    => "Has a database-level DEFAULT ({$default}) — this column should be set explicitly by the app on submit, not auto-filled by MySQL. Likely reintroduced by a raw schema import.",
                ];
            }
            if ($nullable) {
                $issues[] = [
                    'severity' => 'warning',
                    'table'    => $table,
                    'column'   => $column,
                    'issue'    => 'Column allows NULL — every row should carry a real submit timestamp.',
                ];
            }
        }
        return $issues;
    }

    /**
     * Not an issue by itself — `lower_case_table_names` legitimately
     * differs by host — but this app's admin permission tab_keys are
     * written assuming table names come back lowercase from
     * information_schema (see TableRegistry's class doc-comment), so a
     * host that preserves mixed case is a live risk the moment anyone
     * renames a table there the way one was renamed here.
     *
     * @return array<int, array{severity:string, table:string, column:?string, issue:string}>
     */
    private static function checkCaseFolding(): array
    {
        $stmt = self::pdo()->query("SHOW VARIABLES LIKE 'lower_case_table_names'");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        $value = $row['Value'] ?? null;

        if ($value !== '1') {
            return [[
                'severity' => 'info',
                'table'    => '(server)',
                'column'   => null,
                'issue'    => "lower_case_table_names={$value} on this server (this app was built assuming 1). A RENAME TABLE to a mixed-case name keeps that exact casing here instead of being folded to lowercase — check the actual casing in information_schema before writing a 'db_table:' permission tab_key after any rename.",
            ]];
        }
        return [];
    }
}
