<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/PlugDetailsTable.php';

/**
 * Famline and Apref, row by row (user, 2026-11-20: "add a tab in main called
 * Famline and Apref, sub tabs Create and Edit. In Create fetch all column
 * heads ... the user clicks Add row, enters, and saves ... in Edit the user
 * enters a VIN / OEM No, it shows the data and the data displayed are
 * editable").
 *
 * The columns are read from the table itself (information_schema), in its own
 * order, every time - a column added to the table shows in both tabs with no
 * change here. `id` (AUTO_INCREMENT) is shown on Edit and never written.
 * plugdetails' personnel, transactdate and datasource are kept behind the
 * scenes: never sent nor taken (SHEETS' hidden).
 *
 *  - Create: new rows - one, or several at once - each with its needed
 *    column filled (plugdetails: vin; Apref: crossrefno). plugdetails' hidden
 *    columns get the signed-in user, today and "QuickFix Console".
 *  - Edit, plugdetails (user, 2026-11-23: "in Edit all data must not show ... two
 *    inputs should show, VIN, VFAM or OEM No and the search input"): only the
 *    rows found by one column (find()), as the user types.
 *  - Edit, Apref: every row, the newest first (allRows(), sent a row at a
 *    time); the screen narrows them as the user types (crossrefno, afpartno -
 *    SHEETS' search).
 *  - Edit, both: then the cells changed:
 *    each change carries the value the screen saw; a row someone else has
 *    changed since is not written, and comes back as it is now. Delete takes
 *    one row out, the whole of it handed back for the activity log.
 *  - Every value is checked against its column: text up to its length,
 *    whole numbers, dates (YYYY-MM-DD). An empty value is NULL where the
 *    column takes NULL, else ''.
 *  - Apref's crossrefno is its key in Plug Master (PlugMaster::autoplusRow()):
 *    one already on file is refused, on Create and on Edit.
 * Plug Master reads both tables as they are, so what is saved here is what it
 * finds next.
 */
final class DataSheet
{
    /**
     * Each sheet: its table, the column a row needs, the columns Edit
     * searches, a column no two rows may share, columns kept in capitals,
     * the columns kept behind the scenes - never sent to the screen nor
     * taken from it (user, 2026-11-20: "personnel, transactdate, datasource
     * are not needed, those are behind the scenes, so do not fetch them") -
     * and what a new row gets in them ('user': the signed-in user, 'today',
     * else the text itself; as Supplementary's own Create fills them).
     * Edit leaves them as they are.
     */
    public const SHEETS = [
        'famline' => [
            'table' => PlugDetailsTable::NAME, 'label' => 'plugdetails', 'required' => ['vin'], 'search' => ['vin', 'vfam', 'oem_no'],
            // One box that looks through both (user, 2026-11-23: "the VIN input and VFAM input as one").
            'combine' => ['vin_vfam' => ['vin', 'vfam']],
            'unique' => null, 'upper' => ['vin'],
            'hidden' => ['personnel', 'transactdate', 'datasource'],
            'stamp' => ['personnel' => 'user', 'transactdate' => 'today', 'datasource' => 'QuickFix Console'],
            // Written by the system, never typed (user, 2026-11-23: "the note is not part of the data to edit").
            'note' => 'note',
        ],
        'apref' => [
            'table' => 'apref', 'label' => 'Apref', 'required' => ['crossrefno'], 'search' => ['crossrefno', 'afpartno'],
            'unique' => 'crossrefno', 'upper' => [],
            // Behind the scenes, as plugdetails' (user, 2026-12-07: the live
            // apref has transactiondate, datasource and personel, shown as
            // inputs there): never shown or typed; a new record gets the
            // signed-in user, today and "QuickFix Console". Each spelling
            // the column may have; one the table lacks is skipped.
            'hidden' => ['personnel', 'personel', 'transactdate', 'transactiondate', 'datasource'],
            'stamp' => [
                'personnel' => 'user', 'personel' => 'user',
                'transactdate' => 'today', 'transactiondate' => 'today',
                'datasource' => 'QuickFix Console',
            ],
            'note' => null,
            // The only columns shown, on Create and Edit (user, 2026-12-08:
            // the live apref also has a note column, shown as an input there
            // and not here). Any other column the table has - note, the ones
            // above, one added later - stays behind the scenes: never shown,
            // fetched or typed, and Edit leaves it as it is.
            'only' => ['id', 'crossrefno', 'crossrefbrand', 'afpartno', 'probrand', 'plugtype'],
            // Picked from a list, not typed (user, 2026-12-07: "crossrefno and
            // afpartno are inputs, then probrand, plugtype and crossrefbrand are
            // look ups"): the values the table holds, plus these, so a new
            // table still offers them. A value not on the list can still be
            // given (a new brand); one on it in other capitals is saved in the
            // list's spelling (canonical()).
            // n/a on each (user, 2026-12-07: "add n/a"): not applicable - the
            // console's lookups' standard value - so "N/A" typed is saved as n/a.
            'lookups' => [
                'crossrefbrand' => ['NGK', 'DENSO', 'n/a'],
                'probrand' => ['Autoplus', 'n/a'],
                'plugtype' => ['COPPER', 'IRIDIUM', 'PLATINUM', 'RUTHENIUM', 'n/a'],
            ],
            // What a new record starts with: every apref plug is Autoplus's
            // (PlugMaster::AUTOPLUS_PROBRAND).
            'defaults' => ['probrand' => 'Autoplus'],
        ],
    ];

    /** Most rows one Create save takes. */
    public const MAX_ADD = 200;

    /** Most rows one Edit save changes. */
    public const MAX_FOUND = 500;

    /** Most rows one search shows, the fewest characters it is made with, and the most values it takes. */
    public const FIND_LIMIT = 2000;
    public const FIND_MIN = 3;
    private const FIND_VALUES = 50;

    private \PDO $pdo;
    private string $id;
    /** @var array<string, mixed> */
    private array $cfg;
    private ?string $table = null;
    /** @var list<array<string, mixed>>|null */
    private ?array $cols = null;

    public function __construct(string $sheet)
    {
        if (!isset(self::SHEETS[$sheet])) {
            throw new \InvalidArgumentException('Unknown sheet: ' . $sheet);
        }
        $this->id = $sheet;
        $this->cfg = self::SHEETS[$sheet];
        $this->pdo = Database::connection()->pdo;
        PlugDetailsTable::ensure($this->pdo);
    }

    public function label(): string
    {
        return (string) $this->cfg['label'];
    }

    /** The table as this database names it: its spelling, or a former name of it (plugdetails was Famline). */
    public function table(): string
    {
        if ($this->table === null) {
            $stmt = $this->pdo->prepare(
                "SELECT `TABLE_NAME` FROM information_schema.`TABLES`
                 WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE' AND LOWER(`TABLE_NAME`) = ?
                 ORDER BY (`TABLE_NAME` = ?) DESC LIMIT 1"
            );
            $want = (string) $this->cfg['table'];
            $want = $this->pdo instanceof TablePdo ? ($this->pdo->realTable($want) ?? $want) : $want;
            $stmt->execute([strtolower($want), $want]);
            $name = $stmt->fetchColumn();
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                throw new \RuntimeException('The ' . $this->cfg['label'] . ' table is not in this database.');
            }
            $this->table = $name;
        }
        return $this->table;
    }

    /**
     * Every column, in the table's order: name, its SQL type, kind (text,
     * int, decimal, date, datetime), its longest text (max), whether it takes
     * NULL, whether it is the id (auto: shown, never written) - and the ones
     * a new row needs, the ones searched.
     *
     * The ones kept behind the scenes (SHEETS' hidden) are left out: never
     * sent, never taken.
     *
     * @return list<array{name: string, type: string, kind: string, max: ?int, nullable: bool, auto: bool, required: bool, search: bool}>
     */
    public function columns(): array
    {
        return array_values(array_filter($this->allColumns(), static fn (array $c): bool => !$c['hidden']));
    }

    /** "`a`, `b`": the columns shown, for a SELECT - the hidden ones are not fetched. */
    private function selectList(): string
    {
        return implode(', ', array_map(static fn (array $c): string => '`' . $c['name'] . '`', $this->columns()));
    }

    /**
     * Every column, the hidden ones too (flagged) - for filling a new row's.
     *
     * @return list<array<string, mixed>>
     */
    private function allColumns(): array
    {
        if ($this->cols !== null) {
            return $this->cols;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `DATA_TYPE`, `CHARACTER_MAXIMUM_LENGTH`, `IS_NULLABLE`, `EXTRA`, `COLUMN_DEFAULT`
             FROM information_schema.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? ORDER BY `ORDINAL_POSITION`'
        );
        $stmt->execute([$this->table()]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $name = (string) $c['COLUMN_NAME'];
            // Backticks around a name are its only quoting: a name holding one is never used.
            if ($name === '' || str_contains($name, '`')) {
                continue;
            }
            $type = strtolower((string) $c['DATA_TYPE']);
            $kind = in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'], true) ? 'int'
                : (in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) ? 'decimal'
                : ($type === 'date' ? 'date' : (in_array($type, ['datetime', 'timestamp'], true) ? 'datetime' : 'text')));
            $out[] = [
                'name' => $name,
                'type' => (string) $c['COLUMN_TYPE'],
                'kind' => $kind,
                'max' => $c['CHARACTER_MAXIMUM_LENGTH'] !== null ? (int) $c['CHARACTER_MAXIMUM_LENGTH'] : null,
                'nullable' => strtoupper((string) $c['IS_NULLABLE']) === 'YES',
                'auto' => str_contains(strtolower((string) $c['EXTRA']), 'auto_increment'),
                // MariaDB writes "no default" as NULL, older MySQL leaves it NULL too.
                'has_default' => $c['COLUMN_DEFAULT'] !== null || strtoupper((string) $c['IS_NULLABLE']) === 'YES',
                'required' => in_array(strtolower($name), (array) $this->cfg['required'], true),
                'search' => in_array(strtolower($name), (array) $this->cfg['search'], true),
                'hidden' => in_array(strtolower($name), (array) $this->cfg['hidden'], true)
                    || (isset($this->cfg['only']) && !in_array(strtolower($name), (array) $this->cfg['only'], true)),
                'lookup' => isset($this->cfg['lookups'][strtolower($name)]),
                'default' => (string) ($this->cfg['defaults'][strtolower($name)] ?? ''),
            ];
        }
        if ($out === []) {
            throw new \RuntimeException('The ' . $this->cfg['label'] . ' table has no columns to show.');
        }
        return $this->cols = $out;
    }

    /** The id column's name (AUTO_INCREMENT), or null. */
    private function idColumn(): ?string
    {
        foreach ($this->columns() as $c) {
            if ($c['auto']) {
                return $c['name'];
            }
        }
        return null;
    }

    /** @return array<string, array<string, mixed>> the written columns by name, matched without regard to capitals */
    private function writable(): array
    {
        $out = [];
        foreach ($this->columns() as $c) {
            if (!$c['auto']) {
                $out[strtolower($c['name'])] = $c;
            }
        }
        return $out;
    }

    /**
     * One value as its column keeps it: [value, problem]. Text is trimmed
     * (capitals where the sheet keeps them); empty is NULL where the column
     * takes it, else '' for text - and a problem for a number or date.
     *
     * @param array<string, mixed> $c
     * @return array{0: string|int|null, 1: ?string}
     */
    private function clean(array $c, mixed $raw): array
    {
        if (is_array($raw) || is_object($raw)) {
            return [null, 'is not a value'];
        }
        $v = trim((string) ($raw ?? ''));
        if ($v === '') {
            if ($c['nullable']) {
                return [null, null];
            }
            return $c['kind'] === 'text' ? ['', null] : [null, 'needs a value'];
        }
        switch ($c['kind']) {
            case 'int':
                if (!preg_match('/^-?\d{1,18}$/', $v)) {
                    return [null, 'is a whole number'];
                }
                return [(int) $v, null];
            case 'decimal':
                if (!is_numeric($v)) {
                    return [null, 'is a number'];
                }
                return [$v, null];
            case 'date':
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    return [null, 'is a date: YYYY-MM-DD'];
                }
                return [$v, null];
            case 'datetime':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v) || strtotime($v) === false) {
                    return [null, 'is a date and time: YYYY-MM-DD HH:MM'];
                }
                return [$v, null];
        }
        if (in_array(strtolower($c['name']), (array) $this->cfg['upper'], true)) {
            $v = mb_strtoupper($v);
        }
        if (!empty($c['lookup'])) {
            $v = $this->canonical($c['name'], $v);
        }
        if ($c['max'] !== null && mb_strlen($v) > $c['max']) {
            return [null, 'is longer than ' . $c['max'] . ' characters'];
        }
        return [$v, null];
    }

    /** A row from the table as the screen shows it: every value as text, NULL as ''. */
    private static function shape(array $r): array
    {
        $out = [];
        foreach ($r as $k => $v) {
            $out[(string) $k] = $v === null ? '' : (string) $v;
        }
        return $out;
    }

    /**
     * The rows in the table already holding one of these values in the
     * unique column (any capitals), by lower-cased value => id.
     *
     * @param list<string> $values
     * @return array<string, int>
     */
    private function uniqueTaken(array $values): array
    {
        $col = $this->cfg['unique'];
        $id = $this->idColumn();
        if ($col === null || $values === [] || $id === null) {
            return [];
        }
        $realCol = $this->writable()[strtolower((string) $col)]['name'] ?? null;
        if ($realCol === null) {
            return [];
        }
        $out = [];
        $keys = array_values(array_unique(array_filter(array_map([self::class, 'uniqueKey'], $values), static fn (string $k): bool => $k !== '')));
        foreach (array_chunk($keys, 200) as $chunk) {
            $stmt = $this->pdo->prepare('SELECT `' . $id . '`, `' . $realCol . '` FROM `' . $this->table() . '` WHERE ' . self::uniqueKeySql($realCol) . ' IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$rid, $v]) {
                $out[self::uniqueKey((string) $v)] = (int) $rid;
            }
        }
        return $out;
    }

    /**
     * A part number as compared for "already on file" (user, 2026-12-07:
     * "crossrefno entered but exists - pop already exists, edit"): capitals,
     * spaces and hyphens set aside, so BKR6EIX11 is BKR6EIX-11.
     */
    public static function uniqueKey(string $v): string
    {
        return mb_strtolower((string) preg_replace('/[\s\-]+/u', '', $v));
    }

    /** uniqueKey() in SQL, for a column. */
    private static function uniqueKeySql(string $col): string
    {
        return "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`{$col}`, ' ', ''), '-', ''), '\\t', ''), '\\r', ''), '\\n', ''))";
    }

    /**
     * Create's "already on file" check (user, 2026-12-07): the rows whose
     * $by - the unique column or another searched one (Apref's AF Part No) -
     * is this value, by uniqueKey(). Reads only; Create's own tab may ask it.
     *
     * @return array{rows: list<array<string, string>>, total: int}
     */
    public function onFile(string $by, string $value): array
    {
        $col = null;
        foreach ($this->columns() as $c) {
            if (strcasecmp($c['name'], $by) === 0 && ($c['search'] || strcasecmp($c['name'], (string) $this->cfg['unique']) === 0)) {
                $col = $c['name'];
            }
        }
        if ($col === null) {
            throw new \InvalidArgumentException('That column is not checked.');
        }
        $key = self::uniqueKey($value);
        if (mb_strlen($key) < 3) {
            return ['rows' => [], 'total' => 0];
        }
        $idCol = $this->idColumn();
        $stmt = $this->pdo->prepare('SELECT ' . $this->selectList() . ' FROM `' . $this->table() . '` WHERE ' . self::uniqueKeySql($col) . ' = ?'
            . ($idCol !== null ? " ORDER BY `{$idCol}` DESC" : '') . ' LIMIT 20');
        $stmt->execute([$key]);
        $rows = array_map([self::class, 'shape'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        return ['rows' => $rows, 'total' => count($rows)];
    }

    /**
     * Create: the rows given, each {column: value}. A row with nothing in it
     * is passed over. Nothing is written unless every row is right; `errors`
     * says what is not, by the row's place in the list given and the column.
     *
     * @param mixed $rows
     * @return array{error: ?string, errors: array<int, array<string, string>>, added: list<array<string, string>>, skipped: int}
     */
    public function add(mixed $rows, string $user): array
    {
        $out = ['error' => null, 'errors' => [], 'added' => [], 'skipped' => 0];
        if (!is_array($rows) || $rows === []) {
            $out['error'] = 'Add a row, type into it, then save.';
            return $out;
        }
        if (count($rows) > self::MAX_ADD) {
            $out['error'] = 'At most ' . self::MAX_ADD . ' rows at a time.';
            return $out;
        }
        $cols = $this->writable();
        $clean = [];
        foreach (array_values($rows) as $i => $row) {
            if (!is_array($row)) {
                $out['errors'][$i]['_row'] = 'is not a row';
                continue;
            }
            $vals = [];
            $any = false;
            foreach ($row as $name => $raw) {
                $c = $cols[strtolower((string) $name)] ?? null;
                if ($c === null) {
                    continue;   // the id, or a column the table no longer has
                }
                [$v, $problem] = $this->clean($c, $raw);
                if ($problem !== null) {
                    $out['errors'][$i][$c['name']] = $c['name'] . ' ' . $problem;
                    continue;
                }
                if ($v !== null && $v !== '') {
                    $any = true;
                }
                $vals[$c['name']] = $v;
            }
            if (!$any && !isset($out['errors'][$i])) {
                $out['skipped']++;
                continue;
            }
            foreach ($this->columns() as $c) {
                if ($c['required'] && ($vals[$c['name']] ?? '') === '' && !isset($out['errors'][$i][$c['name']])) {
                    $out['errors'][$i][$c['name']] = $c['name'] . ' is needed';
                }
            }
            // Behind the scenes: who added it, when, and from where.
            foreach ((array) $this->cfg['stamp'] as $name => $what) {
                foreach ($this->allColumns() as $c) {
                    if (strtolower($c['name']) !== strtolower($name) || $c['auto']) {
                        continue;
                    }
                    $value = $what === 'user' ? $user : ($what === 'today' ? date($c['kind'] === 'datetime' ? 'Y-m-d H:i:s' : 'Y-m-d') : (string) $what);
                    $vals[$c['name']] = $c['kind'] === 'text' && $c['max'] !== null ? mb_substr($value, 0, $c['max']) : $value;
                }
            }
            // A hidden column the table will not leave empty (NOT NULL, no
            // default - e.g. the live apref's note): its blank, so the save
            // is not refused for a field nobody can see.
            foreach ($this->allColumns() as $c) {
                if ($c['hidden'] && !$c['auto'] && !$c['has_default'] && !array_key_exists($c['name'], $vals)) {
                    $vals[$c['name']] = match ($c['kind']) {
                        'int', 'decimal' => '0',
                        'date' => date('Y-m-d'),
                        'datetime' => date('Y-m-d H:i:s'),
                        default => '',
                    };
                }
            }
            $clean[$i] = $vals;
        }
        // The unique column: not twice in what is given, and not already on file.
        $u = $this->cfg['unique'];
        if ($u !== null && $clean !== []) {
            $realU = $cols[strtolower((string) $u)]['name'] ?? null;
            if ($realU !== null) {
                $seen = [];
                foreach ($clean as $i => $vals) {
                    $key = self::uniqueKey((string) ($vals[$realU] ?? ''));
                    if ($key === '') {
                        continue;
                    }
                    if (isset($seen[$key])) {
                        $out['errors'][$i][$realU] = $realU . ' ' . $vals[$realU] . ' is twice in these rows (row ' . ($seen[$key] + 1) . ')';
                    }
                    $seen[$key] ??= $i;
                }
                $taken = $this->uniqueTaken(array_values(array_filter(array_map(static fn (array $v): string => (string) ($v[$realU] ?? ''), $clean))));
                foreach ($clean as $i => $vals) {
                    $key = self::uniqueKey((string) ($vals[$realU] ?? ''));
                    if ($key !== '' && isset($taken[$key])) {
                        $out['errors'][$i][$realU] = $realU . ' ' . $vals[$realU] . ' is already on file (id ' . $taken[$key] . '): change it in Edit';
                    }
                }
            }
        }
        if ($out['errors'] !== []) {
            ksort($out['errors']);
            $n = count($out['errors']);
            $out['error'] = $n === 1 ? 'One row is not right: nothing was saved.' : $n . ' rows are not right: nothing was saved.';
            return $out;
        }
        if ($clean === []) {
            $out['error'] = 'Every row is empty: type into a row, then save.';
            return $out;
        }
        $idCol = $this->idColumn();
        try {
            $this->pdo->beginTransaction();
            $ids = [];
            foreach ($clean as $vals) {
                $names = array_keys($vals);
                $stmt = $this->pdo->prepare('INSERT INTO `' . $this->table() . '` (`' . implode('`, `', $names) . '`) VALUES ('
                    . implode(', ', array_fill(0, count($names), '?')) . ')');
                $stmt->execute(array_values($vals));
                $ids[] = (int) $this->pdo->lastInsertId();
            }
            $this->pdo->commit();
            $out['added'] = $idCol !== null ? $this->rowsByIds($ids) : array_map([self::class, 'shape'], array_values($clean));
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The rows could not be saved.';
        }
        return $out;
    }

    /**
     * Edit (user, 2026-11-20: "make sure in Edit all data is fetched, all
     * data no matter how long it is; let the search work real time"): every
     * row, the newest first, the columns shown only. The statement is handed
     * back unread, so the caller sends the rows one at a time - even the whole
     * of plugdetails is never held at once - and the screen searches them as the
     * user types.
     */
    public function allRows(): \PDOStatement
    {
        $idCol = $this->idColumn();
        return $this->pdo->query('SELECT ' . $this->selectList() . ' FROM `' . $this->table() . '`'
            . ($idCol !== null ? ' ORDER BY `' . $idCol . '` DESC' : ''));
    }

    /**
     * What a typed value is compared as, for one column: the values apart by
     * commas (a VIN or VFAM also by spaces; an OEM No keeps its own), each
     * without capitals, spaces and hyphens; a VFAM's 9th character also as a
     * mask. Empty when nothing typed has FIND_MIN characters.
     *
     * @return list<string>
     */
    private function codesFor(string $col, string $value): array
    {
        $by = strtolower($col);
        $codes = [];
        foreach (preg_split(in_array($by, ['oem_no'], true) ? '/[,;\r\n\t]+/' : '/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
            $code = VinDetail::searchCode($by === 'vin' ? VinDetail::bareVin($t) : $t);
            if (mb_strlen($code) < self::FIND_MIN) {
                continue;
            }
            $codes[$code] = true;
            if ($by === 'vfam' && mb_strlen($code) >= 9) {
                foreach (['*', '#'] as $mask) {
                    $codes[mb_substr($code, 0, 8) . $mask . mb_substr($code, 9)] = true;
                }
            }
            if (count($codes) >= self::FIND_VALUES) {
                break;
            }
        }
        return array_map(static fn ($c): string => (string) $c, array_keys($codes));
    }

    /**
     * Edit's search (user, 2026-11-23: "enter the VIN, VFAM or OEM No and it
     * fetches its mapped lines"): the rows every box filled in finds - each
     * column holding what its box says, whole or in part; several values in
     * one box apart by commas, any of them. The closest first (user,
     * 2026-11-25): what is typed, then what starts with it, then what holds it
     * - left out when something is exactly it; each the newest first. A whole
     * VIN is that VIN's rows, through the column's index. `short`: a box
     * filled in has nothing of FIND_MIN characters.
     *
     * @param array<string, string> $criteria column => what its box holds
     * @return array{rows: list<array<string, string>>, total: int, more: bool, short: bool}
     */
    public function search(array $criteria): array
    {
        $out = ['rows' => [], 'total' => 0, 'more' => false, 'short' => false];
        // Each box, three ways: any match, only close ones (equal to it or
        // starting with it), and its rank.
        $where = [];
        $params = [];
        $close = [];
        $closeParams = [];
        $equal = [];
        $equalParams = [];
        $ranks = [];
        $rankParams = [];
        $one = function (string $col, string $v): ?array {
            $codes = $this->codesFor($col, $v);
            if ($codes === []) {
                return null;
            }
            $by = strtolower($col);
            if (in_array($by, ['vin', 'vfam'], true) && array_filter($codes, static fn (string $c): bool => !VinDetail::isVehicleId($c)) === []) {
                // Whole VINs: those and no other; no VFAM is as long.
                [$sql, $p] = $by === 'vin' ? VinDetail::exactVinsSql($col, $codes) : ['(1 = 0)', []];
                return ['any' => [$sql, $p], 'close' => [$sql, $p], 'equal' => [$sql, $p], 'rank' => ['0 + 0', []]];
            }
            $expr = VinDetail::searchCodeSql($col);
            $n = count($codes);
            $like = '(' . implode(' OR ', array_fill(0, $n, "{$expr} LIKE ?")) . ')';
            $in = "{$expr} IN (" . implode(', ', array_fill(0, $n, '?')) . ')';
            $esc = array_map(static fn (string $c): string => addcslashes($c, '\\%_'), $codes);
            $starts = array_map(static fn (string $c): string => $c . '%', $esc);
            return [
                'any'   => [$like, array_map(static fn (string $c): string => '%' . $c . '%', $esc)],
                'close' => [$like, $starts],
                'equal' => ["({$in})", $codes],
                'rank'  => ["CASE WHEN {$in} THEN 0 WHEN {$like} THEN 1 ELSE 2 END", array_merge($codes, $starts)],
            ];
        };
        $take = static function (array $parts) use (&$where, &$params, &$close, &$closeParams, &$equal, &$equalParams, &$ranks, &$rankParams): void {
            $or = static fn (string $k): string => '(' . implode(' OR ', array_map(static fn (array $p): string => $p[$k][0], $parts)) . ')';
            $args = static fn (string $k): array => array_merge(...array_map(static fn (array $p): array => $p[$k][1], $parts));
            $where[] = $or('any');
            $params = array_merge($params, $args('any'));
            $close[] = $or('close');
            $closeParams = array_merge($closeParams, $args('close'));
            $equal[] = $or('equal');
            $equalParams = array_merge($equalParams, $args('equal'));
            $sql = array_map(static fn (array $p): string => $p['rank'][0], $parts);
            $ranks[] = count($sql) > 1 ? 'LEAST(' . implode(', ', $sql) . ')' : $sql[0];
            $rankParams = array_merge($rankParams, $args('rank'));
        };
        foreach ($this->columns() as $c) {
            if (!$c['search']) {
                continue;
            }
            $v = trim((string) ($criteria[$c['name']] ?? ''));
            if ($v === '') {
                continue;
            }
            $part = $one($c['name'], $v);
            if ($part === null) {
                $out['short'] = true;
                return $out;
            }
            $take([$part]);
        }
        // A box over several columns: any of them holding it.
        foreach ((array) ($this->cfg['combine'] ?? []) as $key => $cols) {
            $v = trim((string) ($criteria[$key] ?? ''));
            if ($v === '') {
                continue;
            }
            $parts = [];
            foreach ($cols as $col) {
                $part = $one($col, $v);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }
            if ($parts === []) {
                $out['short'] = true;
                return $out;
            }
            $take($parts);
        }
        if ($where === []) {
            $out['short'] = true;
            return $out;
        }
        $idCol = $this->idColumn();
        $has = $this->pdo->prepare('SELECT 1 FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $equal) . ' LIMIT 1');
        $has->execute($equalParams);
        if ($has->fetchColumn() !== false) {
            $where = $close;
            $params = $closeParams;
        }
        $sql = 'SELECT ' . $this->selectList() . ' FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . implode(' + ', array_map(static fn (string $r): string => "({$r})", $ranks))
            . ($idCol !== null ? ', `' . $idCol . '` DESC' : '') . ' LIMIT ' . (self::FIND_LIMIT + 1);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge($params, $rankParams));
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $out['more'] = count($rows) > self::FIND_LIMIT;
        $out['total'] = count($rows);
        if ($out['more']) {
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM `' . $this->table() . '` WHERE ' . implode(' AND ', $where));
            $count->execute($params);
            $out['total'] = (int) $count->fetchColumn();
        }
        $out['rows'] = array_map([self::class, 'shape'], array_slice($rows, 0, self::FIND_LIMIT));
        return $out;
    }

    /**
     * Edit's search by one column (user, 2026-11-23): the rows whose $by holds
     * what is typed, whole or in part - those equal to it first, then those
     * starting with it, then the rest, each the newest first. Several values
     * are apart by commas (a VIN or VFAM also by spaces; an OEM No keeps its
     * own: "A 004 159 14 03"). Capitals, spaces and hyphens are set aside, and
     * the marks around a VIN (*JTDBR32E942032819); a VFAM's 9th character also
     * matches its mask (KMHCT41DBGU finds KMHCT41D*GU).
     * `short`: nothing typed has FIND_MIN characters, so nothing was searched.
     *
     * @return array{rows: list<array<string, string>>, total: int, more: bool, short: bool}
     */
    public function find(string $by, string $value): array
    {
        $out = ['rows' => [], 'total' => 0, 'more' => false, 'short' => false];
        $col = null;
        foreach ($this->columns() as $c) {
            if ($c['search'] && strcasecmp($c['name'], $by) === 0) {
                $col = $c['name'];
            }
        }
        if ($col === null) {
            throw new \InvalidArgumentException('That column is not searched.');
        }
        $codes = $this->codesFor($col, $value);
        if ($codes === []) {
            $out['short'] = true;
            return $out;
        }
        $like = static fn (string $c): string => addcslashes($c, '\\%_');
        $expr = VinDetail::searchCodeSql($col);
        $where = implode(' OR ', array_fill(0, count($codes), "{$expr} LIKE ?"));
        $contains = array_map(static fn (string $c): string => '%' . $like($c) . '%', $codes);
        $idCol = $this->idColumn();
        $rank = "CASE WHEN {$expr} IN (" . implode(', ', array_fill(0, count($codes), '?')) . ') THEN 0 WHEN ('
            . $where . ') THEN 1 ELSE 2 END';
        $stmt = $this->pdo->prepare('SELECT ' . $this->selectList() . ' FROM `' . $this->table() . "` WHERE {$where} ORDER BY {$rank}"
            . ($idCol !== null ? ", `{$idCol}` DESC" : '') . ' LIMIT ' . (self::FIND_LIMIT + 1));
        $stmt->execute(array_merge($contains, $codes, array_map(static fn (string $c): string => $like($c) . '%', $codes)));
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $out['more'] = count($rows) > self::FIND_LIMIT;
        $out['total'] = count($rows);
        if ($out['more']) {
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM `' . $this->table() . "` WHERE {$where}");
            $count->execute($contains);
            $out['total'] = (int) $count->fetchColumn();
        }
        $out['rows'] = array_map([self::class, 'shape'], array_slice($rows, 0, self::FIND_LIMIT));
        return $out;
    }

    /**
     * These rows, by id - Create's "Open in Edit", on arrival.
     *
     * @param list<int> $ids
     * @return list<array<string, string>> the newest first
     */
    public function findIds(array $ids): array
    {
        return array_reverse($this->rowsByIds(array_slice($ids, 0, self::FIND_LIMIT)));
    }

    /**
     * Edit's Delete (user, 2026-11-20: "in Edit make sure I can delete a data
     * row"): one row by id, taken out of the table. The row as it was comes
     * back - every column, the hidden ones too - for the activity log, so it
     * can be put back by hand. `gone`: someone deleted it first.
     *
     * @return array{error: ?string, row: ?array<string, string>, gone: bool}
     */
    public function delete(int $id): array
    {
        $out = ['error' => null, 'row' => null, 'gone' => false];
        $idCol = $this->idColumn();
        if ($idCol === null || $id <= 0) {
            $out['error'] = $idCol === null ? 'The ' . $this->label() . ' table has no id: its rows cannot be deleted here.' : 'Which row? Search again.';
            return $out;
        }
        try {
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare('SELECT * FROM `' . $this->table() . '` WHERE `' . $idCol . '` = ? FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->rollBack();
                $out['gone'] = true;
                return $out;
            }
            $this->pdo->prepare('DELETE FROM `' . $this->table() . '` WHERE `' . $idCol . '` = ?')->execute([$id]);
            $this->pdo->commit();
            $out['row'] = self::shape($row);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The row could not be deleted.';
        }
        return $out;
    }

    /** "VIN or OEM No", as the search columns read. */
    public function searchWords(): string
    {
        return $this->id === 'famline' ? 'VIN, VFAM or OEM No' : 'Cross Ref No or AF Part No';
    }

    /** @var array<string, list<array{value: string, count: int}>>|null */
    private ?array $choiceCache = null;

    /**
     * The lists the lookup columns are picked from (SHEETS' lookups): every
     * value the table holds, the most used first, then the sheet's own ones
     * it does not hold yet (count 0). Values that differ only in capitals or
     * spacing are one entry, in the spelling most rows use.
     *
     * @return array<string, list<array{value: string, count: int}>> column => options
     */
    public function choices(): array
    {
        if ($this->choiceCache !== null) {
            return $this->choiceCache;
        }
        $out = [];
        $cols = $this->writable();
        foreach ((array) ($this->cfg['lookups'] ?? []) as $name => $seed) {
            $c = $cols[$name] ?? null;
            if ($c === null) {
                continue;
            }
            $byKey = [];
            $stmt = $this->pdo->query('SELECT TRIM(`' . $c['name'] . '`) AS v, COUNT(*) AS n FROM `' . $this->table() . '` WHERE TRIM(`'
                . $c['name'] . "`) <> '' GROUP BY TRIM(`" . $c['name'] . '`) ORDER BY n DESC');
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $key = self::choiceKey((string) $r['v']);
                if (isset($byKey[$key])) {
                    $byKey[$key]['count'] += (int) $r['n'];   // the most used spelling came first and stays
                } else {
                    $byKey[$key] = ['value' => (string) $r['v'], 'count' => (int) $r['n']];
                }
            }
            foreach ((array) $seed as $s) {
                $byKey[self::choiceKey((string) $s)] ??= ['value' => (string) $s, 'count' => 0];
            }
            $list = array_values($byKey);
            usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcasecmp($a['value'], $b['value']));
            $out[$c['name']] = $list;
        }
        return $this->choiceCache = $out;
    }

    private static function choiceKey(string $v): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $v));
    }

    /** A lookup value in its list's spelling ("ngk" -> "NGK"); one not on the list as given. */
    private function canonical(string $col, string $v): string
    {
        $key = self::choiceKey($v);
        try {
            foreach ($this->choices()[$col] ?? [] as $o) {
                if (self::choiceKey($o['value']) === $key) {
                    return $o['value'];
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        return $v;
    }

    /**
     * Apref's Create: what plugdetails says of a Cross Ref No - the brand of
     * the plug columns it is listed in (NGK OEM, Denso Iridium TT, ...) and,
     * from the family columns, its Plug Type (PlugMaster's FAMLINE_PLUGS and
     * FAMLINE_PLUG_TYPES - the rules apref's own fill used). Each only when
     * every column it is in agrees. Reads only.
     *
     * @return array{found: bool, crossrefbrand: string, plugtype: string, where: list<string>}
     */
    public function suggest(string $crossrefno): array
    {
        $out = ['found' => false, 'crossrefbrand' => '', 'plugtype' => '', 'where' => []];
        $code = strtoupper((string) preg_replace('/[\s*]+/u', '', $crossrefno));
        if ($this->id !== 'apref' || strlen($code) < 3) {
            return $out;
        }
        require_once __DIR__ . '/PlugMaster.php';
        $famCols = [];
        foreach ($this->pdo->query('SHOW COLUMNS FROM `' . PlugMaster::FAMLINE_TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $famCols[strtolower((string) $name)] = (string) $name;
        }
        $parts = [];
        $params = [];
        foreach (array_keys(PlugMaster::FAMLINE_PLUGS) as $col) {
            $real = $famCols[strtolower($col)] ?? null;
            if ($real === null || str_contains($real, '`')) {
                continue;
            }
            $parts[] = 'SELECT ' . $this->pdo->quote($col) . " AS col, COUNT(*) AS n FROM `" . PlugMaster::FAMLINE_TABLE
                . "` WHERE REPLACE(REPLACE(UPPER(TRIM(`{$real}`)), ' ', ''), '*', '') = ?";
            $params[] = $code;
        }
        if ($parts === []) {
            return $out;
        }
        $stmt = $this->pdo->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);
        // Rows by brand, and by type (a family column) or none (an OEM column).
        // plugdetails has slips - BKR6E-11, a copper plug, is in 450 NGK OEM
        // cells and 3 Iridium IX ones - so the rows decide, not a single hit.
        $brands = [];
        $types = [];
        $untyped = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $n = (int) $r['n'];
            if ($n === 0) {
                continue;
            }
            $col = (string) $r['col'];
            $b = PlugMaster::FAMLINE_PLUGS[$col];
            $brands[$b] = ($brands[$b] ?? 0) + $n;
            if (isset(PlugMaster::FAMLINE_PLUG_TYPES[$col])) {
                $t = PlugMaster::FAMLINE_PLUG_TYPES[$col];
                $types[$t] = ($types[$t] ?? 0) + $n;
            } else {
                $untyped += $n;
            }
            $out['where'][] = $col;
        }
        $out['found'] = $out['where'] !== [];
        // A brand when one has at least 80% of the rows; a type when the plug
        // is mostly in the family columns and one type has 80% of those.
        $top = static function (array $counts): ?string {
            arsort($counts);
            $total = array_sum($counts);
            $first = array_key_first($counts);
            return $first !== null && $total > 0 && $counts[$first] / $total >= 0.8 ? (string) $first : null;
        };
        $brand = $top($brands);
        if ($brand !== null) {
            $out['crossrefbrand'] = $this->canonical('crossrefbrand', $brand);
        }
        $type = array_sum($types) >= $untyped ? $top($types) : null;
        if ($type !== null) {
            $out['plugtype'] = $this->canonical('plugtype', $type);
        }
        return $out;
    }

    /**
     * Edit's Save: each change {id, set: {column: value}, was: {column: value}}
     * - `was` the value the screen showed. Nothing is written unless every
     * change is right and no row was changed by someone else since: those
     * come back in `conflicts` as they are now.
     *
     * @param mixed $changes
     * @return array{error: ?string, errors: array<string, array<string, string>>, conflicts: list<array<string, string>>,
     *               gone: list<int>, rows: list<array<string, string>>, diffs: array<int, array<string, array{from: string, to: string}>>}
     */
    public function update(mixed $changes): array
    {
        $out = ['error' => null, 'errors' => [], 'conflicts' => [], 'gone' => [], 'rows' => [], 'diffs' => []];
        $idCol = $this->idColumn();
        if ($idCol === null) {
            $out['error'] = 'The ' . $this->label() . ' table has no id: its rows cannot be changed here.';
            return $out;
        }
        if (!is_array($changes) || $changes === []) {
            $out['error'] = 'Nothing is changed.';
            return $out;
        }
        if (count($changes) > self::MAX_FOUND) {
            $out['error'] = 'At most ' . self::MAX_FOUND . ' rows at a time.';
            return $out;
        }
        $cols = $this->writable();
        $plan = [];
        foreach ($changes as $ch) {
            $id = is_array($ch) ? (int) ($ch['id'] ?? 0) : 0;
            if ($id <= 0 || !is_array($ch['set'] ?? null)) {
                $out['error'] = 'A change is not complete: search again, then make it.';
                return $out;
            }
            foreach ($ch['set'] as $name => $raw) {
                $c = $cols[strtolower((string) $name)] ?? null;
                // The note is the system's to write (editedNote()), whatever is sent.
                if ($c === null || strtolower($c['name']) === $this->cfg['note']) {
                    continue;
                }
                [$v, $problem] = $this->clean($c, $raw);
                if ($problem === null && $c['required'] && ($v === null || $v === '')) {
                    $problem = 'is needed';
                }
                if ($problem !== null) {
                    $out['errors'][(string) $id][$c['name']] = $c['name'] . ' ' . $problem;
                    continue;
                }
                $was = $ch['was'][$name] ?? null;
                $plan[$id][$c['name']] = ['to' => $v, 'was' => is_scalar($was) ? trim((string) $was) : ''];
            }
        }
        if ($out['errors'] !== []) {
            $n = count($out['errors']);
            $out['error'] = $n === 1 ? 'One row is not right: nothing was saved.' : $n . ' rows are not right: nothing was saved.';
            return $out;
        }
        if ($plan === []) {
            $out['error'] = 'Nothing is changed.';
            return $out;
        }
        try {
            $this->pdo->beginTransaction();
            $ids = array_keys($plan);
            $stmt = $this->pdo->prepare('SELECT ' . $this->selectList() . ' FROM `' . $this->table() . '` WHERE `' . $idCol . '` IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') FOR UPDATE');
            $stmt->execute($ids);
            $now = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $now[(int) $r[$idCol]] = $r;
            }
            foreach ($ids as $id) {
                if (!isset($now[$id])) {
                    $out['gone'][] = $id;
                    continue;
                }
                foreach ($plan[$id] as $name => $p) {
                    if (trim((string) ($now[$id][$name] ?? '')) !== $p['was']) {
                        $out['conflicts'][] = self::shape($now[$id]);
                        continue 2;
                    }
                }
            }
            // The unique column: not to a value another row holds.
            $u = $this->cfg['unique'];
            $realU = $u !== null ? ($cols[strtolower((string) $u)]['name'] ?? null) : null;
            if ($realU !== null && $out['gone'] === [] && $out['conflicts'] === []) {
                $wanted = [];
                foreach ($plan as $id => $set) {
                    if (isset($set[$realU]) && (string) $set[$realU]['to'] !== '') {
                        $key = self::uniqueKey((string) $set[$realU]['to']);
                        if (isset($wanted[$key])) {
                            $out['errors'][(string) $id][$realU] = $realU . ' ' . $set[$realU]['to'] . ' is given to two rows (id ' . $wanted[$key] . ')';
                        }
                        $wanted[$key] ??= $id;
                    }
                }
                foreach ($this->uniqueTaken(array_map(static fn (int|string $k): string => (string) $k, array_keys($wanted))) as $key => $holder) {
                    $mine = $wanted[$key] ?? null;
                    if ($mine !== null && $holder !== $mine && !isset($plan[$holder][$realU])) {
                        $out['errors'][(string) $mine][$realU] = $realU . ' ' . $plan[$mine][$realU]['to'] . ' is already on file (id ' . $holder . ')';
                    }
                }
            }
            if ($out['gone'] !== [] || $out['conflicts'] !== [] || $out['errors'] !== []) {
                $this->pdo->rollBack();
                $out['error'] = $out['errors'] !== [] ? 'A value is already on file: nothing was saved.'
                    : ($out['conflicts'] !== []
                        ? (count($out['conflicts']) === 1 ? 'One row was' : count($out['conflicts']) . ' rows were') . ' changed by someone else meanwhile: they show as they are now. Nothing was saved - make your changes again.'
                        : 'A row was deleted meanwhile: search again. Nothing was saved.');
                return $out;
            }
            foreach ($plan as $id => $set) {
                $parts = [];
                $params = [];
                foreach ($set as $name => $p) {
                    $before = $now[$id][$name] ?? null;
                    if (($before === null ? null : (string) $before) === ($p['to'] === null ? null : (string) $p['to'])) {
                        continue;
                    }
                    $parts[] = '`' . $name . '` = ?';
                    $params[] = $p['to'];
                    $out['diffs'][$id][$name] = ['from' => $before === null ? '' : (string) $before, 'to' => $p['to'] === null ? '' : (string) $p['to']];
                }
                if ($parts === []) {
                    continue;
                }
                $noteCol = $this->cfg['note'] !== null ? ($cols[$this->cfg['note']] ?? null) : null;
                if ($noteCol !== null) {
                    $before = (string) ($now[$id][$noteCol['name']] ?? '');
                    $note = self::editedNote($before, array_keys($out['diffs'][$id]), $noteCol['max']);
                    $parts[] = '`' . $noteCol['name'] . '` = ?';
                    $params[] = $note;
                    $out['diffs'][$id][$noteCol['name']] = ['from' => $before, 'to' => $note];
                }
                $params[] = $id;
                $this->pdo->prepare('UPDATE `' . $this->table() . '` SET ' . implode(', ', $parts) . ' WHERE `' . $idCol . '` = ?')->execute($params);
            }
            $this->pdo->commit();
            $out['rows'] = $this->rowsByIds(array_keys($plan));
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The changes could not be saved.';
        }
        return $out;
    }

    /**
     * The note of a row changed in Edit: what it said, then the day and the
     * columns changed. An earlier edit's line is replaced, so it does not grow;
     * too long for its column, the list of columns is a count, then what it
     * said before is cut.
     *
     * @param list<string> $names
     */
    public static function editedNote(string $note, array $names, ?int $max): string
    {
        $base = trim((string) preg_replace('/\s*Edited \d{4}-\d{2}-\d{2}: .*$/su', '', $note));
        $head = 'Edited ' . date('Y-m-d') . ': ';
        $tail = $head . implode(', ', $names) . '.';
        $room = $max ?? PHP_INT_MAX;
        if (mb_strlen($tail) > min($room, 140)) {
            $tail = $head . count($names) . ' columns.';
        }
        if ($base === '') {
            return mb_substr($tail, 0, $room);
        }
        $left = $room - mb_strlen($tail) - 1;
        return $left < 1 ? mb_substr($tail, 0, $room) : trim(mb_substr($base, 0, $left)) . ' ' . $tail;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, string>>
     */
    private function rowsByIds(array $ids): array
    {
        $idCol = $this->idColumn();
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
        if ($idCol === null || $ids === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT ' . $this->selectList() . ' FROM `' . $this->table() . '` WHERE `' . $idCol . '` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `' . $idCol . '`');
        $stmt->execute($ids);
        return array_map([self::class, 'shape'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
