<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/SearchIndex.php';

use Medoo\Medoo;

/**
 * VIN family/module resolution against the `5_vdetails` and `3v_supplementary` database tables
 * with fallback to standard catalog patterns.
 *
 * A VIN is matched by trying progressively shorter prefixes (longest, most
 * specific match first). Each pattern may contain '*' or '#' as wildcard characters.
 */
final class VinDetail
{
    /**
     * The placeholder the reference tables use in place of a real value — the
     * Engine dropdown's "engine unknown" option, and `eng.secondaryfuel` for
     * an engine with no secondary fuel.
     */
    public const NOT_AVAILABLE = 'n/a';

    private Medoo $db;

    /**
     * Read once per request: an upload asks for each row. learnPattern(), the
     * only thing here that adds to them, drops both.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $rulesRead = null;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $referenceRead = null;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    /**
     * Module MA has no defined Year Position — nothing in it ever carries a
     * model-year check digit, regardless of which modulesub — so this is
     * "n/a" for every MA row, full stop, rather than left to whatever each
     * individual 5_vdetails row's own yearpos column happens to say.
     *
     * That per-row column is otherwise the source of truth for every other
     * module, but it means an MA modulesub that had never been learned yet
     * (no matching row to answer "n/a" for it) fell back to a plain default
     * instead — which is exactly how 87 existing `3v_supplementary` records
     * under modulesub 'ma8' ended up saved with yearpos '10'/'11': the
     * *learned* MA patterns (ch11/ma9/ma10/sc6/sc7) all said n/a, but 'ma8'
     * had no row of its own to say the same. Enforcing the rule here — on
     * every resolve and on every newly learned pattern — means a not-yet-seen
     * MA modulesub can never repeat that, instead of needing a 5_vdetails row
     * added by hand for each new one as it turns up.
     */
    private function normalizeYearpos(string $module, string $yearpos): string
    {
        return strcasecmp(trim($module), 'MA') === 0 ? self::NOT_AVAILABLE : $yearpos;
    }

    /**
     * Resolve a VIN or COD against the reference records by trying:
     * 1. Exact or prefix match against COD
     * 2. Progressively shorter prefix match against VFAM patterns (wildcard-aware)
     * 3. Partial prefix match for shorter queries (>= 3 chars)
     *
     * @return array<string, mixed>|null
     */
    public function resolveByVin(string $query): ?array
    {
        $query = strtoupper(trim($query));

        if ($query === '') {
            return null;
        }

        // Reference patterns only: a VIN with no record of its own fills
        // nothing from another record (one of the same VFAM, or the pattern
        // learned from it). Its own record, if it has one, is loaded by
        // supp-by-vin instead.
        $rows = $this->referenceRead ??= $this->getAllRows(true);

        if (empty($rows)) {
            return null;
        }

        // 1. Direct match by COD (if present)
        foreach ($rows as $row) {
            if (!empty($row['cod']) && strcasecmp((string) $row['cod'], $query) === 0) {
                $row['yearpos'] = $this->normalizeYearpos((string) ($row['module'] ?? ''), (string) ($row['yearpos'] ?? ''));
                return $row;
            }
        }

        // 2. Wildcard prefix matching against VFAM
        $lengths = array_unique(array_map(static fn (array $row): int => (int) ($row['vfamlen'] ?? 0), $rows));
        rsort($lengths, SORT_NUMERIC);

        foreach ($lengths as $length) {
            if ($length <= 0 || strlen($query) < $length) {
                continue;
            }

            $prefix = substr($query, 0, $length);

            foreach ($rows as $row) {
                if ((int) ($row['vfamlen'] ?? 0) !== $length) {
                    continue;
                }

                if (!empty($row['vfam']) && $this->wildcardMatch((string) $row['vfam'], $prefix)) {
                    $row['yearpos'] = $this->normalizeYearpos((string) ($row['module'] ?? ''), (string) ($row['yearpos'] ?? ''));
                    return $row;
                }
            }
        }

        // 3. Partial prefix match for shorter queries (e.g. query has 3 to 10 chars)
        if (strlen($query) >= 3) {
            foreach ($rows as $row) {
                if (empty($row['vfam'])) {
                    continue;
                }
                $vfam = (string) $row['vfam'];
                $subVfam = substr($vfam, 0, strlen($query));
                if ($this->wildcardMatch($subVfam, $query)) {
                    $row['yearpos'] = $this->normalizeYearpos((string) ($row['module'] ?? ''), (string) ($row['yearpos'] ?? ''));
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * Resolve directly by a chosen `modulesub` value (from the search dropdown).
     *
     * @return array<string, mixed>|null
     */
    public function resolveByModuleSub(string $modulesub): ?array
    {
        $modulesub = trim($modulesub);
        if ($modulesub === '') {
            return null;
        }

        $rows = $this->getAllRows();
        foreach ($rows as $row) {
            if (!empty($row['modulesub']) && strcasecmp((string) $row['modulesub'], $modulesub) === 0) {
                $row['yearpos'] = $this->normalizeYearpos((string) ($row['module'] ?? ''), (string) ($row['yearpos'] ?? ''));
                return $row;
            }
        }

        return null;
    }

    /**
     * Distinct `module` values, for the Module search dropdown.
     *
     * @return string[]
     */
    public function listModules(): array
    {
        $rows = $this->getAllRows();
        $modules = [];
        foreach ($rows as $row) {
            $m = trim((string) ($row['module'] ?? ''));
            if ($m !== '') {
                $modules[$m] = true;
            }
        }
        $list = array_map('strval', array_keys($modules));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `modulesub` values, optionally narrowed to one module,
     * for the Module Sub search dropdown.
     *
     * @return string[]
     */
    public function listModuleSubs(?string $module = null): array
    {
        $rows = $this->getAllRows();
        $subs = [];
        $filterModule = ($module !== null && trim($module) !== '') ? trim($module) : null;

        foreach ($rows as $row) {
            if ($filterModule !== null && strcasecmp((string) ($row['module'] ?? ''), $filterModule) !== 0) {
                continue;
            }
            $s = trim((string) ($row['modulesub'] ?? ''));
            if ($s !== '') {
                $subs[$s] = true;
            }
        }
        $list = array_map('strval', array_keys($subs));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * All rows from the `3V_vehiclemodels` reference table (renamed from
     * `5_vehiclemodels`, itself renamed from `3v_vehiclemodels`, itself
     * renamed from `make`; make/model/makecode/modelcode columns are
     * unchanged). Like `3v_supplementary`, a leading digit means Medoo's own
     * query builder can't address this table (it errors with "Incorrect
     * table name"), so this goes through raw PDO instead — see the same
     * note on findSupplementaryRowsByVin().
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllMakeRows(): array
    {
        try {
            $stmt = $this->db->pdo->query('SELECT `make`, `model`, `makecode`, `modelcode` FROM `3V_vehiclemodels`');
            return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Distinct `make` values, for the Make search dropdown.
     *
     * @return string[]
     */
    public function listMakes(): array
    {
        $rows = $this->getAllMakeRows();
        $set = [];
        foreach ($rows as $r) {
            $m = trim((string) ($r['make'] ?? ''));
            if ($m !== '') {
                $set[$m] = true;
            }
        }
        // array_keys() silently casts purely-numeric string keys (e.g. Audi's
        // model "80") to PHP ints, which json_encode then serializes as JSON
        // numbers instead of strings — cast back to string to keep the API
        // contract consistent (frontend always expects string[]).
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `model` values, optionally narrowed to one make,
     * for the Model search dropdown.
     *
     * @return string[]
     */
    public function listModels(?string $make = null): array
    {
        $rows = $this->getAllMakeRows();
        $filterMake = ($make !== null && trim($make) !== '') ? trim($make) : null;
        $set = [];
        foreach ($rows as $r) {
            if ($filterMake !== null && strcasecmp((string) ($r['make'] ?? ''), $filterMake) !== 0) {
                continue;
            }
            $m = trim((string) ($r['model'] ?? ''));
            if ($m !== '') {
                $set[$m] = true;
            }
        }
        // array_keys() silently casts purely-numeric string keys (e.g. Audi's
        // model "80") to PHP ints, which json_encode then serializes as JSON
        // numbers instead of strings — cast back to string to keep the API
        // contract consistent (frontend always expects string[]).
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Look up the stored makecode/modelcode for an exact make+model pair.
     *
     * @return array{makecode: string, modelcode: string}|null
     */
    public function lookupMakeModelCodes(string $make, string $model): ?array
    {
        $make = trim($make);
        $model = trim($model);
        if ($make === '' || $model === '') {
            return null;
        }

        foreach ($this->getAllMakeRows() as $r) {
            if (strcasecmp((string) ($r['make'] ?? ''), $make) === 0 && strcasecmp((string) ($r['model'] ?? ''), $model) === 0) {
                return [
                    'makecode'  => (string) ($r['makecode'] ?? ''),
                    'modelcode' => (string) ($r['modelcode'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * All rows from the `5_engine` reference table (renamed from `1V_engine`;
     * make/engine/DisplacementCC), optionally narrowed to one make, in
     * insertion order — each make's rows end with an "n/a" placeholder so it
     * always sorts last.
     *
     * Like `3v_supplementary` and `3V_vehiclemodels`, a leading digit means
     * Medoo's own query builder can't address this table (it errors with
     * "Incorrect table name"), so this goes through a raw PDO query instead.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllEngineRows(): array
    {
        try {
            $stmt = $this->db->pdo->query(
                'SELECT `make`, `engine`, `enginelayout`, `numberofcylinders`, `primaryfuel`, `secondaryfuel`, `DisplacementCC` FROM `5_engine` ORDER BY `id` ASC'
            );
            return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Options for the Engine lookup dropdown, scoped to the selected make.
     *
     * Selecting ACURA lists ACURA's engines, AUDI lists AUDI's, and so on — so
     * the engine that gets picked really is one of that make's, and the layout,
     * displacement and cylinder count it fills in belong together.
     *
     * The catch is coverage: the Make dropdown is fed by the `3V_vehiclemodels`
     * reference table (renamed from `make`), which is far larger than `5_engine`, so most makes (AM GENERAL, for
     * one) have no engine rows at all — scoping alone left the dropdown empty
     * and unusable for them. Hence the fallback: a make with engines of its own
     * gets exactly those, and a make with none gets the full list instead, each
     * option tagged with the make it belongs to so a cross-make pick stays
     * obvious. Either way the dropdown always has something to offer.
     *
     * Engines with no recorded displacement (the "n/a" placeholders)
     * are collapsed into a single option and listed last — picking one leaves
     * Displacement (CC) and Engine Cylinders empty and editable for manual
     * entry, and is how a make's engine is recorded as simply unknown.
     *
     * @return array<int, array{value:string, hint:string}>
     */
    public function listEngines(string $make = ''): array
    {
        $make = trim($make);
        $rows = $this->getAllEngineRows();

        $ownRows = [];
        if ($make !== '') {
            foreach ($rows as $r) {
                if (strcasecmp(trim((string) ($r['make'] ?? '')), $make) === 0) {
                    $ownRows[] = $r;
                }
            }
        }

        // Scope to the make's own engines where it has any; otherwise offer
        // every engine, and only then is the make worth showing per option
        // (scoped rows all share the selected make, so a hint would be noise).
        $useRows = $ownRows !== [] ? $ownRows : $rows;
        $showHint = $ownRows === [];

        $options = [];
        $placeholders = [];
        $seenPlaceholder = [];

        foreach ($useRows as $r) {
            $engine = trim((string) ($r['engine'] ?? ''));
            if ($engine === '') {
                continue;
            }

            $cc = $r['DisplacementCC'] ?? null;
            if ($cc === null || $cc === '') {
                $key = strtoupper($engine);
                if (!isset($seenPlaceholder[$key])) {
                    $seenPlaceholder[$key] = true;
                    $placeholders[] = ['value' => $engine, 'hint' => ''];
                }
                continue;
            }

            $options[] = [
                'value' => $engine,
                'hint'  => $showHint ? trim((string) ($r['make'] ?? '')) : '',
            ];
        }

        return array_merge($options, $placeholders);
    }

    /**
     * Normalise a reference-table cell to a non-empty string, or null.
     */
    private static function engValue(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }

    /**
     * Look up everything `5_engine` records for one engine: `DisplacementCC`,
     * `enginelayout`, `numberofcylinders`, `primaryfuel` and `secondaryfuel`.
     * The CC is handed back under the key `displacementcc`, the name the
     * console's engine-details answer has always used.
     *
     * Matching is unchanged from when only CC was read: a row matching both
     * make and engine wins outright; otherwise the first non-null value found
     * among the rows carrying that engine name is used per field, so an engine
     * picked from a different make (the Engine list isn't scoped to Make — see
     * listEngines()) still fills what it can. A field stays null when the table
     * has nothing for it — for the "n/a" placeholder engines that is
     * every field — leaving the form field to be filled in by hand.
     *
     * @return array{displacementcc:?string, enginelayout:?string, numberofcylinders:?string, primaryfuel:?string, secondaryfuel:?string}
     */
    public function lookupEngineDetails(string $make, string $engine): array
    {
        $empty = [
            'displacementcc'    => null,
            'enginelayout'      => null,
            'numberofcylinders' => null,
            'primaryfuel'       => null,
            'secondaryfuel'     => null,
        ];

        $engine = trim($engine);
        if ($engine === '') {
            return $empty;
        }

        $make = trim($make);
        $fallback = $empty;

        foreach ($this->getAllEngineRows() as $r) {
            if (strcasecmp((string) ($r['engine'] ?? ''), $engine) !== 0) {
                continue;
            }

            $vals = [
                'displacementcc'    => self::engValue($r['DisplacementCC'] ?? null),
                'enginelayout'      => self::engValue($r['enginelayout'] ?? null),
                'numberofcylinders' => self::engValue($r['numberofcylinders'] ?? null),
                'primaryfuel'       => self::engValue($r['primaryfuel'] ?? null),
                'secondaryfuel'     => self::engValue($r['secondaryfuel'] ?? null),
            ];

            // A real engine with no secondary fuel recorded runs on one fuel,
            // so say so rather than leaving the field blank — a blank reads as
            // "not filled in yet". The "n/a" placeholder engines are exempt:
            // nothing is known about them, secondary fuel included.
            if ($vals['secondaryfuel'] === null
                && strcasecmp(trim((string) ($r['engine'] ?? '')), self::NOT_AVAILABLE) !== 0
            ) {
                $vals['secondaryfuel'] = self::NOT_AVAILABLE;
            }

            if ($make !== '' && strcasecmp((string) ($r['make'] ?? ''), $make) === 0) {
                return $vals;
            }
            foreach ($vals as $k => $v) {
                if ($fallback[$k] === null) {
                    $fallback[$k] = $v;
                }
            }
        }

        return $fallback;
    }

    /**
     * The stored `DisplacementCC` for an engine — see lookupEngineDetails().
     */
    public function lookupEngineDisplacement(string $make, string $engine): ?string
    {
        return $this->lookupEngineDetails($make, $engine)['displacementcc'];
    }

    /**
     * Distinct `fueltype` values from the `1V_vehiclefueltypes` reference
     * table (renamed from `5_vehiclefueltype`; its `fuel` column was renamed
     * to `fueltype` and `fuelid` to `id`). Like `3v_supplementary` and
     * `3V_vehiclemodels`, a leading digit means Medoo's own query builder
     * can't address this table (it errors with "Incorrect table name"), so
     * this goes through a raw PDO query instead.
     *
     * Fuel Type (Primary) and (Secondary) are fed from `5_engine` by the selected
     * engine rather than picked from a list, so nothing in the console calls
     * this any more; it stays as the reference-table endpoint for `1V_vehiclefueltypes`.
     *
     * @return string[]
     */
    public function listFuelTypes(): array
    {
        try {
            $stmt = $this->db->pdo->query('SELECT `fueltype` FROM `1v_vehiclefueltypes`');
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        $set = [];
        foreach ($rows as $r) {
            $f = trim((string) ($r['fueltype'] ?? ''));
            if ($f !== '') {
                $set[$f] = true;
            }
        }
        // array_keys() silently casts purely-numeric string keys (e.g. Audi's
        // model "80") to PHP ints, which json_encode then serializes as JSON
        // numbers instead of strings — cast back to string to keep the API
        // contract consistent (frontend always expects string[]).
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `englayout` values from the `1v_enginelayouts` reference
     * table (renamed from `5_enginelayouts`; its `layoutnumber` column was
     * renamed to `englayout`). Not to be confused with `5_engine`'s own
     * `enginelayout` column, a different table entirely.
     *
     * Like `3v_supplementary` and `5_engine`, a leading digit means Medoo's
     * own query builder can't address this table (it errors with "Incorrect
     * table name"), so this goes through a raw PDO query instead.
     *
     * @return string[]
     */
    public function listEngineLayouts(): array
    {
        try {
            $stmt = $this->db->pdo->query('SELECT `englayout` FROM `1v_enginelayouts`');
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        $set = [];
        foreach ($rows as $r) {
            $l = trim((string) ($r['englayout'] ?? ''));
            if ($l !== '') {
                $set[$l] = true;
            }
        }
        // array_keys() silently casts purely-numeric string keys (e.g. Audi's
        // model "80") to PHP ints, which json_encode then serializes as JSON
        // numbers instead of strings — cast back to string to keep the API
        // contract consistent (frontend always expects string[]).
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * `englayout` -> distinct `cylinders` values, from `1v_enginelayouts`.
     * Backs the Engine tab's layout -> cylinder-count lookup: pick "L" and
     * only the cylinder counts that actually exist for an L-layout engine
     * (3, 4, 6, ...) are offered; pick "V" and only V's (6, 8, ...) are.
     *
     * @return array<string, array<int, int>>
     */
    public function listCylindersByLayout(): array
    {
        try {
            $stmt = $this->db->pdo->query('SELECT `englayout`, `cylinders` FROM `1v_enginelayouts`');
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $layout = trim((string) ($r['englayout'] ?? ''));
            $cyl = (int) ($r['cylinders'] ?? 0);
            if ($layout === '' || $cyl <= 0) {
                continue;
            }
            if (!isset($map[$layout])) {
                $map[$layout] = [];
            }
            if (!in_array($cyl, $map[$layout], true)) {
                $map[$layout][] = $cyl;
            }
        }
        foreach ($map as &$cyls) {
            sort($cyls, SORT_NUMERIC);
        }
        unset($cyls);
        return $map;
    }

    /**
     * Distinct `bodytype` values from the `5_vehiclebodytype` reference
     * table (renamed from `1v_vehiclebodytype`; its `body` column was
     * renamed to `bodytype`). Also leading-digit-named, so this goes through
     * raw PDO for the same reason getAllMakeRows() and `3v_supplementary` do.
     *
     * @return string[]
     */
    public function listBodyTypes(): array
    {
        try {
            $stmt = $this->db->pdo->query('SELECT `bodytype` FROM `5_vehiclebodytype`');
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        $set = [];
        foreach ($rows as $r) {
            $b = trim((string) ($r['bodytype'] ?? ''));
            if ($b !== '') {
                $set[$b] = true;
            }
        }
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `symbol` values from the `currencies` reference table
     * (renamed from `currency`).
     *
     * @return string[]
     */
    public function listCurrencies(): array
    {
        try {
            $rows = $this->db->select('currencies', ['symbol']);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        $set = [];
        foreach ($rows as $r) {
            $c = trim((string) ($r['symbol'] ?? ''));
            if ($c !== '') {
                $set[$c] = true;
            }
        }
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * How many leading VIN characters make up the VMI — what the Country
     * Reference(VMI) box shows and 3V_supplementary.wmi saves: JTD for
     * JTD123456789.
     */
    public const VMI_LENGTH = 3;

    /**
     * `5_m_countries` keys its rows by 2-character codes in
     * `countryreference` (JT, 2F, 38) — see lookupCountryInfoByWmi(), which
     * reads them out of the 3-character VMI.
     */
    public const COUNTRY_CODE_LENGTH = 2;

    /** The VMI of a VIN: its first VMI_LENGTH characters, uppercased. */
    public static function vmiOf(string $vin): string
    {
        $vin = strtoupper(trim($vin));
        return strlen($vin) >= self::VMI_LENGTH ? substr($vin, 0, self::VMI_LENGTH) : '';
    }

    /**
     * Country of manufacture for a VMI, from the `5_m_countries` reference
     * table (renamed from `M_Countries`; its `wmi` column became `vmi` and
     * then `countryreference`, and `country` became `countryofmanufaturer`).
     * Returns null for a code that isn't on file so callers can show "n/a"
     * rather than guess.
     */
    public function lookupCountryByWmi(string $wmi): ?string
    {
        return $this->lookupCountryInfoByWmi($wmi)['country'];
    }

    /**
     * Country of manufacture *and* manufacturer for a VIN, from one
     * `5_m_countries` row matched on `countryreference` (2 characters).
     *
     * Pass the VIN, or at least its first 3 characters. The first two are
     * tried first (JT for JTDBR32E730123456, 38 for 38…); only when no row has
     * those are the last two of the three tried (TD). `reference` is the
     * code that matched (not what the VMI box shows —
     * that is the VIN's first three characters).
     * Several rows can share a code; the earliest-entered one answers.
     *
     * Like `3V_supplementary`, a leading digit in the table name means
     * Medoo's own query builder can't address it, so this is raw PDO.
     *
     * @return array{country: ?string, manufacturer: ?string, reference: ?string}
     */
    public function lookupCountryInfoByWmi(string $wmi): array
    {
        $none = ['country' => null, 'manufacturer' => null, 'reference' => null];
        $v = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $wmi) ?? '');
        if (strlen($v) < self::COUNTRY_CODE_LENGTH) {
            return $none;
        }

        $codes = [substr($v, 0, 2)];
        if (strlen($v) >= 3 && substr($v, 1, 2) !== $codes[0]) {
            $codes[] = substr($v, 1, 2);
        }

        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `countryreference`, `countryofmanufaturer`, `manufacturer` FROM `5_m_countries`
                 WHERE `countryreference` = :code ORDER BY `id` ASC LIMIT 1'
            );
            foreach ($codes as $code) {
                $stmt->execute(['code' => $code]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                if (!is_array($row)) {
                    continue;
                }
                $country = trim((string) ($row['countryofmanufaturer'] ?? ''));
                $manufacturer = trim((string) ($row['manufacturer'] ?? ''));
                return [
                    'country'      => $country !== '' ? $country : null,
                    'manufacturer' => $manufacturer !== '' ? $manufacturer : null,
                    'reference'    => $code,
                ];
            }
        } catch (Throwable $e) {
            Debug::record(__METHOD__, $e);
        }

        return $none;
    }

    /**
     * All rows from the `catrela` reference table (vtype/description/ftype —
     * vtype was `cat`, description was `type` before the columns were
     * renamed to better match what they actually hold: vtype is a short
     * vehicle-type label like "pickup"/"truck"/"van", description is the
     * longer free-text classification underneath it).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllCategoRows(): array
    {
        try {
            return $this->db->select('catrela', ['vtype', 'description', 'ftype']);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Distinct `vtype` values, for the Category search dropdown.
     *
     * @return string[]
     */
    public function listCategoCats(): array
    {
        $set = [];
        foreach ($this->getAllCategoRows() as $r) {
            $c = trim((string) ($r['vtype'] ?? ''));
            if ($c !== '') {
                $set[$c] = true;
            }
        }
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `description` values, optionally narrowed to one `vtype`,
     * for the Type search dropdown — feeds the Category -> Type -> FType
     * cascade (Type selection then auto-fills FType).
     *
     * @return string[]
     */
    public function listCategoTypes(?string $cat = null): array
    {
        $filterCat = ($cat !== null && trim($cat) !== '') ? trim($cat) : null;
        $set = [];
        foreach ($this->getAllCategoRows() as $r) {
            if ($filterCat !== null && strcasecmp((string) ($r['vtype'] ?? ''), $filterCat) !== 0) {
                continue;
            }
            $t = trim((string) ($r['description'] ?? ''));
            if ($t !== '') {
                $set[$t] = true;
            }
        }
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Distinct `ftype` values for one Category (catrela.vtype), for the F Type
     * dropdown in Vehicle Details Main — pickup has one (S2), truck and van
     * four each. Every F Type when no Category is given.
     *
     * @return string[]
     */
    public function listCategoFtypes(?string $cat = null): array
    {
        $filterCat = ($cat !== null && trim($cat) !== '') ? trim($cat) : null;
        $set = [];
        foreach ($this->getAllCategoRows() as $r) {
            if ($filterCat !== null && strcasecmp((string) ($r['vtype'] ?? ''), $filterCat) !== 0) {
                continue;
            }
            $f = trim((string) ($r['ftype'] ?? ''));
            if ($f !== '') {
                $set[$f] = true;
            }
        }
        $list = array_map('strval', array_keys($set));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Look up the ftype for a specific description within a category (vtype).
     * Used when Description is selected in Vehicle Details Main to auto-fill FType.
     *
     * @return string|null
     */
    public function lookupFtypeByDescription(string $cat, string $description): ?string
    {
        $cat = trim($cat);
        $description = trim($description);
        if ($cat === '' || $description === '') {
            return null;
        }

        foreach ($this->getAllCategoRows() as $r) {
            if (strcasecmp((string) ($r['vtype'] ?? ''), $cat) === 0 &&
                strcasecmp((string) ($r['description'] ?? ''), $description) === 0) {
                return trim((string) ($r['ftype'] ?? '')) ?: null;
            }
        }
        return null;
    }

    /**
     * Find the most recently saved supplementary record for an exact VIN match,
     * used to autofill the Vehicle Description tab when a VIN already exists —
     * and the duplicate check on Save. Hyphens, spaces and capitals aside
     * (searchCode()): ZC72S-118492 and zc72s118492 are one VIN.
     *
     * @return array<string, mixed>|null
     */
    public function findSupplementaryByVin(string $vin): ?array
    {
        $vin = self::searchCode($vin);
        if ($vin === '') {
            return null;
        }

        try {
            [$match, $args] = self::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare("SELECT * FROM `3V_supplementary` WHERE {$match} ORDER BY `id` DESC LIMIT 1");
            $stmt->execute($args);
            return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * Every row a VIN has in `3v_supplementary`, not just the newest.
     *
     * findSupplementaryByVin() answers "the record for this VIN" with an
     * ORDER BY id DESC LIMIT 1, which is the right answer only while a VIN has
     * one row. A VIN duplicated onto a second VFAM Ref has two, and that query
     * silently returns the higher ref while the operator believes they are
     * looking at the only record there is. This returns all of them so the
     * caller can say so instead of guessing.
     *
     * Oldest first: refs are assigned in ascending order, so 11 reads before 12.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findSupplementaryRowsByVin(string $vin, int $limit = 12): array
    {
        $vin = self::searchCode($vin);   // hyphens, spaces and capitals aside
        if ($vin === '' || $limit <= 0) {
            return [];
        }

        try {
            [$match, $args] = self::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare("SELECT * FROM `3V_supplementary` WHERE {$match} ORDER BY `id` ASC LIMIT ?");
            foreach ($args as $i => $arg) {
                $stmt->bindValue($i + 1, $arg);
            }
            $stmt->bindValue(count($args) + 1, $limit, \PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The record a family already holds at a given VFAM Ref, if any.
     *
     * VFAM Ref is the character length a VFAM pattern is measured against, so a
     * family has at most one record per ref - and the table bears that out:
     * (vfam, vfamref) is unique across every row in it. That makes this the
     * test for "has this already been duplicated?", which a VIN cannot answer,
     * because a VIN on the copy can be edited afterwards and often is.
     *
     * @return array<string, mixed>|null
     */
    public function findSupplementaryByVfamRef(string $vfam, string $vfamref, int $exceptId = 0): ?array
    {
        $vfam = trim($vfam);
        $vfamref = trim($vfamref);

        if ($vfam === '' || $vfamref === '') {
            return null;
        }

        try {
            $sql = 'SELECT * FROM `3V_supplementary` WHERE `vfam` = ? AND `vfamref` = ?';
            $params = [$vfam, $vfamref];

            if ($exceptId > 0) {
                $sql .= ' AND `id` <> ?';
                $params[] = $exceptId;
            }

            $sql .= ' ORDER BY `id` LIMIT 1';

            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * Every column of every row in `3v_supplementary`, for the View tab's "View All" grid.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAllSupplementary(int $limit = 1000): array
    {
        try {
            $stmt = $this->db->pdo->prepare('SELECT * FROM `3V_supplementary` ORDER BY `id` DESC LIMIT ?');
            $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Distinct known VINs (from previously submitted records), for the
     * VIN field's live suggestion dropdown.
     *
     * @return string[]
     */
    public function listVins(): array
    {
        $vins = [];

        try {
            // Medoo's table-name validator rejects identifiers starting with a
            // digit (like `3v_supplementary`), so this table can only be queried via PDO.
            $stmt = $this->db->pdo->query('SELECT `vin` FROM `3V_supplementary`');
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                $v = strtoupper(trim((string) $v));
                if ($v !== '') {
                    $vins[$v] = true;
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            // 3v_supplementary table unavailable
        }

        $list = array_keys($vins);
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);

        return $list;
    }

    /**
     * Derive the standard 11-character wildcard vfam pattern from a VIN:
     * positions 1-8 and 10-11 literal, position 9 (check digit) wildcarded.
     */
    public function derivePattern(string $vin, string $module = '', string $modulesub = ''): ?array
    {
        $vin = strtoupper(trim($vin));
        $rule = $this->vfamRuleFor($module, $modulesub);
        if ($rule === null || strlen($vin) < $rule['vfamlen']) {
            return null;
        }

        return [
            'vmi'     => strlen($vin) >= 3 ? substr($vin, 0, 3) : $vin,
            'vfam'    => self::sliceVfam($vin, $rule['vfamlen'], $rule['masked']),
            'vfamlen' => $rule['vfamlen'],
            'cod'     => $rule['cod'],
        ];
    }

    /**
     * How each module sub turns a VIN into its VFAM, read from its own
     * `5_vdetails` row (the first one, by id, for that module + module sub):
     * `vfamlen` is how many characters, and `cod` says how — "10P" is a
     * plain prefix (supp: AHTBB9JE000027557 -> AHTBB9JE00), "11ch" masks the
     * check digit at position 9 (ch11: AHTBB9JE*00). Nothing about a
     * particular VIN is kept here; the VFAM itself is always cut from the VIN
     * being entered.
     *
     * @return array<int, array{module: string, modulesub: string, vfamlen: int, masked: bool, cod: string}>
     */
    public function vfamRules(): array
    {
        if ($this->rulesRead !== null) {
            return $this->rulesRead;
        }
        try {
            $stmt = $this->db->pdo->query(
                'SELECT `module`, `modulesub`, `cod`, `vfamlen` FROM `5_vdetails` ORDER BY `id`'
            );
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }

        $rules = [];
        foreach ($rows as $r) {
            $module = trim((string) ($r['module'] ?? ''));
            $sub = trim((string) ($r['modulesub'] ?? ''));
            $len = (int) ($r['vfamlen'] ?? 0);
            $key = strtolower($module . '|' . $sub);
            if ($sub === '' || $len < 1 || $len > 17 || isset($rules[$key])) {
                continue;
            }
            $cod = trim((string) ($r['cod'] ?? ''));
            $rules[$key] = [
                'module'    => $module,
                'modulesub' => $sub,
                'vfamlen'   => $len,
                'masked'    => self::codIsMasked($cod, $sub),
                'cod'       => $cod !== '' ? $cod : $len . (self::codIsMasked($cod, $sub) ? 'ch' : 'P'),
            ];
        }
        return $this->rulesRead = array_values($rules);
    }

    /**
     * Supplementary Create (user, 2026-11-24: "if a valid VFAM cannot be
     * generated or found for that VIN, the record must not be saved"): the
     * VFAM a VIN gives with the Module and Module Sub chosen - cut from the
     * VIN by the module sub's rule, else (a module sub with no rule) the
     * longest VFAM on file under that Module and Module Sub that the VIN
     * starts with. error says what is wrong when there is none.
     *
     * A mark in front of the VIN (*19UDE2F30HA004766) is not part of it.
     *
     * @return array{vfam: string, vfamlen: int, error: string}
     */
    public function vfamFor(string $vin, string $module, string $modulesub): array
    {
        $none = static fn (string $why): array => ['vfam' => '', 'vfamlen' => 0, 'error' => $why];
        $vin = strtoupper(trim($vin));
        $module = trim($module);
        $sub = trim($modulesub);
        $bare = (string) preg_replace('/^[^A-Z0-9]+/', '', $vin);
        if ($bare === '') {
            return $none('No VIN was entered.');
        }
        if ($module === '' || $sub === '' || strcasecmp($module, 'n/a') === 0 || strcasecmp($sub, 'n/a') === 0) {
            return $none($module === '' || strcasecmp($module, 'n/a') === 0 ? 'No Module is chosen.' : 'No Module Sub is chosen.');
        }
        if (!preg_match('/^[A-Z0-9-]+$/', $bare)) {
            return $none('The VIN has characters a VIN cannot have: only letters, numbers and hyphens.');
        }
        // The rule of this very Module + Module Sub; a module sub that only
        // another Module has does not belong here.
        $rule = null;
        $others = [];
        foreach ($this->vfamRules() as $r) {
            if (strcasecmp($r['modulesub'], $sub) !== 0) {
                continue;
            }
            if (strcasecmp($r['module'], $module) === 0) {
                $rule ??= $r;
            } else {
                $others[$r['module']] = true;
            }
        }
        if ($rule === null && $others !== []) {
            return $none("Module Sub {$sub} is not one of Module {$module}'s (it is " . implode(', ', array_keys($others)) . "'s).");
        }
        if ($rule !== null) {
            $len = $rule['vfamlen'];
            // A VFAM is the start of a VIN, never the whole of it.
            if (strlen($bare) <= $len) {
                return $none('The VIN has ' . strlen($bare) . ' character' . (strlen($bare) === 1 ? '' : 's')
                    . "; {$sub} takes the first {$len} as the VFAM, so it needs more than {$len}.");
            }
            return ['vfam' => self::sliceVfam($bare, $len, $rule['masked']), 'vfamlen' => $len, 'error' => ''];
        }
        // No rule: found on file instead.
        try {
            $stmt = $this->db->pdo->prepare(
                "SELECT DISTINCT `vfam` FROM `3V_supplementary` WHERE `module` = ? AND `modulesub` = ? AND `vfam` LIKE ? AND `vfam` <> '' LIMIT 2000"
            );
            $stmt->execute([$module, $sub, substr($bare, 0, 3) . '%']);
            $best = '';
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                $v = strtoupper(trim((string) $v));
                $re = '/^' . str_replace(['\*', '\#'], '.', preg_quote($v, '/')) . './';
                if (strlen($v) > strlen($best) && preg_match($re, $bare)) {
                    $best = $v;
                }
            }
            if ($best !== '') {
                return ['vfam' => $best, 'vfamlen' => strlen($best), 'error' => ''];
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        return $none("Module Sub {$sub} has no VFAM rule, and no VFAM on file under it starts this VIN.");
    }

    /** A cod ending in "ch" masks position 9; one ending in "P" does not. */
    private static function codIsMasked(string $cod, string $modulesub): bool
    {
        if (preg_match('/ch$/i', $cod)) return true;
        if (preg_match('/p$/i', $cod)) return false;
        return (bool) preg_match('/^ch/i', $modulesub);
    }

    /** @return array{vfamlen: int, masked: bool, cod: string}|null */
    private function vfamRuleFor(string $module, string $modulesub): ?array
    {
        $module = strtolower(trim($module));
        $sub = strtolower(trim($modulesub));
        if ($sub === '') return null;
        $fallback = null;
        foreach ($this->vfamRules() as $r) {
            if (strtolower($r['modulesub']) !== $sub) continue;
            if ($module === '' || strtolower($r['module']) === $module) return $r;
            $fallback ??= $r;
        }
        return $fallback;
    }

    /** ch rules keep the first 8 characters, mask the 9th, then continue. */
    private static function sliceVfam(string $vin, int $len, bool $masked): string
    {
        return $masked && $len >= 9
            ? substr($vin, 0, 8) . '*' . substr($vin, 9, $len - 9)
            : substr($vin, 0, $len);
    }

    /**
     * Store a newly-encountered VIN pattern into `5_vdetails` (renamed from
     * `vdetails`) so future VINs from the same family auto-match. Skipped if
     * an equivalent vfam pattern already exists. Leading-digit-named, so
     * this goes through raw PDO for the same reason getAllMakeRows() and
     * `3v_supplementary` do.
     *
     * @return array<string, mixed>|false The new row (with id/cod), or false if not stored.
     */
    /** `5_vdetails.datasource` (16 chars) of a row learned from a saved 3v_supplementary record: supp#<its id>. */
    public const LEARNED_FROM = 'supp#';

    public function learnPattern(string $vin, string $module, string $modulesub, string $yearpos = '10', ?int $sourceId = null): array|false
    {
        $vin = strtoupper(trim($vin));
        $module = trim($module);
        $modulesub = trim($modulesub);

        if ($vin === '' || strlen($vin) < 11 || $module === '' || $modulesub === '') {
            return false;
        }

        // Already known? Don't duplicate.
        if ($this->resolveByVin($vin) !== null) {
            return false;
        }

        // Cut by the module sub's own rule. It used to be the ch11 shape
        // (8 + * + 2, cod "11P") whatever the module sub, so a learned ma9
        // row held an 11-character masked VFAM.
        $pattern = $this->derivePattern($vin, $module, $modulesub);
        if ($pattern === null) {
            return false;
        }
        $cod = $pattern['cod'];
        $yearpos = $this->normalizeYearpos($module, $yearpos !== '' ? $yearpos : '10');

        try {
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO `5_vdetails` (`cod`, `vmi`, `vfam`, `vfamlen`, `module`, `modulesub`, `yearpos`, `datasource`, `transactiondate`)
                 VALUES (:cod, :vmi, :vfam, :vfamlen, :module, :modulesub, :yearpos, :datasource, :transactiondate)'
            );
            $stmt->execute([
                'cod'       => $cod,
                'vmi'       => $pattern['vmi'],
                'vfam'      => $pattern['vfam'],
                'vfamlen'   => $pattern['vfamlen'],
                'module'    => $module,
                'modulesub' => $modulesub,
                'yearpos'   => $yearpos,
                // Which record taught it — deleting that record forgets it again.
                'datasource' => $sourceId !== null && $sourceId > 0 ? self::LEARNED_FROM . $sourceId : '',
                'transactiondate' => date('Y-m-d H:i:s'),
            ]);

            $id = (int) $this->db->pdo->lastInsertId();
            $this->rulesRead = $this->referenceRead = null;

            if ($id <= 0) {
                return false;
            }

            return [
                'id'        => $id,
                'cod'       => $cod,
                'vmi'       => $pattern['vmi'],
                'vfam'      => $pattern['vfam'],
                'vfamlen'   => $pattern['vfamlen'],
                'module'    => $module,
                'modulesub' => $modulesub,
                'yearpos'   => $yearpos,
            ];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * Save or insert a supplementary vehicle record into `3v_supplementary`.
     *
     * @param array<string, mixed> $data
     * @return int|bool Inserted ID or true/false
     */
    public function saveSupplementary(array $data, ?int $id = null): int|bool
    {
        try {
            $vin = strtoupper((string) ($data['vin'] ?? ''));
            $wmi = (string) ($data['wmi'] ?? $data['vmi'] ?? self::vmiOf($vin));
            // module/modulesub (VIN-decode identifiers, from Vehicle Details) and
            // make/model (real vehicle brand/model, from
            // Vehicle Description) are deliberately kept independent — one must never fall back to the
            // other, or a Vehicle-Details-only save would leak a placeholder like
            // "ma" into the make/model fields.
            $module = (string) ($data['module'] ?? '');
            $modulesub = (string) ($data['modulesub'] ?? '');

            $allCols = [
                'datasource'         => (string) ($data['datasource'] ?? 'QuickFix Console'),
                'transactdate'       => (string) ($data['transactdate'] ?? date('Y-m-d H:i:s')),
                'personnel'          => (string) ($data['personnel'] ?? ($_SESSION['user']['username'] ?? 'admin')),
                'make'               => (string) ($data['make'] ?? ''),
                'model'              => (string) ($data['model'] ?? ''),
                'vin'                => $vin,
                'vlen'               => (int) ($data['vlen'] ?? strlen($vin)),
                'vfam'               => (string) ($data['vfam'] ?? ''),
                'checkable'          => (string) ($data['checkable'] ?? ''),
                'wmi'                => $wmi,
                'vfamlen'            => (string) ($data['vfamlen'] ?? ''),
                'module'             => $module,
                'modulesub'          => $modulesub,
                'yearpos'            => (string) ($data['yearpos'] ?? '10'),
                'seriallen'          => (string) ($data['seriallen'] ?? '0'),
                'vfamref'            => (string) ($data['vfamref'] ?? ''),
                'makecode'           => (string) ($data['makecode'] ?? ''),
                'modelcode'          => (string) ($data['modelcode'] ?? ''),
                'vinyear'            => (string) ($data['vinyear'] ?? ''),
                'genfr'              => (string) ($data['genfr'] ?? ''),
                'gento'              => (string) ($data['gento'] ?? ''),
                'genlen'             => (string) ($data['genlen'] ?? ''),
                'engine'             => (string) ($data['engine'] ?? ''),
                'engdesc'            => (string) ($data['engdesc'] ?? ''),
                'displacementL'      => (string) ($data['displacementL'] ?? ''),
                'DisplacementCC'     => (string) ($data['DisplacementCC'] ?? ''),
                'FuelTypePrimary'    => (string) ($data['FuelTypePrimary'] ?? ''),
                'FuelTypeSecondary'  => (string) ($data['FuelTypeSecondary'] ?? ''),
                'engineCylinders'    => (string) ($data['engineCylinders'] ?? ''),
                'englayout'          => (string) ($data['englayout'] ?? ''),
                'bodytype'           => (string) ($data['bodytype'] ?? ''),
                'seats'              => (string) ($data['seats'] ?? ''),
                'doors'              => (string) ($data['doors'] ?? ''),
                'TransmissionSpeeds' => (string) ($data['TransmissionSpeeds'] ?? ''),
                'SeatRows'           => (string) ($data['SeatRows'] ?? ''),
                'weightg'            => (string) ($data['weightg'] ?? ''),
                'weightn'            => (string) ($data['weightn'] ?? ''),
                'body'               => (string) ($data['body'] ?? ''),
                'vinprefix'          => (string) ($data['vinprefix'] ?? ''),
                'vtype'              => (string) ($data['vtype'] ?? ''),
                'weight'             => (string) ($data['weight'] ?? ''),
                'EngineHP'           => (string) ($data['EngineHP'] ?? ''),
                'DriveType'          => (string) ($data['DriveType'] ?? ''),
                'Manufacturer'       => (string) ($data['Manufacturer'] ?? ''),
                // The country of manufacture (WMI lookup). There is no `country`
                // column; a page still running the old script sends it as
                // `country`, so that is taken when PlantCountry is absent.
                'PlantCountry'       => (string) ($data['PlantCountry'] ?? $data['country'] ?? ''),
                'PlantCity'          => (string) ($data['PlantCity'] ?? ''),
                'PlantCompanyName'   => (string) ($data['PlantCompanyName'] ?? ''),
                'PlantCountrycode'   => (string) ($data['PlantCountrycode'] ?? ''),
                'TransmissionStyle'  => (string) ($data['TransmissionStyle'] ?? ''),
                'Transmissiontype'   => (string) ($data['Transmissiontype'] ?? ''),
                'ValveTrainDesign'   => (string) ($data['ValveTrainDesign'] ?? ''),
                'vtfullname'         => (string) ($data['vtfullname'] ?? ''),
                'heading'            => (string) ($data['heading'] ?? ''),
                'trim'               => (string) ($data['trim'] ?? ''),
                'msrp'               => (string) ($data['msrp'] ?? ''),
                'ftype'              => (string) ($data['ftype'] ?? ''),
                // No stand-in values here: a field left empty is stored empty.
                // These two used to default to 'GHS' and 'Vehicle', which put a
                // currency and a category on records nobody had chosen either
                // for — indistinguishable afterwards from a real answer.
                'currency'           => (string) ($data['currency'] ?? ''),
                'category'           => (string) ($data['category'] ?? ''),
                'note'               => (string) ($data['note'] ?? ''),
            ];

            // The caller's id (Upload Data numbers its own), else the table's.
            if ($id !== null) {
                $allCols = ['id' => $id] + $allCols;
            }

            $keys = array_keys($allCols);
            $quotedKeys = array_map(static fn(string $k): string => "`$k`", $keys);
            $placeholders = array_fill(0, count($keys), '?');

            $sql = "INSERT INTO `3V_supplementary` (" . implode(', ', $quotedKeys) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute(array_values($allCols));

            if ($id !== null) {
                return $id;
            }
            $newId = (int) $this->db->pdo->lastInsertId();
            return $newId > 0 ? $newId : true;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }


    /**
     * One `3v_supplementary` row by its primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findSupplementaryById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        try {
            $stmt = $this->db->pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `id` = ? LIMIT 1');
            $stmt->execute([$id]);
            return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * Several whole records in one read, by id (a VIN search's records:
     * one query, not one per record).
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>> keyed by id
     */
    public function findSupplementaryByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        try {
            $stmt = $this->db->pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `id` IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['id']] = $row;
            }
            return $out;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Copy an existing `3v_supplementary` row into a brand new one, with any reviewed
     * edits applied on top.
     *
     * The copy is a record in its own right, not a re-post of the original, so
     * `id`, `transactdate` and `personnel` are re-issued here rather than
     * carried over — the new row is stamped with who made it and when.
     * `datasource` does travel with the copy: it says where the data came
     * from, which duplicating doesn't change.
     *
     * $overrides is whitelisted against the source row itself, so only real
     * columns can be written and the three re-issued ones can't be spoofed.
     *
     * @param array<string, mixed> $overrides
     */
    public function duplicateSupplementary(int $sourceId, array $overrides = []): int|false
    {
        $source = $this->findSupplementaryById($sourceId);

        if ($source === null) {
            return false;
        }

        unset($source['id'], $source['transactdate'], $source['personnel']);

        foreach ($overrides as $col => $val) {
            if (!is_string($col) || !array_key_exists($col, $source)) {
                continue;
            }
            $source[$col] = is_scalar($val) ? (string) $val : '';
        }

        // The copy's VIN is the vehicle's VIN, never with a mark around it:
        // a copy of *KMHDU46D68U489026 (an imported prefix record) is
        // KMHDU46D68U489026, not *, ** or #KMHDU46D68U489026 (bareVin()).
        $source['vin'] = self::bareVin((string) ($source['vin'] ?? ''));

        // VLEN is the VIN's length by definition — recompute it rather than
        // copy it, so an edited VIN can't leave the old count behind.
        $source['vlen'] = strlen(strtoupper(trim((string) ($source['vin'] ?? ''))));

        if ($source['vlen'] === 0) {
            return false;
        }

        $newId = $this->saveSupplementary($source);

        return is_int($newId) && $newId > 0 ? $newId : false;
    }

    /**
     * Tables a sheet may be imported into, with the columns that decide
     * whether a row is already there. Anything else is refused.
     */
    private const IMPORT_TABLES = [
        '3V_supplementary' => ['vin', 'vfam', 'vfamref', 'make', 'model', 'genfr', 'gento'],
        'prefixes' => ['vfam', 'vinprefix', 'uservin', 'make', 'model', 'yearfrom', 'yearto'],
    ];

    /**
     * Import spreadsheet rows into `3V_supplementary` or `prefixes`. Row 0 is the header row;
     * a header is used when it names a column of the table (case-insensitive),
     * and every other header is reported back and left out. `id` is never taken
     * from the file — the table numbers new rows itself.
     *
     * Skipped rather than inserted: blank rows, the all-"X" template row, and
     * rows identical (on that table's IMPORT_TABLES columns) to one already in
     * the table, so importing the same sheet twice adds nothing.
     *
     * A sheet in the other table's layout works too: only the headers both
     * tables share (body, make, model, vfam, vinprefix, ...) carry across.
     *
     * $dryRun reports what would happen without writing anything.
     *
     * @param array<int, array<int, string>> $grid
     * @return array<string, mixed>
     */
    public function importRows(string $table, array $grid, bool $dryRun = false): array
    {
        if (!isset(self::IMPORT_TABLES[$table])) {
            throw new RuntimeException('Rows can only be imported into 3V_supplementary or prefixes.');
        }
        $dupKeys = self::IMPORT_TABLES[$table];

        $headers = array_map(static fn($h) => trim((string) $h), $grid[0] ?? []);
        if ($headers === [] || implode('', $headers) === '') {
            throw new RuntimeException('The first row of the sheet must hold the column headers.');
        }

        $types = [];
        foreach ($this->db->pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $types[(string) $c['Field']] = strtolower((string) $c['Type']);
        }
        $byLower = [];
        foreach (array_keys($types) as $col) {
            $byLower[strtolower($col)] = $col;
        }

        // header position => real column name
        $map = [];
        $unmatched = [];
        foreach ($headers as $i => $h) {
            if ($h === '') {
                continue;
            }
            $col = $byLower[strtolower($h)] ?? null;
            if ($col === null || $col === 'id' || in_array($col, $map, true)) {
                if ($col !== 'id') {
                    $unmatched[] = $h;
                }
                continue;
            }
            $map[$i] = $col;
        }
        if ($map === []) {
            throw new RuntimeException("None of the headers in this sheet match a {$table} column.");
        }

        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
        $now = date('Y-m-d H:i:s');
        $insertCols = array_values(array_filter(array_keys($types), static fn($c) => $c !== 'id'));
        $insert = $this->db->pdo->prepare(
            "INSERT INTO `{$table}` (`" . implode('`, `', $insertCols) . '`) VALUES ('
            . implode(', ', array_fill(0, count($insertCols), '?')) . ')'
        );
        $dupCheck = $this->db->pdo->prepare(
            "SELECT `id` FROM `{$table}` WHERE "
            . implode(' AND ', array_map(static fn($k) => "`{$k}` = ?", $dupKeys)) . ' LIMIT 1'
        );

        $inserted = [];
        $skipped = [];
        $seen = [];
        $total = 0;

        if (!$dryRun) {
            $this->db->pdo->beginTransaction();
        }
        try {
            foreach (array_slice($grid, 1) as $n => $cells) {
                $line = $n + 2; // spreadsheet row number
                $row = [];
                foreach ($map as $i => $col) {
                    $row[$col] = trim((string) ($cells[$i] ?? ''));
                }
                $filled = array_filter($row, static fn($v) => $v !== '');
                if ($filled === []) {
                    continue;
                }
                $total++;
                // The template row: "X" in every text column (a number or two,
                // like vlen, may sit among them).
                $xs = count(array_filter($filled, static fn($v) => strtoupper($v) === 'X'));
                $others = array_filter($filled, static fn($v) => strtoupper($v) !== 'X' && !is_numeric($v));
                if ($xs > 0 && $others === []) {
                    $skipped[] = ['row' => $line, 'reason' => 'template row (all X)'];
                    continue;
                }

                $values = [];
                foreach ($insertCols as $col) {
                    $values[$col] = $row[$col] ?? '';
                }
                foreach (['vin', 'uservin', 'uservin2', 'vfam', 'vinprefix'] as $k) {
                    if (isset($values[$k])) {
                        $values[$k] = strtoupper($values[$k]);
                    }
                }
                if (isset($values['wmi']) && $values['wmi'] === '' && ($values['vin'] ?? '') !== '') {
                    $values['wmi'] = self::vmiOf($values['vin']);
                }
                // The calculated columns are worked out here too, not taken from
                // the sheet (see LookupLearner::autoFields()).
                if ($table === '3V_supplementary') {
                    require_once __DIR__ . '/LookupLearner.php';
                    [$auto] = LookupLearner::applyAuto([], $values);
                    foreach ($auto as $k => $v) {
                        if (array_key_exists($k, $values)) {
                            $values[$k] = $v;
                        }
                    }
                }
                // 3V_supplementary's bookkeeping columns, when the sheet left them blank.
                foreach (['transactdate' => $now, 'personnel' => $user, 'datasource' => 'Sheet import'] as $k => $default) {
                    if (isset($values[$k]) && $values[$k] === '') {
                        $values[$k] = $default;
                    }
                }
                foreach ($types as $col => $type) {
                    if ($col !== 'id' && preg_match('/^(tiny|small|medium|big)?int/', $type)) {
                        $v = $values[$col];
                        $values[$col] = is_numeric($v) ? (int) $v
                            : ($col === 'vlen' ? strlen((string) ($values['vin'] ?? '')) : 0);
                    }
                }

                $key = implode("\x1F", array_map(static fn($k) => (string) ($values[$k] ?? ''), $dupKeys));
                if (isset($seen[$key])) {
                    $skipped[] = ['row' => $line, 'reason' => 'same as row ' . $seen[$key] . ' of this sheet'];
                    continue;
                }
                $seen[$key] = $line;
                $dupCheck->execute(array_map(static fn($k) => (string) ($values[$k] ?? ''), $dupKeys));
                $existing = $dupCheck->fetchColumn();
                if ($existing !== false) {
                    $skipped[] = ['row' => $line, 'reason' => 'already in the table as record #' . $existing];
                    continue;
                }

                if ($dryRun) {
                    $inserted[] = ['row' => $line, 'id' => null, 'vin' => $values['vin'] ?? ($values['uservin'] ?? ''), 'vfam' => $values['vfam'] ?? ''];
                    continue;
                }
                $insert->execute(array_values($values));
                $inserted[] = [
                    'row' => $line,
                    'id' => (int) $this->db->pdo->lastInsertId(),
                    'vin' => $values['vin'] ?? ($values['uservin'] ?? ''),
                    'vfam' => $values['vfam'] ?? '',
                ];
            }
            if (!$dryRun) {
                $this->db->pdo->commit();
            }
        } catch (\Throwable $e) {
            if (!$dryRun && $this->db->pdo->inTransaction()) {
                $this->db->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'table' => $table,
            'matched' => array_values($map),
            'unmatched' => $unmatched,
            'total' => $total,
            'inserted' => $inserted,
            'skipped' => $skipped,
        ];
    }

    /**
     * The Prefixes tab's search, shaped like Edit's: a VIN box and a VFAM box,
     * either alone or both (ORed). The VIN matches `uservin` / `uservin2` —
     * a prefix row's VIN — or its `vinprefix`; the VFAM matches `vfam`.
     * A whole VIN or chassis number, in either box, is looked up exactly and
     * finds only that vehicle's rows (as searchSupplementary()); anything
     * else finds its family (familySql()). Newest first, at most 50.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPrefixes(string $vin = '', string $vfam = ''): array
    {
        $ids = self::vehicleIdsOf([$vin, $vfam]);   // as typed, before the hyphens go
        $rawVin = $vin;
        $vin = self::searchCode($vin);
        $vfam = self::searchCode($vfam);
        if ($vin === '' && $vfam === '') {
            return [];
        }
        try {
            $byVin = function (array $codes): array {
                $conditions = [];
                $params = [];
                foreach ($codes as $c) {
                    foreach (['uservin', 'uservin2'] as $col) {
                        [$conditions[], $p] = self::codeMatch($col, $c);
                        array_push($params, ...$p);
                    }
                }
                $stmt = $this->db->pdo->prepare(
                    'SELECT * FROM `prefixes` WHERE ' . implode(' OR ', $conditions) . ' ORDER BY `id` DESC LIMIT 50'
                );
                $stmt->execute($params);
                return $stmt->fetchAll(\PDO::FETCH_ASSOC);
            };
            // One whole VIN or several in the VIN box: exactly those (user, 2026-11-17).
            if (self::vinInput($rawVin)['exact']) {
                return $ids === [] ? [] : $byVin($ids);
            }
            if ($ids !== []) {
                return $byVin($ids);
            }
            // Some row's whole VIN with its hyphens set aside: that one only.
            $rows = $byVin(array_values(array_unique(array_filter([$vin, $vfam], static fn (string $c): bool => $c !== ''))));
            if ($rows !== []) {
                return $rows;
            }
            $conditions = [];
            $params = [];
            if ($vin !== '') {
                // Its VFAM too (user, 2026-11-19): a VIN typed past its VFAM
                // finds that VFAM's prefixes, as in every other tab.
                [$conditions[], $p] = self::familySql($vin, ['uservin', 'uservin2', 'vinprefix'], 'vfam', 'prefixes');
                array_push($params, ...$p);
            }
            if ($vfam !== '') {
                [$conditions[], $p] = self::familySql($vfam, [], 'vfam', 'prefixes');
                array_push($params, ...$p);
            }
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `prefixes` WHERE ' . implode(' OR ', $conditions) . ' ORDER BY `id` DESC LIMIT 50'
            );
            $stmt->execute($params);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPrefixById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `prefixes` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Update one `prefixes` row. Only columns present in $data are written,
     * and only real columns of the table (never `id`). VIN-like values are
     * stored upper-case, as the search and import store them.
     *
     * @param array<string, mixed> $data
     */
    public function updatePrefix(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            $columns = $this->db->pdo->query('SHOW COLUMNS FROM `prefixes`')->fetchAll(\PDO::FETCH_COLUMN);
            $set = [];
            $params = [];
            foreach ($columns as $col) {
                if ($col === 'id' || !array_key_exists($col, $data)) {
                    continue;
                }
                $v = trim((string) $data[$col]);
                // "n/a" (the Edit form's last stage, left without data) stays as typed.
                if (strtolower($v) !== 'n/a' && in_array($col, ['uservin', 'uservin2', 'vfam', 'vinprefix'], true)) {
                    $v = strtoupper($v);
                }
                $set[] = "`{$col}` = ?";
                $params[] = $v;
            }
            if ($set === []) {
                return true; // nothing to change
            }
            $params[] = $id;
            $stmt = $this->db->pdo->prepare('UPDATE `prefixes` SET ' . implode(', ', $set) . ' WHERE `id` = ?');
            $stmt->execute($params);
            return $this->findPrefixById($id) !== null;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * Add a `prefixes` row (the Prefixes tab's Create and Duplicate). Only the
     * table's own columns are taken, cleaned the way updatePrefix() cleans
     * them; a column not given takes its default.
     *
     * @param array<string, mixed> $data
     * @return int|false the new id
     */
    public function createPrefix(array $data): int|false
    {
        try {
            $columns = $this->db->pdo->query('SHOW COLUMNS FROM `prefixes`')->fetchAll(\PDO::FETCH_COLUMN);
            $names = [];
            $params = [];
            foreach ($columns as $col) {
                if ($col === 'id' || !array_key_exists($col, $data)) {
                    continue;
                }
                $v = trim((string) $data[$col]);
                if (strtolower($v) !== 'n/a' && in_array($col, ['uservin', 'uservin2', 'vfam', 'vinprefix'], true)) {
                    $v = strtoupper($v);
                }
                $names[] = "`{$col}`";
                $params[] = $v;
            }
            if ($names === []) {
                return false;
            }
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO `prefixes` (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')'
            );
            $stmt->execute($params);
            return (int) $this->db->pdo->lastInsertId();
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    public function deletePrefix(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            $stmt = $this->db->pdo->prepare('DELETE FROM `prefixes` WHERE `id` = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * 3V_supplementary column => the prefix column it fills. The first
     * non-empty source wins, so `engine` falls back to the engine description
     * and `body` to the body type.
     */
    private const PREFIX_FROM_SUPP = [
        'make'      => ['make'],
        'model'     => ['model'],
        'body'      => ['bodytype', 'body'],
        'engine'    => ['engine', 'engdesc'],
        'fueltype'  => ['FuelTypePrimary'],
        'fueltype2' => ['FuelTypeSecondary'],
        'cc_md'     => ['DisplacementCC'],
        'make_md'   => ['makecode'],
        'model_md'  => ['modelcode'],
        'seats'     => ['seats'],
        'doors'     => ['doors'],
        'yearfrom'  => ['genfr'],
        'yearto'    => ['gento'],
        'category'  => ['category'],
        'currency'  => ['currency'],
        'ftype'     => ['ftype'],
        'heading'   => ['heading'],
    ];

    /**
     * What a prefix row's EMPTY columns can be filled with: values from the
     * 3V_supplementary record of the same VFAM (the Sheet1 import — a
     * "prefix" datasource row first, else the newest), plus VINs generated
     * from the VFAM. Columns that already hold something are never in the
     * answer, so applying it can only fill gaps.
     *
     * Generated: uservin (built for Year From), uservin2 (for Year To),
     * vinprefix (the VFAM),
     * period ("from-to"), and vfam (from uservin) when only a VIN is known.
     *
     * @param array<string, mixed> $prefix
     * @return array{fields: array<string, string>, source_id: int|null}
     */
    public function prefixSuggestions(array $prefix, ?array $record = null): array
    {
        $val = static fn($k) => trim((string) ($prefix[$k] ?? ''));
        // Empty, or the "n/a" the Edit form saves into a last-stage field it had no data for.
        $blank = static fn($k) => in_array(strtolower($val($k)), ['', 'n/a'], true);
        $vfam = strtoupper($val('vfam'));
        if ($vfam === '' && $val('uservin') !== '') {
            $vfam = substr(strtoupper($val('uservin')), 0, 8);
        }

        $supp = $record;
        if ($supp === null && $vfam !== '') {
            $stmt = $this->db->pdo->prepare(
                "SELECT * FROM `3V_supplementary` WHERE `vfam` = ?
                 ORDER BY (`datasource` = 'prefix') DESC, `id` DESC LIMIT 1"
            );
            $stmt->execute([$vfam]);
            $supp = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        }

        $out = [];
        if ($val('vfam') === '' && $vfam !== '') {
            $out['vfam'] = $vfam;
        }
        if ($supp !== null) {
            foreach (self::PREFIX_FROM_SUPP as $col => $sources) {
                if (!array_key_exists($col, $prefix) || !$blank($col)) {
                    continue;
                }
                foreach ($sources as $src) {
                    $v = trim((string) ($supp[$src] ?? ''));
                    if ($v !== '' && !in_array(strtolower($v), ['n/a', 'n/ap'], true)) {
                        $out[$col] = $v;
                        break;
                    }
                }
            }
        }

        $from = $val('yearfrom') !== '' ? $val('yearfrom') : ($out['yearfrom'] ?? '');
        $to = $val('yearto') !== '' ? $val('yearto') : ($out['yearto'] ?? '');
        if ($val('period') === '' && array_key_exists('period', $prefix) && ($from !== '' || $to !== '')) {
            $out['period'] = $from !== '' && $to !== '' ? "{$from}-{$to}" : ($from !== '' ? $from : $to);
        }

        if ($vfam !== '') {
            $yearpos = $supp !== null ? trim((string) ($supp['yearpos'] ?? '')) : '10';
            if ($val('uservin') === '' && array_key_exists('uservin', $prefix)) {
                // A real VIN on the 3V_supplementary record beats a generated one.
                $realVin = $supp !== null ? strtoupper(trim((string) ($supp['vin'] ?? ''))) : '';
                $out['uservin'] = strlen($realVin) === 17 ? $realVin : self::vinFromVfam($vfam, $from, $yearpos);
            }
            if ($val('uservin2') === '' && array_key_exists('uservin2', $prefix) && $to !== '' && $to !== $from) {
                $out['uservin2'] = self::vinFromVfam($vfam, $to, $yearpos);
            }
            if ($blank('vinprefix') && array_key_exists('vinprefix', $prefix)) {
                $out['vinprefix'] = $vfam; // a prefix's VIN prefix is its VFAM
            }
        }

        // Stage 1 as Edit — Supplementary shows it (VIN, Module, Module Sub,
        // Serial Length, VLEN, VMI, Company / Country, VFAM, VFAMLEN, Year
        // Position). `prefixes` has none of these columns, so they are shown
        // from the same 3V_supplementary record, read-only.
        $stage1 = [];
        if ($supp !== null) {
            foreach (self::PREFIX_STAGE1 as $col) {
                $v = trim((string) ($supp[$col] ?? ''));
                if ($v !== '' && !in_array(strtolower($v), ['n/a'], true)) {
                    $stage1[$col] = $v;
                }
            }
        }

        return ['fields' => $out, 'stage1' => $stage1, 'source_id' => $supp !== null ? (int) $supp['id'] : null];
    }

    /**
     * Prefixes Create: what a new prefix takes from the 3V_supplementary record
     * the user chose. Null when that record is gone.
     *
     * @return array<string, mixed>|null
     */
    public function prefixSuggestionsFromRecord(int $id): ?array
    {
        $record = $this->findSupplementaryById($id);
        if ($record === null) {
            return null;
        }
        $columns = $this->db->pdo->query('SHOW COLUMNS FROM `prefixes`')->fetchAll(\PDO::FETCH_COLUMN);
        $blank = array_fill_keys($columns, '');
        $blank['vfam'] = strtoupper(trim((string) ($record['vfam'] ?? '')));
        return $this->prefixSuggestions($blank, $record);
    }

    /** The 3V_supplementary Stage 1 columns a prefix's Edit form shows. */
    private const PREFIX_STAGE1 = [
        'vin', 'module', 'modulesub', 'seriallen', 'vlen', 'wmi',
        'PlantCompanyName', 'PlantCountry', 'vfam', 'vfamlen', 'yearpos',
    ];

    /**
     * A 17-character VIN for a VFAM: the VFAM, then zeros, with the model-year
     * code for $year at $yearpos (when that is a position the VFAM does not
     * already cover) and the ISO 3779 check digit at position 9 (likewise).
     * A sample VIN for the family — the serial part is all zeros, not a real
     * vehicle's.
     */
    public static function vinFromVfam(string $vfam, string $year = '', string $yearpos = '10'): string
    {
        $vin = str_pad(substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $vfam)), 0, 17), 17, '0');
        $len = min(strlen($vfam), 17);

        $pos = ctype_digit($yearpos) ? (int) $yearpos : 0;
        $code = self::modelYearCode($year);
        if ($pos >= 1 && $pos <= 17 && $pos > $len && $code !== '') {
            $vin[$pos - 1] = $code;
        }
        if ($len < 9) {
            $vin[8] = self::vinCheckDigit($vin);
        }
        return $vin;
    }

    /** VIN position-10 model-year code: 1980-2000 and 2010-2030 letters, 2001-2009 digits. */
    public static function modelYearCode(string $year): string
    {
        if (!ctype_digit($year)) {
            return '';
        }
        $y = (int) $year;
        $letters = 'ABCDEFGHJKLMNPRSTVWXY'; // no I, O, Q, U, Z
        if ($y >= 2001 && $y <= 2009) {
            return (string) ($y - 2000);
        }
        if ($y >= 1980 && $y <= 2000) {
            return $letters[$y - 1980];
        }
        if ($y >= 2010 && $y <= 2030) {
            return $letters[$y - 2010];
        }
        return '';
    }

    /** ISO 3779 / North American VIN check digit for a 17-character VIN. */
    public static function vinCheckDigit(string $vin): string
    {
        $map = [
            'A' => 1, 'B' => 2, 'C' => 3, 'D' => 4, 'E' => 5, 'F' => 6, 'G' => 7, 'H' => 8,
            'J' => 1, 'K' => 2, 'L' => 3, 'M' => 4, 'N' => 5, 'P' => 7, 'R' => 9,
            'S' => 2, 'T' => 3, 'U' => 4, 'V' => 5, 'W' => 6, 'X' => 7, 'Y' => 8, 'Z' => 9,
        ];
        $weights = [8, 7, 6, 5, 4, 3, 2, 10, 0, 9, 8, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $c = $vin[$i];
            $n = ctype_digit($c) ? (int) $c : ($map[$c] ?? 0);
            $sum += $n * $weights[$i];
        }
        $r = $sum % 11;
        return $r === 10 ? 'X' : (string) $r;
    }

    /**
     * A search value as it is compared: capitals, no spaces, no hyphens —
     * GE6-1024563, ge6 1024563 and GE61024563 find the same vehicle. Only the
     * comparison; a VIN is stored as it was typed, hyphen and all.
     */
    public static function searchCode(string $s): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $s) ?? '');
    }

    /** The same, for a column on the database side of the comparison. */
    public static function searchCodeSql(string $col): string
    {
        return "REPLACE(REPLACE(UPPER(TRIM(`{$col}`)), ' ', ''), '-', '')";
    }

    /**
     * SQL matching a searchCode() against a VIN or VFAM column in a form the
     * column's index can serve: searchCodeSql() walks the whole table. The
     * index knows nothing of hyphens, so the code is tried bare and with a
     * hyphen or a space at each place (GE61024563, G-E61024563, GE-61024563 ...),
     * each one a jump to that spot. Capitals are the column's collation's
     * business. Unlike searchCodeSql(), a value stored with two or more
     * hyphens or spaces is found only as it is stored.
     *
     * With $start, values that start with the code, a `*` or `#` standing for
     * any one character.
     *
     * @return array{0: string, 1: list<string>} the condition and its parameters
     */
    public static function codeMatch(string $col, string $code, bool $start = false): array
    {
        // A VIN column: a VIN stored with a mark in front of it is still that
        // VIN (2026-11-12). ~1,000 records imported from prefixes hold one -
        // *KMHDU46D68U489026 - and a search, the Create / Edit / Duplicate
        // lookups and the "VIN already on file" check found nothing for
        // KMHDU46D68U489026. So the code is compared without a mark, and the
        // stored forms with '*', '**' or '#' before it count too.
        $marks = [];
        if (in_array($col, self::VIN_COLUMNS, true)) {
            $bare = self::bareVin($code);
            if ($bare !== '') {
                $code = $bare;
                $marks = ['*', '**', '#'];
            }
        }
        $write = $start
            ? static fn (string $s): string => str_replace(['*', '#'], '_', addcslashes($s, '\\%_'))
            : static fn (string $s): string => $s;
        $forms = [$write($code)];
        $places = min(mb_strlen($code), 32);
        for ($i = 1; $i < $places; $i++) {
            foreach (['-', ' '] as $gap) {
                $forms[] = $write(mb_substr($code, 0, $i)) . $gap . $write(mb_substr($code, $i));
            }
        }
        // The marks are literal here, not "any one character".
        foreach ($marks as $m) {
            $forms[] = ($start ? addcslashes($m, '\\%_') : $m) . $write($code);
        }
        if (!$start) {
            return ["`{$col}` IN (" . implode(', ', array_fill(0, count($forms), '?')) . ')', $forms];
        }
        return [
            '(' . implode(' OR ', array_fill(0, count($forms), "`{$col}` LIKE ?")) . ')',
            array_map(static fn (string $f): string => $f . '%', $forms),
        ];
    }

    /** The columns codeMatch() reads as VINs (see bareVin()). */
    private const VIN_COLUMNS = ['vin', 'uservin', 'uservin2'];

    /**
     * A VIN without the marks some records were stored with around it -
     * *KMHDU46D68U489026, **..., #... - and without spaces at its ends:
     * KMHDU46D68U489026. Anything but a letter or digit at either end goes;
     * a hyphen inside (a chassis number, GE6-1024563) stays.
     */
    public static function bareVin(string $vin): string
    {
        return (string) preg_replace('/^[^A-Za-z0-9]+|[^A-Za-z0-9]+$/', '', trim($vin));
    }

    /**
     * Whether a search value names one vehicle: a whole 17-character VIN
     * (WA1VAFC2XGA123456), or a Japanese chassis / frame number — the frame
     * code and the 6 to 8 digit serial joined by a hyphen (GE6-1024563,
     * NSP130-2108256, ZC72S-118492). A search for one finds that vehicle's
     * own records and nothing else, even when other vehicles share its VFAM.
     * Anything else — a VFAM, a Ref 11 / Ref 12 code, the start of a VIN or a
     * frame code — names a family (familySql()).
     */
    public static function isVehicleId(string $s): bool
    {
        // Read with its hyphen: that is what marks a chassis number.
        $c = strtoupper(preg_replace('/\s+/', '', $s) ?? '');
        return preg_match('/^[A-Z0-9]{17}$/', $c) === 1
            || preg_match('/^[A-Z0-9]{2,10}-\d{6,8}$/', $c) === 1;
    }

    /**
     * What one VIN box holds (user, 2026-11-17): one VIN or several, split at
     * commas, semicolons and spaces - "*JTDBR32E942032819,JTDBR32E730123456
     * WVWZZZ1KZAW123456" is three. Each is trimmed and loses the marks around
     * it (bareVin(): *JTDBR32E942032819 is JTDBR32E942032819), then compared as
     * searchCode() reads it.
     *  - ids     the whole VINs / chassis numbers among them, each once;
     *  - others  the rest, as typed (a VFAM, the start of a VIN);
     *  - exact   a VIN search: two or more values, or one whole VIN. It is
     *            exact equality only - never a prefix, never "contains" - so
     *            a whole VIN never finds another VIN that merely starts alike.
     *
     * @return array{ids: list<string>, others: list<string>, exact: bool}
     */
    public static function vinInput(string $value): array
    {
        $tokens = preg_split('/[\s,;]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ids = [];
        $others = [];
        foreach ($tokens as $t) {
            $bare = self::bareVin($t);
            if ($bare !== '' && self::isVehicleId($bare)) {
                $code = self::searchCode($bare);
                if (!in_array($code, $ids, true)) {
                    $ids[] = $code;
                }
            } else {
                $others[] = $t;
            }
        }
        return ['ids' => $ids, 'others' => $others, 'exact' => count($tokens) > 1 || $ids !== []];
    }

    /**
     * The values among $values that name one vehicle (isVehicleId(), the marks
     * around it aside; several to a value allowed - vinInput()), each as
     * searchCode() compares it, once.
     *
     * @param list<string> $values
     * @return list<string>
     */
    public static function vehicleIdsOf(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            foreach (self::vinInput((string) $v)['ids'] as $code) {
                if (!in_array($code, $out, true)) {
                    $out[] = $code;
                }
            }
        }
        return $out;
    }

    /**
     * SQL for rows whose VIN column is one of these whole VINs - exact
     * equality, each as codeMatch() compares it (a mark stored in front, a
     * hyphen or space, capitals aside), never a prefix.
     *
     * @param list<string> $codes
     * @return array{0: string, 1: list<string>}
     */
    public static function exactVinsSql(string $col, array $codes): array
    {
        $parts = [];
        $params = [];
        foreach ($codes as $c) {
            [$parts[], $p] = self::codeMatch($col, $c);
            array_push($params, ...$p);
        }
        return $parts === [] ? ['(1 = 0)', []] : ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * SQL for the records a search value names that is not a whole VIN (see
     * isVehicleId(); a whole VIN is matched exactly elsewhere), ignoring case,
     * spaces and hyphens. One family only, never its neighbours (user,
     * 2026-11-19: KMHCT41DBGU99999 listed KMHCT41DBJU344964 of VFAM KMHCT41DB
     * and KMHL381E1NA991122 of VFAM KMH beside KMHCT41DBGU234567; JN1FBAK12A0
     * listed JN1FBAK12AD in the Create tabs):
     *  1. a VFAM: the value is a VFAM on file - JN1FBAK12A0, KMHCT41D*GU, or
     *     KMHCT41DBGU read off a VIN (the 9th character, the check digit, is
     *     masked as `*` / `#` in a Ref 11 VFAM and stands for any one) - only
     *     that VFAM's records;
     *  2. otherwise the start of one: the VINs and VFAMs that begin with it
     *     (GE6 finds GE6-1024563; JN1FBAK1 finds JN1FBAK12A0 and JN1FBAK12AD,
     *     to choose from);
     *  3. otherwise a VIN typed past its VFAM, not whole (KMHCT41DBGU99999):
     *     the records of the longest VFAM it starts with (KMHCT41D*GU).
     * Nothing else: no "contains", no shorter VFAM the value also starts with.
     * Each step reads the VFAM column's index; the table is $table.
     *
     * @param list<string> $vinCols
     * @return array{0: string, 1: list<string>} the condition (ORed parts) and its parameters
     */
    public static function familySql(string $value, array $vinCols, ?string $vfamCol, string $table = ''): array
    {
        $code = self::searchCode($value);
        if ($code === '') {
            return ['(1 = 0)', []];
        }
        $vinParts = [];
        $vinParams = [];
        foreach ($vinCols as $col) {
            [$vinParts[], $p] = self::codeMatch($col, $code, true);
            array_push($vinParams, ...$p);
        }
        $vinSql = $vinParts === [] ? '' : '(' . implode(' OR ', $vinParts) . ')';
        if ($vfamCol === null || $table === '') {
            return $vinSql === '' ? ['(1 = 0)', []] : [$vinSql, $vinParams];
        }
        $in = static fn (array $codes): array => ["`{$vfamCol}` IN (" . implode(', ', array_fill(0, count($codes), '?')) . ')', array_values($codes)];
        try {
            $pdo = Database::connection()->pdo;
            // 1. The value is a VFAM.
            $exact = self::vfamsEqualTo($pdo, $table, $vfamCol, $code);
            if ($exact !== []) {
                return $in($exact);
            }
            // 2. The start of VINs or VFAMs.
            $stmt = $pdo->prepare("SELECT DISTINCT `{$vfamCol}` FROM `{$table}` WHERE `{$vfamCol}` LIKE ? LIMIT " . SearchIndex::MAX_FAMILIES);
            $stmt->execute([addcslashes($code, '\%_') . '%']);
            $starts = array_values(array_filter($stmt->fetchAll(\PDO::FETCH_COLUMN), static fn ($v): bool => trim((string) $v) !== ''));
            $vinHit = false;
            if ($vinSql !== '') {
                $stmt = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE {$vinSql} LIMIT 1");
                $stmt->execute($vinParams);
                $vinHit = $stmt->fetchColumn() !== false;
            }
            if ($starts !== [] || $vinHit) {
                $parts = $vinHit ? [$vinSql] : [];
                $params = $vinHit ? $vinParams : [];
                if ($starts !== []) {
                    [$sql, $p] = $in($starts);
                    $parts[] = $sql;
                    array_push($params, ...$p);
                }
                return ['(' . implode(' OR ', $parts) . ')', $params];
            }
            // 3. Typed past its VFAM: the longest VFAM it starts with.
            $longest = self::longestVfamOf($pdo, $table, $vfamCol, $code);
            return $longest === '' ? ['(1 = 0)', []] : $in([$longest]);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return $vinSql === '' ? ['(1 = 0)', []] : [$vinSql, $vinParams];
        }
    }

    /**
     * The VFAMs on file (as stored) that are $code: equal once case and spaces
     * are set aside, a `*` or `#` on either side standing for any one
     * character (KMHCT41DBGU is KMHCT41D*GU). Read through the column's index
     * (LIKE with the 9th character open).
     *
     * @return list<string>
     */
    private static function vfamsEqualTo(\PDO $pdo, string $table, string $col, string $code): array
    {
        $chars = preg_split('//u', $code, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pattern = '';
        foreach ($chars as $i => $c) {
            $pattern .= ($i === 8 || $c === '*' || $c === '#') ? '_' : addcslashes($c, '\%_');
        }
        $stmt = $pdo->prepare("SELECT DISTINCT `{$col}` FROM `{$table}` WHERE `{$col}` LIKE ? LIMIT 50");
        $stmt->execute([$pattern]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $stored) {
            $s = preg_split('//u', self::searchCode((string) $stored), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($s) !== count($chars)) {
                continue;
            }
            $same = true;
            foreach ($s as $i => $c) {
                if ($c !== $chars[$i] && !in_array($c, ['*', '#'], true) && !in_array($chars[$i], ['*', '#'], true)) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                $out[] = (string) $stored;
            }
        }
        return $out;
    }

    /**
     * The longest VFAM on file (as stored) that $code starts with, shorter
     * than $code - its 9th character, the check digit, matched as is or as a
     * mask (`*` / `#`); '' when none. Through the column's index.
     */
    public static function longestVfamOf(\PDO $pdo, string $table, string $col, string $code): string
    {
        $starts = [];
        for ($i = 1, $n = mb_strlen($code); $i < $n; $i++) {
            $start = mb_substr($code, 0, $i);
            $starts[] = $start;
            if ($i >= 9) {
                foreach (['*', '#'] as $mask) {
                    $starts[] = mb_substr($start, 0, 8) . $mask . mb_substr($start, 9);
                }
            }
        }
        if ($starts === []) {
            return '';
        }
        $stmt = $pdo->prepare(
            "SELECT `{$col}` FROM `{$table}` WHERE `{$col}` IN (" . implode(', ', array_fill(0, count($starts), '?')) . ")
             AND TRIM(`{$col}`) <> '' ORDER BY CHAR_LENGTH(TRIM(`{$col}`)) DESC LIMIT 1"
        );
        $stmt->execute($starts);
        $v = $stmt->fetchColumn();
        return $v === false ? '' : (string) $v;
    }

    /**
     * The Edit — Supplementary search (and every VIN / VFAM box built on
     * /api/vin/search-records). A whole VIN or chassis number (isVehicleId(),
     * in either box) is looked up exactly: only that vehicle's own records —
     * one per VFAM Ref it is on — never other vehicles of its family, and
     * nothing when it has none. Anything else is a family search
     * (familySql()), every record of it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchSupplementary(string $vin = '', string $vfam = ''): array
    {
        // Told apart as typed (a chassis number by its hyphen), then compared
        // as searchCode() reads them.
        $ids = self::vehicleIdsOf([$vin, $vfam]);
        // The VIN box holding one whole VIN, or several values: exactly those
        // VINs, never a family or a prefix (user, 2026-11-17).
        if (self::vinInput($vin)['exact']) {
            return $this->supplementaryByVins($ids);
        }
        $terms = array_values(array_unique(array_filter(
            [self::searchCode($vin), self::searchCode($vfam)],
            static fn (string $t): bool => $t !== ''
        )));
        if ($terms === []) {
            return [];
        }

        try {
            $select = fn (array $conditions, array $params, int $limit): array => $this->supplementaryChoices($conditions, $params, $limit);

            $byVin = function (array $codes) use ($select): array {
                [$sql, $params] = self::exactVinsSql('vin', $codes);
                return $select([$sql], $params, 25);
            };
            if ($ids !== []) {
                return $byVin($ids);
            }

            // A value that is some record's whole VIN once hyphens and spaces
            // are set aside (ZC72S118492 for ZC72S-118492) is that vehicle
            // too: only its own records, not the family it would also start.
            $rows = $byVin($terms);
            if ($rows !== []) {
                return $rows;
            }

            $conditions = [];
            $params = [];
            foreach ($terms as $t) {
                [$sql, $p] = self::familySql($t, ['vin'], 'vfam', '3V_supplementary');
                $conditions[] = $sql;
                array_push($params, ...$p);
            }
            return $select($conditions, $params, 200);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The records of these whole VINs (searchCode() codes) - exact equality
     * (exactVinsSql()): *JTDBR32E942032819 and JTDBR32E942032819 are one VIN,
     * JTDBR32E730123456 is never among them. Every VFAM Ref each VIN is on.
     *
     * @param list<string> $codes
     * @return array<int, array<string, mixed>>
     */
    public function supplementaryByVins(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, static fn ($c): bool => (string) $c !== '')));
        if ($codes === []) {
            return [];
        }
        try {
            [$sql, $params] = self::exactVinsSql('vin', $codes);
            return $this->supplementaryChoices([$sql], $params, min(200, max(25, 6 * count($codes))));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The columns a chooser shows of the records matching any of $conditions.
     * `engine` is here for the same reason `make` and `model` are: it tells
     * two records sharing a VIN apart, and the chooser reads this result, not
     * the full record. `engineCylinders` is Plug Master's Prod Qty.
     *
     * @param list<string> $conditions
     * @param list<string> $params
     * @return array<int, array<string, mixed>>
     */
    private function supplementaryChoices(array $conditions, array $params, int $limit): array
    {
        $sql = "SELECT `id`, `vin`, `wmi`, `vfam`, `vfamlen`, `module`, `modulesub`, `yearpos`, `seriallen`, `make`, `model`,
                       `engine`, `engineCylinders`, `vfamref`, `vinyear`, `genfr`, `gento`, `trim`, `msrp`
                FROM `3V_supplementary` WHERE " . implode(' OR ', $conditions) . " ORDER BY `id` DESC LIMIT {$limit}";
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * The Create tabs after Supplementary (Trim, Prefixes, Plug Master, MAYT):
     * the same search as searchSupplementary() (user, 2026-11-19). A whole VIN
     * finds its own records only; a VFAM only that VFAM's; the start of one
     * the VINs and VFAMs beginning with it; a VIN typed past its VFAM the
     * records of that VFAM (familySql()). It no longer takes the first 8
     * characters, which listed other VFAMs (KMHCT41DBGU99999 gave six
     * KMHCT41D... vehicles; JN1FBAK12A0 gave JN1FBAK12AD too).
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchForCreate(string $value): array
    {
        return $this->searchSupplementary($value);
    }

    /**
     * Update an existing supplementary record in `3v_supplementary` by id.
     *
     * @param array<string, mixed> $data
     */
    public function updateSupplementary(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }

        // Whitelisted, section-agnostic column set. Only columns actually present
        // in $data get updated — a Vehicle Details edit (vin/module/modulesub/...)
        // must not blank out a record's Vehicle Description fields (make/model/
        // FuelType.../engdesc/...) and vice versa, since both flows share this
        // same update path against the same `3v_supplementary` row.
        $allowedCols = [
            'vin', 'wmi', 'module', 'modulesub', 'vfam', 'vfamlen', 'yearpos', 'seriallen',
            'make', 'model', 'vfamref', 'makecode', 'modelcode', 'vinyear', 'genfr', 'gento',
            'genlen', 'engine', 'engdesc', 'displacementL', 'DisplacementCC', 'FuelTypePrimary',
            'FuelTypeSecondary', 'engineCylinders', 'englayout', 'EngineHP',
            'seats', 'SeatRows', 'doors', 'weightg', 'weightn', 'weight', 'body', 'currency',
            'category', 'ftype',
            // Vehicle Details 3 — transmission, plant and identity text fields.
            'TransmissionSpeeds', 'vinprefix', 'vtype', 'Manufacturer', 'PlantCountry',
            'PlantCity', 'PlantCompanyName', 'PlantCountrycode', 'TransmissionStyle',
            'Transmissiontype', 'ValveTrainDesign', 'vtfullname', 'checkable', 'DriveType',
            'heading', 'msrp', 'trim',
            // The remaining data columns, so a form offering every field to edit
            // (Duplicate's draft form) can actually write every field back.
            'bodytype', 'note', 'datasource',
            // Edit all lets VLEN be typed; a blank or non-number one falls
            // back to the VIN's length below.
            'vlen',
        ];

        $cols = [];
        foreach ($allowedCols as $col) {
            if (array_key_exists($col, $data)) {
                $cols[$col] = (string) $data[$col];
            }
        }

        if (isset($cols['vin'])) {
            $cols['vin'] = strtoupper(trim($cols['vin']));
            if (!isset($cols['wmi']) || $cols['wmi'] === '') {
                $cols['wmi'] = self::vmiOf((string) $cols['vin']);
            }
            // VLEN is the VIN's length by default, so an edited VIN carries
            // it along rather than leaving the old count behind — unless a
            // number was typed for it (Edit all), which is kept.
            if (!isset($cols['vlen']) || !ctype_digit(trim($cols['vlen']))) {
                $cols['vlen'] = (string) strlen($cols['vin']);
            }
        } elseif (isset($cols['vlen']) && !ctype_digit(trim($cols['vlen']))) {
            unset($cols['vlen']); // an int column: never write '' or text into it
        }

        if (empty($cols)) {
            return false;
        }

        try {
            $setClause = implode(', ', array_map(
                static fn (string $k): string => "`{$k}` = ?",
                array_keys($cols)
            ));

            $sql = "UPDATE `3V_supplementary` SET {$setClause} WHERE `id` = ?";
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute([...array_values($cols), $id]);

            return true;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * Delete one `3v_supplementary` row outright — the Edit tab's "Delete
     * record" action. Irreversible from here on; the confirm prompt lives in
     * the UI, not this method.
     */
    public function deleteSupplementary(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        try {
            $stmt = $this->db->pdo->prepare('DELETE FROM `3V_supplementary` WHERE `id` = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 0) {
                return false;
            }
            $this->forgetLearnedPattern($id);

            return true;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * A deleted record's VIN is new again: the `5_vdetails` pattern saving it
     * taught (Module, Module Sub, VFAM…) goes too, unless another
     * 3v_supplementary record still has that VFAM. Rows that were set up by
     * hand (not learned from a record) are never touched.
     */
    private function forgetLearnedPattern(int $sourceId): void
    {
        try {
            $rows = $this->db->pdo->prepare('SELECT `id`, `vfam` FROM `5_vdetails` WHERE `datasource` = ?');
            $rows->execute([self::LEARNED_FROM . $sourceId]);
            // By the VFAM index: the column's collation already ignores case,
            // and UPPER(TRIM()) on the column read every record.
            $inUse = $this->db->pdo->prepare('SELECT COUNT(*) FROM `3V_supplementary` WHERE `vfam` = TRIM(?)');
            $drop = $this->db->pdo->prepare('DELETE FROM `5_vdetails` WHERE `id` = ?');
            foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $inUse->execute([(string) $r['vfam']]);
                if ((int) $inUse->fetchColumn() === 0) {
                    $drop->execute([(int) $r['id']]);
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /**
     * Retrieve all reference rows from database (5_vdetails, 3v_supplementary)
     * merged with fallback catalogue data.
     *
     * $referenceOnly: the 5_vdetails reference patterns alone — no pattern
     * learned from a saved record and no 3v_supplementary row. A VIN being
     * resolved for a new record is filled only from those, never from
     * another vehicle's record that happens to share its VFAM.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllRows(bool $referenceOnly = false): array
    {
        $all = [];
        $seen = [];

        // 1. Load from `5_vdetails`
        try {
            // A pattern learned from a saved record (datasource supp#<id>)
            // counts only while a 3v_supplementary record still has its VFAM:
            // once that record is gone — deleted here or straight from the
            // database — its VIN is new again and fills nothing in.
            //
            // Asked in two steps (2026-11-12). It was one query whose EXISTS
            // compared UPPER(TRIM()) of every 3v_supplementary VFAM for each
            // learned row - no index can serve that, so ~200 learned rows x
            // ~51,000 records took 10-11 s here. Every Module and Module Sub
            // list, VIN resolve and VFAM step reads this, so on the host the
            // lookups timed out and records were saved with them empty. Now
            // the learned rows' VFAMs are looked up once, by the index
            // (vfamsInUse()): the same answer in a few milliseconds.
            $stmt = $this->db->pdo->query(
                'SELECT d.`id`, d.`cod`, d.`vmi`, d.`vfam`, d.`vfamlen`, d.`module`, d.`modulesub`, d.`yearpos`, d.`datasource`
                 FROM `5_vdetails` d ORDER BY d.`id`'
            );
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
            $learned = static fn (array $r): bool => stripos((string) ($r['datasource'] ?? ''), self::LEARNED_FROM) === 0;
            $inUse = $referenceOnly ? [] : $this->vfamsInUse(array_map(
                static fn (array $r): string => (string) ($r['vfam'] ?? ''),
                array_filter($rows, $learned)
            ));
            if (!empty($rows)) {
                foreach ($rows as $r) {
                    if ($learned($r) && !isset($inUse[strtoupper(trim((string) ($r['vfam'] ?? '')))])) {
                        continue;
                    }
                    unset($r['datasource']);
                    $r['wmi'] = $r['vmi'] ?? '';
                    $key = strtoupper((string) ($r['vfam'] ?? '') . '|' . (string) ($r['modulesub'] ?? ''));
                    $seen[$key] = true;
                    $all[] = $r;
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            // 5_vdetails table unavailable
        }

        if ($referenceOnly) {
            return $all;
        }

        // 2. Load from `3v_supplementary` if present.
        // Medoo's table-name validator rejects identifiers starting with a
        // digit (like `3v_supplementary`), so this table can only be queried via PDO.
        try {
            $stmt = $this->db->pdo->query(
                'SELECT `id`, `wmi`, `vfam`, `vfamlen`, `module`, `modulesub`, `yearpos`, `seriallen`, `make`, `model`, `vfamref`, `makecode` FROM `3V_supplementary` LIMIT 100'
            );
            $suppRows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($suppRows as $sr) {
                if (empty($sr['vfam']) && empty($sr['modulesub'])) continue;
                $key = strtoupper((string) ($sr['vfam'] ?? '') . '|' . (string) ($sr['modulesub'] ?? ''));
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $sr['vmi'] = $sr['wmi'] ?? '';
                $sr['cod'] = $sr['vfamref'] ?? $sr['makecode'] ?? '';
                $all[] = $sr;
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            // 3v_supplementary table unavailable
        }

        return $all;
    }

    /**
     * Which of $vfams some 3v_supplementary record holds, as keys in capitals
     * without surrounding spaces. Matched by the VFAM index (bound values, so
     * whatever the two tables' collations are), a few hundred at a time.
     *
     * @param list<string> $vfams
     * @return array<string, true>
     */
    private function vfamsInUse(array $vfams): array
    {
        $want = [];
        foreach ($vfams as $v) {
            $want[strtoupper(trim($v))] = trim($v);
        }
        $found = [];
        foreach (array_chunk(array_values($want), 500) as $chunk) {
            try {
                $stmt = $this->db->pdo->prepare('SELECT DISTINCT `vfam` FROM `3V_supplementary` WHERE `vfam` IN ('
                    . implode(', ', array_fill(0, count($chunk), '?')) . ')');
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                    $found[strtoupper(trim((string) $v))] = true;
                }
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
            }
        }
        return $found;
    }

    /**
     * Compare a stored vfam pattern against a VIN prefix,
     * treating '*' and '#' in pattern or value as single-character wildcards.
     */
    private function wildcardMatch(string $pattern, string $value): bool
    {
        if (strlen($pattern) !== strlen($value)) {
            return false;
        }

        for ($i = 0, $len = strlen($pattern); $i < $len; $i++) {
            $p = $pattern[$i];
            $v = $value[$i];
            if ($p !== '*' && $p !== '#' && $v !== '*' && $v !== '#' && strcasecmp($p, $v) !== 0) {
                return false;
            }
        }

        return true;
    }
}
