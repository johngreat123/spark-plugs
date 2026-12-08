<?php

declare(strict_types=1);

/**
 * A PDO connection that uses every table's name exactly as the connected
 * database spells it.
 *
 * MySQL on Windows (XAMPP, lower_case_table_names=1) stores and compares table
 * names in lowercase, so `3V_supplementary` and `3v_supplementary` are the same
 * table there. On Linux hosting (GoDaddy) they are two different names, and
 * the live tables carry their original capitals (`3V_supplementary`, ...).
 * Rather than hard-code one spelling per table and have it be wrong on one
 * of the two servers, every statement is passed through here first: each
 * quoted identifier — `name` or "name" (Medoo runs with ANSI_QUOTES) — that
 * matches a real table ignoring case is replaced by that table's real name.
 *
 * Column and alias names that happen to share a table's name (`category`,
 * `trim`) are safe to touch: MySQL never treats column names by case.
 *
 * A table the code names by its current name that this server still holds
 * only under an earlier one (FORMER_NAMES - a rename that never ran here)
 * is used under that earlier name, so the app reads it before the rename is
 * done. Two tables differing only in capitals: the one holding rows is used.
 *
 * The table list is read once per request (SchemaCache keeps it in memory
 * only, nothing on disk since 2026-12-07); code that creates a table calls
 * forgetTables(), so its new name is used at once.
 */
require_once __DIR__ . '/SchemaCache.php';

final class TablePdo extends \PDO
{
    private const CACHE_KEY = 'tables-v2';

    /**
     * Earlier names of tables the code reads under their current one
     * (current => earlier names, newest first; all lower case). On the live
     * server (2026-11-12) Vehicle Models and Engine Layouts were missing from
     * the admin console and Supplementary's Stage 2 had no makes, models or
     * engine layouts: those tables were still under their earlier names there.
     * database/atl_table_names_20261112.sql renames them; until it is run,
     * they are read under the earlier name.
     */
    public const FORMER_NAMES = [
        '3v_vehiclemodels'    => ['5_vehiclemodels'],
        '1v_enginelayouts'    => ['5_enginelayouts'],
        '1v_vehiclefueltypes' => ['5_vehiclefueltype', '5_vehiclefueltypes'],
        '3p_priceshistory'    => ['3p_pricehistory'],
        // Incomplete VINs (user, 2026-11-19); IncompleteVin::ensureTable() renames it.
        '5_vin_process_tracking' => ['tbl_5_vin_process_tracking'],
        // Plug lines by VIN, VFAM and OEM (user, 2026-11-24); PlugDetailsTable::ensure() renames it.
        'plugdetails' => ['famline'],
    ];

    /** @var array<string, string>|null lowercase name => real name */
    private ?array $tables = null;

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        return parent::prepare($this->realNames($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $query = $this->realNames($query);
        return $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec($this->realNames($statement));
    }

    /**
     * Re-read the table list — for code that has just created or renamed a
     * table and wants to query it under its new name in the same request.
     */
    public function forgetTables(): void
    {
        $this->tables = null;
        SchemaCache::forget(self::CACHE_KEY);
    }

    /**
     * The name this server holds a table under: its own spelling of $name, or
     * of an earlier name of it (FORMER_NAMES). Null when it has neither, or
     * two spellings of it that cannot be told apart.
     */
    public function realTable(string $name): ?string
    {
        $real = $this->resolve(strtolower($name));
        return $real === null || $real === '' ? null : $real;
    }

    /** @return string|null the real name, '' when two spellings tie, null when none */
    private function resolve(string $lower): ?string
    {
        $tables = $this->tableMap();
        if (isset($tables[$lower])) {
            return $tables[$lower];
        }
        foreach (self::FORMER_NAMES[$lower] ?? [] as $old) {
            if (($tables[$old] ?? '') !== '') {
                return $tables[$old];
            }
        }
        return null;
    }

    /** @return array<string, string> lower-case name => real name ('' when two spellings tie) */
    private function tableMap(): array
    {
        if ($this->tables === null) {
            $this->tables = SchemaCache::remember(self::CACHE_KEY, function (): array {
                $spellings = [];
                // parent::query — this class's own query() would call back here.
                $stmt = parent::query('SHOW TABLES');
                if ($stmt !== false) {
                    foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
                        $spellings[strtolower((string) $name)][] = (string) $name;
                    }
                }
                $tables = [];
                foreach ($spellings as $lower => $names) {
                    if (count($names) === 1) {
                        $tables[$lower] = $names[0];
                        continue;
                    }
                    // Two tables that differ only in capitals (`3V_vehiclemodels`
                    // and an empty `3v_vehiclemodels` an import made, on a
                    // case-sensitive server): the one holding the most rows.
                    // A tie cannot be told apart: neither is rewritten.
                    $rows = [];
                    foreach ($names as $n) {
                        $c = parent::query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $n) . '`');
                        $rows[$n] = $c !== false ? (int) $c->fetchColumn() : 0;
                    }
                    arsort($rows);
                    $top = array_keys($rows);
                    $tables[$lower] = $rows[$top[0]] > $rows[$top[1]] ? $top[0] : '';
                }
                return $tables;
            });
        }
        return $this->tables;
    }

    private function realNames(string $sql): string
    {
        if ($this->tableMap() === []) {
            return $sql;
        }

        return (string) preg_replace_callback(
            '/([`"])([A-Za-z0-9_$]+)\1/',
            function (array $m): string {
                $real = $this->resolve(strtolower($m[2]));
                return ($real === null || $real === '' || $real === $m[2]) ? $m[0] : $m[1] . $real . $m[1];
            },
            $sql
        );
    }
}
