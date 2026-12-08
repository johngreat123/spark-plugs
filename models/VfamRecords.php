<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/SearchIndex.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/Trim.php';

/**
 * What the VFAM box of a search tab finds (user, 2026-11-23: "when a VFAM
 * length is entered in the search tab, fetch all matching VFAM records and
 * display them in a selection popup ... show the VFAM, trim, and any relevant
 * specification details"). Reads only.
 *
 * Every tab looks through its own table (SOURCES), and a record is what that
 * tab opens: a 3V_supplementary record, a prefix, or - Plug Master and MAYT,
 * which keep many lines of one - a VFAM at one VFAM Ref.
 *
 * Which VFAMs match what was typed, ignoring case, spaces and hyphens, the
 * 9th character (the check digit, masked `*` / `#` in a Ref 11 VFAM) standing
 * for any one on either side:
 *  1. those equal to it, then the longer ones that start with it - KMHDG41C
 *     finds KMHDG41C0, KMHDG41C2 ... One typed whole and shorter than
 *     FULL characters (KMH) is matched by itself: half the table starts so;
 *  2. Supplementary and Trim, when none does: records whose VIN starts so;
 *  3. otherwise the longest VFAM it starts with (VinDetail::familySql()'s
 *     third step): KMHCT41DBGU99999 finds KMHCT41D*GU.
 */
final class VfamRecords
{
    /** The most records one answer holds; `more` says there were others. */
    public const LIMIT = 200;

    /** The length of nearly every VFAM: entered, it is looked up by itself (workflow-console.js VFAM_FULL). */
    public const FULL = 8;

    /** What each search tab's VFAM box looks through. */
    private const SOURCES = [
        'supplementary' => '3V_supplementary',
        'trim'          => '3V_supplementary',
        'prefix'        => 'prefixes',
        'plugmaster'    => '3P_plugmaster',
        'mayt'          => '3V_mayt',
    ];

    /** The 3V_supplementary columns a tab needs of a record it is handed (VinDetail::supplementaryChoices()). */
    private const LEAN = ['id', 'vin', 'wmi', 'vfam', 'vfamlen', 'module', 'modulesub', 'yearpos', 'seriallen', 'make', 'model',
        'engine', 'engineCylinders', 'vfamref', 'vinyear', 'genfr', 'gento', 'trim', 'msrp'];

    /** The details the pop-up shows, by their 3V_supplementary names. */
    private const SPEC = ['vin', 'vfam', 'vfamref', 'make', 'model', 'module', 'modulesub', 'genfr', 'gento', 'vinyear', 'trim', 'msrp',
        'currency', 'engine', 'engdesc', 'displacementL', 'DisplacementCC', 'engineCylinders', 'englayout', 'FuelTypePrimary',
        'FuelTypeSecondary', 'EngineHP', 'bodytype', 'body', 'doors', 'seats', 'DriveType', 'TransmissionStyle', 'TransmissionSpeeds',
        'ftype', 'category'];

    /** The most trim names listed for one record. */
    private const TRIM_NAMES = 8;

    private \PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection()->pdo;
    }

    public static function has(string $source): bool
    {
        return isset(self::SOURCES[$source]);
    }

    /**
     * The records the VFAM typed finds. Each carries, under `_vf`, what the
     * pop-up shows of it: `spec` (SPEC), `trims` (its VFAM + Ref's trims in
     * vehicleprices), `exact` (its VFAM is the one typed) and, for Plug Master
     * and MAYT, `count` (the lines on file). `match` says how they were found:
     * exact, starts, vin or longest; '' when none.
     *
     * @return array{records: list<array<string, mixed>>, match: string, more: bool}
     */
    public function find(string $value, string $source): array
    {
        $none = ['records' => [], 'match' => '', 'more' => false];
        $code = VinDetail::searchCode($value);
        if (trim($code, '*#') === '' || !self::has($source)) {
            return $none;
        }
        try {
            $table = self::SOURCES[$source];
            [$exact, $longer] = $this->vfamsOf($table, $code);
            $priced = [];
            if ($source === 'trim') {
                // A VFAM that has trims and no record of its own counts too.
                $priced = $this->vfamsOf('vehicleprices', $code);
                $exact = self::union($exact, $priced[0]);
                $longer = self::union($longer, $priced[1]);
            }
            // Typed whole: a short one names itself, not all that start so.
            if ($exact !== [] && mb_strlen($code) < self::FULL) {
                $longer = [];
            }
            $vfams = array_merge($exact, $longer);
            $match = $exact !== [] ? 'exact' : ($longer !== [] ? 'starts' : '');
            $rows = [];
            if ($vfams !== []) {
                $rows = $this->rowsOf($table, $vfams, $exact);
            } elseif ($table === '3V_supplementary') {
                $rows = $this->rowsByVinStart($code);
                $match = $rows === [] ? '' : 'vin';
            }
            if ($vfams === [] && $rows === []) {
                $longest = VinDetail::longestVfamOf($this->pdo, $table, 'vfam', $code);
                if ($longest === '' && $source === 'trim') {
                    $longest = VinDetail::longestVfamOf($this->pdo, 'vehicleprices', 'vfam', $code);
                }
                if ($longest === '') {
                    return $none;
                }
                $vfams = [$longest];
                $rows = $this->rowsOf($table, $vfams, []);
                $match = 'longest';
            }
            $isExact = array_flip(array_map(static fn (string $v): string => self::key($v), $exact));
            $records = match ($source) {
                'prefix'             => $this->prefixes($rows),
                'plugmaster', 'mayt' => $this->byRef($rows, $source),
                default              => $this->supplementary($rows),
            };
            if ($source === 'trim' && $vfams !== []) {
                $records = array_merge($records, $this->pricedOnly($vfams, $records));
            }
            foreach ($records as &$r) {
                $r['_vf']['exact'] = isset($isExact[self::key((string) $r['vfam'])]);
            }
            unset($r);
            if ($source === 'trim') {
                usort($records, static fn (array $a, array $b): int => self::inOrder($a, $b));
            }
            $more = count($records) > self::LIMIT;
            return ['records' => array_slice($records, 0, self::LIMIT), 'match' => $match, 'more' => $more];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return $none;
        }
    }

    // -------- which VFAMs --------

    /**
     * The VFAMs of $table (as stored) that are $code, and the longer ones that
     * start with it. Read through the column's index, the 9th character and a
     * typed `*` / `#` open, then compared one by one.
     *
     * @return array{0: list<string>, 1: list<string>} [equal, longer]
     */
    private function vfamsOf(string $table, string $code): array
    {
        $chars = mb_str_split($code);
        $pattern = '';
        foreach ($chars as $i => $c) {
            $pattern .= ($i === 8 || $c === '*' || $c === '#') ? '_' : addcslashes($c, '\%_');
        }
        $stmt = $this->pdo->prepare("SELECT DISTINCT `vfam` FROM `{$table}` WHERE `vfam` LIKE ? ORDER BY `vfam` LIMIT " . (SearchIndex::MAX_FAMILIES + 1));
        $stmt->execute([$pattern . '%']);
        $equal = [];
        $longer = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $stored) {
            $s = mb_str_split(VinDetail::searchCode((string) $stored));
            if (count($s) < count($chars) || !self::startsAlike($chars, $s)) {
                continue;
            }
            if (count($s) === count($chars)) {
                $equal[] = (string) $stored;
            } else {
                $longer[] = (string) $stored;
            }
        }
        return [$equal, $longer];
    }

    /**
     * Whether the stored characters start with the typed ones, a `*` or `#` on
     * either side standing for any one.
     *
     * @param list<string> $typed
     * @param list<string> $stored
     */
    private static function startsAlike(array $typed, array $stored): bool
    {
        foreach ($typed as $i => $c) {
            $s = $stored[$i] ?? '';
            if ($s !== $c && $c !== '*' && $c !== '#' && $s !== '*' && $s !== '#') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string> both, one of each whatever its capitals
     */
    private static function union(array $a, array $b): array
    {
        $out = [];
        foreach (array_merge($a, $b) as $v) {
            $out[self::key($v)] ??= $v;
        }
        return array_values($out);
    }

    private static function key(string $vfam): string
    {
        return mb_strtoupper(trim($vfam));
    }

    private static function refKey(string $vfam, string $ref): string
    {
        return self::key($vfam) . "\0" . mb_strtoupper(trim($ref));
    }

    private static function marks(array $list): string
    {
        return implode(', ', array_fill(0, count($list), '?'));
    }

    // -------- their rows --------

    /**
     * Every row of these VFAMs: the ones typed whole first, then by VFAM and
     * VFAM Ref.
     *
     * @param list<string> $vfams
     * @param list<string> $first
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $table, array $vfams, array $first): array
    {
        $id = $table === '3V_mayt' ? 'ID' : 'id';
        // Plug Master and MAYT keep many lines of one VFAM + Ref (byRef()).
        $limit = in_array($table, ['3P_plugmaster', '3V_mayt'], true) ? 4000 : self::LIMIT + 1;
        $order = $first === [] ? '' : '(`vfam` IN (' . self::marks($first) . ')) DESC, ';
        $ref = $table === 'prefixes' ? '' : 'CAST(`vfamref` AS UNSIGNED), ';
        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE `vfam` IN (" . self::marks($vfams)
            . ") ORDER BY {$order}`vfam`, {$ref}`{$id}` LIMIT {$limit}");
        $stmt->execute(array_merge($vfams, $first));
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> the 3V_supplementary records whose VIN starts with $code */
    private function rowsByVinStart(string $code): array
    {
        [$sql, $params] = VinDetail::codeMatch('vin', $code, true);
        $stmt = $this->pdo->prepare("SELECT * FROM `3V_supplementary` WHERE {$sql} ORDER BY `vfam`, CAST(`vfamref` AS UNSIGNED), `id` LIMIT "
            . (self::LIMIT + 1));
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * 3V_supplementary rows as the tabs take them, with their details.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function supplementary(array $rows): array
    {
        $trims = $this->trimsOf(array_map(static fn (array $r): string => (string) $r['vfam'], $rows));
        $lean = array_flip(self::LEAN);
        return array_map(static fn (array $r): array => array_intersect_key($r, $lean) + [
            '_vf' => [
                'spec'  => self::spec($r),
                'trims' => $trims[self::refKey((string) $r['vfam'], (string) $r['vfamref'])] ?? null,
            ],
        ], $rows);
    }

    /**
     * `prefixes` rows, whole (the tab lays every column out), with their
     * details under the names the pop-up reads.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function prefixes(array $rows): array
    {
        $vfams = array_map(static fn (array $r): string => (string) $r['vfam'], $rows);
        $trims = $this->trimsOf($vfams, false);
        $supp = $this->suppByVfam($vfams);
        $out = [];
        foreach ($rows as $r) {
            $s = $supp[self::key((string) $r['vfam'])][0] ?? [];
            // The prefix's own values first, 3V_supplementary's where it has none.
            $own = [
                'vin' => $r['uservin'] ?? '', 'vfam' => $r['vfam'] ?? '', 'make' => $r['make'] ?? '', 'model' => $r['model'] ?? '',
                'genfr' => $r['yearfrom'] ?? '', 'gento' => $r['yearto'] ?? '', 'engdesc' => $r['engine'] ?? '',
                'FuelTypePrimary' => $r['fueltype'] ?? '', 'bodytype' => $r['body'] ?? '', 'doors' => $r['doors'] ?? '',
                'seats' => $r['seats'] ?? '', 'ftype' => $r['ftype'] ?? '', 'category' => $r['category'] ?? '',
            ];
            $spec = self::spec($own);
            foreach (['engdesc', 'bodytype', 'DriveType', 'TransmissionStyle', 'TransmissionSpeeds', 'doors', 'EngineHP', 'module', 'modulesub'] as $k) {
                if ($spec[$k] === '') {
                    $spec[$k] = self::val($s[$k] ?? '');
                }
            }
            $spec['trim'] = self::trimNames($supp[self::key((string) $r['vfam'])] ?? []);
            $out[] = $r + ['_vf' => ['spec' => $spec, 'trims' => $trims[self::key((string) $r['vfam'])] ?? null]];
        }
        return $out;
    }

    /**
     * Plug Master / MAYT lines, one record per VFAM at one VFAM Ref, with its
     * 3V_supplementary record's details (the line's own where it has none).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function byRef(array $rows, string $source): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[self::refKey((string) $r['vfam'], (string) $r['vfamref'])][] = $r;
        }
        $vfams = array_map(static fn (array $g): string => (string) $g[0]['vfam'], array_values($groups));
        $trims = $this->trimsOf($vfams);
        $supp = $this->suppByVfam($vfams);
        $plug = $source === 'plugmaster';
        $out = [];
        foreach ($groups as $key => $lines) {
            $r = $lines[0];
            $vins = array_values(array_unique(array_filter(array_map(static fn (array $l): string => trim((string) $l['vin']), $lines))));
            $mine = array_values(array_filter($supp[self::key((string) $r['vfam'])] ?? [], static fn (array $s): bool =>
                self::refKey((string) $s['vfam'], (string) $s['vfamref']) === $key));
            // Of that ref's records, the one of the line's own VIN.
            $s = $mine[0] ?? [];
            foreach ($mine as $m) {
                if ($vins !== [] && strcasecmp(VinDetail::bareVin((string) $m['vin']), VinDetail::bareVin($vins[0])) === 0) {
                    $s = $m;
                    break;
                }
            }
            $spec = self::spec($s);
            $line = [
                'vin' => $vins[0] ?? '', 'vfam' => $r['vfam'], 'vfamref' => $r['vfamref'],
                'make' => $r[$plug ? 'vehiclemake' : 'make'] ?? '', 'model' => $r['model'] ?? '',
                'genfr' => $r[$plug ? 'partgenfr' : 'genfr'] ?? '', 'gento' => $r[$plug ? 'partgento' : 'gento'] ?? '',
                'modulesub' => $plug ? '' : ($r['modulesub'] ?? ''),
            ];
            foreach ($line as $k => $v) {
                if (self::val($v) !== '') {
                    $spec[$k] = self::val($v);
                }
            }
            if ($spec['trim'] === '') {
                $spec['trim'] = self::trimNames($mine);
            }
            $out[] = [
                'vfam' => (string) $r['vfam'], 'vfamref' => (string) $r['vfamref'], 'vin' => $spec['vin'],
                '_vf'  => ['spec' => $spec, 'trims' => $trims[$key] ?? null, 'count' => count($lines), 'vins' => count($vins)],
            ];
        }
        return $out;
    }

    /**
     * Trim's VFAM + Refs that have rows in vehicleprices and no record in
     * $have, each from its first row.
     *
     * @param list<string> $vfams
     * @param list<array<string, mixed>> $have
     * @return list<array<string, mixed>>
     */
    private function pricedOnly(array $vfams, array $have): array
    {
        $known = [];
        foreach ($have as $r) {
            $known[self::refKey((string) $r['vfam'], (string) $r['vfamref'])] = true;
        }
        $stmt = $this->pdo->prepare('SELECT `id`, `vin`, `vfam`, `vfamref`, `make`, `model`, `genfr`, `gento` FROM `vehicleprices`
            WHERE `vfam` IN (' . self::marks($vfams) . ') ORDER BY `vfam`, `vfamref`, `id`');
        $stmt->execute($vfams);
        $out = [];
        $trims = $this->trimsOf($vfams);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $key = self::refKey((string) $r['vfam'], (string) $r['vfamref']);
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $out[] = ['id' => null] + array_diff_key($r, ['id' => 0]) + ['_vf' => ['spec' => self::spec($r), 'trims' => $trims[$key] ?? null]];
        }
        return $out;
    }

    /** The ones typed whole first, then by VFAM, VFAM Ref and record number. */
    private static function inOrder(array $a, array $b): int
    {
        return ($b['_vf']['exact'] <=> $a['_vf']['exact'])
            ?: strcmp(self::key((string) $a['vfam']), self::key((string) $b['vfam']))
            ?: ((int) $a['vfamref'] <=> (int) $b['vfamref'])
            ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
    }

    // -------- the details --------

    /** A value as shown: nothing for an "n/a" or a lone dot. */
    private static function val(mixed $v): string
    {
        $t = trim((string) $v);
        return in_array(strtolower($t), ['n/a', 'na', '.', '-', 'null'], true) ? '' : $t;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, string>
     */
    private static function spec(array $r): array
    {
        $out = [];
        foreach (self::SPEC as $k) {
            $out[$k] = self::val($r[$k] ?? '');
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $rows 3V_supplementary records; their trims, each once */
    private static function trimNames(array $rows): string
    {
        $names = [];
        foreach ($rows as $r) {
            $t = self::val($r['trim'] ?? '');
            if ($t !== '') {
                $names[mb_strtolower($t)] ??= $t;
            }
        }
        return implode(', ', array_slice(array_values($names), 0, self::TRIM_NAMES));
    }

    /**
     * The 3V_supplementary records of these VFAMs, by VFAM (as key() reads it).
     *
     * @param list<string> $vfams
     * @return array<string, list<array<string, mixed>>>
     */
    private function suppByVfam(array $vfams): array
    {
        $vfams = self::union($vfams, []);
        if ($vfams === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `vfam` IN (' . self::marks($vfams)
            . ') ORDER BY `vfam`, CAST(`vfamref` AS UNSIGNED), `id` LIMIT 2000');
        $stmt->execute($vfams);
        $out = [];
        while (($r = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $out[self::key((string) $r['vfam'])][] = array_intersect_key($r, array_flip(array_merge(['id'], self::SPEC)));
        }
        return $out;
    }

    /**
     * The trims vehicleprices keeps for these VFAMs: per VFAM + Ref, or per
     * VFAM ($byRef false). `incomplete` counts the years that have no trim yet
     * (Trim::PLACEHOLDER rows).
     *
     * @param list<string> $vfams
     * @return array<string, array{names: list<string>, total: int, from: string, to: string, incomplete: int}>
     */
    private function trimsOf(array $vfams, bool $byRef = true): array
    {
        $vfams = self::union($vfams, []);
        if ($vfams === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT `vfam`, `vfamref`, `trim`, MIN(`year`) AS lo, MAX(`year`) AS hi, COUNT(*) AS n FROM `vehicleprices`
            WHERE `vfam` IN (' . self::marks($vfams) . ') GROUP BY `vfam`, `vfamref`, `trim` ORDER BY `trim`');
        $stmt->execute($vfams);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $key = $byRef ? self::refKey((string) $r['vfam'], (string) $r['vfamref']) : self::key((string) $r['vfam']);
            $out[$key] ??= ['names' => [], 'total' => 0, 'from' => '', 'to' => '', 'incomplete' => 0];
            $name = trim((string) $r['trim']);
            if ($name === '') {
                continue;
            }
            if (Trim::isPlaceholderTrim($name)) {
                $out[$key]['incomplete'] += (int) $r['n'];
                continue;
            }
            if (in_array($name, $out[$key]['names'], true)) {
                continue;
            }
            $out[$key]['total']++;
            if (count($out[$key]['names']) < self::TRIM_NAMES) {
                $out[$key]['names'][] = $name;
            }
            $lo = trim((string) $r['lo']);
            $hi = trim((string) $r['hi']);
            if ($lo !== '' && ($out[$key]['from'] === '' || $lo < $out[$key]['from'])) {
                $out[$key]['from'] = $lo;
            }
            if ($hi !== '' && $hi > $out[$key]['to']) {
                $out[$key]['to'] = $hi;
            }
        }
        return $out;
    }
}
