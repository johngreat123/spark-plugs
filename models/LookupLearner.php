<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * Keeps the lookup lists (makes and models, engines, engine layouts, body
 * types, currencies, categories) in step with what the Create and Edit forms
 * save.
 *
 * - canonicalize(): a lookup value typed with different capitals or spacing
 *   ("honda", " HONDA ") is replaced by the value as it is stored ("Honda"),
 *   so a record never carries a second spelling of an existing lookup.
 * - learn(): a value that is not in its lookup table at all is added to it,
 *   trimmed, together with the related fields the form saved alongside it
 *   (a new engine with its CC, layout, cylinders and fuels; a new model with
 *   its make and model codes; a new category description with its F Type).
 *   Existing lookup rows are never changed: a record that picked "Honda" and
 *   then edited the auto-filled codes keeps those edits to itself.
 *
 * While a record is still being edited (autosave sends it mid-typing), a
 * row it added follows it: later saves refine the row's related fields or
 * rename it, and drop it if the record moves to an existing value — see
 * sync(). After FOLLOW_SECONDS it is an ordinary lookup row.
 *
 * Two people saving "Honda" at the same moment cannot both add it: each
 * insert happens under a named database lock and re-checks first, and each
 * table carries a unique index on its lookup key (added by ensureSchema();
 * the tables' utf8mb4_unicode_ci collation makes those indexes ignore case
 * and trailing spaces, and values are trimmed before they are written).
 *
 * Matching rule, everywhere: trim, collapse runs of spaces, ignore case.
 */
final class LookupLearner
{
    /** What the forms put in a field for "nothing known" — never a lookup value. */
    private const PLACEHOLDERS = ['n/a', 'n/ap', 'na', '-', '—', 'none', 'null'];

    /**
     * Each lookup table's key, and the unique index that guards it.
     * id_auto: the table's id has to become AUTO_INCREMENT for rows to be added.
     */
    private const TABLES = [
        '3V_vehiclemodels'  => ['index' => 'uniq_lookup_make_model', 'cols' => ['make', 'model'], 'id_auto' => true],
        '5_engine'          => ['index' => 'uniq_lookup_make_engine', 'cols' => ['make', 'engine']],
        '1v_enginelayouts'  => ['index' => 'uniq_lookup_layout_cyl', 'cols' => ['englayout', 'cylinders']],
        '5_vehiclebodytype' => ['index' => 'uniq_lookup_bodytype', 'cols' => ['bodytype']],
        'currencies'        => ['index' => 'uniq_lookup_symbol', 'cols' => ['symbol']],
        'catrela'           => ['index' => 'uniq_lookup_vtype_desc', 'cols' => ['vtype', 'description']],
    ];

    /** @var array<string, array<int, array<string, mixed>>> rows read this request */
    private static array $rows = [];
    private static bool $schemaChecked = false;
    /** @var array<string, string> norm()'s answers this request */
    private static array $normed = [];

    public static function norm(?string $v): string
    {
        // Remembered: every lookup walks its whole list, and an upload walks
        // them for each of up to 2,000 rows, so the same few hundred strings
        // come through here hundreds of thousands of times.
        $v = (string) $v;
        return self::$normed[$v] ??= mb_strtolower(self::clean($v));
    }

    /** Trimmed, with runs of spaces inside collapsed to one. */
    public static function clean(?string $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $v));
    }

    private static function isValue(?string $v): bool
    {
        $n = self::norm($v);
        return $n !== '' && !in_array($n, self::PLACEHOLDERS, true);
    }

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /** The table's name on this server, a former name included (core/TablePdo.php). */
    private static function realName(string $table): string
    {
        $pdo = self::pdo();
        return $pdo instanceof TablePdo ? ($pdo->realTable($table) ?? $table) : $table;
    }

    /** @return array<int, array<string, mixed>> */
    private static function rows(string $table): array
    {
        if (!isset(self::$rows[$table])) {
            try {
                $stmt = self::pdo()->query("SELECT * FROM `{$table}`");
                self::$rows[$table] = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (Throwable $e) {
                Debug::record(__METHOD__, $e);
                self::$rows[$table] = [];
            }
        }
        return self::$rows[$table];
    }

    /**
     * The stored spelling of $value among $rows' $col, or null.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function find(array $rows, string $col, ?string $value): ?string
    {
        $n = self::norm($value);
        if ($n === '') {
            return null;
        }
        foreach ($rows as $r) {
            if (self::norm((string) ($r[$col] ?? '')) === $n) {
                return (string) $r[$col];
            }
        }
        return null;
    }

    /** @return array<int, array<string, mixed>> rows of $rows whose $col matches $value */
    private static function where(array $rows, string $col, ?string $value): array
    {
        $n = self::norm($value);
        return array_values(array_filter($rows, static fn(array $r): bool => self::norm((string) ($r[$col] ?? '')) === $n));
    }

    /**
     * The engines a make's Engine list offers (as VinDetail::listEngines()
     * does): the make's own where it has any, every engine otherwise.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function engineScope(string $make): array
    {
        $all = self::rows('5_engine');
        $own = $make !== '' ? self::where($all, 'make', $make) : [];
        return $own !== [] ? $own : $all;
    }

    /** The record columns the system works out; a value sent for one is ignored. */
    public const COMPUTED_FIELDS = ['makecode', 'modelcode', 'DisplacementCC', 'displacementL', 'engdesc'];

    /** N/A picked on a lookup ("not applicable"), in any capitals. */
    public static function isNa(?string $v): bool
    {
        return self::norm($v) === 'n/a';
    }

    /**
     * The calculated fields a lookup set to N/A leaves to the record: an N/A
     * Make has no codes to give, an N/A Model no model code, and an N/A
     * Engine no CC — so the values typed beside it are the record's own, and
     * applyAuto() keeps them instead of working them out.
     *
     * @param array<string, mixed> $rec
     * @return list<string>
     */
    public static function naFields(array $rec): array
    {
        $na = static fn(string $f): bool => self::isNa((string) ($rec[$f] ?? ''));
        $out = [];
        if ($na('make')) {
            array_push($out, 'makecode', 'modelcode');
        } elseif ($na('model')) {
            $out[] = 'modelcode';
        }
        if ($na('engine')) {
            array_push($out, 'DisplacementCC', 'displacementL', 'engdesc');
        }
        return $out;
    }

    /**
     * The calculated fields of a record, from its lookups:
     *  - makecode:       the Make's code (any row of that make that has one)
     *  - modelcode:      the Make + Model row's code
     *  - DisplacementCC: the Engine's `5_engine` DisplacementCC — the make's own
     *                    row first, then any make's, as the Engine list offers them;
     *                    an engine the table has no CC for takes the Displacement (L)
     *                    typed on the record in cc (1.8 -> 1800, ccOfLitres())
     *  - displacementL:  DisplacementCC in litres, one decimal, rounded (2140 -> 2.1),
     *                    or the litres typed when the CC comes from them
     *  - engdesc:        "2.2L V8 2240cc Petrol" (litres to one decimal), from those and the layout,
     *                    cylinders and primary fuel
     * and the F Type rule: when Category + Description is an existing pair,
     * its stored F Type is the value and is locked (ftypeLocked); otherwise
     * F Type is whatever was typed. A record that has no Description (the
     * column does not exist on 3V_supplementary) gets the one its Category +
     * F Type identify, when exactly one does.
     *
     * A field with nothing to work from comes back '' with a hint saying why.
     * $ownL: the record's Displacement (L) was typed by hand (Supplementary
     * Edit), so its CC is used even when the Engine has one of its own, and
     * the description follows it.
     *
     * @param array<string, mixed> $rec the record's fields (form field names)
     * @return array{values: array<string, string>, hints: array<string, string>, ftypeLocked: bool, ftype: ?string, description: ?string}
     */
    public static function autoFields(array $rec, ?string $tag = null, bool $ownL = false): array
    {
        $get = static fn(string $f): string => self::isValue((string) ($rec[$f] ?? '')) ? self::clean((string) $rec[$f]) : '';
        $make = $get('make');
        $model = $get('model');
        $engine = $get('engine');
        $values = ['makecode' => '', 'modelcode' => '', 'DisplacementCC' => '', 'displacementL' => '', 'engdesc' => ''];
        $hints = [];

        $makeRows = $make !== '' ? self::where(self::rows('3V_vehiclemodels'), 'make', $make) : [];
        foreach ($makeRows as $r) {
            $code = self::clean((string) ($r['makecode'] ?? ''));
            if ($code !== '') {
                $values['makecode'] = $code;
                break;
            }
        }
        // An N/A Make or Model has its codes typed by hand: no note under them.
        // Nor under a box still waiting for its Make, Model or Engine (user, 2026-11-25).
        $naMake = self::isNa((string) ($rec['make'] ?? ''));
        $naModel = $naMake || self::isNa((string) ($rec['model'] ?? ''));
        if ($values['makecode'] === '') {
            $hints['makecode'] = $naMake || $make === '' ? '' : 'No make code saved for this make';
        }

        if ($make !== '' && $model !== '') {
            $row = self::where($makeRows, 'model', $model)[0] ?? null;
            $values['modelcode'] = $row ? self::clean((string) ($row['modelcode'] ?? '')) : '';
        }
        if ($values['modelcode'] === '') {
            $hints['modelcode'] = $naModel || $model === '' ? '' : 'No model code saved for this model';
        }

        if ($engine !== '') {
            $rows = self::where(self::rows('5_engine'), 'engine', $engine);
            usort($rows, static fn(array $a, array $b): int =>
                (self::norm((string) ($b['make'] ?? '')) === self::norm($make)) <=> (self::norm((string) ($a['make'] ?? '')) === self::norm($make)));
            foreach ($rows as $r) {
                $cc = (string) ($r['DisplacementCC'] ?? '');
                if ($cc !== '' && (int) $cc > 0) {
                    $values['DisplacementCC'] = (string) (int) $cc;
                    break;
                }
            }
        }
        // An engine the table has no CC for — a new one typed in, or n/a —
        // takes the Displacement (L) typed on the record (the form opens that
        // box for it): its CC is those litres in cc, and the description
        // follows. The record's CC stays when it already is those litres (a
        // stored 1798 beside 1.8). A record with no litres keeps a CC it has
        // (an older record, an import), and the litres follow that.
        $typedCc = trim((string) ($rec['DisplacementCC'] ?? ''));
        $typedL = self::litresTyped((string) ($rec['displacementL'] ?? ''));
        $fromL = false;
        if ($values['DisplacementCC'] === '' || $ownL) {
            if ($typedL !== '') {
                $keep = preg_match('/^\d+$/', $typedCc) && (int) $typedCc > 0
                    && preg_match('/^\d+(\.\d)?$/', $typedL) && self::litres((int) $typedCc) === number_format((float) $typedL, 1, '.', '');
                $values['DisplacementCC'] = $keep ? (string) (int) $typedCc : self::ccOfLitres($typedL);
                $values['displacementL'] = $typedL;
                $fromL = true;
            } elseif ($values['DisplacementCC'] === '' && preg_match('/^\d+$/', $typedCc) && (int) $typedCc > 0) {
                $values['DisplacementCC'] = (string) (int) $typedCc;
            }
        }
        if (!$fromL && $values['DisplacementCC'] !== '') {
            $values['displacementL'] = self::litres((int) $values['DisplacementCC']);
        } elseif (!$fromL) {
            // A new / n/a engine's litres are typed in: no note for it.
            $hints['DisplacementCC'] = $hints['displacementL'] = '';
        }

        $values['engdesc'] = self::engineDesc(
            $values['displacementL'], $get('englayout'), $get('engineCylinders'), $values['DisplacementCC'], $get('FuelTypePrimary')
        );

        // Category / Description / F Type.
        $category = $get('category');
        $description = $get('description');
        $catRows = $category !== '' ? self::where(self::rows('catrela'), 'vtype', $category) : [];
        $derived = null;
        if ($description === '' && $catRows !== [] && $get('ftype') !== '') {
            $byFtype = array_values(array_filter(self::where($catRows, 'ftype', $get('ftype')),
                static fn(array $r): bool => self::clean((string) ($r['description'] ?? '')) !== ''));
            if (count($byFtype) === 1) {
                $derived = (string) $byFtype[0]['description'];
                $description = $derived;
            }
        }
        $pair = ($catRows !== [] && $description !== '') ? (self::where($catRows, 'description', $description)[0] ?? null) : null;
        // A pair this record added a moment ago (autosave stored the new
        // Description before its F Type was typed) is still being filled in:
        // its F Type stays the record's to type, and the row follows it.
        if ($pair !== null && $tag !== null) {
            $fresh = self::freshRow('catrela', $tag);
            if ($fresh !== null && (int) $fresh['id'] === (int) $pair['id']) {
                $pair = null;
            }
        }

        return [
            'values' => $values,
            'hints' => $hints,
            'ftypeLocked' => $pair !== null,
            'categoryKnown' => $catRows !== [],
            'ftype' => $pair !== null ? (string) ($pair['ftype'] ?? '') : null,
            'description' => $derived,
        ];
    }

    /**
     * The Engine Description, exactly as the form's engineDescOf() builds it:
     *   <litres>L <layout code><cylinders> <cc>cc <Fuel>   "1.8L L4 1796cc Gasoline"
     * Litres one decimal (litres()); the layout's letter (Inline / Straight /
     * I -> L, V-type -> V, W -> W, Boxer / Flat -> H, any other as typed)
     * joined to the cylinder count, only when both are known, and none for
     * an electric layout; the fuel capitalised. A blank or n/a value leaves
     * its part out.
     */
    public static function engineDesc(string $litres, string $layout, string $cylinders, string $cc, string $fuel): string
    {
        $val = static function (string $v): string {
            $v = self::clean($v);
            return self::isValue($v) ? $v : '';
        };
        $l = $val($litres);
        $cyl = $val($cylinders);
        $code = self::layoutCode($layout);
        $c = $val($cc);
        $f = $val($fuel);
        $parts = [];
        if ($l !== '') {
            $parts[] = number_format(round((float) $l, 1), 1, '.', '') . 'L';
        }
        if ($code !== '' && preg_match('/^\d+$/', $cyl)) {
            $parts[] = $code . $cyl;
        }
        if ($c !== '') {
            $parts[] = $c . 'cc';
        }
        if ($f !== '') {
            $parts[] = mb_strtoupper(mb_substr($f, 0, 1)) . mb_substr($f, 1);
        }
        return implode(' ', $parts);
    }

    /** A layout's letter for the Engine Description (see engineDesc()); '' for none. */
    public static function layoutCode(string $layout): string
    {
        $t = trim((string) preg_replace('/\d+$/', '', self::clean($layout)));
        if ($t === '' || !self::isValue($t)) {
            return '';
        }
        $k = (string) preg_replace('/[\s_-]+/', '', strtolower($t));
        return match (true) {
            in_array($k, ['electric', 'ev'], true) => '',
            in_array($k, ['l', 'i', 'inline', 'straight', 'inlinetype', 'straighttype'], true) => 'L',
            in_array($k, ['v', 'vtype', 'vee'], true) => 'V',
            in_array($k, ['w', 'wtype'], true) => 'W',
            in_array($k, ['h', 'b', 'boxer', 'flat', 'flattype', 'opposed'], true) => 'H',
            default => $t,
        };
    }

    /**
     * The CC in litres, one decimal, rounded half up — 1949 -> "1.9", 1950 ->
     * "2.0", 2140 -> "2.1", 998 -> "1.0" — as the form's litresOf(). Whole
     * numbers (CC / 100), so a half-way CC never rounds down through a float.
     */
    public static function litres(int $cc): string
    {
        if ($cc <= 0) {
            return '';
        }
        return number_format(intdiv($cc + 50, 100) / 10, 1, '.', '');
    }

    /**
     * Litres as typed in Displacement (L), cleaned: "1.8", "1,8" and "1.8L"
     * give "1.8", a whole "2" gives "2.0"; anything that is not a positive
     * number gives ''. As the form's ccOfLitres() reads them.
     */
    public static function litresTyped(string $l): string
    {
        $s = str_replace(',', '.', trim((string) preg_replace('/\s*l$/i', '', trim($l))));
        if (!preg_match('/^\d+(\.\d+)?$/', $s) || (float) $s <= 0) {
            return '';
        }
        return str_contains($s, '.') ? $s : $s . '.0';
    }

    /** Litres in cc, whole: "1.8" -> "1800", "2.25" -> "2250" ('' when not litres). */
    public static function ccOfLitres(string $l): string
    {
        $s = self::litresTyped($l);
        if ($s === '') {
            return '';
        }
        $cc = (int) round((float) $s * 1000);
        return $cc > 0 ? (string) $cc : '';
    }

    /**
     * Force the calculated fields into a record about to be written: every
     * COMPUTED_FIELDS value sent is replaced by the one autoFields() works out
     * from $merged (the stored record with this save's changes on top), and
     * F Type takes the stored value of an existing Category + Description.
     *
     * $typed (Supplementary Edit, where these fields can be typed in): the
     * fields typed by hand. Each keeps what was typed, and a field the
     * lookups have nothing for (a new engine, make or model) keeps what was
     * sent — or what is stored, when nothing was — instead of being emptied.
     * Without it (Add, Duplicate, import) every value is the worked-out one.
     *
     * A field an N/A lookup leaves to the record (naFields()) keeps the value
     * sent, or the stored one when none was sent; the worked-out value only
     * fills it when it is empty. On every save path, $typed or not.
     *
     * @param array<string, mixed> $data   what will be written
     * @param array<string, mixed> $merged the whole record as it will be
     * @param list<string>|null    $typed  the fields typed by hand, or null
     * @return array{0: array<string, mixed>, 1: array<string, string>} the data, and what was set (for the form)
     */
    public static function applyAuto(array $data, array $merged, ?int $recordId = null, string $source = 's', ?array $typed = null): array
    {
        $ownL = $typed !== null && in_array('displacementL', $typed, true);
        $auto = self::autoFields($merged, $recordId ? 'auto ' . $source . $recordId : null, $ownL);
        $set = $auto['values'];
        if ($auto['ftypeLocked']) {
            $set['ftype'] = (string) $auto['ftype'];
        }
        $na = self::naFields($merged);
        foreach ($set as $k => $v) {
            if (in_array($k, $na, true)) {
                $mine = trim((string) ($data[$k] ?? $merged[$k] ?? ''));
                if ($mine !== '' || $v === '') {
                    unset($set[$k]);
                    continue;
                }
            }
            if ($typed !== null && (in_array($k, $typed, true) || $v === '')) {
                unset($set[$k]);
                continue;
            }
            $data[$k] = $v;
        }

        // Last, on every save path (Create, Edit, Edit all, Duplicate,
        // import): Displacement (CC) and (L) agree, and so does the Engine
        // Description, whatever was kept above - typed by hand, kept by an
        // N/A Engine, or carried in from a sheet. 4.1 L beside 3000 cc is
        // never written.
        $now = static fn(string $k): string => trim((string) ($data[$k] ?? $merged[$k] ?? ''));
        $lLeads = $typed !== null && in_array('displacementL', $typed, true) && !in_array('DisplacementCC', $typed, true);
        [$cc, $l] = self::syncDisplacement($now('DisplacementCC'), $now('displacementL'), $lLeads);
        $desc = $now('engdesc');
        $newDesc = $desc === ''
            ? self::engineDesc($l, $now('englayout'), $now('engineCylinders'), $cc, $now('FuelTypePrimary'))
            : self::syncEngdesc($desc, $l, $cc);
        foreach (['DisplacementCC' => $cc, 'displacementL' => $l, 'engdesc' => $newDesc] as $k => $v) {
            if ($v !== $now($k) || (array_key_exists($k, $set) && $set[$k] !== $v)) {
                $data[$k] = $v;
                $set[$k] = $v;
            }
        }
        return [$data, $set];
    }

    /** Displacement (CC) as typed, cleaned: "3000", "3,000", "3000cc" -> "3000"; '' when not a positive whole number. */
    public static function ccTyped(string $cc): string
    {
        $s = (string) preg_replace('/cc$/i', '', (string) preg_replace('/[\s,]+/', '', $cc));
        return preg_match('/^\d+$/', $s) && (int) $s > 0 ? (string) (int) $s : '';
    }

    /**
     * Displacement (CC) and (L) made to agree:
     *   (L)  = (CC) / 1000, one decimal (litres()): 3000 -> 3.0, 4100 -> 4.1, 1796 -> 1.8
     *   (CC) = (L) x 1000 when there is no CC, or when the litres were the one
     *          typed ($lLeads) - a CC already there that rounds to them stays
     *          (1796 beside 1.8).
     * The CC leads otherwise. Nothing numeric in either: both as given.
     *
     * @return array{0: string, 1: string} [cc, litres]
     */
    public static function syncDisplacement(string $cc, string $l, bool $lLeads = false): array
    {
        $c = self::ccTyped($cc);
        $lt = self::litresTyped($l);
        if ($lt !== '' && ($c === '' || $lLeads)) {
            $sameL = $c !== '' && self::litres((int) $c) === number_format(round((float) $lt, 1), 1, '.', '');
            if (!$sameL) {
                $c = self::ccOfLitres($lt);
            }
        }
        if ($c !== '') {
            return [$c, self::litres((int) $c)];
        }
        return [trim($cc), trim($l)];
    }

    /**
     * An Engine Description's litres and CC made the displacement's, its
     * wording kept: beside 3000 cc, "4.1L L4 3000cc Gasoline" becomes
     * "3.0L L4 3000cc Gasoline". As the form's engdescSynced().
     */
    public static function syncEngdesc(string $desc, string $litres, string $cc): string
    {
        $lt = self::litresTyped($litres);
        if ($lt !== '') {
            $desc = (string) preg_replace('/\b\d+(?:[.,]\d+)?\s*L\b/i', number_format(round((float) $lt, 1), 1, '.', '') . 'L', $desc, 1);
        }
        $c = self::ccTyped($cc);
        if ($c !== '') {
            $desc = (string) preg_replace('/\b\d+\s*cc\b/i', $c . 'cc', $desc, 1);
        }
        return $desc;
    }

    /**
     * Replace every lookup field in $data whose value matches a stored one
     * (ignoring case and spacing) with the stored spelling. Only fields
     * present in $data are touched; anything else is returned as it came.
     *
     * @param array<string, mixed> $data a record's fields (form field names)
     * @return array<string, mixed>
     */
    public static function canonicalize(array $data): array
    {
        $set = static function (string $field, ?string $stored) use (&$data): void {
            if ($stored !== null && array_key_exists($field, $data)) {
                $data[$field] = $stored;
            }
        };
        $has = static fn(string $f): bool => array_key_exists($f, $data) && self::isValue((string) $data[$f]);

        $models = self::rows('3V_vehiclemodels');
        if ($has('make')) {
            $set('make', self::find($models, 'make', (string) $data['make']));
        }
        if ($has('model') && $has('make')) {
            $set('model', self::find(self::where($models, 'make', (string) $data['make']), 'model', (string) $data['model']));
        }
        // A make's code is the make's: a known make saved with no code (a new
        // model of it, say) takes the code the make already has.
        if ($has('make') && array_key_exists('makecode', $data) && !self::isValue((string) $data['makecode'])) {
            foreach (self::where($models, 'make', (string) $data['make']) as $r) {
                $code = self::clean((string) ($r['makecode'] ?? ''));
                if ($code !== '') {
                    $data['makecode'] = $code;
                    break;
                }
            }
        }
        if ($has('engine')) {
            $set('engine', self::find(self::engineScope(self::clean((string) ($data['make'] ?? ''))), 'engine', (string) $data['engine']));
        }
        if ($has('englayout')) {
            $set('englayout', self::find(self::rows('1v_enginelayouts'), 'englayout', (string) $data['englayout']));
        }
        if ($has('body')) {
            $set('body', self::find(self::rows('5_vehiclebodytype'), 'bodytype', (string) $data['body']));
        }
        if ($has('currency')) {
            $set('currency', self::find(self::rows('currencies'), 'symbol', (string) $data['currency']));
        }
        $cats = self::rows('catrela');
        if ($has('category')) {
            $set('category', self::find($cats, 'vtype', (string) $data['category']));
        }
        $inCat = $has('category') ? self::where($cats, 'vtype', (string) $data['category']) : $cats;
        if ($has('description')) {
            $set('description', self::find($inCat, 'description', (string) $data['description']));
        }
        if ($has('ftype')) {
            $set('ftype', self::find($inCat, 'ftype', (string) $data['ftype']));
        }
        return $data;
    }

    /**
     * How long a lookup row a record added keeps following that record's
     * edits (see sync()). Autosave sends a record while it is still being
     * typed, so a new engine is saved before its CC is; for this long the row
     * takes the record's later values instead of keeping the first ones.
     */
    private const FOLLOW_SECONDS = 1800;

    /**
     * Bring the lookup tables in line with one saved record: each lookup
     * value its table does not have is added, with the related fields the
     * form saved alongside it (a new engine with its CC, layout, cylinders
     * and fuels; a new model with its make and model codes; a new category
     * description with its F Type). Call after the record itself was saved,
     * with the canonicalized data. Never throws: a lookup that cannot be
     * written leaves the record saved as it is.
     *
     * $source names the record's table ('s' 3V_supplementary, 'p' prefixes),
     * so a row this record added can be told from everyone else's.
     *
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>> what changed
     */
    public static function learn(array $data, ?int $recordId = null, string $source = 's'): array
    {
        $v = static fn(string $f): string => array_key_exists($f, $data) && self::isValue((string) $data[$f])
            ? self::clean((string) $data[$f]) : '';
        $opt = static function (string $f) use ($data): ?string {
            $s = array_key_exists($f, $data) ? self::clean((string) $data[$f]) : '';
            return self::isValue($s) ? $s : null;
        };
        $int = static function (string $f) use ($opt): ?int {
            $s = $opt($f);
            return $s !== null && preg_match('/^\d+$/', $s) ? (int) $s : null;
        };
        $sent = static fn(string $f): bool => array_key_exists($f, $data);

        $make = $v('make');
        $model = $v('model');
        $engine = $v('engine');
        $layout = $v('englayout');
        $body = $v('body');
        $currency = $v('currency');
        $category = $v('category');
        $description = $v('description');
        if ($make === '' && $engine === '' && $layout === '' && $body === '' && $currency === '' && $category === '') {
            return [];
        }

        self::ensureSchema();
        $tag = $recordId ? 'auto ' . $source . $recordId : null;
        $own = ['source' => $source, 'id' => $recordId];
        $specs = [];

        // Makes and models: one row per make + model pair. A new model of a
        // known make takes that make's code when the form had none.
        if ($make !== '') {
            $specs[] = [
                'table' => '3V_vehiclemodels',
                'label' => $make . ($model !== '' ? ' ' . $model : ''),
                'match' => function () use ($make, $model): ?array {
                    $rows = self::where(self::rows('3V_vehiclemodels'), 'make', $make);
                    if ($model === '') {
                        return $rows[0] ?? null;
                    }
                    return self::where($rows, 'model', $model)[0] ?? null;
                },
                'key' => ['make' => $make, 'model' => $model],
                'related' => function () use ($make, $opt, $sent): array {
                    $out = [];
                    if ($sent('makecode') || $sent('modelcode')) {
                        $known = self::where(self::rows('3V_vehiclemodels'), 'make', $make);
                        $out['makecode'] = $opt('makecode') ?? ($known !== [] ? (self::clean((string) ($known[0]['makecode'] ?? '')) ?: null) : null);
                        $out['modelcode'] = $opt('modelcode');
                    }
                    return $out;
                },
                'uses' => fn(array $r): array => [['3v_supplementary', ['make' => $r['make'], 'model' => $r['model']]], ['prefixes', ['make' => $r['make'], 'model' => $r['model']]]],
            ];
        }

        // Engines, scoped as the Engine list is (see engineScope()).
        if ($engine !== '') {
            $specs[] = [
                'table' => '5_engine',
                'label' => ($make !== '' ? $make . ' ' : '') . $engine,
                'match' => function () use ($make, $engine): ?array {
                    return self::where(self::engineScope($make), 'engine', $engine)[0] ?? null;
                },
                'key' => ['make' => $make, 'engine' => $engine],
                'related' => function () use ($opt, $int, $sent): array {
                    $out = [];
                    foreach (['englayout' => ['enginelayout', $opt], 'engineCylinders' => ['numberofcylinders', $int],
                        'FuelTypePrimary' => ['primaryfuel', $opt], 'FuelTypeSecondary' => ['secondaryfuel', $opt],
                        'DisplacementCC' => ['DisplacementCC', $int]] as $field => [$col, $fn]) {
                        if ($sent($field)) {
                            $out[$col] = $fn($field);
                        }
                    }
                    return $out;
                },
                'uses' => fn(array $r): array => [['3v_supplementary', ['engine' => $r['engine']]], ['prefixes', ['engine' => $r['engine']]]],
            ];
        }

        if ($layout !== '') {
            $specs[] = [
                'table' => '1v_enginelayouts',
                'label' => $layout,
                'match' => fn(): ?array => self::where(self::rows('1v_enginelayouts'), 'englayout', $layout)[0] ?? null,
                'key' => ['englayout' => $layout],
                'related' => fn(): array => $sent('engineCylinders') ? ['cylinders' => $int('engineCylinders')] : [],
                'uses' => fn(array $r): array => [['3v_supplementary', ['englayout' => $r['englayout']]]],
            ];
        }

        if ($body !== '') {
            $specs[] = [
                'table' => '5_vehiclebodytype',
                'label' => $body,
                'match' => fn(): ?array => self::where(self::rows('5_vehiclebodytype'), 'bodytype', $body)[0] ?? null,
                'key' => ['bodytype' => $body],
                'related' => fn(): array => [],
                'uses' => fn(array $r): array => [['3v_supplementary', ['body' => $r['bodytype']]], ['prefixes', ['body' => $r['bodytype']]]],
            ];
        }

        if ($currency !== '') {
            $specs[] = [
                'table' => 'currencies',
                'label' => $currency,
                'match' => fn(): ?array => self::where(self::rows('currencies'), 'symbol', $currency)[0] ?? null,
                'key' => ['symbol' => $currency],
                'related' => fn(): array => [],
                'uses' => fn(array $r): array => [['3v_supplementary', ['currency' => $r['symbol']]], ['prefixes', ['currency' => $r['symbol']]]],
            ];
        }

        // Categories: a row per category + description, carrying its F Type.
        // A record stores Category and F Type but no Description, so a pair is
        // "in use" by a record holding that Category with that F Type.
        if ($category !== '') {
            $specs[] = [
                'table' => 'catrela',
                'label' => $category . ($description !== '' ? ' / ' . $description : ''),
                'match' => function () use ($category, $description): ?array {
                    $rows = self::where(self::rows('catrela'), 'vtype', $category);
                    if ($description === '') {
                        return $rows[0] ?? null;
                    }
                    return self::where($rows, 'description', $description)[0] ?? null;
                },
                'key' => ['vtype' => $category, 'description' => $description !== '' ? $description : null],
                'related' => fn(): array => $sent('ftype') ? ['ftype' => $opt('ftype') ?? ''] : [],
                'uses' => fn(array $r): array => [['3v_supplementary', ['category' => $r['vtype'], 'ftype' => (string) ($r['ftype'] ?? '')]], ['prefixes', ['category' => $r['vtype'], 'ftype' => (string) ($r['ftype'] ?? '')]]],
            ];
        }

        $changed = [];
        foreach ($specs as $spec) {
            $c = self::sync($spec, $tag, $own);
            if ($c !== null) {
                $changed[] = $c;
            }
        }
        if ($changed !== []) {
            self::announce($changed, $recordId);
        }
        return $changed;
    }

    /**
     * One lookup table against one record, under a named lock (so two saves
     * of the same new value add one row; the unique index turns any insert
     * that still races into a duplicate-key error, meaning "someone else just
     * added it").
     *
     * - The value exists and is not this record's own new row: nothing is
     *   written — a picked lookup's auto-filled fields edited on the record
     *   stay on the record. A row this record added a moment ago for a value
     *   it no longer has is removed again, if nothing else uses it.
     * - It is this record's own new row (added within FOLLOW_SECONDS, by the
     *   same user): its related fields take the record's latest values.
     * - It does not exist: this record's own new row, if it has one nothing
     *   else uses, is renamed to it ("ZZ Cou" saved mid-word becomes
     *   "ZZ Coupe"); otherwise a row is added.
     *
     * @param array<string, mixed> $spec
     * @param array{source: string, id: ?int} $own
     * @return array<string, mixed>|null
     */
    private static function sync(array $spec, ?string $tag, array $own): ?array
    {
        $table = $spec['table'];
        $pdo = self::pdo();
        $lock = 'atl_lookup_' . $table;
        try {
            $got = $pdo->query("SELECT GET_LOCK('{$lock}', 5)")->fetchColumn();
            try {
                unset(self::$rows[$table]); // re-read: another save may have changed it
                $existing = $spec['match']();
                $fresh = $tag !== null ? self::freshRow($table, $tag) : null;
                $related = $spec['related']();

                if ($existing !== null) {
                    if ($fresh !== null && (int) $existing['id'] === (int) $fresh['id']) {
                        $diff = [];
                        foreach ($related as $col => $val) {
                            if ((string) ($existing[$col] ?? '') !== (string) ($val ?? '')) {
                                $diff[$col] = $val;
                            }
                        }
                        if ($diff === []) {
                            return null;
                        }
                        self::updateRow($table, (int) $existing['id'], $diff);
                        return ['table' => $table, 'value' => $spec['label'], 'id' => (int) $existing['id'], 'action' => 'updated'];
                    }
                    if ($fresh !== null && !self::inUse($spec['uses']($fresh), $own)) {
                        $pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ?")->execute([(int) $fresh['id']]);
                        return ['table' => $table, 'value' => self::rowLabel($fresh, $spec), 'id' => (int) $fresh['id'], 'action' => 'removed'];
                    }
                    return null;
                }

                if ($fresh !== null && !self::inUse($spec['uses']($fresh), $own)) {
                    self::updateRow($table, (int) $fresh['id'], $spec['key'] + $related);
                    return ['table' => $table, 'value' => $spec['label'], 'id' => (int) $fresh['id'], 'action' => 'updated'];
                }

                $id = self::insert($table, $spec['key'] + $related + ($tag !== null ? ['note' => $tag] : []));
                return $id === null ? null : ['table' => $table, 'value' => $spec['label'], 'id' => $id, 'action' => 'added'];
            } finally {
                unset(self::$rows[$table]);
                if ((int) $got === 1) {
                    $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
                }
            }
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return null; // a concurrent save added it first
            }
            Debug::record(__METHOD__, $e);
            return null;
        } catch (Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * The latest row of $table this record added (its note carries $tag),
     * if the same user added it within FOLLOW_SECONDS.
     *
     * @return array<string, mixed>|null
     */
    private static function freshRow(string $table, string $tag): ?array
    {
        $user = (string) ($_SESSION['user']['username'] ?? 'console');
        $best = null;
        foreach (self::rows($table) as $r) {
            if ((string) ($r['note'] ?? '') !== $tag) {
                continue;
            }
            $who = null;
            $when = null;
            foreach ($r as $col => $val) {
                $lower = strtolower((string) $col);
                if (str_starts_with($lower, 'person')) {
                    $who = (string) $val;
                } elseif (str_starts_with($lower, 'transact')) {
                    $when = strtotime((string) $val);
                }
            }
            if ($who !== $user || !$when || time() - $when > self::FOLLOW_SECONDS) {
                continue;
            }
            if ($best === null || (int) $r['id'] > (int) $best['id']) {
                $best = $r;
            }
        }
        return $best;
    }

    /**
     * Whether any record other than this one holds the lookup value.
     *
     * @param array<int, array{0: string, 1: array<string, mixed>}> $uses
     * @param array{source: string, id: ?int} $own
     */
    private static function inUse(array $uses, array $own): bool
    {
        $pdo = self::pdo();
        foreach ($uses as [$table, $match]) {
            $where = [];
            $params = [];
            foreach ($match as $col => $val) {
                $where[] = "`{$col}` = ?";
                $params[] = (string) $val;
            }
            $self = ($table === '3v_supplementary' && $own['source'] === 's') || ($table === 'prefixes' && $own['source'] === 'p');
            if ($self && $own['id']) {
                $where[] = '`id` <> ?';
                $params[] = $own['id'];
            }
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE " . implode(' AND ', $where));
                $stmt->execute($params);
                if ((int) $stmt->fetchColumn() > 0) {
                    return true;
                }
            } catch (Throwable $e) {
                // A table without that column cannot be using the value.
            }
        }
        return false;
    }

    /** @param array<string, mixed> $values */
    private static function updateRow(string $table, int $id, array $values): void
    {
        if ($values === []) {
            return;
        }
        $set = implode(', ', array_map(static fn(string $c): string => "`{$c}` = ?", array_keys($values)));
        self::pdo()->prepare("UPDATE `{$table}` SET {$set} WHERE `id` = ?")->execute([...array_values($values), $id]);
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $spec */
    private static function rowLabel(array $row, array $spec): string
    {
        return implode(' ', array_filter(array_map(static fn(string $c): string => (string) ($row[$c] ?? ''), array_keys($spec['key']))));
    }

    /**
     * INSERT with the table's bookkeeping columns filled in (who, when,
     * source), and anything else NOT NULL without a default given ''.
     *
     * @param array<string, mixed> $values
     */
    private static function insert(string $table, array $values): ?int
    {
        $pdo = self::pdo();
        $cols = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        $user = (string) ($_SESSION['user']['username'] ?? 'console');
        $now = date('Y-m-d H:i:s');

        $row = [];
        $names = [];
        foreach ($cols as $c) {
            $name = (string) $c['Field'];
            $names[] = $name;
            if ($name === 'id' || array_key_exists($name, $values)) {
                continue;
            }
            $lower = strtolower($name);
            if (str_starts_with($lower, 'person')) {
                $row[$name] = $user;
            } elseif (str_starts_with($lower, 'transact')) {
                $row[$name] = $now;
            } elseif ($lower === 'datasource') {
                $row[$name] = 0;
            } elseif ($c['Null'] === 'NO' && $c['Default'] === null && !str_contains((string) $c['Extra'], 'auto_increment')) {
                $row[$name] = '';
            }
        }
        foreach ($values as $k => $val) {
            if (in_array($k, $names, true)) {
                $row[$k] = $val;
            }
        }

        // A table whose id is not AUTO_INCREMENT yet (ensureSchema() could not
        // change it) gets the next number, which the lock held by the caller
        // keeps from being handed out twice.
        $idCol = null;
        foreach ($cols as $c) {
            if ($c['Field'] === 'id') {
                $idCol = $c;
            }
        }
        if ($idCol !== null && !str_contains((string) $idCol['Extra'], 'auto_increment')) {
            $row['id'] = (int) $pdo->query("SELECT COALESCE(MAX(`id`), 0) + 1 FROM `{$table}`")->fetchColumn();
        }

        $keys = array_keys($row);
        $stmt = $pdo->prepare(
            "INSERT INTO `{$table}` (`" . implode('`, `', $keys) . '`) VALUES ('
            . implode(', ', array_fill(0, count($keys), '?')) . ')'
        );
        $stmt->execute(array_values($row));
        $id = isset($row['id']) ? (int) $row['id'] : (int) $pdo->lastInsertId();
        return $id > 0 ? $id : null;
    }

    /**
     * Once per request that learns something: make sure each lookup table has
     * its unique index (and an AUTO_INCREMENT id where rows get added). A
     * table that already holds two spellings of one value is left without the
     * index and logged — the lock in sync() still prevents new
     * duplicates — so a database that needs cleaning up first never breaks a
     * save.
     */
    public static function ensureSchema(): array
    {
        if (self::$schemaChecked) {
            return [];
        }
        self::$schemaChecked = true;
        $report = [];
        $pdo = self::pdo();
        foreach (self::TABLES as $table => $def) {
            try {
                $stmt = $pdo->prepare(
                    // Ignoring case, as TablePdo does: the live (Linux) table
                    // may be spelled with capitals.
                    'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND INDEX_NAME = ?'
                );
                // Under the name this server holds it (a former one included),
                // or the index is never found and is added again every time.
                $stmt->execute([self::realName($table), $def['index']]);
                if ((int) $stmt->fetchColumn() === 0) {
                    $cols = '`' . implode('`, `', $def['cols']) . '`';
                    $dupes = (int) $pdo->query(
                        "SELECT COUNT(*) FROM (SELECT 1 FROM `{$table}` GROUP BY {$cols} HAVING COUNT(*) > 1) d"
                    )->fetchColumn();
                    if ($dupes > 0) {
                        $report[$table] = "{$dupes} duplicate value(s) — unique index not added";
                        error_log("LookupLearner: {$table} has {$dupes} duplicate lookup value(s); unique index {$def['index']} not added.");
                    } else {
                        $pdo->exec("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$def['index']}` ({$cols})");
                        $report[$table] = 'unique index added';
                    }
                }
                if (!empty($def['id_auto'])) {
                    $col = $pdo->query("SHOW COLUMNS FROM `{$table}` WHERE `Field` = 'id'")->fetch(PDO::FETCH_ASSOC);
                    if ($col && !str_contains((string) $col['Extra'], 'auto_increment')) {
                        // An imported row can sit at id 0 (3V_vehiclemodels' header
                        // row does); without NO_AUTO_VALUE_ON_ZERO the ALTER would
                        // renumber it to 1 and collide with the real row 1.
                        $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
                        $pdo->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
                        try {
                            $pdo->exec("ALTER TABLE `{$table}` MODIFY `id` INT(11) NOT NULL AUTO_INCREMENT");
                            $report[$table . '.id'] = 'now AUTO_INCREMENT';
                        } finally {
                            $pdo->prepare('SET SESSION sql_mode = ?')->execute([$mode]);
                        }
                    }
                }
            } catch (Throwable $e) {
                $report[$table] = 'not changed: ' . $e->getMessage();
                Debug::record(__METHOD__, $e);
            }
        }
        return $report;
    }

    /** @param array<int, array<string, mixed>> $changed */
    private static function announce(array $changed, ?int $recordId): void
    {
        require_once __DIR__ . '/../access/models/ActivityLog.php';
        require_once __DIR__ . '/../core/EventBroadcaster.php';
        foreach ($changed as $a) {
            ActivityLog::record('lookup_' . ($a['action'] ?? 'added'), $a['table'], isset($a['id']) ? (string) $a['id'] : null,
                ['value' => $a['value']] + ($recordId ? ['from_record' => $recordId] : []));
        }
        // Every open console drops its cached lists, so new values show up
        // as suggestions straight away.
        EventBroadcaster::publish('lookups_changed', 'Lookup lists updated',
            count($changed) . ' lookup value(s) changed.',
            ['tables' => array_values(array_unique(array_column($changed, 'table')))]);
    }
}
