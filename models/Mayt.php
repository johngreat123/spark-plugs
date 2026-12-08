<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/AppState.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/SuppLink.php';

use Medoo\Medoo;

/**
 * MAYT — the serial ranges that tell a chassis number's year, laid out as
 * doc/MAYT.xlsx's sheet, in the `3V_mayt` table (doc/MAYT.sql makes the same
 * table with its rows; a database still holding it as `MAYT` has it renamed
 * on first use, see ensureTable()).
 *
 * A line is one vehicle record at one year with a Serial From / Serial To:
 *
 *   - the vehicle (make, model, vin, vfam, vfamref, vfamlen, modulesub,
 *     genfr, gento, seriallen) is read from the chosen `3V_supplementary`
 *     record by its id, never typed, and gen is gento - genfr;
 *   - the year is never picked on Create: the console lays out one line per
 *     year of genfr..gento (2021–2022 is two lines), and a year has to sit
 *     inside genfr..gento when the record has both;
 *   - Serial From / Serial To are digits, stored with a leading "_" as the
 *     sheet stores them (so a serial keeps its leading zeros); a box left
 *     empty is saved as "_0000";
 *   - count is always serialto - serialfr + 1 (both ends counted; a blank
 *     range is 0 - see countOf()), worked out here whatever the form
 *     sent, and a Serial To below the Serial From is refused.
 */
final class Mayt
{
    public const TABLE = '3V_mayt';
    /** The table's name before it was 3V_mayt, renamed by ensureTable(). */
    private const OLD_TABLE = 'MAYT';

    /** Every column after `ID`, in the order of doc/MAYT.xlsx's headers. */
    public const COLUMNS = [
        'make', 'model', 'vin', 'vfam', 'vfamref', 'vfamlen', 'modulesub', 'genfr', 'gento', 'gen',
        'seriallen', 'year', 'serialfr', 'serialto', 'count', 'datasource', 'personel',
    ];
    /** Whole-number columns (NULL when the record has nothing for them). */
    private const INT_COLUMNS = ['vfamlen', 'genfr', 'gento', 'gen', 'seriallen', 'year', 'count'];

    /** A serial box left empty. */
    public const SERIAL_EMPTY = '_0000';
    /** Most digits a serial takes (the console's MAYT_SERIAL_MAX). */
    private const SERIAL_MAX = 12;

    /** What Edit and Duplicate may change on a line; the vehicle stays its record's. */
    public const EDITABLE = ['vfamref', 'year', 'serialfr', 'serialto'];

    /** Most lines one Create save may write. */
    private const MAX_LINES = 100;

    private Medoo $db;
    private static bool $tableEnsured = false;

    public function __construct()
    {
        $this->db = Database::connection();
        $this->ensureTable();
    }

    /**
     * Makes the table when it is missing (same statement as doc/MAYT.sql), so
     * a server that never ran the SQL still works — and when the database
     * still has it under its old name, MAYT, renames that to 3V_mayt first,
     * lines and ids as they are. Checked once an hour.
     */
    private function ensureTable(): void
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;
        $signature = md5((string) json_encode([self::TABLE, self::COLUMNS]));
        if (AppState::fresh('table_check:mayt-table', $signature, 3600)) {
            return;
        }
        $pdo = $this->db->pdo;
        try {
            // Names as the server holds them (case matters on Linux).
            $stmt = $pdo->query(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                 AND LOWER(TABLE_NAME) IN ('" . strtolower(self::TABLE) . "', '" . strtolower(self::OLD_TABLE) . "')"
            );
            $have = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
                $have[strtolower((string) $name)] = (string) $name;
            }
            if (!isset($have[strtolower(self::TABLE)]) && isset($have[strtolower(self::OLD_TABLE)])) {
                $pdo->exec('RENAME TABLE `' . $have[strtolower(self::OLD_TABLE)] . '` TO `' . self::TABLE . '`');
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        $cols = [];
        foreach (self::COLUMNS as $c) {
            $cols[] = in_array($c, self::INT_COLUMNS, true)
                ? "`{$c}` INT(11) DEFAULT NULL"
                : "`{$c}` VARCHAR(" . (in_array($c, ['vfamref', 'modulesub'], true) ? 16 : (in_array($c, ['serialfr', 'serialto'], true) ? 32 : 100)) . ") NOT NULL DEFAULT ''";
        }
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `ID` INT(11) NOT NULL AUTO_INCREMENT, ' . implode(', ', $cols) . ',
                PRIMARY KEY (`ID`), KEY `idx_mayt_vfam` (`vfam`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            if (method_exists($pdo, 'forgetTables')) {
                $pdo->forgetTables();
            }
            AppState::put('table_check:mayt-table', $signature);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /** A code as it is stored and compared: upper-case, every space taken out. */
    public static function code(string $s): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', $s));
    }

    /** SQL for a column compared the way code() compares. */
    private static function codeSql(string $col): string
    {
        return "REPLACE(REPLACE(UPPER(TRIM(`{$col}`)), ' ', ''), '\t', '')";
    }

    /**
     * A serial as stored: "_" and its characters. Empty is SERIAL_EMPTY; anything
     * but letters and digits (after an optional leading "_") is null — refused.
     */
    public static function serial(string $v): ?string
    {
        $v = ltrim(trim($v), '_');
        if ($v === '') {
            return self::SERIAL_EMPTY;
        }
        return preg_match('/^[A-Za-z0-9]{1,' . self::SERIAL_MAX . '}$/', $v) ? '_' . strtoupper($v) : null;
    }

    /**
     * How many serials a range holds, both ends counted (user, 2026-12-03:
     * _30123456 to _30123456 is one vehicle): serialto - serialfr + 1. A blank
     * range (both zeros) is 0; Serial To below Serial From is negative, which
     * line() refuses; serials with letters count 1 when the same, else 0.
     * The console's maytCount() follows the same rule.
     */
    public static function countOf(string $fr, string $to): int
    {
        $a = ltrim($fr, '_');
        $b = ltrim($to, '_');
        $zero = static fn (string $v): bool => $v === '' || (bool) preg_match('/^0+$/', $v);
        if ($zero($a) && $zero($b)) {
            return 0;
        }
        if (preg_match('/^\d+$/', $a === '' ? '0' : $a) && preg_match('/^\d+$/', $b === '' ? '0' : $b)) {
            $d = (int) $b - (int) $a;
            return $d < 0 ? $d : $d + 1;
        }
        return strtoupper($a) === strtoupper($b) ? 1 : 0;
    }

    private static function intOrNull($v): ?int
    {
        $s = trim((string) $v);
        return preg_match('/^-?\d+$/', $s) ? (int) $s : null;
    }

    /** A four-digit year, or null. */
    private static function year($v): ?int
    {
        if ($v === null || $v === '') return null;
        $s = trim((string) $v);
        if ($s === '0') return 0;
        if (preg_match('/^(19|20)\d{2}$/', $s)) return (int) $s;
        if (preg_match('/^-?\d+$/', $s)) {
            $i = (int)$s;
            if ($i >= 0 && $i <= 2100) return $i;
        }
        return null;
    }

    /**
     * What a 3V_supplementary record lacks of Gen From, Gen To and VIN Year
     * (0 counts as empty) — Create lays out no lines without all three. The
     * console's maytMissing() asks the same.
     *
     * @param array<string, mixed> $rec
     * @return array<int, string>
     */
    public static function missing(array $rec): array
    {
        $names = ['genfr' => 'Gen From', 'gento' => 'Gen To', 'vinyear' => 'VIN Year'];
        $miss = [];
        foreach ($names as $col => $name) {
            if ((int) (self::year($rec[$col] ?? '') ?? 0) <= 0) {
                $miss[] = $name;
            }
        }
        // As maytGenYears() on the console: from 1900, To not before From, at most 80 years.
        $lo = (int) $rec['genfr'];
        $hi = (int) $rec['gento'];
        if ($miss === [] && ($lo < 1900 || $hi < $lo || $hi - $lo > 80)) {
            $miss[] = 'a valid Gen From–To range';
        }
        return $miss;
    }

    /**
     * The vehicle part of a line, read from a 3V_supplementary record.
     *
     * @param array<string, mixed> $rec
     * @return array<string, mixed>
     */
    public static function vehicleFields(array $rec): array
    {
        $genfr = self::year($rec['genfr'] ?? '');
        $gento = self::year($rec['gento'] ?? '');
        if ($genfr !== null && $genfr <= 0) $genfr = 0;
        if ($gento !== null && $gento <= 0) $gento = 0;
        $vin = self::code((string) ($rec['vin'] ?? ''));
        $seriallen = self::intOrNull($rec['seriallen'] ?? '');
        $rawSerial = strtolower(trim((string)($rec['seriallen'] ?? '')));
        if ($rawSerial === '' || $rawSerial === '-' || $rawSerial === '—' || $rawSerial === 'n/a' || $rawSerial === 'n/ap') {
            $seriallen = null;
        } elseif ($seriallen === null || $seriallen <= 0) {
            $seriallen = null;
        }
        $gen = null;
        if ($genfr !== null && $gento !== null && $genfr > 0 && $gento > 0 && $gento >= $genfr) {
            $gen = $gento - $genfr + 1;
        } elseif ($genfr === 0 && $gento === 0) {
            $gen = 0;
        }
        return [
            'make' => trim((string) ($rec['make'] ?? '')),
            'model' => trim((string) ($rec['model'] ?? '')),
            'vin' => $vin,
            'vfam' => self::code((string) ($rec['vfam'] ?? '')),
            'vfamref' => trim((string) ($rec['vfamref'] ?? '')),
            'vfamlen' => self::intOrNull($rec['vfamlen'] ?? ''),
            'modulesub' => trim((string) ($rec['modulesub'] ?? '')),
            'genfr' => $genfr,
            'gento' => $gento,
            'gen' => $gen,
            'seriallen' => $seriallen,
        ];
    }

    /**
     * Checks a year and two serials against a vehicle; the fields to store or
     * the reason they are refused.
     *
     * @param array<string, mixed> $vehicle
     * @return array{fields: array<string, mixed>, error: string|null}
     */
    private static function line(array $vehicle, $yearRaw, string $frRaw, string $toRaw, string $where = ''): array
    {
        $fail = static fn (string $m): array => ['fields' => [], 'error' => ($where !== '' ? $where . ': ' : '') . $m];
        $year = self::year($yearRaw);
        if ($year === null || $year < 0) {
            return $fail('Pick the year (four digits).');
        }
        $lo = $vehicle['genfr'] ?? null;
        $hi = $vehicle['gento'] ?? null;
        if ($year !== 0 && $lo !== null && $hi !== null && $lo > 0 && $hi > 0 && ($year < $lo || $year > $hi)) {
            return $fail("The year {$year} is outside this record's generation, {$lo}–{$hi}.");
        }
        $fr = self::serial($frRaw);
        $to = self::serial($toRaw);
        if ($fr === null || $to === null) {
            return $fail('Serial From and Serial To take letters and digits only, up to ' . self::SERIAL_MAX . ' (a leading "_" is fine).');
        }
        $count = self::countOf($fr, $to);
        if ($count < 0) {
            // Only enforce numeric ordering
            $frClean = ltrim($fr, '_');
            $toClean = ltrim($to, '_');
            if (preg_match('/^\d+$/', $frClean) && preg_match('/^\d+$/', $toClean)) {
                return $fail('Serial To (' . $to . ') is lower than Serial From (' . $fr . ').');
            }
        }
        return ['fields' => ['year' => $year, 'serialfr' => $fr, 'serialto' => $to, 'count' => $count], 'error' => null];
    }

    /** A blank range: both serials 0 (_0000), which never counts as a repeat. */
    private static function blankRange(string $fr, string $to): bool
    {
        return (int) ltrim($fr, '_') === 0 && (int) ltrim($to, '_') === 0;
    }

    /**
     * Two serial boxes as a new line leaves them: each empty or zeros of any
     * length (_0000, _00000000). Anything else — other digits, or not digits
     * at all — was typed. Edit's + refuses a new line left like this.
     */
    public static function untouched(string $fr, string $to): bool
    {
        $zero = static fn (string $v): bool => (bool) preg_match('/^_0+$/', (string) self::serial($v));
        return $zero($fr) && $zero($to);
    }

    /**
     * The same family, ref, year and range as a stored line. Serials are
     * compared as numbers, so _0140000 and _140000 are the same serial. A
     * blank range is a repeat only when $withBlank (Create, which saves every
     * line of a generation, zeros included).
     */
    private function sameLine(array $vehicle, int $year, string $fr, string $to, int $exceptId = 0, bool $withBlank = false): ?int
    {
        if (!$withBlank && self::blankRange($fr, $to)) {
            return null;
        }
        $num = static fn (string $col): string => "CAST(TRIM(LEADING '_' FROM `{$col}`) AS UNSIGNED)";
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `ID` FROM `' . self::TABLE . '` WHERE ' . self::codeSql('vfam') . ' = ? AND TRIM(`vfamref`) = ?
                 AND `year` = ? AND ' . $num('serialfr') . ' = ? AND ' . $num('serialto') . ' = ? AND `ID` <> ? LIMIT 1'
            );
            $stmt->execute([$vehicle['vfam'], trim((string) $vehicle['vfamref']), $year,
                (int) ltrim($fr, '_'), (int) ltrim($to, '_'), $exceptId]);
            $id = $stmt->fetchColumn();
            return $id === false ? null : (int) $id;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * Create: the lines of one 3V_supplementary record, each at its own year
     * (one per year of the generation on the console), in one go — all saved
     * or none. Every line is saved, zeros included, except one that is
     * already on file (or twice in what was sent): that one is skipped and
     * counted, so pressing Save lines again never doubles a line.
     *
     * $adopt (user, 2026-11-19: "add those years"): the record's years were
     * changed in Supplementary after its lines were made, and the new years
     * are being added. In the same go, the lines already on file that sit in
     * the record's years now take its new Gen From / Gen To (their year and
     * serials kept), so they are no longer out of date; a line whose year is
     * outside the new range is left as it was. With $adopt the lines may be
     * none (only the move).
     *
     * @param array<int, array<string, mixed>> $lines each { year, serialfr, serialto }
     * @return array{ids: array<int, int>, skipped: int, adopted: int, error: string|null}
     */
    public function createLines(int $suppId, array $lines, string $user, bool $adopt = false): array
    {
        $fail = static fn (string $m): array => ['ids' => [], 'skipped' => 0, 'adopted' => 0, 'error' => $m];
        $rec = $suppId > 0 ? (new VinDetail())->findSupplementaryById($suppId) : null;
        if ($rec === null) {
            return $fail('The vehicle record could not be found — search the VIN again.');
        }
        if ($missing = self::missing($rec)) {
            return $fail('This record has no ' . implode(', ', $missing) . ' — add ' . (count($missing) === 1 ? 'it' : 'them') . ' in Supplementary Edit first.');
        }
        $lines = array_values(array_filter($lines, 'is_array'));
        if ($lines === [] && !$adopt) {
            return $fail('There are no lines to save.');
        }
        if (count($lines) > self::MAX_LINES) {
            return $fail('At most ' . self::MAX_LINES . ' lines can be saved at once.');
        }
        $vehicle = self::vehicleFields($rec);
        if ($vehicle['vin'] === '' && $vehicle['vfam'] === '') {
            return $fail('The vehicle record has no VIN or VFAM.');
        }
        // Not typed on the console: every line keeps its record's own data source.
        $datasource = mb_substr(trim((string) ($rec['datasource'] ?? '')), 0, 100);
        $rows = [];
        $seen = [];
        $skipped = 0;
        foreach ($lines as $i => $line) {
            $res = self::line($vehicle, $line['year'] ?? '', (string) ($line['serialfr'] ?? ''), (string) ($line['serialto'] ?? ''), 'Line ' . ($i + 1));
            if ($res['error'] !== null) {
                return $fail($res['error']);
            }
            $f = $res['fields'];
            $key = $f['year'] . '|' . (int) ltrim($f['serialfr'], '_') . '|' . (int) ltrim($f['serialto'], '_');
            if (isset($seen[$key]) || $this->sameLine($vehicle, $f['year'], $f['serialfr'], $f['serialto'], 0, true) !== null) {
                $skipped++;
                continue;
            }
            $seen[$key] = true;
            $rows[] = $vehicle + $f + ['datasource' => $datasource, 'personel' => $user];
        }
        if ($rows === [] && !$adopt) {
            return ['ids' => [], 'skipped' => $skipped, 'adopted' => 0, 'error' => null];
        }
        $pdo = $this->db->pdo;
        try {
            $pdo->beginTransaction();
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = $this->insert($row);
            }
            $adopted = 0;
            if ($adopt) {
                // The lines on file made with another range, whose year is in the record's years now.
                $stmt = $pdo->prepare(
                    'UPDATE `' . self::TABLE . '` SET `genfr` = ?, `gento` = ?, `gen` = ?
                     WHERE ' . self::codeSql('vfam') . ' = ? AND ' . self::codeSql('vfamref') . ' = ?
                       AND `genfr` > 0 AND `gento` > 0 AND (`genfr` <> ? OR `gento` <> ?) AND `year` BETWEEN ? AND ?'
                );
                $stmt->execute([
                    $vehicle['genfr'], $vehicle['gento'], $vehicle['gen'],
                    $vehicle['vfam'], self::code((string) $vehicle['vfamref']),
                    $vehicle['genfr'], $vehicle['gento'], $vehicle['genfr'], $vehicle['gento'],
                ]);
                $adopted = $stmt->rowCount();
            }
            $pdo->commit();
            return ['ids' => $ids, 'skipped' => $skipped, 'adopted' => $adopted, 'error' => null];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            return $fail('The lines could not be saved.');
        }
    }

    /**
     * Edit: a line's VFAM Ref, year and serials (count follows them).
     *
     * @param array<string, mixed> $data
     * @return string|null the reason it was refused, or null once saved
     */
    public function update(int $id, array $data): ?string
    {
        $current = $this->find($id);
        if ($current === null) {
            return 'The line could not be updated — it may have been deleted.';
        }
        $prep = $this->prepareEdit($current, $data, $id);
        if ($prep['error'] !== null) {
            return $prep['error'];
        }
        try {
            $set = array_map(static fn ($c) => "`{$c}` = ?", array_keys($prep['fields']));
            $stmt = $this->db->pdo->prepare('UPDATE `' . self::TABLE . '` SET ' . implode(', ', $set) . ' WHERE `ID` = ?');
            $stmt->execute([...array_values($prep['fields']), $id]);
            return null;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return 'The line could not be updated.';
        }
    }

    /**
     * Duplicate: a stored line saved again as a new one, with the editable
     * fields changed as given. The source is left as it is.
     *
     * @param array<string, mixed> $data
     * @return array{id: int|null, error: string|null}
     */
    public function duplicate(int $sourceId, array $data, string $user): array
    {
        $source = $this->find($sourceId);
        if ($source === null) {
            return ['id' => null, 'error' => 'The line to copy could not be found — it may have been deleted.'];
        }
        $prep = $this->prepareEdit($source, $data, 0);
        if ($prep['error'] !== null) {
            return ['id' => null, 'error' => $prep['error']];
        }
        $row = [];
        foreach (self::COLUMNS as $c) {
            $row[$c] = $source[$c];
        }
        $row = array_merge($row, $prep['fields'], ['personel' => $user]);
        try {
            return ['id' => $this->insert($row), 'error' => null];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return ['id' => null, 'error' => 'The copy could not be saved.'];
        }
    }

    /**
     * The editable fields of a line, checked as Create checks them.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $data
     * @return array{fields: array<string, mixed>, error: string|null}
     */
    private function prepareEdit(array $current, array $data, int $exceptId): array
    {
        $vehicle = [
            'vfam' => self::code((string) $current['vfam']),
            'vfamref' => array_key_exists('vfamref', $data) ? trim((string) $data['vfamref']) : trim((string) $current['vfamref']),
            'genfr' => self::year($current['genfr'] ?? ''),
            'gento' => self::year($current['gento'] ?? ''),
        ];
        if (strlen($vehicle['vfamref']) > 16) {
            return ['fields' => [], 'error' => 'VFAM Ref is at most 16 characters.'];
        }
        $res = self::line(
            $vehicle,
            array_key_exists('year', $data) ? $data['year'] : $current['year'],
            array_key_exists('serialfr', $data) ? (string) $data['serialfr'] : (string) $current['serialfr'],
            array_key_exists('serialto', $data) ? (string) $data['serialto'] : (string) $current['serialto']
        );
        if ($res['error'] !== null) {
            return $res;
        }
        $f = $res['fields'];
        $dup = $this->sameLine($vehicle, $f['year'], $f['serialfr'], $f['serialto'], $exceptId);
        if ($dup !== null) {
            return ['fields' => [], 'error' => 'That line is already on file as MAYT #' . $dup . '.'];
        }
        return ['fields' => ['vfamref' => $vehicle['vfamref']] + $f, 'error' => null];
    }

    /**
     * Lines by VIN, or else by VFAM, ignoring case and spaces — the rule
     * VinDetail::searchSupplementary() follows. A whole VIN or chassis number
     * (VinDetail::isVehicleId(), in either box) finds only its own lines,
     * never other vehicles of its family; anything else finds the family
     * (VinDetail::familySql()). Ordered by year and serial, as the sheet reads.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $vin, string $vfam, int $limit = 200): array
    {
        // One whole VIN or several in the VIN box (or a whole VIN in the VFAM
        // box): exactly those VINs' lines, never a family or a prefix
        // (VinDetail::vinInput(), user 2026-11-17).
        $typed = trim($vin) !== '' ? $vin : $vfam;
        $in = VinDetail::vinInput($typed);
        $vin = self::code($vin);
        $vfam = self::code($vfam);
        $limit = max(1, min(500, $limit));
        $run = function (string $where, array $args) use ($limit): array {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::TABLE . '` WHERE ' . $where
                . " ORDER BY `year`, `serialfr`, `ID` LIMIT {$limit}"
            );
            $stmt->execute($args);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        };
        try {
            $value = $vin !== '' ? $vin : $vfam;
            if ($value === '') {
                return [];
            }
            if ($in['exact']) {
                if ($in['ids'] === []) {
                    return [];
                }
                [$where, $args] = VinDetail::exactVinsSql('vin', $in['ids']);
                return $run($where, $args);
            }
            // The VIN compared with hyphens, spaces and capitals set aside
            // (VinDetail::searchCode()): ZC72S-118492 and zc72s118492 match.
            [$exact, $code] = VinDetail::codeMatch('vin', VinDetail::searchCode($value));
            if (VinDetail::isVehicleId($value)) {
                return $run($exact, $code);
            }
            // Some line's whole VIN, hyphens aside: that vehicle only.
            $rows = $run($exact, $code);
            if ($rows !== []) {
                return $rows;
            }
            [$where, $args] = $vin !== ''
                ? VinDetail::familySql($vin, ['vin'], 'vfam', self::TABLE)
                : VinDetail::familySql($vfam, [], 'vfam', self::TABLE);
            return $run($where, $args);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The lines one record already has: its VFAM at its VFAM Ref.
     *
     * @return list<array<string, mixed>>
     */
    public function linesOf(string $vfam, string $vfamref): array
    {
        $vfam = self::code($vfam);
        if ($vfam === '') {
            return [];
        }
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::TABLE . '` WHERE ' . self::codeSql('vfam') . ' = ? AND ' . self::codeSql('vfamref') . ' = ?
                 ORDER BY `year`, `serialfr`, `ID`'
            );
            $stmt->execute([$vfam, self::code($vfamref)]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * A line's Gen From–To as it was made, or null when it holds none (an old
     * line without one is never taken as changed).
     *
     * @param array<string, mixed> $line
     * @return array{0: int, 1: int}|null
     */
    private static function rangeOf(array $line): ?array
    {
        $fr = (int) (self::year($line['genfr'] ?? '') ?? 0);
        $to = (int) (self::year($line['gento'] ?? '') ?? 0);
        return $fr > 0 && $to > 0 ? [$fr, $to] : null;
    }

    // ------------------------ What Supplementary holds by now (user, 2026-11-25)

    /** Supplementary's values a line keeps, compared with its record's (range, gen and newyears besides). */
    private const SUPP_FIELDS = ['vin', 'vfam', 'vfamlen', 'vfamref', 'make', 'model', 'modulesub'];

    /**
     * The lines of one VIN at one VFAM and VFAM Ref.
     *
     * @return list<array<string, mixed>>
     */
    private function vinLines(string $vin, string $vfam, string $vfamref, bool $lock = false): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM `' . self::TABLE . '` WHERE ' . self::codeSql('vin') . ' = ? AND ' . self::codeSql('vfam') . ' = ? AND ' . self::codeSql('vfamref') . ' = ?
             ORDER BY `year`, `serialfr`, `ID`' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([self::code($vin), self::code($vfam), self::code($vfamref)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null the Supplementary record the lines belong to (SuppLink::owner()) */
    private function suppOfLines(string $vin, string $vfam, string $vfamref): ?array
    {
        return SuppLink::owner($this->db->pdo, self::TABLE, $vin, $vfam, $vfamref);
    }

    /**
     * What lines of one VIN, VFAM and Ref would take from their Supplementary
     * record, or null when they hold it all. Never an empty value or n/a. The
     * Gen From–To (and Gen with it) is compared on the lines whose year is in
     * the record's years and that hold a range; a line outside them stays as
     * it is. newyears: the record's years with no line yet.
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $supp
     * @return array<string, mixed>|null
     */
    private function suppRow(array $lines, array $supp): ?array
    {
        $to = self::vehicleFields($supp);
        $first = $lines[0];
        $set = SuppLink::diff($lines, $to, self::SUPP_FIELDS, self::INT_COLUMNS);
        $notes = [];
        if (isset($set['vfam']) || isset($set['vfamref'])) {
            $ids = array_column($lines, 'ID');
            $at = $this->linesOf($set['vfam']['to'] ?? (string) $first['vfam'], $set['vfamref']['to'] ?? (string) $first['vfamref']);
            if (array_diff(array_column($at, 'ID'), $ids) !== []) {
                $notes[] = 'VFAM ' . $to['vfam'] . ($to['vfamref'] !== '' ? ' Ref ' . $to['vfamref'] : '') . ' already has MAYT lines, so the VFAM and Ref stay.';
                unset($set['vfam'], $set['vfamlen'], $set['vfamref']);
            }
        }
        $lo = (int) ($to['genfr'] ?? 0);
        $hi = (int) ($to['gento'] ?? 0);
        $years = [];
        $have = [];
        $outside = [];
        if ($lo >= 1900 && $hi >= $lo && $hi - $lo <= 80) {
            $ranges = [];
            $gens = [];
            foreach ($lines as $l) {
                $y = (int) $l['year'];
                if ($y > 0 && ($y < $lo || $y > $hi)) {
                    $outside[$y] = $y;
                    continue;
                }
                $r = self::rangeOf($l);
                if ($y > 0 && $r !== null && $r !== [$lo, $hi]) {
                    $ranges[$r[0] . '–' . $r[1]] = true;
                    $gens[(string) ($l['gen'] ?? '')] = true;
                }
            }
            if ($ranges !== []) {
                $set['range'] = ['from' => implode(', ', array_slice(array_keys($ranges), 0, 3)), 'to' => $lo . '–' . $hi];
                $set['gen'] = ['from' => implode(', ', array_slice(array_keys($gens), 0, 3)), 'to' => (string) $to['gen']];
            }
            if ($outside !== []) {
                $notes[] = SuppLink::outsideNote(array_values($outside), 'line');
            }
            if (self::missing($supp) === []) {
                $have = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) $l['year'], $this->linesOf((string) $first['vfam'], (string) $first['vfamref'])))));
                $years = array_values(array_diff(range($lo, $hi), $have));
                if ($years !== []) {
                    $set['newyears'] = ['from' => '', 'to' => SuppLink::yearsText($years)];
                }
            }
        }
        $set += SuppLink::diff($lines, $to, ['seriallen'], self::INT_COLUMNS);
        if ($set === []) {
            return null;
        }
        $row = [
            'id' => (int) $first['ID'], 'vin' => (string) $first['vin'], 'vfam' => (string) $first['vfam'], 'vfamref' => trim((string) $first['vfamref']),
            'lines' => count($lines), 'supp_id' => (int) $supp['id'], 'set' => $set, 'note' => implode(' ', $notes),
            // The years question: MAYT's, Supplementary's, those with no line, and those MAYT alone has.
            'have' => $have, 'supp_years' => $years !== [] ? range($lo, $hi) : [], 'years' => $years, 'outside' => array_values($outside),
        ];
        $row['sig'] = md5((string) json_encode([$row, $to, $supp['vinyear'] ?? '', array_column($lines, 'ID')]));
        return $row;
    }

    /**
     * End to End and Create: what the lines given (their whole VIN, VFAM and
     * Ref) would take from Supplementary - a make, a module sub, a year
     * changed there since they were made - and the new years. Writes nothing.
     *
     * @param array<int, array<string, mixed>> $lines 3V_mayt rows
     * @return list<array<string, mixed>>
     */
    public function suppChanges(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $key = self::code((string) $l['vin']) . '|' . self::code((string) $l['vfam']) . '|' . self::code((string) $l['vfamref']);
            if (array_key_exists($key, $out)) {
                continue;
            }
            $supp = $this->suppOfLines((string) $l['vin'], (string) $l['vfam'], (string) $l['vfamref']);
            $out[$key] = $supp === null ? null : $this->suppRow($this->vinLines((string) $l['vin'], (string) $l['vfam'], (string) $l['vfamref']), $supp);
        }
        return array_values(array_filter($out));
    }

    /**
     * The lines by their ids.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function byIds(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0))), 0, 500);
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `ID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Create: the lines of Supplementary records - at each one's VFAM and
     * Ref, and those of its VIN made before its VFAM or Ref was changed there
     * (`moved`, by record id), so they are not created a second time.
     *
     * @param list<int> $suppIds
     * @return array{lines: list<array<string, mixed>>, moved: array<int, list<array<string, mixed>>>}
     */
    public function linesOfRecords(array $suppIds): array
    {
        $lines = [];
        $moved = [];
        $vd = new VinDetail();
        foreach (array_slice(array_unique(array_map('intval', $suppIds)), 0, 500) as $id) {
            $rec = $vd->findSupplementaryById($id);
            if ($rec === null) {
                continue;
            }
            $own = $this->linesOf((string) $rec['vfam'], (string) $rec['vfamref']);
            if ($own === [] && self::code((string) $rec['vin']) !== '') {
                $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE ' . self::codeSql('vin') . ' = ? ORDER BY `year`, `serialfr`, `ID`');
                $stmt->execute([self::code((string) $rec['vin'])]);
                $own = array_values(array_filter($stmt->fetchAll(\PDO::FETCH_ASSOC), fn (array $l): bool =>
                    (int) ($this->suppOfLines((string) $l['vin'], (string) $l['vfam'], (string) $l['vfamref'])['id'] ?? 0) === $id));
                if ($own !== []) {
                    $moved[$id] = $own;
                }
            }
            foreach ($own as $l) {
                $lines[(int) $l['ID']] = $l;
            }
        }
        return ['lines' => array_values($lines), 'moved' => $moved];
    }

    /** A new line's serials, as Create starts it: the VIN's serial at the VIN Year, else zeros of the Serial Len. */
    private static function startSerial(array $vehicle, int $year, int $vinYear): string
    {
        $len = (int) ($vehicle['seriallen'] ?? 0);
        if ($len <= 0) {
            return '_00000000';
        }
        if ($year === $vinYear) {
            $vin = self::code((string) $vehicle['vin']);
            $vfam = self::code((string) $vehicle['vfam']);
            $tail = $vfam !== '' && str_starts_with($vin, $vfam) ? substr($vin, strlen($vfam)) : $vin;
            preg_match('/[0-9]*$/', substr((string) preg_replace('/[^A-Z0-9]/', '', $tail), -$len), $m);
            if (($m[0] ?? '') !== '') {
                return '_' . $m[0];
            }
        }
        return '_' . str_repeat('0', $len);
    }

    /**
     * The ticked values, taken by every line of the VIN, VFAM and Ref, and
     * the new years added to them, each a line as Create starts it - all
     * together or none. Nothing is deleted; a line keeps its year and
     * serials. Lines changed since they were listed are left as they are and
     * named in `skipped`.
     *
     * @param array<int, mixed> $list [{vin, vfam, vfamref, sig, fields: [...]}]
     * @return array{error: string|null, taken: list<array<string, mixed>>, skipped: list<string>}
     */
    public function takeSupplementary(array $list, string $user): array
    {
        $pdo = $this->db->pdo;
        $taken = [];
        $skipped = [];
        try {
            $pdo->beginTransaction();
            foreach (array_slice($list, 0, 100) as $e) {
                $vin = is_array($e) ? (string) ($e['vin'] ?? '') : '';
                $vfam = is_array($e) ? (string) ($e['vfam'] ?? '') : '';
                $ref = is_array($e) ? (string) ($e['vfamref'] ?? '') : '';
                $lines = $this->vinLines($vin, $vfam, $ref, true);
                $supp = $lines === [] ? null : $this->suppOfLines($vin, $vfam, $ref);
                $row = $supp === null ? null : $this->suppRow($lines, $supp);
                if ($row === null || !hash_equals($row['sig'], (string) ($e['sig'] ?? ''))) {
                    $skipped[] = $vin !== '' ? $vin : $vfam;
                    continue;
                }
                $want = array_filter(is_array($e['fields'] ?? null) ? $e['fields'] : [], 'is_string');
                // The new years come with the record's Gen From–To, VFAM Len with its VFAM.
                if (in_array('newyears', $want, true)) {
                    $want[] = 'range';
                }
                if (in_array('vfam', $want, true)) {
                    $want[] = 'vfamlen';
                }
                $set = array_intersect_key($row['set'], array_flip($want));
                if ($set === []) {
                    continue;
                }
                $to = self::vehicleFields($supp);
                $values = [];
                foreach ([...self::SUPP_FIELDS, 'seriallen'] as $f) {
                    if (isset($set[$f])) {
                        $values[$f] = $to[$f];
                    }
                }
                $ids = array_map(static fn (array $l): int => (int) $l['ID'], $lines);
                $in = implode(',', $ids);
                $changed = 0;
                if ($values !== []) {
                    $stmt = $pdo->prepare('UPDATE `' . self::TABLE . '` SET ' . implode(', ', array_map(static fn (string $c): string => "`{$c}` = ?", array_keys($values))) . " WHERE `ID` IN ({$in})");
                    $stmt->execute(array_values($values));
                    $changed = count($ids);
                }
                if (isset($set['range'])) {
                    $stmt = $pdo->prepare('UPDATE `' . self::TABLE . "` SET `genfr` = ?, `gento` = ?, `gen` = ? WHERE `ID` IN ({$in}) AND `genfr` > 0 AND `gento` > 0 AND `year` BETWEEN ? AND ?");
                    $stmt->execute([$to['genfr'], $to['gento'], $to['gen'], $to['genfr'], $to['gento']]);
                    $changed = max($changed, $stmt->rowCount());
                }
                $added = [];
                // The vehicle as the lines hold it now, with the record's years.
                $vehicle = array_merge(array_intersect_key($lines[0], array_flip(self::COLUMNS)), $values, ['genfr' => $to['genfr'], 'gento' => $to['gento'], 'gen' => $to['gen']]);
                if (isset($set['newyears'])) {
                    foreach ($row['years'] as $y) {
                        $s = self::startSerial($vehicle, $y, (int) (self::year($supp['vinyear'] ?? '') ?? 0));
                        $added[] = $this->insert(array_merge($vehicle, [
                            'year' => $y, 'serialfr' => $s, 'serialto' => $s, 'count' => self::countOf($s, $s),
                            'datasource' => mb_substr(trim((string) ($supp['datasource'] ?? '')), 0, 100), 'personel' => $user,
                        ]));
                    }
                }
                $taken[] = [
                    'supp_id' => $row['supp_id'], 'lines' => $changed, 'ids' => $ids, 'added' => $added, 'changes' => $set,
                    'years' => $added !== [] ? SuppLink::yearsText($row['years']) : '',
                    'was' => ['vin' => $row['vin'], 'vfam' => $row['vfam'], 'vfamref' => $row['vfamref']],
                    'now' => ['vin' => (string) $vehicle['vin'], 'vfam' => (string) $vehicle['vfam'], 'vfamref' => trim((string) $vehicle['vfamref'])],
                ];
            }
            $pdo->commit();
            return ['error' => null, 'taken' => $taken, 'skipped' => $skipped];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            return ['error' => 'Nothing was updated: the lines could not be updated together.', 'taken' => [], 'skipped' => []];
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `ID` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function delete(int $id): bool
    {
        try {
            $stmt = $this->db->pdo->prepare('DELETE FROM `' . self::TABLE . '` WHERE `ID` = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row): int
    {
        $cols = array_keys($row);
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO `' . self::TABLE . '` (`' . implode('`, `', $cols) . '`) VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')'
        );
        $stmt->execute(array_values($row));
        return (int) $this->db->pdo->lastInsertId();
    }
}
