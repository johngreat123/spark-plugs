<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../models/PlugDetailsTable.php';

/**
 * Dynamic database-table introspection for the table monitor. Nothing here
 * hardcodes a table name or its casing — `lower_case_table_names` differs by
 * environment, and this app's own code already queries `3v_supplementary`
 * lowercase (renamed from `3v_supp`) against a server whose own RENAME TABLE
 * silently lowercased the mixed-case name it was given, so every name is
 * sourced fresh from information_schema at request time rather than assumed.
 */
final class TableRegistry
{
    /**
     * The exact set of tables the admin table-monitor is allowed to turn
     * into a tab — an allowlist, not a blacklist. This app is meant to run
     * on shared hosting the client also has direct database access to, so a
     * table someone creates by hand (or a migration adds later) must not
     * silently become a new, unreviewed tab in the console; it only shows up
     * here once someone deliberately adds its name to this list.
     *
     * Matched case-insensitively since MySQL's own RENAME TABLE has already
     * been seen silently lowercasing a mixed-case name on this server (see
     * columnsOf()'s doc-comment) — listTables() lowercases before comparing.
     */
    /**
     * Columns the generic table monitor/CSV-export must never return, per
     * table — regardless of which role has been granted that table's tab.
     * Row editing already refuses to touch `password` (see
     * AccessTableController::updateRow()'s own note), but that only
     * protects the write path; previewRows()/streamAllRows() built their
     * SELECT from columnsOf()'s full, unfiltered list, so any role granted
     * `db_table:5_priv_users` — which access/migration.sql seeds for
     * `admin` by default, alongside every other table — could read every
     * bcrypt hash in the system straight out of the preview grid or a CSV
     * export.
     */
    private const SENSITIVE_COLUMNS = [
        // The totp_* columns for the same reason and one more: they are not
        // just secret but load-bearing. Clearing someone's totp_enabled_at
        // from a generic grid would switch their 2FA off and invite whoever
        // holds their password to enroll a device of their own. Filtering
        // them here removes them from updateRow()/insertRow()'s allowed
        // columns as well as from every read.
        '5_priv_users' => ['password', 'totp_secret', 'totp_enabled_at', 'totp_last_step', 'totp_required'],
    ];

    private const ALLOWED_TABLES = [
        '1v_enginelayouts',
        '1v_vehiclefueltypes',
        // Plug Master: its records, the plug details and price history it
        // looks up, and the suppliers Stage 3 picks from.
        '3p_plugmaster',
        '3p_priceshistory',
        '3v_supplementary',
        // MAYT's serial ranges (models/Mayt.php).
        '3v_mayt',
        // Incomplete VINs: Plug / Duty process tracking (models/IncompleteVin.php;
        // tbl_5_vin_process_tracking until 2026-11-19, a former name in TablePdo).
        '5_vin_process_tracking',
        '3v_vehiclemodels',
        '5_engine',
        '5_m_countries',
        '5_plugdetails',
        '5_priv_admin_activity_log',
        '5_priv_admin_permissions',
        '5_priv_admin_user_permissions',
        '5_priv_app_settings',
        '5_priv_roles',
        '5_priv_system_events',
        '5_priv_users',
        '5_vdetails',
        '5_vehiclebodytype',
        '5v_supplier',
        // Plug Master Stage 3's plugs (Cross Ref No -> brand, AF Part No, ...).
        'apref',
        'category',
        'catrela',
        'currencies',
        // Stage 2's Lookup Types (PlugMaster::OEMS_TABLE): OEM No, NGK OEM, Denso OEM.
        'oems',
        // Plug Master Stage 2's plug lines (models/PlugDetailsTable.php; Famline until
        // 2026-11-24, a former name in TablePdo). Not 5_plugdetails.
        'plugdetails',
        'prefixes',
        'vehicleprices',
    ];

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * The name this server holds a table under (core/TablePdo.php): its own
     * capitals, or a former name (`5_vehiclemodels` for `3v_vehiclemodels`)
     * where the rename never ran. The name as given when it has neither.
     */
    private static function real(string $tableName): string
    {
        $pdo = self::pdo();
        return $pdo instanceof TablePdo ? ($pdo->realTable($tableName) ?? $tableName) : $tableName;
    }

    /** The allow-listed current name a former table name stands for, or null. */
    private static function currentNameOf(string $lower): ?string
    {
        foreach (TablePdo::FORMER_NAMES as $current => $former) {
            if (in_array($lower, $former, true) && in_array($current, self::ALLOWED_TABLES, true)) {
                return $current;
            }
        }
        return null;
    }

    /** listTables()'s answer, made once a request (user, 2026-11-20: the console took minutes to load). */
    private static ?array $listed = null;

    /** @var list<string>|null tableNames()'s answer, made once a request */
    private static ?array $names = null;

    /**
     * Every table listTables() gives, by name only - no row counted, nothing
     * MAX()'d. The tab keys need no more (Permission::adminTabCandidates()):
     * boot and the Permissions list each counted every row of every table
     * for them - 1-2 s a time here, minutes on a busy PC, the session held
     * meanwhile, so the console's other requests waited and gave up ("Could
     * not reach the server", user 2026-11-20).
     *
     * @return list<string>
     */
    public static function tableNames(): array
    {
        if (self::$names === null) {
            self::$names = array_map(static fn (array $t): string => $t['name'], self::shownTables());
        }
        return self::$names;
    }

    /**
     * Each table shown, with its row count, size and last change: the table
     * tabs' figures and the dashboard's. Made once a request.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listTables(): array
    {
        if (self::$listed !== null) {
            return self::$listed;
        }
        $out = [];
        foreach (self::shownTables() as $t) {
            $row = $t['row'];
            $out[] = [
                'name'          => $t['name'],
                'row_count'     => self::exactRowCount($t['real']),
                'size_bytes'    => (int) ($row['DATA_LENGTH'] ?? 0) + (int) ($row['INDEX_LENGTH'] ?? 0),
                'size_fmt'      => self::formatBytes((int) ($row['DATA_LENGTH'] ?? 0) + (int) ($row['INDEX_LENGTH'] ?? 0)),
                'last_modified' => self::lastModified($t['real'], $row['UPDATE_TIME'] ?? null),
            ];
        }
        return self::$listed = $out;
    }

    /**
     * The tables shown: allow-listed ones (or under a former name), each the
     * one the app reads under its name.
     *
     * @return list<array{name: string, real: string, row: array<string, mixed>}>
     */
    private static function shownTables(): array
    {
        $pdo = self::pdo();
        PlugDetailsTable::ensure($pdo);
        $stmt = $pdo->prepare(
            "SELECT TABLE_NAME, DATA_LENGTH, INDEX_LENGTH, UPDATE_TIME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME ASC"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $row) {
            $name = (string) $row['TABLE_NAME'];
            $lower = strtolower($name);
            // An allow-listed table, or one still under its former name
            // (TablePdo::FORMER_NAMES), which is listed - and its tab keyed -
            // under the current name, so its label and permission rows hold.
            $current = in_array($lower, self::ALLOWED_TABLES, true) ? $lower : self::currentNameOf($lower);
            // The name comes from information_schema itself (a base table of
            // this schema): only its shape is checked, not asked again.
            if ($current === null || !self::plainName($name)) {
                continue;
            }
            // Only the table the app reads under that name: not an empty copy
            // beside it in other capitals, nor a former-named one beside the
            // current. (Two spellings that cannot be told apart: both listed.)
            $pdo = self::pdo();
            $read = $pdo instanceof TablePdo ? $pdo->realTable($current) : $name;
            if ($read !== null && $read !== $name) {
                continue;
            }

            $out[] = ['name' => $lower === $current ? $name : $current, 'real' => $name, 'row' => $row];
        }

        return $out;
    }

    /**
     * The one place a table name gets interpolated into SQL. An identifier
     * can never be bound as a placeholder — only a value can — so this first
     * re-checks existence with the name as a bound parameter against
     * information_schema (the step that actually neutralizes injection), and
     * only then, as defense-in-depth, requires it match a plain identifier
     * shape before it is ever backtick-interpolated.
     */
    public static function isValidTable(string $tableName): bool
    {
        if ($tableName === '' || !preg_match('/^[A-Za-z0-9_]+$/', $tableName)) {
            return false;
        }

        $stmt = self::pdo()->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME = :t"
        );
        $stmt->execute(['t' => self::real($tableName)]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /** A plain identifier: the shape every table name must have before it is backtick-interpolated. */
    private static function plainName(string $tableName): bool
    {
        return $tableName !== '' && preg_match('/^[A-Za-z0-9_]+$/', $tableName) === 1;
    }

    // Given only names from shownTables() (information_schema's own): checked for shape.
    private static function exactRowCount(string $tableName): int
    {
        if (!self::plainName($tableName)) {
            return 0;
        }
        $stmt = self::pdo()->query("SELECT COUNT(*) FROM `{$tableName}`");
        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return round($bytes / (1024 * 1024), 2) . ' MB';
    }

    /**
     * Fallback chain: information_schema's UPDATE_TIME (accurate for InnoDB
     * only rarely — confirmed NULL for most tables in this app) -> a
     * plausible timestamp/datetime/date column, MAX()'d -> "-" if the only
     * candidate is text (e.g. 3v_supplementary.transactdate, stored as TEXT) or
     * nothing usable exists at all.
     */
    private static function lastModified(string $tableName, $updateTime): string
    {
        if (!empty($updateTime)) {
            return (string) $updateTime;
        }

        // Given only names from shownTables() (information_schema's own): checked for shape.
        if (!self::plainName($tableName)) {
            return '-';
        }

        $candidates = ['updated_at', 'updated', 'modified_at', 'last_modified', 'created_at', 'transactdate'];

        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
             AND LOWER(COLUMN_NAME) IN ('updated_at','updated','modified_at','last_modified','created_at','transactdate')"
        );
        $stmt->execute(['t' => self::real($tableName)]);
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$cols) {
            return '-';
        }

        $byName = [];
        foreach ($cols as $c) {
            $byName[strtolower((string) $c['COLUMN_NAME'])] = $c;
        }

        foreach ($candidates as $cand) {
            if (!isset($byName[$cand])) {
                continue;
            }
            $col = $byName[$cand];
            $type = strtolower((string) $col['DATA_TYPE']);
            if (!in_array($type, ['timestamp', 'datetime', 'date'], true)) {
                continue; // e.g. transactdate stored as TEXT — never parsed, fall through
            }
            $colName = (string) $col['COLUMN_NAME'];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $colName)) {
                continue;
            }
            $r = self::pdo()->query("SELECT MAX(`{$colName}`) FROM `{$tableName}`");
            $val = $r !== false ? $r->fetchColumn() : null;
            if (!empty($val)) {
                return (string) $val;
            }
        }

        return '-';
    }

    /**
     * @return array<int, string>
     */
    public static function columnsOf(string $tableName): array
    {
        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION ASC"
        );
        $stmt->execute(['t' => self::real($tableName)]);
        $columns = array_map(static fn($c) => (string) $c, $stmt->fetchAll(PDO::FETCH_COLUMN));

        $denied = array_flip(array_map('strtolower', self::SENSITIVE_COLUMNS[strtolower($tableName)] ?? []));
        if ($denied !== []) {
            $columns = array_values(array_filter($columns, static fn(string $c): bool => !isset($denied[strtolower($c)])));
        }

        return self::withTransactDateLast($columns);
    }

    /**
     * Every table-tab column list flows through columnsOf() — the preview
     * grid's header row, its data rows (SELECT is built from this same
     * list, so PDO::FETCH_ASSOC's key order follows it too), and both the
     * Edit and Add Row modals. Reordering once here, rather than in each
     * consumer, is what keeps the transaction-date column pinned last
     * everywhere instead of just in whichever view remembered to do it.
     *
     * Matched on the column name with underscores/spaces stripped, so
     * `transactdate`, `transactiondate`, `transaction_date` and
     * `Transaction Date` are all recognized the same way; case-insensitive
     * for the same reason every other name check in this class is (see the
     * class doc-comment on `lower_case_table_names`).
     *
     * @param array<int, string> $columns
     * @return array<int, string>
     */
    private static function withTransactDateLast(array $columns): array
    {
        $rest = [];
        $dateCols = [];
        foreach ($columns as $col) {
            $normalized = strtolower(str_replace(['_', ' '], '', $col));
            if ($normalized === 'transactdate' || $normalized === 'transactiondate') {
                $dateCols[] = $col;
            } else {
                $rest[] = $col;
            }
        }

        return array_merge($rest, $dateCols);
    }

    /**
     * A row-level exclusion, per table, layered under the table's own
     * search filter. `5_priv_users` hides developer accounts here the same
     * way AccessUser::all() already hides them from the dedicated
     * Permissions & Roles list — the generic table monitor must not be a
     * second, wider window onto rows the dedicated screen deliberately
     * keeps invisible to admin. A developer viewer sees every row, as in
     * the Users list (AccessUser::all()). The session role is the one
     * AccessGuard re-read from the database for this request.
     */
    private static function hiddenRowsCondition(string $tableName): string
    {
        if ((string) ($_SESSION['user']['role'] ?? '') === 'developer') {
            return '';
        }
        return strtolower($tableName) === '5_priv_users' ? "`role` <> 'developer'" : '';
    }

    /**
     * @return array{ok: bool, columns: array<int,string>, rows: array<int, array<string,mixed>>, total: int, page: int, pageSize: int}
     */
    public static function previewRows(string $tableName, int $page = 1, int $pageSize = 25, string $search = ''): array
    {
        if (!self::isValidTable($tableName)) {
            return ['ok' => false, 'columns' => [], 'rows' => [], 'total' => 0, 'page' => 1, 'pageSize' => $pageSize];
        }

        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $columns = self::columnsOf($tableName);
        if ($columns === []) {
            return ['ok' => true, 'columns' => [], 'rows' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize];
        }

        $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $pdo = self::pdo();

        $conditions = [];
        $params = [];
        $hidden = self::hiddenRowsCondition($tableName);
        if ($hidden !== '') {
            $conditions[] = $hidden;
        }
        if ($search !== '') {
            $concatCols = implode(", ' ', ", array_map(static fn(string $c): string => "COALESCE(`{$c}`, '')", $columns));
            $conditions[] = "CONCAT_WS(' ', {$concatCols}) LIKE :q";
            $params['q'] = '%' . $search . '%';
        }
        $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$tableName}` {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $pageSize;
        $stmt = $pdo->prepare("SELECT {$colList} FROM `{$tableName}` {$where} LIMIT :lim OFFSET :off");
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['ok' => true, 'columns' => $columns, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    /**
     * Walks an entire table in fixed-size chunks, invoking $onRow once per
     * row — used by the CSV export, which needs every row (unlike
     * previewRows()'s one page) without pulling a large table's whole
     * result set into memory at once the way fetchAll() would.
     *
     * @param array<int, string> $columns Must be columnsOf($tableName)'s own
     *        output (or a subset of it) — not re-validated here since this
     *        is always called right after columnsOf(), never with
     *        client-supplied column names.
     * @param callable(array<string, mixed>): void $onRow
     */
    public static function streamAllRows(string $tableName, array $columns, callable $onRow): void
    {
        if (!self::isValidTable($tableName) || $columns === []) {
            return;
        }

        $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $pdo = self::pdo();
        $chunk = 500;
        $offset = 0;

        $hidden = self::hiddenRowsCondition($tableName);
        $where = $hidden !== '' ? "WHERE {$hidden}" : '';

        while (true) {
            $stmt = $pdo->prepare("SELECT {$colList} FROM `{$tableName}` {$where} LIMIT :lim OFFSET :off");
            $stmt->bindValue(':lim', $chunk, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $onRow($row);
            }

            if (count($rows) < $chunk) {
                break;
            }
            $offset += $chunk;
        }
    }

    /**
     * @return array<int, string>
     */
    public static function primaryKeyColumns(string $tableName): array
    {
        if (!self::isValidTable($tableName)) {
            return [];
        }

        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = 'PRIMARY'
             ORDER BY ORDINAL_POSITION ASC"
        );
        $stmt->execute(['t' => self::real($tableName)]);

        return array_map(static fn($c) => (string) $c, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The table's auto-increment column(s) — the number MySQL assigns itself.
     * Add Row has no field for them (user, 2026-11-26), and insertRow() never
     * takes a value for one.
     *
     * @return array<int, string>
     */
    public static function autoIncrementColumns(string $tableName): array
    {
        if (!self::isValidTable($tableName)) {
            return [];
        }

        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND EXTRA LIKE '%auto_increment%'
             ORDER BY ORDINAL_POSITION ASC"
        );
        $stmt->execute(['t' => self::real($tableName)]);

        return array_map(static fn($c) => (string) $c, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The columns the admin console's Add row / Edit row fill in themselves
     * rather than letting them be typed (user, 2026-11-26: "create should
     * auto fill with current date", "transactdate automatically use current
     * date, personnel or personel the logged in user"):
     *  - a date / datetime / timestamp column MySQL fills with the current
     *    time by default (5_priv_roles.created_at, plug_master.CreatedDate) -
     *    left to MySQL;
     *  - one named for when the row was created, updated or submitted
     *    (created_at, updated_at, CreatedDate) and transactdate /
     *    transactiondate whatever their type (most are text) - the current
     *    date and time, written here;
     *  - personnel / personel - the signed-in user's username, cut to the
     *    column's length.
     * Edit row stamps again what says who touched the row last (the
     * transaction date, updated_at, personnel); when it was created stays.
     * A date the row is about (effectivedate, next_run_at, deleted_at) is
     * still typed in.
     *
     * @return array<string, array{how: string, fmt: string, len: int, edit: bool}>
     *   how: 'default' (MySQL's own current time), 'now' (fmt, a PHP date
     *   format) or 'user'
     */
    public static function stampedColumns(string $tableName): array
    {
        if (!self::isValidTable($tableName)) {
            return [];
        }

        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME, DATA_TYPE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH, EXTRA FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
             ORDER BY ORDINAL_POSITION ASC"
        );
        $stmt->execute(['t' => self::real($tableName)]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $name = (string) $c['COLUMN_NAME'];
            $type = strtolower((string) $c['DATA_TYPE']);
            $len = (int) ($c['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
            $isDate = in_array($type, ['date', 'datetime', 'timestamp'], true);
            $nowDefault = $isDate && stripos((string) $c['COLUMN_DEFAULT'], 'current_timestamp') === 0;
            $onUpdate = stripos((string) $c['EXTRA'], 'on update') !== false;
            $transact = (bool) preg_match('/^transact(?:ion)?date$/i', $name);
            $updated = (bool) preg_match('/^(?:(?:updated|modified)(?:_?(?:at|on|date|time))?|date_?(?:updated|modified))$/i', $name);
            $created = (bool) preg_match('/^(?:created(?:_?(?:at|on|date|time))?|date_?created)$/i', $name);
            $fmt = $type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s';
            if (preg_match('/^person+el$/i', $name)) {
                $out[$name] = ['how' => 'user', 'fmt' => '', 'len' => $len, 'edit' => true];
            } elseif ($transact) {
                $out[$name] = ['how' => 'now', 'fmt' => $fmt, 'len' => $len, 'edit' => true];
            } elseif ($nowDefault) {
                // MySQL's own time on insert; an updated_at it also moves itself.
                $out[$name] = ['how' => 'default', 'fmt' => $fmt, 'len' => 0, 'edit' => $updated && !$onUpdate];
            } elseif ($isDate && ($created || $updated)) {
                $out[$name] = ['how' => 'now', 'fmt' => $fmt, 'len' => 0, 'edit' => $updated];
            }
        }
        return $out;
    }

    /**
     * The stamped values for a save (stampedColumns()): $values with each one
     * set - or, for a column MySQL fills itself, removed.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withStamps(string $tableName, array $values, string $user, bool $edit): array
    {
        foreach (self::stampedColumns($tableName) as $col => $s) {
            if ($edit && !$s['edit']) {
                continue;
            }
            if ($s['how'] === 'user') {
                $values[$col] = $s['len'] > 0 ? mb_substr($user, 0, $s['len']) : $user;
            } elseif ($s['how'] === 'now' || $edit) {
                $values[$col] = date($s['fmt']);
            } else {
                unset($values[$col]);
            }
        }
        return $values;
    }
    /**
     * Updates exactly one row, identified by its full primary key. Column
     * names are whitelisted against information_schema (same regex +
     * existence-check discipline as everywhere else in this class) before
     * ever being interpolated; values are always bound as parameters. A
     * table with no primary key is refused outright — there's no safe way
     * to address "one row" without one.
     *
     * @param array<string, mixed> $pkValues
     * @param array<string, mixed> $setValues
     * @return array{ok: bool, message: string}
     */
    public static function updateRow(string $tableName, array $pkValues, array $setValues, string $user = ''): array
    {
        if (!self::isValidTable($tableName)) {
            return ['ok' => false, 'message' => 'Table not found.'];
        }

        $pkCols = self::primaryKeyColumns($tableName);
        if ($pkCols === []) {
            return ['ok' => false, 'message' => 'This table has no primary key — row editing is not supported.'];
        }
        foreach ($pkCols as $pk) {
            if (!array_key_exists($pk, $pkValues)) {
                return ['ok' => false, 'message' => "Missing primary key value for \"{$pk}\"."];
            }
        }

        $allowedCols = array_flip(self::columnsOf($tableName));
        $pkColSet = array_flip($pkCols);
        // The transaction date, personnel and the like: now, and who saves.
        $setValues = self::withStamps($tableName, $setValues, $user, true);
        $nullable = self::nullableColumns($tableName);

        $setParts = [];
        $params = [];
        $i = 0;
        foreach ($setValues as $col => $val) {
            $col = (string) $col;
            // Unknown columns are dropped rather than erroring — a client
            // sending the whole row back (including columns it can't edit)
            // is normal, not an attack.
            if (!isset($allowedCols[$col]) || isset($pkColSet[$col]) || !preg_match('/^[A-Za-z0-9_ ]+$/', $col)) {
                continue;
            }
            // Emptied: NULL where the column allows it, else its own default
            // ('' for description NOT NULL DEFAULT '') - not a NULL it refuses.
            if ($val === '' && !($nullable[$col] ?? true)) {
                $setParts[] = "`{$col}` = DEFAULT(`{$col}`)";
                continue;
            }
            $ph = 'v' . $i++;
            $setParts[] = "`{$col}` = :{$ph}";
            $params[$ph] = $val === '' ? null : $val;
        }

        if ($setParts === []) {
            return ['ok' => false, 'message' => 'No editable columns were provided.'];
        }

        $whereParts = [];
        foreach ($pkCols as $pk) {
            $ph = 'pk_' . $pk;
            $whereParts[] = "`{$pk}` = :{$ph}";
            $params[$ph] = $pkValues[$pk];
        }

        $sql = "UPDATE `{$tableName}` SET " . implode(', ', $setParts) . ' WHERE ' . implode(' AND ', $whereParts) . ' LIMIT 1';
        try {
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
        } catch (PDOException $e) {
            return ['ok' => false, 'message' => self::saveError($e)];
        }

        return ['ok' => true, 'message' => 'Row updated.'];
    }

    /**
     * Inserts one new row. Column names are whitelisted against
     * information_schema exactly like updateRow(); a column left out of
     * $setValues (or an auto-increment primary key sent empty) is simply
     * omitted from the INSERT so the column's own DEFAULT applies.
     *
     * @param array<string, mixed> $setValues
     * @return array{ok: bool, message: string, id: int|null}
     */
    public static function insertRow(string $tableName, array $setValues, string $user = ''): array
    {
        if (!self::isValidTable($tableName)) {
            return ['ok' => false, 'message' => 'Table not found.', 'id' => null];
        }

        $allowedCols = array_flip(self::columnsOf($tableName));
        $pkCols = array_flip(self::primaryKeyColumns($tableName));
        // Numbered by MySQL, never by the form: a value sent for one is dropped.
        $autoCols = array_flip(self::autoIncrementColumns($tableName));

        // When it was added and by whom are stamped, not typed: created_at,
        // the transaction date, personnel and the like (stampedColumns()).
        $setValues = self::withStamps($tableName, $setValues, $user, false);
        $nullable = self::nullableColumns($tableName);

        $cols = [];
        $placeholders = [];
        $params = [];
        $i = 0;
        foreach ($setValues as $col => $val) {
            $col = (string) $col;
            if (!isset($allowedCols[$col]) || isset($autoCols[$col]) || !preg_match('/^[A-Za-z0-9_ ]+$/', $col)) {
                continue;
            }
            // An empty primary-key field means "let it auto-increment" —
            // never send an empty string into an int PK column.
            if (isset($pkCols[$col]) && $val === '') {
                continue;
            }
            // Left empty in a column that refuses NULL: left out, so its own
            // default applies (5_priv_roles.description NOT NULL DEFAULT '').
            if ($val === '' && !($nullable[$col] ?? true)) {
                continue;
            }
            $ph = 'v' . $i++;
            $cols[] = "`{$col}`";
            $placeholders[] = ':' . $ph;
            $params[$ph] = $val === '' ? null : $val;
        }

        if ($cols === []) {
            return ['ok' => false, 'message' => 'No column values were provided.', 'id' => null];
        }

        $sql = "INSERT INTO `{$tableName}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $pdo = self::pdo();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (PDOException $e) {
            return ['ok' => false, 'message' => self::saveError($e), 'id' => null];
        }

        return ['ok' => true, 'message' => 'Row added.', 'id' => (int) $pdo->lastInsertId()];
    }

    /** @return array<string, bool> column => whether it takes NULL */
    private static function nullableColumns(string $tableName): array
    {
        $stmt = self::pdo()->prepare(
            "SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t"
        );
        $stmt->execute(['t' => self::real($tableName)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[(string) $c['COLUMN_NAME']] = strtoupper((string) $c['IS_NULLABLE']) === 'YES';
        }
        return $out;
    }

    /** What MySQL refused, said plainly in the pop-up instead of a server error. */
    private static function saveError(PDOException $e): string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $msg = (string) ($e->errorInfo[2] ?? $e->getMessage());
        $col = preg_match("/(?:Column|Field) '([^']+)'/", $msg, $m) ? $m[1] : '';
        if ($code === 1062) {
            return preg_match("/Duplicate entry '([^']*)'/", $msg, $d)
                ? 'A row with "' . $d[1] . '" already exists.' : 'That row already exists.';
        }
        if (($code === 1048 || $code === 1364) && $col !== '') {
            return $col . ' must be filled in.';
        }
        if (in_array($code, [1265, 1292, 1366, 1406], true)) {
            return ($col !== '' ? $col : 'A value') . ($code === 1406 ? ' is too long.' : ' is not in the right format.');
        }
        error_log('TableRegistry save: ' . $e->getMessage());
        return 'The row could not be saved (' . $msg . ').';
    }

    /**
     * Deletes exactly one row, identified by its full primary key.
     *
     * @param array<string, mixed> $pkValues
     * @return array{ok: bool, message: string}
     */
    public static function deleteRow(string $tableName, array $pkValues): array
    {
        if (!self::isValidTable($tableName)) {
            return ['ok' => false, 'message' => 'Table not found.'];
        }

        $pkCols = self::primaryKeyColumns($tableName);
        if ($pkCols === []) {
            return ['ok' => false, 'message' => 'This table has no primary key — row deletion is not supported.'];
        }
        foreach ($pkCols as $pk) {
            if (!array_key_exists($pk, $pkValues)) {
                return ['ok' => false, 'message' => "Missing primary key value for \"{$pk}\"."];
            }
        }

        $params = [];
        $whereParts = [];
        foreach ($pkCols as $pk) {
            $ph = 'pk_' . $pk;
            $whereParts[] = "`{$pk}` = :{$ph}";
            $params[$ph] = $pkValues[$pk];
        }

        $sql = "DELETE FROM `{$tableName}` WHERE " . implode(' AND ', $whereParts) . ' LIMIT 1';
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);

        $deleted = $stmt->rowCount() > 0;
        return ['ok' => $deleted, 'message' => $deleted ? 'Row deleted.' : 'Row not found — it may have already been removed.'];
    }
}
