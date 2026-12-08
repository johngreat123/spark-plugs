<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/SuppLink.php';

use Medoo\Medoo;

/**
 * A trim save that breaks a rule (a year not created, a reserved or repeated
 * name, a row of another record). Nothing has been written when it is thrown;
 * its code is the HTTP status the endpoint answers with (400, or 409 for rows
 * that changed under the request).
 */
final class TrimRuleError extends \RuntimeException
{
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message, $status);
    }
}

/**
 * Trim/MSRP rows for a vehicle family, in the `vehicleprices` table.
 *
 * A record is one `vfam` + `vfamref` pair. Every year of it exists as at least
 * one row: a year Create Trim made and nobody has given trims yet is a single
 * placeholder row whose trim is 'Incomplete' (user, 2026-11-16). Trims are
 * added on Add Trim, and only to years that exist, so the writes here take the
 * record's rows under lock (SELECT ... FOR UPDATE) inside one transaction.
 */
final class Trim
{
    private Medoo $db;

    /**
     * Whether `vehicleprices.msrp` accepts NULL, or `null` while that is still
     * being asked the first time.
     *
     * Resolved from information_schema rather than assumed, because the same
     * code is deployed against two schemas that disagree here: the development
     * database declares the column nullable, and the production one does not.
     * Writing an unpriced row therefore either works or dies with
     * "Column 'msrp' cannot be null" depending on which host answered, which is
     * the worst way for a schema difference to show up — a save that is only
     * broken for some of the years' rows, on one machine, in production.
     *
     * Asked, not changed: the column is left as the database has it, and only
     * the value this code sends differs. See blankMsrp().
     *
     * Cached per process: the answer cannot change under a running request, and
     * it is asked once per row otherwise.
     */
    private static ?bool $msrpNullable = null;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    /**
     * A VIN or VFAM as a search compares it: capitals, no spaces, no hyphens
     * — GE6-1024563, ge6 1024563 and GE61024563 are the same vehicle. Only
     * the comparison; what is stored keeps its own spelling.
     */
    public static function code(string $s): string
    {
        return strtoupper(preg_replace('/[\s-]+/u', '', $s) ?? '');
    }

    /**
     * SQL for rows whose VIN or VFAM is one of these codes, the way code()
     * compares (VinDetail::codeMatch()).
     *
     * @param array<int, string> $codes
     * @return array{0: string, 1: list<string>} the condition and its parameters
     */
    private static function vinOrVfam(array $codes): array
    {
        $parts = [];
        $params = [];
        foreach ($codes as $code) {
            foreach (['vin', 'vfam'] as $col) {
                [$parts[], $p] = VinDetail::codeMatch($col, $code);
                array_push($params, ...$p);
            }
        }
        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * A blank MSRP, as the column will actually accept it.
     *
     * A trim line-up is worth recording before it is priced — the spread
     * across a generation writes every other year unpriced, and a name typed
     * with no price yet is a real row the operator means to come back to. So
     * "no price" has to be storable, and the only thing standing in the way is
     * a column that will not take NULL.
     *
     * The column is left exactly as the database has it — same type, same
     * nullability, nothing altered. What changes is what this code sends: the
     * schema is asked once what it accepts, and a blank price is written as
     * NULL where NULL is allowed and as 0.00 where it is not. The insert is
     * then accepted either way, which was the whole point — a batch was being
     * lost in full because a few of its rows had no price to put in.
     *
     * @return string|null
     */
    private function blankMsrp()
    {
        if (self::$msrpNullable === null) {
            try {
                $stmt = $this->db->pdo->prepare(
                    // Ignoring case: on Linux hosting the table's real name
                    // may carry capitals this code does not spell.
                    'SELECT `IS_NULLABLE` FROM information_schema.COLUMNS'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND COLUMN_NAME = ?'
                );
                $stmt->execute(['vehicleprices', 'msrp']);
                $v = $stmt->fetchColumn();
                self::$msrpNullable = ($v === false) ? false : (strtoupper((string) $v) === 'YES');
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
                // Unknown schema: assume the stricter of the two, so a row is
                // never rejected for being too careful about NULL.
                self::$msrpNullable = false;
            }
        }

        return self::$msrpNullable ? null : '0.00';
    }

    /** Why wholeMsrp() refused a price. */
    public const MSRP_WHOLE_MESSAGE = 'MSRP is a whole number - no decimals (not 2.5 or 2,5). Type 21990 or 21,990.';

    /**
     * An MSRP as a whole number of digits: "21990", "21,990" (commas only as
     * thousands separators) and a stored "21990.00" all give "21990", blank
     * gives ''. "2.5", "2,5" and anything else that is not a whole number give
     * null - never coerced (stripping the comma would turn "2,5" into 25).
     */
    public static function wholeMsrp(string $raw): ?string
    {
        $s = (string) preg_replace('/\s+/u', '', $raw);
        if ($s === '') {
            return '';
        }
        if (!preg_match('/^(\d+|\d{1,3}(?:,\d{3})+)(?:\.0+)?$/', $s, $m)) {
            return null;
        }
        $d = ltrim(str_replace(',', '', $m[1]), '0');
        return $d === '' ? '0' : $d;
    }

    /**
     * year is the model year this price belongs to — it varies row by row
     * across a generation. genfr/gento are that generation's span, copied from
     * the 3v_supplementary record so a priced row still says which generation it sits
     * in once it is read back on its own.
     */
    private const COLS = ['vin', 'vfam', 'make', 'model', 'vfamref', 'year', 'genfr', 'gento', 'trim', 'msrp', 'transactiondate'];

    // ---- Incomplete years (user, 2026-11-16) --------------------------------
    //
    // A year that exists for a record but has no trims yet is one ordinary row
    // whose trim is PLACEHOLDER: a value, not a column. It is made by Create
    // Trim (createYearPlaceholders()), filled by the first trim Add Trim gives
    // the year, and comes back when the year loses its last trim. Readers leave
    // it out unless they ask for it, so 'Incomplete' is never listed as a trim.

    /** The trim of a year created with no trims yet. */
    public const PLACEHOLDER = 'Incomplete';

    /**
     * The SQL test for a placeholder row, as isPlaceholderTrim() tests a value;
     * NOT (...) is a real trim. The one place the comparison is written in SQL.
     */
    public const PLACEHOLDER_SQL = "LOWER(TRIM(`trim`)) = 'incomplete'";

    /** Said when someone types the placeholder as a trim name. */
    public const RESERVED_MESSAGE = "'Incomplete' is reserved. Enter the real trim name.";

    /** The SQL test for a real trim (not a placeholder). */
    private static function realSql(): string
    {
        return 'NOT (' . self::PLACEHOLDER_SQL . ')';
    }

    /** Whether a trim value is the placeholder: 'Incomplete' in any case, spaces around it aside. */
    public static function isPlaceholderTrim(string $t): bool
    {
        return strtolower(trim($t)) === 'incomplete';
    }

    /** A name no one may give a trim: the placeholder, however it is spaced (" in complete "). */
    public static function isReservedTrim(string $t): bool
    {
        return self::isPlaceholderTrim((string) preg_replace('/\s+/u', '', $t));
    }

    /**
     * Whether a VIN belongs to a family: longer than the VFAM, and starting with
     * it - up to its first wildcard ('*'), capitals, spaces and hyphens aside.
     * A record with no VIN takes the VIN it was searched by only on this test.
     */
    public static function vinOfFamily(string $vin, string $vfam): bool
    {
        $v = self::code(ltrim(trim($vin), '*'));
        $f = self::code(trim($vfam));
        $star = strpos($f, '*');
        $prefix = $star === false ? $f : substr($f, 0, $star);
        return $prefix !== '' && strlen($v) > strlen($prefix) && strlen(trim($vin)) <= 64
            && strncmp($v, $prefix, strlen($prefix)) === 0;
    }

    /** The VIN a record's rows already carry, '' when none does. */
    private static function rowsVin(array $rows): string
    {
        foreach ($rows as $r) {
            $v = trim((string) ($r['vin'] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * The VIN new rows of a record are written with. A record's rows keep one
     * VIN (2026-11-17): once its rows carry one, rows added later carry it too
     * - also when the record was reached through another VIN mapped to it by
     * the same VFAM and VFAM Ref - so an exact search for that VIN finds them
     * all. A record with no rows yet takes its own VIN (else the one searched).
     */
    private static function recordVin(string $own, array $lockedRows): string
    {
        $onRows = self::rowsVin($lockedRows);
        return $onRows !== '' ? $onRows : $own;
    }

    /**
     * The vehicle a record's new rows are written with: the VIN, make and model
     * its rows hold. Supplementary's, where it holds others by now, are taken
     * by all its rows together, when the user ticks them (takeSupplementary()).
     *
     * @param array<string, string> $rec
     * @param array<int, array<string, mixed>> $lockedRows
     * @return array<string, string>
     */
    private static function asRows(array $rec, array $lockedRows): array
    {
        $rec['vin'] = self::recordVin($rec['vin'], $lockedRows);
        foreach (['make', 'model'] as $k) {
            foreach ($lockedRows as $r) {
                if (trim((string) ($r[$k] ?? '')) !== '') {
                    $rec[$k] = trim((string) $r[$k]);
                    break;
                }
            }
        }
        return $rec;
    }

    /** The connection the writes below take, for a caller that must pass it in. */
    public function pdo(): \PDO
    {
        return $this->db->pdo;
    }

    /**
     * A record as the writes take it: the vehicle columns every row carries and
     * its year range, which has to be whole (four digits each, From <= To).
     *
     * @param array<string, mixed> $r
     * @return array{vin:string, vfam:string, make:string, model:string, vfamref:string, genfr:string, gento:string}
     */
    private static function recordOf(array $r): array
    {
        $rec = [];
        foreach (['vin', 'vfam', 'make', 'model', 'vfamref', 'genfr', 'gento'] as $k) {
            $rec[$k] = trim((string) ($r[$k] ?? ''));
        }
        if ($rec['vfam'] === '') {
            throw new TrimRuleError('VFAM is required — search a VIN first.');
        }
        if (!preg_match('/^\d{4}$/', $rec['genfr']) || !preg_match('/^\d{4}$/', $rec['gento'])) {
            throw new TrimRuleError('This record has no whole year range (Year From and Year To, four digits each). Add its years first.');
        }
        if ((int) $rec['genfr'] > (int) $rec['gento']) {
            throw new TrimRuleError('Year From (' . $rec['genfr'] . ') is after Year To (' . $rec['gento'] . ').');
        }
        if ((int) $rec['gento'] - (int) $rec['genfr'] > 60) {
            throw new TrimRuleError('A range of ' . ((int) $rec['gento'] - (int) $rec['genfr'] + 1) . ' years is longer than any generation this screen will write.');
        }
        return $rec;
    }

    /**
     * A trim name as saved: spaces trimmed, at most 64 characters, never the
     * placeholder. '' is returned as '' - whether blank is allowed is the
     * caller's call.
     */
    private static function validName(string $raw, string $where): string
    {
        $name = trim($raw);
        if ($name !== '' && self::isReservedTrim($name)) {
            throw new TrimRuleError(self::RESERVED_MESSAGE);
        }
        if (mb_strlen($name) > 64) {
            throw new TrimRuleError($where . ': the trim name is longer than the 64 characters the column holds.');
        }
        return $name;
    }

    /** A price as saved: a whole number, 0 or more, that fits decimal(14,2); '' is no price (NULL). */
    private static function validMsrp(string $raw, string $where): string
    {
        $m = self::wholeMsrp($raw);
        if ($m === null) {
            throw new TrimRuleError($where . ': ' . self::MSRP_WHOLE_MESSAGE);
        }
        if (strlen($m) > 12) {
            throw new TrimRuleError($where . ': the MSRP is more than the column holds (12 digits).');
        }
        return $m;
    }

    /** "Year 2025 has" / "Years 2024 and 2025 have". */
    private static function yearsHave(array $years): string
    {
        sort($years);
        $n = count($years);
        $list = $n === 1 ? (string) $years[0]
            : implode(', ', array_slice($years, 0, $n - 1)) . ' and ' . $years[$n - 1];
        return ($n === 1 ? 'Year ' : 'Years ') . $list . ($n === 1 ? ' has' : ' have');
    }

    /**
     * A record's rows, locked until the transaction ends. The record is
     * `vfam` + `vfamref`; idx_vfam keeps the lock to that family.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lockRecord(\PDO $db, string $vfam, string $vfamref): array
    {
        $stmt = $db->prepare(
            'SELECT `id`, `vin`, `vfam`, `vfamref`, `make`, `model`, `year`, `trim`, `msrp`, `genfr`, `gento`
             FROM `vehicleprices` WHERE `vfam` = ? AND `vfamref` = ? ORDER BY `id` FOR UPDATE'
        );
        $stmt->execute([$vfam, $vfamref]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Gives a record its years, each as one placeholder row (trim 'Incomplete',
     * no price): Create Trim's whole job, and Add Trim's answer to years the
     * record's range has and vehicleprices does not.
     *
     * One transaction. The record's rows are locked; a year that already has
     * any row is skipped; every other year gets its placeholder; either all of
     * them are written or none. Permission and CSRF are checked by the endpoint
     * before this runs (TrimController::createYears(), and index.php for every
     * /api/trim/ write). One audit entry names the years created and skipped.
     *
     * @param array<string, mixed>     $record vin, vfam, make, model, vfamref, genfr, gento
     * @param array<int, int|string>   $years
     * @return array{created: list<string>, skipped: list<string>, ids: list<int>}
     */
    public function createYearPlaceholders(\PDO $db, array $record, array $years): array
    {
        $rec = self::recordOf($record);
        $lo = (int) $rec['genfr'];
        $hi = (int) $rec['gento'];

        $want = [];
        foreach ($years as $y) {
            $s = trim((string) $y);
            if (!preg_match('/^\d{4}$/', $s)) {
                throw new TrimRuleError('"' . $s . '" is not a four-digit year.');
            }
            $n = (int) $s;
            if ($n < $lo || $n > $hi) {
                throw new TrimRuleError('Year ' . $n . ' is outside this record’s range ' . $lo . '–' . $hi . '.');
            }
            $want[$n] = true;
        }
        if ($want === []) {
            throw new TrimRuleError('Choose at least one year to create.');
        }
        $want = array_keys($want);
        sort($want);

        $created = [];
        $skipped = [];
        $db->beginTransaction();
        try {
            $have = [];
            $locked = $this->lockRecord($db, $rec['vfam'], $rec['vfamref']);
            foreach ($locked as $row) {
                $have[trim((string) $row['year'])] = true;
            }
            $rec = self::asRows($rec, $locked);
            $rows = [];
            foreach ($want as $y) {
                $year = (string) $y;
                if (isset($have[$year])) {
                    $skipped[] = $year;
                    continue;
                }
                $rows[] = $rec + ['year' => $year, 'trim' => self::PLACEHOLDER, 'msrp' => ''];
                $created[] = $year;
            }
            $ids = $this->insertInto($db, $rows);
            // The record's range onto its other rows, as every Add Trim save does.
            if ($ids !== []) {
                $this->stampGeneration($db, $rec['vfam'], $rec['vfamref'], $rec['genfr'], $rec['gento']);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        ActivityLog::record('trim_years_created', 'vehicleprices', null, [
            'vfam' => $rec['vfam'], 'vfamref' => $rec['vfamref'],
            'created' => $created, 'skipped' => $skipped, 'ids' => $ids,
        ]);

        return ['created' => $created, 'skipped' => $skipped, 'ids' => $ids];
    }

    /**
     * Trims for the years of a record's range that have none (user,
     * 2026-11-18): its range was changed on Supplementary Edit or Add Trim,
     * and the operator chose to "add trims for the new year(s)". One
     * transaction, the record's rows locked.
     *
     *  - Only years inside genfr–gento (four digits each) are taken.
     *  - A year that already has a trim (any row that is not the placeholder)
     *    is left exactly as it is and reported: nothing is written twice.
     *  - $from, a year of this record with named trims: its names - not its
     *    prices, each year's MSRP is its own and is entered on Add MSRP - go
     *    into every year chosen. A year whose only row is its placeholder has
     *    that row filled by the first name; the rest are inserted.
     *  - $from '': a year with no row gets its placeholder (trim 'Incomplete'),
     *    as Create Trim makes it; a year already Incomplete is left as it is.
     *
     * @param array<string, mixed>   $record vin, vfam, make, model, vfamref, genfr, gento
     * @param array<int, int|string> $years
     * @return array{created: list<string>, named: list<string>, kept: list<string>, waiting: list<string>, names: list<string>, ids: list<int>, filled: list<int>}
     */
    public function addRangeTrims(\PDO $db, array $record, array $years, string $from): array
    {
        $rec = self::recordOf($record);
        $lo = (int) $rec['genfr'];
        $hi = (int) $rec['gento'];

        $want = [];
        foreach ($years as $y) {
            $s = trim((string) $y);
            if (!preg_match('/^\d{4}$/', $s)) {
                throw new TrimRuleError('"' . $s . '" is not a four-digit year.');
            }
            $n = (int) $s;
            if ($n < $lo || $n > $hi) {
                throw new TrimRuleError('Year ' . $n . ' is outside this record’s range ' . $lo . '–' . $hi . '.');
            }
            $want[$n] = true;
        }
        if ($want === []) {
            throw new TrimRuleError('Choose at least one year to add trims to.');
        }
        $want = array_keys($want);
        sort($want);
        $from = trim($from);
        if ($from !== '' && !preg_match('/^\d{4}$/', $from)) {
            throw new TrimRuleError('The trim names are copied from a year: "' . $from . '" is not one.');
        }

        $created = [];
        $named = [];
        $kept = [];
        $waiting = [];
        $names = [];
        $db->beginTransaction();
        try {
            $locked = $this->lockRecord($db, $rec['vfam'], $rec['vfamref']);
            $real = [];
            $placeholder = [];
            $seen = [];
            foreach ($locked as $r) {
                $y = trim((string) $r['year']);
                $t = trim((string) $r['trim']);
                if (self::isPlaceholderTrim($t)) {
                    $placeholder[$y] = $placeholder[$y] ?? (int) $r['id'];
                    continue;
                }
                $real[$y] = true;
                if ($from !== '' && $y === $from && $t !== '' && !isset($seen[mb_strtolower($t)])) {
                    $seen[mb_strtolower($t)] = true;
                    $names[] = $t;
                }
            }
            if ($from !== '' && $names === []) {
                throw new TrimRuleError($from . ' has no named trims on this record to copy. Pick another year, or none.', 409);
            }
            $rec = self::asRows($rec, $locked);

            $inserts = [];
            $fills = [];
            foreach ($want as $n) {
                $y = (string) $n;
                if (isset($real[$y])) {
                    $kept[] = $y;
                    continue;
                }
                if ($names === []) {
                    if (isset($placeholder[$y])) {
                        $waiting[] = $y;
                        continue;
                    }
                    $inserts[] = $rec + ['year' => $y, 'trim' => self::PLACEHOLDER, 'msrp' => ''];
                    $created[] = $y;
                    continue;
                }
                $list = $names;
                if (isset($placeholder[$y])) {
                    $fills[] = ['id' => $placeholder[$y], 'trim' => array_shift($list)];
                }
                foreach ($list as $t) {
                    $inserts[] = $rec + ['year' => $y, 'trim' => $t, 'msrp' => ''];
                }
                $named[] = $y;
            }

            $blank = $this->blankMsrp();
            $set = $db->prepare('UPDATE `vehicleprices` SET `trim` = ?, `msrp` = ? WHERE `id` = ?');
            $filled = [];
            foreach ($fills as $f) {
                $set->execute([$f['trim'], $blank, $f['id']]);
                $filled[] = $f['id'];
            }
            $ids = $this->insertInto($db, $inserts);
            // The record's range onto all its rows, and its VIN onto any saved
            // without one - as Add Trim's save does.
            if ($ids !== [] || $filled !== []) {
                $this->stampGeneration($db, $rec['vfam'], $rec['vfamref'], $rec['genfr'], $rec['gento']);
                if ($rec['vin'] !== '') {
                    $db->prepare("UPDATE `vehicleprices` SET `vin` = ? WHERE `vfam` = ? AND `vfamref` = ? AND TRIM(`vin`) = ''")
                        ->execute([$rec['vin'], $rec['vfam'], $rec['vfamref']]);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        if ($ids !== [] || $filled !== []) {
            ActivityLog::record('trim_range_years', 'vehicleprices', null, [
                'vfam' => $rec['vfam'], 'vfamref' => $rec['vfamref'], 'range' => $lo . '-' . $hi,
                'from' => $from, 'named' => $named, 'created' => $created, 'kept' => $kept,
                'ids' => $ids, 'filled' => $filled,
            ]);
        }

        return ['created' => $created, 'named' => $named, 'kept' => $kept, 'waiting' => $waiting,
            'names' => $names, 'ids' => $ids, 'filled' => $filled];
    }

    /**
     * Add Trim's save: new trims into years the record already has, and edits
     * to its rows by id - one transaction, the record locked, every rule
     * checked before anything is written.
     *
     *  - A line's year must already have a row for this record (Create Trim
     *    made it) and lie inside genfr–gento. This is what makes adding a trim
     *    to a year with no Incomplete row impossible, whoever sends the request.
     *  - A name: trimmed, not 'Incomplete', at most 64 characters, not twice
     *    in one year in the request. A name the year already holds (case
     *    aside) is skipped and reported, never written twice.
     *  - A price: a whole number, 0 or more, blank = NULL, fits decimal(14,2).
     *  - Either may be blank (user, 2026-11-17): a line with a price and no
     *    name is saved as a trim with no name yet. Both blank only when
     *    $blankOk - the user answered Yes to "Do you wish to save?" (user,
     *    2026-11-18): the line is a trim with no name and no price yet.
     *  - In a year whose only row is its placeholder, the first new trim fills
     *    that row (UPDATE by id); the rest are inserted. A placeholder someone
     *    else filled meanwhile is seen under the lock, so the line is inserted.
     *  - An edit is by id, and only to a row of this record. A saved trim is not
     *    renamed to blank - unless $blankOk (asked first on screen). A
     *    placeholder given a price and no name becomes a trim with no name yet
     *    and that price.
     *
     * @param array<string, mixed>              $record vin, vfam, make, model, vfamref, genfr, gento
     * @param array<int, array<string, mixed>>  $lines  {year, trim, msrp}
     * @param array<int, array<string, mixed>>  $edits  {id, trim, msrp}
     * @return array{inserted: list<int>, filled: list<int>, updated: list<int>, skipped: list<array{year:string, trim:string}>, years: list<string>}
     */
    public function saveRecordTrims(\PDO $db, array $record, array $lines, array $edits, bool $blankOk = false): array
    {
        $rec = self::recordOf($record);
        $lo = (int) $rec['genfr'];
        $hi = (int) $rec['gento'];

        // The request, checked whole before the record is read.
        $new = [];
        $inRequest = [];
        foreach (array_values($lines) as $i => $line) {
            if (!is_array($line)) {
                continue;
            }
            $year = trim((string) ($line['year'] ?? ''));
            if (!preg_match('/^\d{4}$/', $year)) {
                throw new TrimRuleError('Line ' . ($i + 1) . ' has no year.');
            }
            $where = 'Line ' . ($i + 1) . ' (' . $year . ')';
            $name = self::validName((string) ($line['trim'] ?? ''), $where);
            $msrp = self::validMsrp((string) ($line['msrp'] ?? ''), $name === '' ? $where : '“' . $name . '” (' . $year . ')');
            if ($name === '' && $msrp === '' && !$blankOk) {
                throw new TrimRuleError($where . ' has no trim name and no MSRP. Type either one, or bin the line.');
            }
            if ($name !== '') {
                $key = $year . '|' . mb_strtolower($name);
                if (isset($inRequest[$key])) {
                    throw new TrimRuleError('Two lines in ' . $year . ' are both “' . $name . '”. A year cannot hold a trim twice.');
                }
                $inRequest[$key] = true;
            }
            $new[] = ['year' => $year, 'trim' => $name, 'msrp' => $msrp];
        }
        $change = [];
        foreach ($edits as $edit) {
            if (!is_array($edit) || (int) ($edit['id'] ?? 0) <= 0) {
                continue;
            }
            $id = (int) $edit['id'];
            $change[$id] = [
                'id'   => $id,
                'trim' => self::validName((string) ($edit['trim'] ?? ''), 'An edited row'),
                'msrp' => self::validMsrp((string) ($edit['msrp'] ?? ''), 'An edited row'),
            ];
        }
        if ($new === [] && $change === []) {
            throw new TrimRuleError('Nothing to save — add a trim, or edit one.');
        }

        $blank = $this->blankMsrp();
        $db->beginTransaction();
        try {
            $byId = [];
            $idsByYear = [];
            $locked = $this->lockRecord($db, $rec['vfam'], $rec['vfamref']);
            foreach ($locked as $r) {
                $byId[(int) $r['id']] = $r;
                $idsByYear[trim((string) $r['year'])][] = (int) $r['id'];
            }
            $rec = self::asRows($rec, $locked);

            // A trim goes only into a year this record has.
            $outside = [];
            $missing = [];
            foreach ($new as $l) {
                $y = (int) $l['year'];
                if (!isset($idsByYear[$l['year']])) {
                    $missing[$y] = true;
                } elseif ($y < $lo || $y > $hi) {
                    $outside[$y] = true;
                }
            }
            // A year with no row is the first thing said, in or out of range.
            if ($missing !== []) {
                throw new TrimRuleError(self::yearsHave(array_keys($missing)) . ' not been created. Create '
                    . (count($missing) === 1 ? 'it' : 'them') . ' on Create Trim first.');
            }
            if ($outside !== []) {
                throw new TrimRuleError(self::yearsHave(array_keys($outside)) . ' no place in this record’s range ' . $lo . '–' . $hi . '.');
            }

            // Each row's name once the edits apply.
            $name = [];
            foreach ($byId as $id => $r) {
                $name[$id] = trim((string) $r['trim']);
            }
            $updates = [];
            foreach ($change as $id => $c) {
                if (!isset($byId[$id])) {
                    throw new TrimRuleError('A row you edited is not one of this record’s rows. Search the record again; nothing was changed.', 409);
                }
                $old = $name[$id];
                $year = trim((string) $byId[$id]['year']);
                $was = self::isPlaceholderTrim($old);
                $to = $c['trim'];
                if ($to === '') {
                    if (!$was && $old !== '' && !$blankOk) {
                        throw new TrimRuleError('“' . $old . '” (' . $year . ') cannot be left without a name. Enter the trim name.');
                    }
                    // The placeholder priced with no name is a trim with no name
                    // yet (user, 2026-11-17), as is a saved trim whose name was
                    // cleared and saved after asking ($blankOk); a placeholder
                    // with neither stays as it is.
                    $to = $was ? ($c['msrp'] !== '' ? '' : $old) : '';
                }
                if (self::isPlaceholderTrim($to) && $c['msrp'] !== '') {
                    throw new TrimRuleError('A price needs a real trim: name ' . $year . '’s Incomplete row first.');
                }
                $stored = $byId[$id]['msrp'] === null ? '' : (string) self::wholeMsrp((string) $byId[$id]['msrp']);
                $name[$id] = $to;
                if ($to === $old && $c['msrp'] === $stored) {
                    continue;   // as it is on file
                }
                $updates[$id] = ['id' => $id, 'trim' => $to, 'msrp' => $c['msrp'], 'fill' => $was && !self::isPlaceholderTrim($to)];
            }

            // A year holds a name once, edits applied.
            $taken = [];   // year => lower name => id
            foreach ($byId as $id => $r) {
                $n = $name[$id];
                if ($n === '' || self::isPlaceholderTrim($n)) {
                    continue;
                }
                $y = trim((string) $r['year']);
                $k = mb_strtolower($n);
                if (isset($taken[$y][$k]) && (isset($updates[$id]) || isset($updates[$taken[$y][$k]]))) {
                    throw new TrimRuleError($y . ' already has “' . $n . '”. A year cannot hold a trim twice.');
                }
                $taken[$y][$k] = $id;
            }

            // Years whose only rows are placeholders: the first new trim fills one.
            $free = [];
            foreach ($idsByYear as $y => $ids) {
                $real = false;
                $ph = 0;
                foreach ($ids as $id) {
                    if (self::isPlaceholderTrim($name[$id])) {
                        $ph = $ph ?: $id;
                    } else {
                        $real = true;
                    }
                }
                if ($ph && !$real) {
                    $free[(string) $y] = $ph;
                }
            }
            $skipped = [];
            $fills = [];
            $inserts = [];
            $touched = [];
            foreach ($new as $l) {
                $y = $l['year'];
                // A line with no name never clashes with another.
                if ($l['trim'] !== '') {
                    $k = mb_strtolower($l['trim']);
                    if (isset($taken[$y][$k])) {
                        $skipped[] = ['year' => $y, 'trim' => $l['trim']];
                        continue;
                    }
                    $taken[$y][$k] = -1;
                }
                $touched[$y] = true;
                if (isset($free[$y])) {
                    $fills[] = ['id' => $free[$y], 'trim' => $l['trim'], 'msrp' => $l['msrp']];
                    unset($free[$y]);
                    continue;
                }
                $inserts[] = $rec + $l;
            }

            $set = $db->prepare('UPDATE `vehicleprices` SET `trim` = ?, `msrp` = ? WHERE `id` = ?');
            $updated = [];
            $filled = [];
            foreach ($updates as $u) {
                $set->execute([$u['trim'], $u['msrp'] === '' ? $blank : $u['msrp'], $u['id']]);
                if ($u['fill']) {
                    $filled[] = $u['id'];
                } else {
                    $updated[] = $u['id'];
                }
                $touched[trim((string) $byId[$u['id']]['year'])] = true;
            }
            foreach ($fills as $f) {
                $set->execute([$f['trim'], $f['msrp'] === '' ? $blank : $f['msrp'], $f['id']]);
                $filled[] = $f['id'];
            }
            $inserted = $this->insertInto($db, $inserts);
            // The record's range onto its rows, as every Add Trim save has done,
            // and its VIN onto any of them saved without one.
            if ($inserted !== [] || $filled !== []) {
                $this->stampGeneration($db, $rec['vfam'], $rec['vfamref'], $rec['genfr'], $rec['gento']);
                if ($rec['vin'] !== '') {
                    $db->prepare("UPDATE `vehicleprices` SET `vin` = ? WHERE `vfam` = ? AND `vfamref` = ? AND TRIM(`vin`) = ''")
                        ->execute([$rec['vin'], $rec['vfam'], $rec['vfamref']]);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $years = array_map('strval', array_keys($touched));
        sort($years);
        return ['inserted' => $inserted, 'filled' => $filled, 'updated' => $updated, 'skipped' => $skipped, 'years' => $years];
    }

    /**
     * Edit Trim, Add MSRP and a row's bin: rows changed and rows deleted by id,
     * in one transaction with the records they belong to locked.
     *
     *  - $owns(row) decides whether a row belongs to the record the request
     *    named; one that does not stops the whole request.
     *  - A name: never 'Incomplete'; a saved trim is not renamed to blank -
     *    unless $blankOk, the user having answered Yes to "Do you wish to
     *    save?" (user, 2026-11-18); no name twice in one year. A placeholder
     *    takes no price until named.
     *  - Deleting a year's last real trim turns it back into the placeholder
     *    (trim 'Incomplete', no price) instead, so the year stays created.
     *  - Deleting a placeholder (its bin, user 2026-11-18) takes its year away:
     *    the rows of that year named go with it and, with none left, the year
     *    is no longer created (it shows as "not created" and can be created
     *    again).
     *
     * @param array<int, array<string, mixed>> $changes {id, trim?, msrp?}, msrp already whole or ''
     * @param array<int, int>                  $deletes
     * @param callable(array<string, mixed>): bool $owns
     * @return array{rows:int, trims:int, deleted:list<int>, reverted:list<int>, revertedYears:list<string>, removedYears:list<string>, updated:list<int>}
     */
    public function changeRows(\PDO $db, array $changes, array $deletes, callable $owns, bool $blankOk = false): array
    {
        $deletes = array_values(array_unique(array_filter(array_map('intval', $deletes), static fn (int $v): bool => $v > 0)));
        $ids = $deletes;
        foreach ($changes as $c) {
            $ids[] = (int) $c['id'];
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            throw new TrimRuleError('Nothing to save.');
        }

        $blank = $this->blankMsrp();
        $db->beginTransaction();
        try {
            $marks = rtrim(str_repeat('?,', count($ids)), ',');
            $stmt = $db->prepare("SELECT `id`, `vin`, `vfam`, `vfamref`, `year`, `trim` FROM `vehicleprices` WHERE `id` IN ({$marks}) FOR UPDATE");
            $stmt->execute($ids);
            $named = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if (count($named) !== count($ids)) {
                throw new TrimRuleError('Some of these rows are no longer on file. Search the record again to see what it holds now.', 409);
            }
            // Every row of each record named, locked: what else its years hold.
            $all = [];
            $locked = [];
            foreach ($named as $row) {
                if (!$owns($row)) {
                    throw new TrimRuleError('A row in this save belongs to a different record. Nothing was changed.');
                }
                $rk = (string) $row['vfam'] . "\0" . (string) $row['vfamref'];
                if (isset($locked[$rk])) {
                    continue;
                }
                $locked[$rk] = true;
                foreach ($this->lockRecord($db, (string) $row['vfam'], (string) $row['vfamref']) as $r) {
                    $all[(int) $r['id']] = $r;
                }
            }
            $yearKey = static fn (array $r): string => strtoupper(trim((string) $r['vfam'])) . "\0" . trim((string) $r['vfamref']) . "\0" . trim((string) $r['year']);
            $name = [];
            foreach ($all as $id => $r) {
                $name[$id] = trim((string) $r['trim']);
            }

            // The changes, checked. A name counts as renamed only when it moves.
            $plan = [];
            $renamed = [];
            foreach ($changes as $c) {
                $id = (int) $c['id'];
                $row = $all[$id] ?? null;
                if ($row === null) {
                    throw new TrimRuleError('Some of these rows are no longer on file. Search the record again to see what it holds now.', 409);
                }
                $old = $name[$id];
                $year = trim((string) $row['year']);
                $p = ['id' => $id];
                if (array_key_exists('trim', $c)) {
                    $to = self::validName((string) $c['trim'], $year);
                    if ($to === '') {
                        $placeholder = self::isPlaceholderTrim($old);
                        if (!$placeholder && $old !== '' && !$blankOk) {
                            throw new TrimRuleError('“' . $old . '” (' . $year . ') cannot be left without a name. Enter the trim name.');
                        }
                        // A placeholder left blank stays as it is; a saved trim
                        // cleared after asking has no name now.
                        $to = $placeholder ? $old : '';
                    }
                    $name[$id] = $to;
                    $p['trim'] = $to;
                    if ($to !== $old) {
                        $renamed[$id] = true;
                    }
                }
                if (array_key_exists('msrp', $c)) {
                    if (self::isPlaceholderTrim($name[$id]) && (string) $c['msrp'] !== '') {
                        throw new TrimRuleError('A price needs a real trim: ' . $year . ' is Incomplete. Give it a trim name first (Edit Trim with Trim, or Add Trim).');
                    }
                    $p['msrp'] = (string) $c['msrp'];
                }
                $plan[] = $p;
            }
            $taken = [];
            foreach ($all as $id => $r) {
                $n = $name[$id];
                if ($n === '' || self::isPlaceholderTrim($n) || in_array($id, $deletes, true)) {
                    continue;
                }
                $k = $yearKey($r) . "\0" . mb_strtolower($n);
                if (isset($taken[$k]) && (isset($renamed[$id]) || isset($renamed[$taken[$k]]))) {
                    throw new TrimRuleError(trim((string) $r['year']) . ' already has “' . $n . '”. A year cannot hold a trim twice.');
                }
                $taken[$k] = $id;
            }

            // The deletes. A year whose placeholder is deleted goes (the year is
            // taken away); otherwise a year never loses its last row - its last
            // real trim turns back into the placeholder.
            $byYear = [];
            foreach ($all as $id => $r) {
                $byYear[$yearKey($r)][] = $id;
            }
            $drop = [];
            $revert = [];
            $revertedYears = [];
            $removedYears = [];
            $doomed = array_flip($deletes);
            $takeYear = [];
            foreach ($deletes as $id) {
                if (self::isPlaceholderTrim($name[$id])) {
                    $takeYear[$yearKey($all[$id])] = true;
                }
            }
            $seenYear = [];
            foreach ($deletes as $id) {
                $yk = $yearKey($all[$id]);
                if (isset($seenYear[$yk])) {
                    continue;
                }
                $seenYear[$yk] = true;
                $gone = array_values(array_filter($byYear[$yk], static fn (int $x): bool => isset($doomed[$x])));
                $left = array_values(array_filter($byYear[$yk], static fn (int $x): bool => !isset($doomed[$x])));
                if ($left === [] && isset($takeYear[$yk])) {
                    $removedYears[] = trim((string) $all[$id]['year']);
                } elseif ($left === []) {
                    sort($gone);
                    $keep = array_shift($gone);
                    $revert[] = $keep;
                    $revertedYears[] = trim((string) $all[$keep]['year']);
                }
                foreach ($gone as $x) {
                    $drop[] = $x;
                }
            }

            $priceOnly = $db->prepare('UPDATE `vehicleprices` SET `msrp` = ? WHERE `id` = ?');
            $both = $db->prepare('UPDATE `vehicleprices` SET `msrp` = ?, `trim` = ? WHERE `id` = ?');
            $nameOnly = $db->prepare('UPDATE `vehicleprices` SET `trim` = ? WHERE `id` = ?');
            $n = 0;
            $t = 0;
            $updated = [];
            // What each row's save changed (year, trim and MSRP, old -> new),
            // for the activity log (2026-11-30).
            $changed = [];
            foreach ($plan as $p) {
                if (in_array($p['id'], $deletes, true)) {
                    continue;
                }
                $was = $all[$p['id']];
                $diff = [];
                if (array_key_exists('trim', $p) && trim((string) $was['trim']) !== (string) $p['trim']) {
                    $diff['trim'] = ['from' => trim((string) $was['trim']), 'to' => (string) $p['trim']];
                }
                if (array_key_exists('msrp', $p) && trim((string) $was['msrp']) !== ($p['msrp'] === '' ? (string) $blank : $p['msrp'])) {
                    $diff['msrp'] = ['from' => trim((string) $was['msrp']), 'to' => $p['msrp'] === '' ? (string) $blank : $p['msrp']];
                }
                if ($diff !== [] && count($changed) < 60) {
                    $changed[] = ['year' => trim((string) $was['year'])] + $diff;
                }
                if (array_key_exists('msrp', $p)) {
                    $m = $p['msrp'] === '' ? $blank : $p['msrp'];
                    if (array_key_exists('trim', $p)) {
                        $both->execute([$m, $p['trim'], $p['id']]);
                        $t++;
                    } else {
                        $priceOnly->execute([$m, $p['id']]);
                    }
                } elseif (array_key_exists('trim', $p)) {
                    $nameOnly->execute([$p['trim'], $p['id']]);
                    $t++;
                } else {
                    continue;
                }
                $n++;
                $updated[] = $p['id'];
            }
            foreach ($revert as $id) {
                $both->execute([$blank, self::PLACEHOLDER, $id]);
            }
            if ($drop !== []) {
                $marks = rtrim(str_repeat('?,', count($drop)), ',');
                $db->prepare("DELETE FROM `vehicleprices` WHERE `id` IN ({$marks})")->execute($drop);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        sort($removedYears);
        $first = $all[$ids[0]] ?? [];
        return ['rows' => $n, 'trims' => $t, 'deleted' => $drop, 'reverted' => $revert, 'revertedYears' => $revertedYears,
            'removedYears' => $removedYears, 'updated' => $updated, 'changes' => $changed,
            'vin' => trim((string) ($first['vin'] ?? '')), 'vfam' => trim((string) ($first['vfam'] ?? '')), 'vfamref' => trim((string) ($first['vfamref'] ?? ''))];
    }

    /**
     * A record's rows, placeholders included, and how its years stand: the
     * answer the writes above send back.
     *
     * @return array{rows: array<int, array<string, mixed>>, incomplete: list<string>, missing: list<string>}
     */
    public function recordState(string $vfam, string $vfamref, string $genfr, string $gento): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`, `year`, `genfr`, `gento`, `trim`, `msrp`
             FROM `vehicleprices` WHERE `vfam` = ? AND `vfamref` = ? ORDER BY CAST(`year` AS UNSIGNED), `id`'
        );
        $stmt->execute([$vfam, $vfamref]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $real = [];
        $have = [];
        foreach ($rows as $r) {
            $y = trim((string) $r['year']);
            $have[$y] = true;
            if (!self::isPlaceholderTrim((string) $r['trim'])) {
                $real[$y] = true;
            }
        }
        $incomplete = [];
        $missing = [];
        $lo = (int) $genfr;
        $hi = (int) $gento;
        if ($lo > 0 && $hi >= $lo && $hi - $lo <= 60) {
            for ($y = $lo; $y <= $hi; $y++) {
                $s = (string) $y;
                if (!isset($have[$s])) {
                    $missing[] = $s;
                } elseif (!isset($real[$s])) {
                    $incomplete[] = $s;
                }
            }
        }
        return ['rows' => $rows, 'incomplete' => $incomplete, 'missing' => $missing];
    }

    /**
     * A record's generation onto all its rows. Each row carries it, so years
     * added to a longer run must not leave the older rows saying the old one.
     */
    private function stampGeneration(\PDO $db, string $vfam, string $vfamref, string $genfr, string $gento): void
    {
        $db->prepare(
            'UPDATE `vehicleprices` SET `genfr` = ?, `gento` = ? WHERE `vfam` = ? AND `vfamref` = ? AND (`genfr` <> ? OR `gento` <> ?)'
        )->execute([$genfr, $gento, $vfam, $vfamref, $genfr, $gento]);
    }

    /**
     * The insert loop, without a transaction of its own: every caller is
     * already inside one. Columns as Create Trim has always written them -
     * transactiondate stamped here, datasource / note / personel left to their
     * defaults (0, NULL, NULL).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<int>
     */
    private function insertInto(\PDO $pdo, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $blank = $this->blankMsrp();

        $sql = 'INSERT INTO `vehicleprices` (`' . implode('`,`', self::COLS) . '`) VALUES ('
            . rtrim(str_repeat('?,', count(self::COLS)), ',') . ')';
        $stmt = $pdo->prepare($sql);

        $ids = [];
        foreach ($rows as $row) {
            $params = [];
            foreach (self::COLS as $col) {
                if ($col === 'transactiondate') {
                    // Stamped fresh per row rather than taken from the
                    // client — the submission time of the batch, same as
                    // `3v_supplementary`'s transactdate.
                    $params[] = date('Y-m-d H:i:s');
                    continue;
                }
                $v = $row[$col] ?? '';
                // msrp is the one column an operator may leave blank. What
                // blank becomes depends on the schema — see blankMsrp().
                $params[] = ($col === 'msrp')
                    ? (($v === '' || $v === null) ? $blank : $v)
                    : (string) $v;
            }
            $stmt->execute($params);
            $ids[] = (int) $pdo->lastInsertId();
        }

        return $ids;
    }

    // ---- What Supplementary holds by now (user, 2026-11-25) --------------------

    /** Supplementary's values a record's rows keep, compared with it now (range besides). */
    private const SUPP_FIELDS = ['vin', 'vfam', 'vfamref', 'make', 'model'];

    /** @return list<array<string, mixed>> a record's rows, Incomplete ones included */
    private function keyRows(string $vfam, string $vfamref, bool $lock = false): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT `id`, `vin`, `vfam`, `vfamref`, `make`, `model`, `year`, `genfr`, `gento` FROM `vehicleprices`
             WHERE `vfam` = ? AND `vfamref` = ? ORDER BY CAST(`year` AS UNSIGNED), `id`' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$vfam, $vfamref]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * What a record's rows would take from their Supplementary record, and its
     * years with no row; null when there is neither (or no telling which record
     * is theirs). The Gen From–To is compared on the rows whose year is in the
     * record's years; a row outside them stays as it is.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private function suppRow(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }
        $first = $rows[0];
        $vin = self::rowsVin($rows);
        $supp = SuppLink::owner($this->db->pdo, 'vehicleprices', $vin, (string) $first['vfam'], (string) $first['vfamref']);
        if ($supp === null) {
            return null;
        }
        $set = SuppLink::diff($rows, $supp, self::SUPP_FIELDS);
        $vins = [];
        foreach ($rows as $r) {
            $vins[VinDetail::searchCode(VinDetail::bareVin((string) $r['vin']))] = true;
        }
        unset($vins['']);
        if (count($vins) > 1) {
            unset($set['vin']);   // rows of several VINs: none is renamed to another
        }
        $notes = [];
        if (isset($set['vfam']) || isset($set['vfamref'])) {
            $toVfam = $set['vfam']['to'] ?? (string) $first['vfam'];
            $toRef = $set['vfamref']['to'] ?? (string) $first['vfamref'];
            if ($this->keyRows($toVfam, $toRef) !== []) {
                $notes[] = 'VFAM ' . $toVfam . ($toRef !== '' ? ' Ref ' . $toRef : '') . ' already has trim rows, so the VFAM and Ref stay.';
                unset($set['vfam'], $set['vfamref']);
            }
        }
        $fr = trim((string) $supp['genfr']);
        $to = trim((string) $supp['gento']);
        $lo = (int) $fr;
        $hi = (int) $to;
        $whole = (bool) preg_match('/^\d{4}$/', $fr) && (bool) preg_match('/^\d{4}$/', $to) && $hi >= $lo && $hi - $lo <= 60;
        $years = [];
        $have = [];
        $outside = [];
        if ($whole) {
            $ranges = [];
            foreach ($rows as $r) {
                $y = (int) $r['year'];
                if ($y <= 0) {
                    continue;
                }
                $have[$y] = $y;
                if ($y < $lo || $y > $hi) {
                    $outside[$y] = $y;
                    continue;
                }
                $was = [trim((string) $r['genfr']), trim((string) $r['gento'])];
                if ($was[0] !== '' && $was[1] !== '' && $was !== [$fr, $to]) {
                    $ranges[$was[0] . '–' . $was[1]] = true;
                }
            }
            if ($ranges !== []) {
                $set['range'] = ['from' => implode(', ', array_slice(array_keys($ranges), 0, 3)), 'to' => $fr . '–' . $to];
            }
            if ($outside !== []) {
                $notes[] = SuppLink::outsideNote(array_values($outside), 'row');
            }
            $years = array_values(array_diff(range($lo, $hi), $have));
        }
        if ($set === [] && $years === []) {
            return null;
        }
        $row = [
            'id' => (int) $first['id'], 'vin' => $vin, 'vfam' => (string) $first['vfam'], 'vfamref' => trim((string) $first['vfamref']),
            'lines' => count($rows), 'supp_id' => (int) $supp['id'], 'genfr' => $fr, 'gento' => $to, 'set' => $set, 'years' => $years,
            'note' => implode(' ', $notes),
        ];
        $row['sig'] = md5((string) json_encode([$row, array_column($rows, 'id')]));
        return $row;
    }

    /**
     * Edit Trim and Add Trim, on a record: suppRow() of its rows. A record
     * with none of its own ($suppId) whose VIN's rows were made before its
     * VFAM or Ref was changed in Supplementary: those rows', so they are not
     * created a second time. Writes nothing.
     *
     * @return array<string, mixed>|null
     */
    public function suppChange(string $vfam, string $vfamref, int $suppId = 0): ?array
    {
        $rows = $this->keyRows(trim($vfam), trim($vfamref));
        if ($rows !== [] || $suppId <= 0) {
            return $this->suppRow($rows);
        }
        $rec = (new VinDetail())->findSupplementaryById($suppId);
        $vin = $rec === null ? '' : SuppLink::code((string) $rec['vin']);
        if ($vin === '') {
            return null;
        }
        $stmt = $this->db->pdo->prepare('SELECT DISTINCT `vfam`, `vfamref` FROM `vehicleprices` WHERE ' . SuppLink::codeSql('vin') . ' = ?');
        $stmt->execute([$vin]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $k) {
            $row = $this->suppRow($this->keyRows((string) $k['vfam'], (string) $k['vfamref']));
            if ($row !== null && $row['supp_id'] === $suppId) {
                return $row;
            }
        }
        return null;
    }

    /**
     * The ticked values, taken by every row of the record - all together or
     * none. No row is added or deleted; a row keeps its year, trim and MSRP.
     * Rows changed since they were listed are refused.
     *
     * @param list<string> $fields
     * @return array<string, mixed> {supp_id, rows, ids, changes, was, now}
     */
    public function takeSupplementary(string $vfam, string $vfamref, string $sig, array $fields): array
    {
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $rows = $this->keyRows(trim($vfam), trim($vfamref), true);
            $row = $this->suppRow($rows);
            if ($row === null || !hash_equals($row['sig'], $sig)) {
                throw new TrimRuleError('These rows or their Supplementary record were changed meanwhile. Search again.', 409);
            }
            $set = array_intersect_key($row['set'], array_flip($fields));
            if ($set === []) {
                throw new TrimRuleError('Nothing was selected.');
            }
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $in = implode(',', $ids);
            $values = [];
            foreach (self::SUPP_FIELDS as $f) {
                if (isset($set[$f])) {
                    $values[$f] = mb_substr($set[$f]['to'], 0, $f === 'vfamref' ? 32 : 64);
                }
            }
            $n = 0;
            if ($values !== []) {
                $pdo->prepare('UPDATE `vehicleprices` SET ' . implode(', ', array_map(static fn (string $c): string => "`{$c}` = ?", array_keys($values))) . " WHERE `id` IN ({$in})")
                    ->execute(array_values($values));
                $n = count($ids);
            }
            if (isset($set['range'])) {
                $stmt = $pdo->prepare("UPDATE `vehicleprices` SET `genfr` = ?, `gento` = ? WHERE `id` IN ({$in}) AND `genfr` <> '' AND `gento` <> '' AND CAST(`year` AS UNSIGNED) BETWEEN ? AND ?");
                $stmt->execute([$row['genfr'], $row['gento'], (int) $row['genfr'], (int) $row['gento']]);
                $n = max($n, $stmt->rowCount());
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $was = ['vin' => $row['vin'], 'vfam' => $row['vfam'], 'vfamref' => $row['vfamref']];
        return ['supp_id' => $row['supp_id'], 'rows' => $n, 'ids' => $ids, 'changes' => $set, 'was' => $was,
            'now' => array_merge($was, array_intersect_key($values, $was))];
    }

    // ---- Reads ----------------------------------------------------------------
    //
    // Every read leaves placeholder rows out unless $withPlaceholders asks for
    // them (Create Trim and Add Trim do; Edit Trim, Add MSRP, Report and any
    // other reader do not), so 'Incomplete' is never listed as a trim or priced.

    /**
     * Trim rows a family already holds, narrowed to a ref and a year.
     *
     * `vfamref` narrows it, and has to: one VFAM can carry two records - the
     * same pattern at two ref lengths - and each prices its own generation.
     * Passing '' keeps the family whole.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByVfamYear(string $vfam, string $year, string $vfamref = '', bool $withPlaceholders = false): array
    {
        if (trim($vfam) === '') {
            return [];
        }

        try {
            $sql = 'SELECT `id`, `vin`, `vfam`, `vfamref`, `make`, `model`, `year`, `trim`, `msrp`
                    FROM `vehicleprices` WHERE `vfam` = ?';
            $params = [trim($vfam)];

            if (trim($vfamref) !== '') {
                $sql .= ' AND `vfamref` = ?';
                $params[] = trim($vfamref);
            }

            if (trim($year) !== '') {
                $sql .= ' AND `year` = ?';
                $params[] = trim($year);
            }

            if (!$withPlaceholders) {
                $sql .= ' AND ' . self::realSql();
            }

            $sql .= ' ORDER BY `year`, `id` LIMIT 200';

            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Every trim row attached to a VIN or family, in year order — the working
     * set for Edit trim.
     *
     * Both filters are optional and both matter.
     *
     * `vfamref` is the record. A family can hold the same pattern at two ref
     * lengths, each pricing its own generation, and a VIN duplicated onto a
     * second ref appears on both records' rows.
     *
     * `year` is the scope. Six years of four trims is 24 rows; the operator is
     * almost always working on one of those years.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByVinOrVfam(string $q, string $vfamref = '', string $year = '', string $yearTo = '', bool $withPlaceholders = false): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }

        return $this->filteredRows($q, $vfamref, $year, $yearTo, $withPlaceholders);
    }

    /**
     * Every row of several VINs or families in one read, matched as
     * findByVinOrVfam() matches one.
     *
     * @param array<int, string> $terms
     * @return array<int, array<string, mixed>>
     */
    public function findByAny(array $terms, bool $withPlaceholders = false): array
    {
        $codes = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => self::code($t), $terms),
            static fn (string $c): bool => $c !== ''
        )));
        if ($codes === []) {
            return [];
        }

        try {
            [$match, $args] = self::vinOrVfam($codes);
            $stmt = $this->db->pdo->prepare(
                'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`,
                        `year`, `genfr`, `gento`, `trim`, `msrp`,
                        `datasource`, `note`, `transactiondate`, `personel`
                 FROM `vehicleprices`
                 WHERE ' . $match . ($withPlaceholders ? '' : ' AND ' . self::realSql()) . '
                 ORDER BY `year`, `id` LIMIT 2000'
            );
            $stmt->execute($args);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The rows of these whole VINs (VinDetail::searchCode() codes): exact
     * equality, a mark stored in front aside (*JTDBR32E942032819 is
     * JTDBR32E942032819), never a VIN that only shares its start (Trim's
     * lookups, user 2026-11-17).
     *
     * @param list<string> $codes
     * @return array<int, array<string, mixed>>
     */
    public function rowsOfVins(array $codes, bool $withPlaceholders = false): array
    {
        if ($codes === []) {
            return [];
        }
        try {
            [$match, $args] = VinDetail::exactVinsSql('vin', $codes);
            $stmt = $this->db->pdo->prepare(
                'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`,
                        `year`, `genfr`, `gento`, `trim`, `msrp`,
                        `datasource`, `note`, `transactiondate`, `personel`
                 FROM `vehicleprices`
                 WHERE ' . $match . ($withPlaceholders ? '' : ' AND ' . self::realSql()) . '
                 ORDER BY `year`, `id` LIMIT 2000'
            );
            $stmt->execute($args);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Every row of these records - each its VFAM and VFAM Ref, the key the
     * trims are kept by - whatever VIN the rows carry.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array<int, array<string, mixed>>
     */
    public function rowsOfRecords(array $records, bool $withPlaceholders = false): array
    {
        $parts = [];
        $args = [];
        $seen = [];
        foreach ($records as $r) {
            $vfam = trim((string) ($r['vfam'] ?? ''));
            $ref = trim((string) ($r['vfamref'] ?? ''));
            $key = strtoupper($vfam) . "\0" . $ref;
            if ($vfam === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $parts[] = '(`vfam` = ? AND `vfamref` = ?)';
            array_push($args, $vfam, $ref);
        }
        if ($parts === []) {
            return [];
        }
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`,
                        `year`, `genfr`, `gento`, `trim`, `msrp`,
                        `datasource`, `note`, `transactiondate`, `personel`
                 FROM `vehicleprices`
                 WHERE (' . implode(' OR ', $parts) . ')' . ($withPlaceholders ? '' : ' AND ' . self::realSql()) . '
                 ORDER BY `year`, `id` LIMIT 2000'
            );
            $stmt->execute($args);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Every trim row on file, narrowed only by ref and years. Real trims only.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllFiltered(string $vfamref = '', string $year = '', string $yearTo = ''): array
    {
        return $this->filteredRows(null, $vfamref, $year, $yearTo, false);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function filteredRows(?string $q, string $vfamref, string $year, string $yearTo, bool $withPlaceholders): array
    {
        try {
            // Every column the table holds, so Edit can show a row whole.
            $sql = 'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`,
                           `year`, `genfr`, `gento`, `trim`, `msrp`,
                           `datasource`, `note`, `transactiondate`, `personel`
                    FROM `vehicleprices` WHERE 1 = 1';
            $params = [];

            // null is "the whole table"; a string is one VIN or family, matched
            // ignoring case, spaces and hyphens (code()).
            if ($q !== null) {
                [$match, $params] = self::vinOrVfam([self::code($q)]);
                $sql .= ' AND ' . $match;
            }

            if (trim($vfamref) !== '') {
                $sql .= ' AND `vfamref` = ?';
                $params[] = trim($vfamref);
            }

            // `year` alone is one year; with `yearTo` it is the first year of
            // a range. year is varchar, so the range compares it as a number.
            $yearTo = trim($yearTo);
            if (trim($year) !== '' && $yearTo !== '' && $yearTo !== trim($year)) {
                $lo = min((int) $year, (int) $yearTo);
                $hi = max((int) $year, (int) $yearTo);
                $sql .= ' AND CAST(`year` AS UNSIGNED) BETWEEN ? AND ?';
                $params[] = $lo;
                $params[] = $hi;
            } elseif (trim($year) !== '') {
                $sql .= ' AND `year` = ?';
                $params[] = trim($year);
            }

            if (!$withPlaceholders) {
                $sql .= ' AND ' . self::realSql();
            }

            $sql .= $q === null
                ? ' ORDER BY `vfam`, `vfamref`, `year`, `id` LIMIT 2000'
                : ' ORDER BY `year`, `id` LIMIT 1000';

            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Every trim row on file, newest first. Real trims only.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAll(int $limit = 1000): array
    {
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `id`, `vin`, `vfam`, `make`, `model`, `vfamref`,
                        `year`, `genfr`, `gento`, `trim`, `msrp`
                 FROM `vehicleprices` WHERE ' . self::realSql() . ' ORDER BY `id` DESC LIMIT ?'
            );
            $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The years a VIN/family actually has rows in, with how many in each - what
     * the year picker is built from, so only years with rows behind them are
     * offered. Not narrowed by year: narrowing to 2021 must not shrink the list
     * of years you can narrow to next.
     *
     * `count` is the rows of the year and `real` its real trims; with
     * placeholders left out the two are the same.
     *
     * @return array<int, array{year:string, count:int, real:int}>
     */
    public function yearsOnFile(string $q, string $vfamref = '', bool $all = false, bool $withPlaceholders = false): array
    {
        $q = trim($q);
        if ($q === '' && !$all) {
            return [];
        }

        try {
            // $all with no q: every year in the table, for the unsearched view.
            $sql = 'SELECT `year`, COUNT(*) AS `n`, SUM(CASE WHEN ' . self::PLACEHOLDER_SQL . ' THEN 0 ELSE 1 END) AS `r`
                    FROM `vehicleprices` WHERE 1 = 1';
            $params = [];
            if ($q !== '') {
                [$match, $params] = self::vinOrVfam([self::code($q)]);
                $sql .= ' AND ' . $match;
            }

            if (trim($vfamref) !== '') {
                $sql .= ' AND `vfamref` = ?';
                $params[] = trim($vfamref);
            }

            if (!$withPlaceholders) {
                $sql .= ' AND ' . self::realSql();
            }

            $sql .= " AND TRIM(`year`) <> '' GROUP BY `year` ORDER BY CAST(`year` AS UNSIGNED) LIMIT 200";

            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute($params);

            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[] = ['year' => (string) $r['year'], 'count' => (int) $r['n'], 'real' => (int) $r['r']];
            }

            return $out;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Which records a VIN or family has rows under: per family and ref, the
     * rows (`count`), the real trims (`real`) and, year by year, the same two -
     * what Add Trim's VFAM Ref lookup and Create Trim's statuses are built from.
     * With placeholders left out, `count` and `real` are the same.
     *
     * @return array<int, array{vfam:string, vfamref:string, count:int, real:int, years:list<array{year:string, count:int, real:int}>}>
     */
    public function refsOnFile(string $q, bool $withPlaceholders = false): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }

        try {
            [$match, $args] = self::vinOrVfam([self::code($q)]);
            $stmt = $this->db->pdo->prepare(
                'SELECT `vfam`, `vfamref`, `year`, COUNT(*) AS `n`,
                        SUM(CASE WHEN ' . self::PLACEHOLDER_SQL . ' THEN 0 ELSE 1 END) AS `r`
                 FROM `vehicleprices` WHERE ' . $match . ($withPlaceholders ? '' : ' AND ' . self::realSql()) . '
                 GROUP BY `vfam`, `vfamref`, `year` ORDER BY `vfamref`, CAST(`year` AS UNSIGNED) LIMIT 2000'
            );
            $stmt->execute($args);

            return self::refSummary(array_map(static fn (array $r): array => [
                'vfam' => (string) $r['vfam'], 'vfamref' => (string) $r['vfamref'], 'year' => (string) $r['year'],
                'count' => (int) $r['n'], 'real' => (int) $r['r'],
            ], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Per family and ref, from rows (each a trim row, or a year's counts with
     * `count` / `real`): the shape refsOnFile() answers in.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{vfam:string, vfamref:string, count:int, real:int, years:list<array{year:string, count:int, real:int}>}>
     */
    public static function refSummary(array $rows): array
    {
        $refs = [];
        foreach ($rows as $row) {
            $key = strtoupper(trim((string) $row['vfam'])) . "\0" . trim((string) $row['vfamref']);
            if (!isset($refs[$key])) {
                $refs[$key] = ['vfam' => (string) $row['vfam'], 'vfamref' => (string) $row['vfamref'], 'count' => 0, 'real' => 0, 'years' => []];
            }
            $n = array_key_exists('count', $row) ? (int) $row['count'] : 1;
            $real = array_key_exists('real', $row) ? (int) $row['real']
                : (self::isPlaceholderTrim((string) ($row['trim'] ?? '')) ? 0 : 1);
            $y = trim((string) $row['year']);
            $refs[$key]['count'] += $n;
            $refs[$key]['real'] += $real;
            if (!isset($refs[$key]['years'][$y])) {
                $refs[$key]['years'][$y] = ['year' => $y, 'count' => 0, 'real' => 0];
            }
            $refs[$key]['years'][$y]['count'] += $n;
            $refs[$key]['years'][$y]['real'] += $real;
        }
        foreach ($refs as $k => $r) {
            $years = array_values($r['years']);
            usort($years, static fn (array $a, array $b): int => (int) $a['year'] <=> (int) $b['year']);
            $refs[$k]['years'] = $years;
        }
        return array_values($refs);
    }

    /**
     * How many trims the whole table holds at each VFAM Ref - the ref lookup's
     * options before anything has been searched. Real trims only.
     *
     * @return array<int, array{vfam:string, vfamref:string, count:int}>
     */
    public function refsAll(): array
    {
        try {
            $stmt = $this->db->pdo->query(
                'SELECT `vfamref`, COUNT(*) AS `n` FROM `vehicleprices` WHERE ' . self::realSql() . '
                 GROUP BY `vfamref` ORDER BY `vfamref` LIMIT 50'
            );
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[] = ['vfam' => '', 'vfamref' => (string) $r['vfamref'], 'count' => (int) $r['n']];
            }
            return $out;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }
}
