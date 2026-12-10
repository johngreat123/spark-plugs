<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/SchemaCache.php';
require_once __DIR__ . '/../core/AppState.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/LookupLearner.php';
require_once __DIR__ . '/PlugDetailsTable.php';

use Medoo\Medoo;

/**
 * Plug Master records — which spark plug fits which vehicle — laid out the way
 * doc/plug master.xlsx ("main" sheet) lays them out, in two stages:
 *
 *   1. the vehicle, filled from its 3V_supplementary record by VIN
 *      (Prod Qty from engineCylinders, Year From / To from genfr / gento),
 *      and its Plug Fam Ref — stage 1 of doc/plug master2.xlsx's "stages"
 *      sheet — which is never typed: every new record gets 101;
 *   2. the plug, from the VIN's `plugdetails` row (doc/plug master2.xlsx):
 *      OEM Man, OEM No, OEM Man No and the
 *      plug's sizes are read from it — never typed — and Cross Ref No is
 *      picked from its NGK / DENSO plug columns; picking the OEM's own plug
 *      (OEM Man No) brings OEM Flag "*". Mileage comes from the row picked.
 *      The same save fills Cross Ref Brand, AF Part No, Pro Brand, Plug Type,
 *      Price and Stock from the plug's apref row (the former Stage 3,
 *      Autoplus); Specific Price and Preference are typed.
 *   Wholesale price and bookkeeping are not on the form: "n/a" on a new record.
 *
 * Stage 1 creates the record; Stage 2 only ever updates one that exists, so
 * it cannot be saved first. The rules are enforced here, whatever the
 * form sent (see prepare()).
 *
 * The tables are created on first use (doc/plugmaster.sql has the same
 * statements, with the sample rows of the workbook's sheets), so a server that
 * never ran the SQL still works.
 */
final class PlugMaster
{
    /**
     * Every 3P_plugmaster column after `id`, in the order of the headers of
     * doc/plugmaster table.xlsx — the table is laid out exactly so (see
     * ensureTables()). Which stage writes which is STAGE_FIELDS below.
     */
    public const COLUMNS = [
        'datasource', 'plugfamref', 'vehiclemake', 'model', 'vin', 'vfam', 'vfamlen', 'vfamref', 'vinyear', 'partgenfr', 'partgento',
        'probrand', 'supplierid', 'material', 'plugtype', 'oemman', 'oemmanno', 'preference', 'afpartno', 'price',
        'specificprice', 'oemno', 'stock', 'proqty', 'crossrefno', 'crossrefbrand', 'thno', 'SpannerSize',
        'Diameter_mm', 'ThreadLength_mm', 'threadsize', 'localref', 'comment', 'wholesaleprice', 'mileage', 'oemflag',
        'personel', 'note',
        // From doc/plugmaster design.xlsx's headers: new columns the table did
        // not have. Separate from oemman / oemno / oemmanno / plugfamref.
        'oem_man', 'oem_no', 'oem_man_no', 'famref',
        // vinyear, beside vfamref above (user, 2026-11-24): the vehicle's VIN Year,
        // written from its 3V_supplementary record, never typed (prepare()).
    ];
    /**
     * Columns the table had under another name before it followed the
     * workbook's headers (old => new): renamed, data and all. Year From / To
     * became the part's generation span, and Personnel takes the workbook's
     * spelling.
     */
    private const RENAMED_COLUMNS = ['yearfrom' => 'partgenfr', 'yearto' => 'partgento', 'personnel' => 'personel'];
    /** Columns the table once had that the workbook does not: dropped. */
    private const DROPPED_COLUMNS = ['created_at', 'updated_at'];

    /** The columns each stage's Save writes. */
    public const STAGE_FIELDS = [
        1 => ['vin', 'vehiclemake', 'model', 'vfam', 'vfamlen', 'vfamref', 'proqty', 'partgenfr', 'partgento'],
        // Plug Details, from plugdetails (see famlineFields()), merged with the
        // former Autoplus stage: Specific Price and Preference are typed; the
        // rest come from the apref row of the Cross Ref No (autoplusFields()).
        // Supplier is no longer on the form: its column, and what records hold
        // in it, stay.
        2 => ['crossrefno', 'oemman', 'oemno', 'oemmanno', 'SpannerSize', 'Diameter_mm', 'ThreadLength_mm',
              'threadsize', 'localref', 'mileage', 'oemflag',
              'specificprice', 'preference', 'crossrefbrand', 'afpartno', 'probrand', 'plugtype', 'price', 'stock'],
        // No longer a stage on the form: a new record's are n/a (see saveStage),
        // and Edit all and Duplicate can still change them. TH No and Comment
        // are not on the form either. Kept for prepare/save compatibility.
        4 => ['wholesaleprice', 'datasource', 'personel', 'note'],
    ];
    /**
     * The Plug Fam Ref every new record is given (the console's
     * PM_PLUGFAMREF). Stage 1 shows it read-only; no save can change it.
     */
    public const PLUGFAMREF_DEFAULT = '101';

    /** The Autoplus fields are saved with Stage 2 (Plug Details). */
    public const AUTOPLUS_STAGE = 2;
    /** The notes fields, in STAGE_FIELDS: "n/a" when left empty. */
    public const NOTES_STAGE = 4;

    /**
     * The apref table (doc/plugmaster design.xlsx, "autoplus"): one row per
     * plug, by Cross Ref No and its brand. Stage 2 reads it.
     */
    public const AUTOPLUS_TABLE = 'apref';
    /** The table's earlier names, newest first, moved by renameAutoplus(). */
    private const AUTOPLUS_OLD_TABLES = ['autoplusref', 'autoplus'];
    public const AUTOPLUS_COLUMNS = ['crossrefno', 'crossrefbrand', 'afpartno', 'probrand', 'plugtype'];
    /** The rows the table starts with when it is first made. */
    private const AUTOPLUS_SEED = [
        ['BKR6E-11', 'NGK', '', '', 'COPPER'],
        ['BKR6EIX-11', 'NGK', '', '', ''],
        ['FR6AP-10', 'NGK', '', '', ''],
        ['PK16PR-L11', 'DENSO', '', '', ''],
        ['FR6BHX-S', 'NGK', '', '', ''],
        ['IK16TT', '', '', '', ''],
    ];
    /**
     * The plugs apref knows the Autoplus part for (Cross Ref No => brand,
     * AF Part No, Plug Type): the pairs 5_plugdetails and saved records
     * confirm, and three that follow the same naming (IK20 -> IL20 as
     * IK16 -> IL16; TR55IX -> TR55IY). Every AF Part No is in 3P_priceshistory.
     */
    private const AUTOPLUS_KNOWN = [
        'BKR6E-11'   => ['NGK', 'BLR6F-11', 'COPPER'],
        'BKR6EIX-11' => ['NGK', 'BLR6FIY-11', 'IRIDIUM'],
        'PFR6G-11'   => ['NGK', 'BLR6FHP', 'PLATINUM'],
        'TR55IX'     => ['NGK', 'TR55IY', 'IRIDIUM'],
        'PK16PR-L11' => ['DENSO', 'BLR5FHP', 'PLATINUM'],
        'IK16'       => ['DENSO', 'IL16', 'IRIDIUM'],
        'IK16TT'     => ['DENSO', 'IL16TT', 'IRIDIUM'],
        'IK20'       => ['DENSO', 'IL20', 'IRIDIUM'],
        'IK20TT'     => ['DENSO', 'IL20TT', 'IRIDIUM'],
        'K16R-U11'   => ['DENSO', 'K16R-V11', 'COPPER'],
    ];
    /** A plugdetails plug's Plug Type, by the column (family) it is listed in. */
    public const FAMLINE_PLUG_TYPES = [
        'plug_ngk_IridiumIX' => 'IRIDIUM', 'plug_ngk_Rutheinum_HXIgnitable' => 'RUTHENIUM',
        'Plug_ngk_Iridium tt' => 'IRIDIUM', 'plug_ngk_Iridium_power' => 'IRIDIUM',
    ];
    /** Every apref plug's Pro Brand. */
    public const AUTOPLUS_PROBRAND = 'Autoplus';
    /** The table comment that says the one-time fill (fillAutoplus()) has run. */
    private const AUTOPLUS_FILLED = 'autoplus fill 1';

    /**
     * Stage 3's automatic fields, never typed: Cross Ref Brand, AF Part No,
     * Pro Brand and Plug Type from apref (AF Part No, when apref has none,
     * from the price history by Autoplus's numbering: afPartFromPrices()),
     * Price from the price history, and Stock "Yes" for any plug apref has -
     * found in full or not (user, 2026-11-12) - "No" only for one it has not.
     */
    public const AUTOPLUS_FIELDS = ['crossrefbrand', 'afpartno', 'probrand', 'plugtype', 'price', 'stock'];

    /** Stock is one of these two, nothing else (see stockValue()). */
    public const STOCK_VALUES = ['Yes', 'No'];

    /**
     * Stage 2's plug details, read from the vehicle's `plugdetails` row (Famline until
     * 2026-11-24, hence the names here; doc/plug
     * master2.xlsx, "famline" and "stages" sheets) — 3P_plugmaster column =>
     * plugdetails column. Never typed: prepare() always takes them from plugdetails.
     */
    public const FAMLINE_TABLE = PlugDetailsTable::NAME;
    /**
     * The Lookup Type lists (OEM No, NGK OEM, Denso OEM): each column of this
     * table is its own list of values, in id order. The value picked is then
     * looked up in plugdetails' same column for its plugs (oemsSearch()).
     */
    public const OEMS_TABLE = 'OEMS';
    public const FAMLINE_FIELDS = [
        'oemman' => 'oem_man', 'mileage' => 'mileage', 'oemno' => 'oem_no', 'oemmanno' => 'oem_man_no',
        'SpannerSize' => 'SpannerSize', 'Diameter_mm' => 'Diameter_mm', 'ThreadLength_mm' => 'ThreadLength_mm',
        'threadsize' => 'threadsize', 'localref' => 'localref',
        // The same three under plugdetails' own names (doc/plugmaster design.xlsx).
        'oem_man' => 'oem_man', 'oem_no' => 'oem_no', 'oem_man_no' => 'oem_man_no',
    ];
    /**
     * The plugdetails columns Cross Ref No is picked from - the six plug headers
     * of doc/Famline_20261111_170942.csv, in its order - and the maker each
     * plug is shown under: BKR6EIX-11 in plug_ngk_IridiumIX is
     * "NGK-BKR6EIX-11". The two Iridium TT / Power columns say ngk but hold
     * Denso plugs (IXEH22TT, IK16L), so they show as DENSO-.
     */
    public const FAMLINE_PLUGS = [
        'plug_ngk_oem' => 'NGK', 'plug_denso_oem' => 'DENSO',
        'plug_ngk_IridiumIX' => 'NGK', 'plug_ngk_Rutheinum_HXIgnitable' => 'NGK',
        'Plug_ngk_Iridium tt' => 'DENSO', 'plug_ngk_Iridium_power' => 'DENSO',
    ];
    /** What the Cross-Reference Lookup calls each plug column. */
    private const FAMLINE_PLUG_LABELS = [
        'plug_ngk_oem' => 'NGK OEM', 'plug_denso_oem' => 'Denso OEM',
        'plug_ngk_IridiumIX' => 'Iridium IX', 'plug_ngk_Rutheinum_HXIgnitable' => 'Ruthenium HX',
        'Plug_ngk_Iridium tt' => 'Iridium TT', 'plug_ngk_Iridium_power' => 'Iridium Power',
    ];
    /** A plug in one of these is the OEM's own, as is one equal to OEM Man No. */
    private const FAMLINE_OEM_COLUMNS = ['oem_man_no', 'plug_ngk_oem', 'plug_denso_oem'];
    /** Stage 2's Step C searches these (doc/Spark writeup.docx). */
    private const FAMLINE_SEARCH_COLUMNS = ['oem_no', 'plug_ngk_oem', 'plug_denso_oem'];
    /** The most lines one lookup lists. */
    private const FAMLINE_MAX_LINES = 50;
    /**
     * A Lookup Type's list comes a page at a time (user, 2026-12-03: "20,000+
     * records ... return only relevant matches ... rather than loading all
     * records at once"): this many rows a page, browsed or typed, and the next
     * page is asked for as the list is scrolled (`offset`). 2,000 rows a
     * search came to 1.5-3.3 MB and up to 0.6 s on a 25,000-row OEMS table;
     * a page is ~80 KB.
     */
    private const FAMLINE_PAGE = 50;
    /** The furthest a list is paged: past it, typing narrows it. */
    private const FAMLINE_MAX_OFFSET = 20000;
    /** OEM Flag when the plug picked is the OEM's own (see isOemPlug()). */
    public const OEM_FLAG = '*';

    /**
     * The 5_plugdetails columns the old OEM No + AF Part No lookup read
     * (partDetails(), the /part endpoint). Stage 2 no longer uses it.
     */
    public const AUTO_FIELDS = [
        'probrand', 'plugtype', 'oemman', 'SpannerSize', 'Diameter_mm', 'ThreadLength_mm', 'threadsize',
        'localref', 'crossrefno', 'material', 'crossrefbrand', 'preference', 'mileage', 'price',
    ];

    /** A field left empty (Stage 2's typed plug details, Stage 3's notes) is saved as this. */
    public const NOT_APPLICABLE = 'n/a';
    public const NOTES_EMPTY = self::NOT_APPLICABLE;
    /**
     * Who added a record, and what: Personnel is the signed-in user who
     * created it, Note says it was added, Data Source where. Filled on create
     * and on any later save that finds them blank or n/a; never "n/a".
     */
    public const NOTE_ADDED = 'Plug added';
    public const DATASOURCE_DEFAULT = 'Plug Master';
    private const STAMP_FIELDS = ['personel', 'note', 'datasource'];

    /** Codes: stored upper-case with no spaces, as VINs and part numbers are everywhere else. */
    private const CODES = ['vin', 'vfam', 'oemno', 'oem_no', 'afpartno'];

    /** The plug master records themselves. */
    public const MAIN_TABLE = '3P_plugmaster';
    /** The plugs Stage 2 picks from (OEM No + AF Part No and their details). */
    public const DETAILS_TABLE = '5_plugdetails';
    /** The price history (Stage 2's Price) and the suppliers (Stage 2's Supplier lookup). */
    public const PRICE_TABLE = '3P_priceshistory';
    public const SUPPLIER_TABLE = '5v_supplier';

    /**
     * The 5_plugdetails columns: the plug details sheet's, plus `material`
     * and `preference`, which the main sheet lists as filled from this table.
     */
    public const DETAIL_COLUMNS = [
        'oemno', 'crossrefno', 'oemman', 'afpartno', 'crossrefbrand', 'mileage', 'plugtype', 'SpannerSize',
        'Diameter_mm', 'ThreadLength_mm', 'threadsize', 'localref', 'material', 'preference',
    ];

    /**
     * Edit (user, 2026-11-24: "you must be able to edit any input in edit"):
     * the automatic boxes that can be typed over there. What is typed is
     * kept until another plug is picked (prepare()'s $manual).
     */
    public const MANUAL_FIELDS = [
        'oemman', 'oemno', 'oemmanno', 'SpannerSize', 'Diameter_mm', 'ThreadLength_mm', 'threadsize', 'localref', 'mileage', 'oemflag',
        'crossrefbrand', 'afpartno', 'probrand', 'plugtype', 'price', 'stock', 'vfamlen',
    ];
    /** Their copies under plugdetails' own names. */
    private const MANUAL_COPIES = ['oemman' => 'oem_man', 'oemno' => 'oem_no', 'oemmanno' => 'oem_man_no'];
    /** A 3P_plugmaster text column's length (mainColumnSql()). */
    private const TEXT_MAX = 100;

    /**
     * Stage 1's fields and the 3V_supplementary columns they are mapped to
     * (matchFields()): a change to one on Edit is compared with the vehicle's
     * other records (syncPreview()).
     */
    public const SYNC_FIELDS = [
        'vin' => 'vin', 'vehiclemake' => 'make', 'model' => 'model', 'vfam' => 'vfam', 'vfamlen' => 'vfamlen',
        'vfamref' => 'vfamref', 'proqty' => 'engineCylinders', 'partgenfr' => 'genfr', 'partgento' => 'gento',
    ];
    /** Most records of each table the list offers. */
    public const SYNC_MAX = 200;

    private Medoo $db;
    /** famlineWhere() read as many rows as it may: there can be more. */
    private bool $famCut = false;
    /** plugdetails' columns on this server: famKey() => the name as the table spells it. */
    private ?array $famColMap = null;
    /** Why plugdetails could not be read this request ('' when it could): shown by the lookup. */
    private string $famError = '';
    private static bool $tablesEnsured = false;

    public function __construct()
    {
        $this->db = Database::connection();
        $this->ensureTables();
    }

    /**
     * Makes or aligns the four tables when they are missing or out of line.
     * Checked once and remembered (SchemaCache) until the column lists below
     * change or an hour has passed — not on every request, where the dozen
     * statements it takes came before every search and record (~70 ms here).
     */
    private function ensureTables(): void
    {
        if (self::$tablesEnsured) {
            return;
        }
        self::$tablesEnsured = true;
        PlugDetailsTable::ensure($this->db->pdo);
        $signature = md5((string) json_encode([self::COLUMNS, self::DETAIL_COLUMNS, self::RENAMED_COLUMNS, self::DROPPED_COLUMNS, self::AUTOPLUS_TABLE, self::AUTOPLUS_COLUMNS, 'famcopy-1', 'famcase-2', self::AUTOPLUS_FILLED, self::FAMLINE_TABLE, self::PRICE_TABLE]));
        if (AppState::fresh('table_check:plugmaster-tables', $signature, 3600)) {
            return;
        }
        $cols = [];
        foreach (self::COLUMNS as $c) {
            $cols[] = "`{$c}` " . self::mainColumnSql($c);
        }
        $pdo = $this->db->pdo;
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::MAIN_TABLE . '` (
                `id` INT AUTO_INCREMENT PRIMARY KEY, ' . implode(', ', $cols) . ',
                KEY `idx_vin` (`vin`), KEY `idx_vfam` (`vfam`), KEY `idx_oemno` (`oemno`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->alignMainTable($pdo);
            $detail = [];
            foreach (self::DETAIL_COLUMNS as $c) {
                $detail[] = "`{$c}` VARCHAR(100) NOT NULL DEFAULT ''";
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::DETAILS_TABLE . '` (
                `id` INT AUTO_INCREMENT PRIMARY KEY, ' . implode(', ', $detail) . ',
                KEY `idx_oemno` (`oemno`), KEY `idx_afpartno` (`afpartno`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            // Columns added after the table was first made (Diameter_mm and the rest).
            $have = $pdo->query('SHOW COLUMNS FROM `' . self::DETAILS_TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN);
            foreach (array_diff(self::DETAIL_COLUMNS, $have) as $c) {
                $pdo->exec("ALTER TABLE `" . self::DETAILS_TABLE . "` ADD COLUMN `{$c}` VARCHAR(100) NOT NULL DEFAULT ''");
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::PRICE_TABLE . "` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `probrand` VARCHAR(100) NOT NULL DEFAULT '',
                `afpartno` VARCHAR(100) NOT NULL DEFAULT '',
                `price` VARCHAR(50) NOT NULL DEFAULT '',
                `wholesaleprice` VARCHAR(50) NOT NULL DEFAULT '',
                `wholesalepercentage` VARCHAR(50) NOT NULL DEFAULT '',
                `effectivedate` DATE NULL DEFAULT NULL,
                `note` VARCHAR(255) NOT NULL DEFAULT '',
                `personnel` VARCHAR(100) NOT NULL DEFAULT '',
                `transactdate` DATE NULL DEFAULT NULL,
                KEY `idx_afpartno` (`afpartno`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Wholesale Price / Wholesale Percentage, added after the table was first made.
            $havePrice = $pdo->query('SHOW COLUMNS FROM `' . self::PRICE_TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN);
            foreach (['wholesaleprice' => 'price', 'wholesalepercentage' => 'wholesaleprice'] as $c => $after) {
                if (!in_array($c, $havePrice, true)) {
                    $pdo->exec('ALTER TABLE `' . self::PRICE_TABLE . "` ADD COLUMN `{$c}` VARCHAR(50) NOT NULL DEFAULT '' AFTER `{$after}`");
                    $havePrice[] = $c;
                }
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::SUPPLIER_TABLE . "` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `supplierid` VARCHAR(50) NOT NULL,
                `suppliername` VARCHAR(150) NOT NULL DEFAULT '',
                `contact` VARCHAR(100) NOT NULL DEFAULT '',
                `phone` VARCHAR(50) NOT NULL DEFAULT '',
                `location` VARCHAR(150) NOT NULL DEFAULT '',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_supplierid` (`supplierid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->ensureAutoplus($pdo);
            // The plugdetails-named copies (oem_man, oem_no, oem_man_no) and famref,
            // for records saved before those columns: the values the record
            // already holds under its own names. Only empty ones are filled.
            $pdo->exec('UPDATE `' . self::MAIN_TABLE . "` SET
                `oem_man` = IF(`oem_man` = '', `oemman`, `oem_man`),
                `oem_no` = IF(`oem_no` = '', `oemno`, `oem_no`),
                `oem_man_no` = IF(`oem_man_no` = '', `oemmanno`, `oem_man_no`),
                `famref` = IF(`famref` = '', `plugfamref`, `famref`)
                WHERE `oem_man` = '' OR `oem_no` = '' OR `oem_man_no` = '' OR `famref` = ''");
            // vfamlen, for records saved before the column.
            $pdo->exec('UPDATE `' . self::MAIN_TABLE . "` SET `vfamlen` = CHAR_LENGTH(TRIM(`vfam`)) WHERE `vfamlen` = '' AND TRIM(`vfam`) <> ''");
            if (method_exists($pdo, 'forgetTables')) {
                $pdo->forgetTables();
            }
            AppState::put('table_check:plugmaster-tables', $signature);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /**
     * The VIN Year Supplementary has for a vehicle (yearFrom()); '' when none.
     * $from: the Supplementary record it is on.
     */
    public function vinYearOf(string $vin, string $vfamref, string $vfam, int &$from = 0): string
    {
        $row = $this->withVehicleDetails([['vin' => $vin, 'vfamref' => $vfamref, 'vfam' => $vfam]])[0];
        $from = (int) ($row['vinyear_from'] ?? 0);
        return trim((string) ($row['vinyear'] ?? ''));
    }

    /** A VIN as it is compared: marks around it, hyphens, spaces and capitals aside. */
    private static function vinKey(string $vin): string
    {
        return VinDetail::searchCode(VinDetail::bareVin($vin));
    }

    /**
     * Supplementary records (by VFAM Ref, then id) as yearFrom() looks a year
     * up: each VIN's years with their VFAM Ref, and the years of each VFAM by
     * the model-year character (the 10th) of the VIN they are on - only years
     * that character stands for, so a year typed wrong reaches no other VIN.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{vin: array<string, list<array{0: string, 1: string, 2: int}>>, vfam: array<string, array<string, int>>} with each year's record
     */
    private static function yearIndex(array $rows): array
    {
        $out = ['vin' => [], 'vfam' => []];
        foreach ($rows as $row) {
            $year = trim((string) ($row['vinyear'] ?? ''));
            $vin = self::vinKey((string) ($row['vin'] ?? ''));
            if (!preg_match('/^(19|20)\d{2}$/', $year) || $vin === '') {
                continue;
            }
            $out['vin'][$vin][] = [strtoupper(trim((string) $row['vfamref'])), $year, (int) $row['id']];
            $vfam = VinDetail::searchCode((string) ($row['vfam'] ?? ''));
            if ($vfam !== '' && in_array((int) $year, self::codeYears($vin), true)) {
                $out['vfam'][$vfam . '|' . $vin[9]]['y' . $year] ??= (int) $row['id'];
            }
        }
        return $out;
    }

    /** @return list<int> the years a 17-character VIN's 10th character stands for; none for 0, U, Z ... */
    private static function codeYears(string $vin): array
    {
        $at = strlen($vin) === 17 ? strpos('ABCDEFGHJKLMNPRSTVWXY123456789', $vin[9]) : false;
        return $at === false ? [] : [1980 + $at, 2010 + $at];
    }

    /**
     * A vehicle's VIN Year: its VIN's at its VFAM Ref - whichever of the
     * records there has one (118 VINs are on file twice at one Ref, one of
     * them without) - else its VIN's at any Ref. A VIN with none takes its
     * VFAM's (user, 2026-11-25: "that vin or vfam"), where the VFAM has one
     * year for that VIN's model-year character. Another year's car of the same
     * VFAM is never taken.
     *
     * @param array{vin: array<string, list<array{0: string, 1: string, 2: int}>>, vfam: array<string, array<string, int>>} $index
     * @return array{0: string, 1: int} the year ('' when none) and the Supplementary record it is on
     */
    private static function yearFrom(array $index, string $vin, string $vfamref, string $vfam): array
    {
        $code = self::vinKey($vin);
        $own = $index['vin'][$code] ?? [];
        $ref = strtoupper(trim($vfamref));
        foreach ($own as [$r, $year, $id]) {
            if ($r === $ref) {
                return [$year, $id];
            }
        }
        if ($own !== []) {
            return [$own[0][1], $own[0][2]];
        }
        if (self::codeYears($code) === [] || !self::vinFits($vin, $vfam)) {
            return ['', 0];
        }
        $years = $index['vfam'][VinDetail::searchCode($vfam) . '|' . $code[9]] ?? [];
        return count($years) === 1 ? [substr((string) array_key_first($years), 1), reset($years)] : ['', 0];
    }

    /**
     * 3P_plugmaster laid out as doc/plugmaster table.xlsx's headers: renamed
     * columns take their new names (data kept), columns the workbook does
     * not have are dropped, missing ones added, and every column put in the
     * workbook's order. Each step runs only when something is out of line,
     * so a table already in shape costs one SHOW COLUMNS.
     */
    private function alignMainTable(\PDO $pdo): void
    {
        $t = '`' . self::MAIN_TABLE . '`';
        $def = static fn (string $c): string => self::mainColumnSql($c);
        $have = $pdo->query('SHOW COLUMNS FROM ' . $t)->fetchAll(\PDO::FETCH_COLUMN);
        foreach (self::RENAMED_COLUMNS as $old => $new) {
            if (in_array($old, $have, true) && !in_array($new, $have, true)) {
                $pdo->exec("ALTER TABLE {$t} CHANGE `{$old}` `{$new}` " . $def($new));
                $have[array_search($old, $have, true)] = $new;
            }
        }
        foreach (self::DROPPED_COLUMNS as $c) {
            if (in_array($c, $have, true)) {
                $pdo->exec("ALTER TABLE {$t} DROP COLUMN `{$c}`");
                $have = array_values(array_diff($have, [$c]));
            }
        }
        foreach (array_diff(self::COLUMNS, $have) as $c) {
            $pdo->exec("ALTER TABLE {$t} ADD COLUMN `{$c}` " . $def($c));
            $have[] = $c;
        }
        $want = array_merge(['id'], self::COLUMNS);
        $order = array_values(array_intersect($have, $want));
        if ($order !== $want) {
            $parts = [];
            $after = 'id';
            foreach (self::COLUMNS as $c) {
                $parts[] = "MODIFY `{$c}` " . $def($c) . " AFTER `{$after}`";
                $after = $c;
            }
            $pdo->exec("ALTER TABLE {$t} " . implode(', ', $parts));
        }
    }

    /**
     * A 3P_plugmaster column's type. plugfamref defaults to 101, so records
     * already on file take it when the column is added.
     */
    private static function mainColumnSql(string $c): string
    {
        if (in_array($c, ['comment', 'note'], true)) {
            return 'TEXT NULL';
        }
        if ($c === 'plugfamref') {
            return "VARCHAR(16) NOT NULL DEFAULT '" . self::PLUGFAMREF_DEFAULT . "'";
        }
        return "VARCHAR(100) NOT NULL DEFAULT ''";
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

    // ---------------------------------------------------------------- Stage 1

    /**
     * The 3V_supplementary records a VIN matches, as Stage 1 values: the
     * records of that exact VIN, otherwise every record whose VFAM the VIN
     * starts with (longest VFAM first). Records that would fill Stage 1 the
     * same way are listed once, so more than one row means a real choice.
     *
     * @return array<int, array<string, string|int>>
     */
    public function vinMatches(string $vin, bool $forCreate = false): array
    {
        // A whole VIN (a mark in front aside), or several: exactly those VINs'
        // own records, never the vehicles sharing their first characters
        // (VinDetail::vinInput(), user 2026-11-17).
        $in = VinDetail::vinInput($vin);
        if ($in['exact']) {
            if ($in['ids'] === []) {
                return [];
            }
            try {
                [$match, $args] = VinDetail::exactVinsSql('vin', $in['ids']);
                $stmt = $this->db->pdo->prepare(
                    "SELECT * FROM `3v_supplementary` WHERE {$match} ORDER BY (`vfamref` + 0), `id` LIMIT 100"
                );
                $stmt->execute($args);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
                return [];
            }
            // Create, one whole VIN that 3V_supplementary does not have - a new
            // vehicle of a family on file (user, 2026-11-19: JN1FBAK12A0522133,
            // plugdetails' Nissan MICRA, where 3V_supplementary has VFAM
            // JN1FBAK12A0 through JN1FBAK12A0010338): the records of the longest
            // VFAM the VIN starts with, to choose the vehicle details from. The
            // form keeps the VIN typed ("Keep the VIN I pasted"). A VIN with
            // records of its own still gets only those, and only Create asks.
            if ($rows === [] && $forCreate && count($in['ids']) === 1 && $in['others'] === []) {
                return $this->matchFields($this->familyOfVin($in['ids'][0]), null, true);
            }
            // One VIN typed (not Create): filled in as typed, as before.
            return $this->matchFields($rows, count($in['ids']) === 1 && $in['others'] === [] && !$forCreate ? VinDetail::searchCode(trim($vin)) : null);
        }
        $vin = VinDetail::searchCode($vin);   // hyphens, spaces and capitals aside
        if ($vin === '') {
            return [];
        }
        // Create: a whole VIN on file lists that vehicle's own records only,
        // every VFAM Ref of it - KMHCT41DBGU234567 on refs 11 and 12 is two
        // rows, not the six vehicles of KMHCT41D (user, 2026-11-12). Any
        // other value (a VIN not on file, a VFAM) by its first 8 characters,
        // each match keeping its own VIN.
        if ($forCreate) {
            if (VinDetail::isVehicleId($vin)) {
                $own = $this->vinRecords($vin);
                if ($own !== []) {
                    return $this->matchFields($own, null);
                }
            }
            return $this->matchFields((new VinDetail())->searchForCreate($vin), null, true);
        }
        try {
            [$match, $args] = VinDetail::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare(
                "SELECT * FROM `3v_supplementary` WHERE {$match} ORDER BY `id` DESC LIMIT 100"
            );
            $stmt->execute($args);
            // The VIN's own records only. Another VIN of the same VFAM is
            // another vehicle: a VIN not in 3v_supplementary matches nothing,
            // and Stage 1 is typed in.
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
        return $this->matchFields($rows, $vin);
    }

    /**
     * The 3v_supplementary records of the longest VFAM a VIN starts with: the
     * family a VIN not on file belongs to (vinMatches(), Create). A VFAM is the
     * start of its VINs, its 9th character - the check digit - masked as `*`
     * or `#` in some (KMHCT41D*GU); VinDetail::longestVfamOf() finds it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function familyOfVin(string $vin): array
    {
        try {
            $vfam = VinDetail::longestVfamOf($this->db->pdo, '3v_supplementary', 'vfam', self::code(VinDetail::bareVin($vin)));
            if (trim($vfam) === '') {
                return [];
            }
            // Newest first, as matchFields() takes Create's choices.
            $rows = $this->db->pdo->prepare(
                'SELECT * FROM `3v_supplementary` WHERE `vfam` = ? ORDER BY `id` DESC LIMIT 100'
            );
            $rows->execute([$vfam]);
            return $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * A VIN's own 3v_supplementary records, by VFAM Ref (11, then 12 ...).
     *
     * @return array<int, array<string, mixed>>
     */
    private function vinRecords(string $vin): array
    {
        try {
            [$match, $args] = VinDetail::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare(
                "SELECT * FROM `3v_supplementary` WHERE {$match} ORDER BY (`vfamref` + 0), `id` LIMIT 100"
            );
            $stmt->execute($args);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * 3v_supplementary rows as Stage 1 values, each different set once.
     * $oneVehicleOnce (Create's chooser): a vehicle on file twice with only
     * its VFAM Ref different (a copied record) is listed once, as its first
     * record, the one with the lowest id. Rows come newest first.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function matchFields(array $rows, ?string $vin, bool $oneVehicleOnce = false): array
    {
        $out = [];
        foreach ($oneVehicleOnce ? array_reverse($rows) : $rows as $row) {
            $fields = [
                'vin'         => $vin ?? self::code((string) ($row['vin'] ?? '')),
                'vehiclemake' => trim((string) ($row['make'] ?? '')),
                'model'       => trim((string) ($row['model'] ?? '')),
                'vfam'        => self::code((string) ($row['vfam'] ?? '')),
                'vfamlen'     => trim((string) ($row['vfamlen'] ?? '')),
                'vfamref'     => trim((string) ($row['vfamref'] ?? '')),
                'proqty'      => trim((string) ($row['engineCylinders'] ?? '')),
                'partgenfr'   => trim((string) ($row['genfr'] ?? '')),
                'partgento'   => trim((string) ($row['gento'] ?? '')),
            ];
            $keyFields = $fields;
            if ($oneVehicleOnce) {
                unset($keyFields['vfamref']);
            }
            $key = strtolower(implode("\x1f", $keyFields));
            if (!isset($out[$key])) {
                // Shown in the pop-ups beside the Stage 1 values, never filled in.
                $out[$key] = ['source_id' => (int) $row['id']] + $fields + self::vehicleDetails($row);
            }
        }
        return $oneVehicleOnce ? array_reverse(array_values($out)) : array_values($out);
    }

    /**
     * What a 3V_supplementary row says of the vehicle that Plug Master does
     * not keep: Module, Module Sub, Engine and Year - for the pop-ups that
     * list a VIN's records (user, 2026-11-13), as Supplementary's own record
     * picker shows them.
     *
     * @param array<string, mixed> $row
     * @return array{module: string, modulesub: string, engine: string, vinyear: string}
     */
    private static function vehicleDetails(array $row): array
    {
        return [
            'module'    => trim((string) ($row['module'] ?? '')),
            'modulesub' => trim((string) ($row['modulesub'] ?? '')),
            'engine'    => trim((string) ($row['engine'] ?? '')),
            'vinyear'   => trim((string) ($row['vinyear'] ?? '')),
        ];
    }

    /**
     * Plug master records with their vehicle's Module, Module Sub and Engine
     * (vehicleDetails()) from its 3V_supplementary record: the same VIN
     * (marks aside) at the same VFAM Ref, else that VIN's first record - and
     * its VIN Year (yearFrom()). Only read for showing; nothing is saved. A
     * record keeps any it has already - the VIN Year it saved too, until it
     * takes a new one (suppSet()).
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public function withVehicleDetails(array $records): array
    {
        $vins = [];
        foreach ($records as $r) {
            $vins[self::vinKey((string) ($r['vin'] ?? ''))] = true;
        }
        unset($vins['']);
        if ($vins === []) {
            return $records;
        }
        $byVin = [];
        $none = static fn (array $r): bool => trim((string) ($r['vinyear'] ?? '')) === '';
        try {
            $read = function (array $codes, string $col): array {
                $rows = [];
                foreach (array_chunk(array_map('strval', array_keys($codes)), 40) as $chunk) {
                    $where = [];
                    $args = [];
                    foreach ($chunk as $c) {
                        [$where[], $a] = VinDetail::codeMatch($col, $c);
                        array_push($args, ...$a);
                    }
                    $stmt = $this->db->pdo->prepare(
                        'SELECT `id`, `vin`, `vfam`, `vfamref`, `module`, `modulesub`, `engine`, `vinyear` FROM `3V_supplementary` WHERE ('
                        . implode(' OR ', $where) . ')' . ($col === 'vfam' ? " AND TRIM(`vinyear`) <> ''" : '') . ' ORDER BY (`vfamref` + 0), `id`'
                    );
                    $stmt->execute($args);
                    array_push($rows, ...$stmt->fetchAll(\PDO::FETCH_ASSOC));
                }
                return $rows;
            };
            $found = $read($vins, 'vin');
            foreach ($found as $row) {
                $byVin[self::vinKey((string) $row['vin'])][] = $row;
            }
            $index = self::yearIndex($found);
            // The VFAMs of the VINs still without a year.
            $vfams = [];
            foreach ($records as $r) {
                $code = self::vinKey((string) ($r['vin'] ?? ''));
                $vfam = VinDetail::searchCode((string) ($r['vfam'] ?? ''));
                if ($none($r) && $vfam !== '' && !isset($index['vin'][$code]) && self::codeYears($code) !== []) {
                    $vfams[$vfam] = true;
                }
            }
            if ($vfams !== []) {
                $index['vfam'] = self::yearIndex($read($vfams, 'vfam'))['vfam'];
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return $records;
        }
        foreach ($records as $i => $r) {
            [$year, $from] = $none($r) ? self::yearFrom($index, (string) ($r['vin'] ?? ''), (string) ($r['vfamref'] ?? ''), (string) ($r['vfam'] ?? '')) : ['', 0];
            if ($year !== '') {
                // Not the record's own yet: Edit asks before it is saved (suppChanges()).
                $records[$i]['vinyear'] = $year;
                $records[$i]['vinyear_from'] = $from;
            }
            $rows = $byVin[self::vinKey((string) ($r['vin'] ?? ''))] ?? [];
            if ($rows === []) {
                continue;
            }
            $ref = strtoupper(trim((string) ($r['vfamref'] ?? '')));
            $hit = $rows[0];
            foreach ($rows as $row) {
                if (strtoupper(trim((string) $row['vfamref'])) === $ref) {
                    $hit = $row;
                    break;
                }
            }
            foreach (self::vehicleDetails($hit) as $k => $v) {
                if (trim((string) ($records[$i][$k] ?? '')) === '') {
                    // Not a year yearFrom() did not take (not four digits).
                    $records[$i][$k] = $k === 'vinyear' ? '' : $v;
                }
            }
        }
        return $records;
    }

    // ---------------------------------------------------------------- Stage 2

    /**
     * OEM numbers in 5_plugdetails containing what was typed (capitals and
     * spaces ignored), those starting with it first.
     *
     * @return array<int, string>
     */
    public function oemSearch(string $q, int $limit = 50): array
    {
        $q = self::code($q);
        $limit = max(1, min(200, $limit));
        try {
            $col = self::codeSql('oemno');
            $stmt = $this->db->pdo->prepare(
                "SELECT {$col} AS o FROM `" . self::DETAILS_TABLE . "` WHERE `oemno` <> '' AND {$col} LIKE ?
                 GROUP BY o ORDER BY (o = ?) DESC, (o LIKE ?) DESC, o LIMIT {$limit}"
            );
            $stmt->execute(['%' . $q . '%', $q, $q . '%']);
            return $stmt->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * The AF part numbers listed for an OEM No, each with the cross reference
     * it came from as its hint.
     *
     * @return array<int, array{value: string, hint: string}>
     */
    public function partsForOem(string $oemno): array
    {
        $oemno = self::code($oemno);
        if ($oemno === '') {
            return [];
        }
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `afpartno`, `crossrefno`, `crossrefbrand` FROM `' . self::DETAILS_TABLE . '`
                 WHERE ' . self::codeSql('oemno') . " = ? AND `afpartno` <> '' ORDER BY `id`"
            );
            $stmt->execute([$oemno]);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $af = self::code((string) $r['afpartno']);
                $cross = trim((string) $r['crossrefno']);
                $key = $af . '|' . self::code($cross);
                if (isset($out[$key])) {
                    continue;
                }
                $out[$key] = [
                    'value' => $af,
                    'crossrefno' => $cross,
                    'hint' => trim($r['crossrefbrand'] . ' ' . $cross),
                ];
            }
            return array_values($out);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Stage 2's Steps A and B (doc/Spark writeup.docx): every plugdetails row of
     * this VIN, otherwise every row of its VFAM. The VFAM is Stage 1's; without
     * one, the longest VFAM the VIN starts with. `step` says which matched.
     *
     * Only a row with an OEM number and plugs can be picked. A VIN plugdetails has
     * with none like that is not "not found", so Step B does not apply: nothing
     * comes back, and the form offers Apply.
     *
     * @return array{step: string, rows: list<array<string, mixed>>}
     */
    public function famlineRows(string $vin, string $vfam = ''): array
    {
        // Hyphens, spaces, capitals and a mark in front aside (*JTDBR32E942032819
        // is JTDBR32E942032819, user 2026-11-17).
        $vin = VinDetail::searchCode(VinDetail::bareVin($vin));
        $vfam = VinDetail::searchCode($vfam);
        try {
            $vinCol = $this->famCol('vin');
            $vfamCol = $this->famCol('vfam');
            // Each step through the column's index (famMatch()): ~1 ms each,
            // where comparing every row's searchCodeSql() walked plugdetails'
            // 23,000 rows - four times for a VIN plugdetails does not have.
            if ($vin !== '') {
                [$where, $params] = $this->famMatch($vinCol, [$vin]);
                $rows = $this->famlineWhere($where, $params);
                if ($rows !== []) {
                    return ['step' => 'vin', 'rows' => $rows];
                }
                $known = $this->db->pdo->prepare('SELECT 1 FROM `' . self::FAMLINE_TABLE . '` WHERE ' . $where . ' LIMIT 1');
                $known->execute($params);
                if ($known->fetchColumn() !== false) {
                    return ['step' => '', 'rows' => []];
                }
            }
            if ($vfam === '' && $vin !== '') {
                // The longest VFAM the VIN starts with: every start of the
                // VIN (J, JT, JTD ... the whole VIN) is a VFAM it may hold.
                $starts = [];
                for ($i = 1, $n = mb_strlen($vin); $i <= $n; $i++) {
                    $starts[] = mb_substr($vin, 0, $i);
                }
                [$where, $params] = $this->famMatch($vfamCol, $starts);
                $stmt = $this->db->pdo->prepare(
                    'SELECT `' . $vfamCol . '` FROM `' . self::FAMLINE_TABLE . "` WHERE TRIM(`{$vfamCol}`) <> '' AND {$where}
                     ORDER BY CHAR_LENGTH(TRIM(`{$vfamCol}`)) DESC LIMIT 1"
                );
                $stmt->execute($params);
                $vfam = VinDetail::searchCode((string) $stmt->fetchColumn());
            }
            if ($vfam !== '') {
                [$where, $params] = $this->famMatch($vfamCol, [$vfam]);
                $rows = $this->famlineWhere($where, $params);
                if ($rows !== []) {
                    return ['step' => 'vfam', 'rows' => $rows];
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->famError = self::famProblem($e);
        }
        return ['step' => '', 'rows' => []];
    }

    /**
     * A plugdetails column equal to any of $codes (VinDetail::searchCode() forms),
     * in a form its index serves, as `searchCodeSql(col) IN (codes)` would
     * find - that walks every row. Each code goes in bare and with one hyphen
     * or space at each place, the ends included (JTDBR32E, J-TDBR32E, JT DBR32E
     * ... JTDBR32E-); capitals and
     * trailing spaces are the collation's business. The few values spelled
     * otherwise (two or more hyphens or spaces, a space in front, small
     * letters under a collation that minds them) come from famOddSpellings(),
     * so the answer is the same. The code is not stripped of a VIN mark
     * (*KMHDU46D68U489026): plugdetails is matched as typed, as before.
     *
     * @param list<string> $codes
     * @return array{0: string, 1: list<string>} the condition and its parameters
     */
    private function famMatch(string $col, array $codes): array
    {
        $forms = [];
        $odd = $this->famOddSpellings($col);
        foreach ($codes as $code) {
            if ($code === '') {
                continue;
            }
            $forms[$code] = true;
            // Every place, the two ends too: plugdetails has VFAMs like VTGE24-.
            for ($i = 0, $n = min(mb_strlen($code), 32); $i <= $n; $i++) {
                foreach (['-', ' '] as $gap) {
                    $forms[mb_substr($code, 0, $i) . $gap . mb_substr($code, $i)] = true;
                }
            }
            foreach ($odd === null ? [] : ($odd[$code] ?? []) as $stored) {
                $forms[$stored] = true;
            }
        }
        if ($odd === null) {
            // Too many odd spellings to list: compare every row, as before.
            $codes = array_values(array_filter($codes, static fn (string $c): bool => $c !== ''));
            return $codes === []
                ? ['0 = 1', []]
                : [VinDetail::searchCodeSql($col) . ' IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')', $codes];
        }
        if ($forms === []) {
            return ['0 = 1', []];
        }
        return ['`' . $col . '` IN (' . implode(', ', array_fill(0, count($forms), '?')) . ')', array_map('strval', array_keys($forms))];
    }

    /**
     * plugdetails' values in column $col that famMatch()'s forms do not reach,
     * by their searchCode(): two or more hyphens / spaces inside, a space at
     * either end, or small letters. plugdetails' VIN and VFAM hold a dozen (none
     * of the first kinds here). Read once in five minutes (SchemaCache) -
     * spellings, not records; a value typed in that oddly since is found when
     * it expires. Null when there are too many to list (famMatch() then
     * compares every row).
     *
     * @return array<string, list<string>>|null
     */
    private function famOddSpellings(string $col): ?array
    {
        $key = 'plugdetails-odd-' . strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $col));
        $map = SchemaCache::remember($key, function () use ($col): array {
            $gaps = "(CHAR_LENGTH(TRIM(`{$col}`)) - CHAR_LENGTH(REPLACE(REPLACE(TRIM(`{$col}`), '-', ''), ' ', '')))";
            $stmt = $this->db->pdo->query(
                'SELECT DISTINCT `' . $col . '` FROM `' . self::FAMLINE_TABLE . "` WHERE TRIM(`{$col}`) <> '' AND ({$gaps} >= 2
                 OR `{$col}` LIKE ' %' OR `{$col}` LIKE '% ' OR BINARY `{$col}` <> BINARY UPPER(`{$col}`)) LIMIT 2001"
            );
            $values = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            if (count($values) > 2000) {
                return ['many' => true];
            }
            $out = [];
            foreach ($values as $v) {
                // The code plugdetails' own comparison gave it (searchCodeSql()).
                $code = strtoupper(str_replace([' ', '-'], '', trim((string) $v, ' ')));
                $out[$code][] = (string) $v;
            }
            return ['many' => false, 'codes' => $out];
        });
        if (!is_array($map) || !empty($map['many'])) {
            return null;
        }
        return is_array($map['codes'] ?? null) ? $map['codes'] : [];
    }

    /** A column name with capitals, spaces and underscores aside: "Plug_NGK OEM" is plug_ngk_oem. */
    private static function famKey(string $col): string
    {
        return strtolower((string) preg_replace('/[\s_]+/', '', $col));
    }

    /**
     * plugdetails' columns as this server's table spells them, read once per
     * request. A table typed in by hand or imported from a sheet online can
     * name a column `OEM_NO` or `Plug NGK OEM`; MySQL takes either in SQL, but
     * PHP reads a row by the exact name, so every name goes through here.
     *
     * @return array<string, string>
     */
    private function famColumns(): array
    {
        if ($this->famColMap === null) {
            $this->famColMap = [];
            foreach ($this->db->pdo->query('SHOW COLUMNS FROM `' . self::FAMLINE_TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN) as $c) {
                $this->famColMap[self::famKey((string) $c)] ??= (string) $c;
            }
        }
        return $this->famColMap;
    }

    /** A plugdetails column's name on this server; the name as given when it has none like it. */
    private function famCol(string $col): string
    {
        return $this->famColumns()[self::famKey($col)] ?? $col;
    }

    /**
     * A plugdetails row with every column this code reads under the name it reads
     * it by, when the table spells it otherwise (see famColumns()).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function canonFamRow(array $row): array
    {
        static $names = null;
        $names ??= array_values(array_unique(array_merge(
            ['id', 'vin', 'vfam', 'make', 'model', 'vinyear', 'order', 'module', 'capacity'],
            array_keys(self::FAMLINE_PLUGS),
            array_values(self::FAMLINE_FIELDS)
        )));
        $byKey = [];
        foreach (array_keys($row) as $k) {
            $byKey[self::famKey((string) $k)] ??= $k;
        }
        foreach ($names as $n) {
            if (!array_key_exists($n, $row) && isset($byKey[self::famKey($n)])) {
                $row[$n] = $row[$byKey[self::famKey($n)]];
            }
        }
        foreach ($row as $k => $v) {
            if (is_string($v) && $v !== '') {
                $row[$k] = self::cleanFamValue($v);
            }
        }
        return $row;
    }

    /**
     * A plugdetails value as it should read (user, 2026-11-18: "CYFS12Y3<br><br>"):
     * no HTML tag, &nbsp; or line break inside it. Only a '<' starting a tag
     * (a letter or '/' after it) goes, so a value such as "<5" stays.
     */
    public static function cleanFamValue(string $v): string
    {
        if (strpbrk($v, "<&\r\n\t") === false) {
            return $v;
        }
        $v = (string) preg_replace('~</?[a-z][^>]*>~i', ' ', $v);
        $v = str_ireplace(['&nbsp;', '&#160;'], ' ', $v);
        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    /** What the lookup says when plugdetails cannot be read: the database's own words, one line. */
    private static function famProblem(\Throwable $e): string
    {
        $msg = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        return 'plugdetails could not be read: ' . substr($msg, 0, 200);
    }

    /**
     * plugdetails rows that offer a plug, each different line once. $needOem:
     * only those with an OEM number too. Step C goes without it, since it can
     * find a row by the plug columns alone.
     *
     * @param list<string> $params
     * @return list<array<string, mixed>>
     */
    private function famlineWhere(string $where, array $params, bool $needOem = true, int $max = self::FAMLINE_MAX_LINES, string $order = '`id`', bool $everyRow = false, int $offset = 0): array
    {
        if ($order === '`id`') {
            $order = '`' . $this->famCol('id') . '`';
        }
        // The ids first, in order, then those rows: sorting thousands of whole
        // rows to keep a few hundred took most of a search's time.
        // $offset (every row, a Lookup Type's page): the rows before it are skipped.
        $idCol = $this->famCol('id');
        $skip = $everyRow && $offset > 0 ? $offset . ', ' : '';
        $stmt = $this->db->pdo->prepare('SELECT `' . $idCol . '` FROM `' . self::FAMLINE_TABLE . "` WHERE {$where} ORDER BY {$order} LIMIT " . $skip . max($everyRow ? $max : 500, $max));
        $stmt->execute($params);
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->famCut = !$everyRow && count($ids) >= max(500, $max);
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::FAMLINE_TABLE . '` WHERE `' . $idCol . '` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $byId = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byId[(int) $row[$idCol]] = $row;
        }
        $out = [];
        foreach ($ids as $id) {
            $row = $byId[(int) $id] ?? null;
            if ($row === null) {
                continue;
            }
            $row = self::canonFamRow($row);
            $options = self::famlineOptions($row);
            if ($options === [] || ($needOem && trim((string) ($row['oem_no'] ?? '')) === '')) {
                continue;
            }
            // $everyRow: rows that read the same are each listed (the lookup
            // by one column shows every plugdetails row, duplicates and all).
            $key = $everyRow ? 'id' . $row['id'] : json_encode([self::famlineFields($row, ''), array_column($options, 'value')]);
            $out[$key] ??= $row;
        }
        return array_slice(array_values($out), 0, $max);
    }

    /**
     * Stage 2's Step C, the live lookup: what is typed so far, found in the
     * columns the spec names with spaces and hyphens aside. Only rows with a
     * plug are read, so ones with nothing to pick do not use up the rows read.
     * Columns this server's plugdetails lacks are skipped. $by: one of those
     * columns, to search that one alone: then nothing typed lists what the
     * column holds, in its order, so it can be browsed before typing, and what
     * is typed narrows that same list. With no $by something must be typed.
     * `more`: the list stops short and there is more to narrow down to.
     * With $by the list comes a page at a time (FAMLINE_PAGE): $offset rows
     * on, and `next` is the offset of the page after it while there is `more`.
     *
     * @return array<string, mixed> as famlineFor(), with `more`
     */
    public function famlineSearch(string $oem, string $by = '', bool $fromOems = false, int $offset = 0, bool $distinct = false): array
    {
        $code = VinDetail::searchCode($oem);
        $none = ['match' => false, 'step' => 'oem', 'lines' => [], 'more' => false];
        $one = in_array($by, self::FAMLINE_SEARCH_COLUMNS, true);
        if ($code === '' && !$one) {
            return $none;
        }
        $max = $one ? self::FAMLINE_PAGE : self::FAMLINE_MAX_LINES;
        $offset = $one ? max(0, min(self::FAMLINE_MAX_OFFSET, $offset)) : 0;
        // The maker typed before a plug (NGK-BKR6E-11): the columns hold the plug.
        $plugCode = preg_match('/^(?:NGK|DENSO|DEN)(.{2,})$/', $code, $mk) === 1 ? $mk[1] : $code;
        // Not in plugdetails by VIN, VFAM or OEM No ($fromOems): a Lookup Type chosen
        // lists the OEMS table's column, when the server has it. Otherwise plugdetails.
        // A value typed that the OEMS table does not have is then looked for in
        // plugdetails (user, 2026-12-10): each different row once, one page.
        $once = false;
        if ($one && $fromOems) {
            $oems = $this->oemsSearch($code, $by, $max, $offset, $distinct);
            if ($oems !== null && ($oems['match'] || $code === '' || $offset > 0)) {
                return $oems;
            }
            $once = $oems !== null;
        }
        try {
            // Each column under the name this server's plugdetails spells it
            // (capitals, spaces and underscores aside: see famCol()).
            $real = function (array $names): array {
                $out = [];
                foreach ($names as $n) {
                    if (isset($this->famColumns()[self::famKey($n)])) {
                        $out[] = $this->famCol($n);
                    }
                }
                return array_values(array_unique($out));
            };
            // 'any' (Edit all's plug search): every plug column, not only the OEM ones.
            $wanted = $one ? [$by] : ($by === 'any'
                ? array_merge(self::FAMLINE_SEARCH_COLUMNS, array_keys(self::FAMLINE_PLUGS)) : self::FAMLINE_SEARCH_COLUMNS);
            $columns = $real($wanted);
            $plugs = $real(array_keys(self::FAMLINE_PLUGS));
            if ($columns === [] || $plugs === []) {
                $this->famError = 'plugdetails has no ' . ($columns === [] ? implode(' / ', $wanted) : 'plug') . ' column.';
                return $none + ['error' => $this->famError];
            }
            $byCol = $one ? $columns[0] : '';
            // The column chosen as stored (`col` <> '', ORDER BY `col`), so its
            // index (idx_famline_oem_no / _ngk / _denso) gives the order and a
            // page is read without sorting the whole table. An all-space
            // value is '' to the comparison as well.
            $filled = static fn (string $c): string => 'TRIM(`' . $c . "`) <> ''";
            $where = '(' . implode(' OR ', array_map($filled, $plugs)) . ')' . ($one ? ' AND `' . $byCol . "` <> ''" : '');
            $params = [];
            $order = $one ? '`' . $byCol . '`, `' . $this->famCol('id') . '`' : '`' . $this->famCol('id') . '`';
            if ($code !== '') {
                // The closest first, before the list is cut (rankMatches() on the page).
                $codes = array_map(fn (string $c): string => self::famKey($c) === 'oemno' ? $code : $plugCode, $columns);
                [$find, $rank, $findParams, $rankParams] = self::rankSql($columns, $codes);
                $where = "({$find}) AND {$where}";
                $params = array_merge($findParams, $rankParams);
                $order = $rank . ', ' . $order;
            }
            $rows = $this->famlineWhere($where, $params, false, $max + 1, $order, $one && !$once, $offset);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return $none + ['error' => self::famProblem($e)];
        }
        $shown = array_slice($rows, 0, $max);
        $more = count($rows) > count($shown) || $this->famCut;
        return [
            'match' => $rows !== [],
            'step'  => 'oem',
            'lines' => array_map([self::class, 'famlineLine'], $shown),
            'more'  => $more,
        ] + ($one ? ['offset' => $offset, 'next' => $more && !$once && $offset + $max <= self::FAMLINE_MAX_OFFSET ? $offset + $max : null] : []);
    }

    /**
     * Stage 2's one box on Create for a VIN plugdetails does not have (user,
     * 2026-12-10): an OEM No pasted or typed. `lines`: plugdetails' rows of
     * exactly that OEM No (capitals, spaces and hyphens aside), each different
     * set of details once - 198 of the 1,460 numbers have more than one, and
     * the form asks which. `matches`: the OEM numbers holding what is typed,
     * each once, the closest first; with nothing typed, the first ones.
     * `oems`: the OEMS table has the number, whether or not plugdetails does.
     *
     * @return array<string, mixed>
     */
    public function oemLookup(string $oem): array
    {
        $code = VinDetail::searchCode(mb_substr($oem, 0, self::TEXT_MAX));
        $out = ['lines' => [], 'matches' => [], 'more' => false, 'oems' => false];
        try {
            $col = $this->famCol('oem_no');
            $plugs = [];
            foreach (array_keys(self::FAMLINE_PLUGS) as $c) {
                if (isset($this->famColumns()[self::famKey($c)])) {
                    $plugs[] = 'TRIM(`' . $this->famCol($c) . "`) <> ''";
                }
            }
            if ($plugs === [] || !isset($this->famColumns()['oemno'])) {
                return $out + ['error' => 'plugdetails has no OEM No or plug column.'];
            }
            if ($code !== '') {
                [$where, $params] = $this->famMatch($col, [$code]);
                $out['lines'] = array_map([self::class, 'famlineLine'], $this->famlineWhere($where, $params, true, 2000));
            }
            $where = "`{$col}` <> '' AND (" . implode(' OR ', $plugs) . ')';
            $order = "`{$col}`";
            $params = [];
            if ($code !== '') {
                [$find, $rank, $findParams, $rankParams] = self::rankSql([$col], [$code]);
                $where = "({$find}) AND {$where}";
                $order = "MIN({$rank}), {$order}";
                $params = array_merge($findParams, $rankParams);
            }
            $stmt = $this->db->pdo->prepare("SELECT `{$col}` FROM `" . self::FAMLINE_TABLE . "` WHERE {$where} GROUP BY `{$col}` ORDER BY {$order} LIMIT " . (self::FAMLINE_PAGE + 1));
            $stmt->execute($params);
            $found = array_values(array_unique(array_filter(array_map(
                static fn ($v): string => trim(self::cleanFamValue((string) $v)),
                $stmt->fetchAll(\PDO::FETCH_COLUMN)
            ), static fn (string $v): bool => $v !== '')));
            $out['more'] = count($found) > self::FAMLINE_PAGE;
            $out['matches'] = array_slice($found, 0, self::FAMLINE_PAGE);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return $out + ['error' => self::famProblem($e)];
        }
        if ($code !== '' && $out['lines'] === []) {
            try {
                [$where, $params] = [VinDetail::searchCodeSql('oem_no') . ' = ?', [$code]];
                $stmt = $this->db->pdo->prepare('SELECT 1 FROM `' . self::OEMS_TABLE . "` WHERE {$where} LIMIT 1");
                $stmt->execute($params);
                $out['oems'] = $stmt->fetchColumn() !== false;
            } catch (\Throwable $e) {
                $out['oems'] = false;   // no OEMS table here
            }
        }
        return $out;
    }

    /**
     * A search of several columns, the closest first: what is typed, then what
     * starts with it, then what holds it - the rules of the page's
     * rankMatches(). Capitals, spaces and hyphens are set aside.
     *
     * @param list<string> $columns
     * @param list<string> $codes what is typed, per column (VinDetail::searchCode())
     * @return array{0: string, 1: string, 2: list<string>, 3: list<string>} the condition, its rank, the parameters of each
     */
    private static function rankSql(array $columns, array $codes): array
    {
        $find = [];
        $exact = [];
        $starts = [];
        $contains = [];
        $starting = [];
        foreach ($columns as $i => $c) {
            // searchCodeSql() without its TRIM: every space goes anyway.
            $expr = "REPLACE(REPLACE(UPPER(`{$c}`), ' ', ''), '-', '')";
            $like = addcslashes($codes[$i], '%_\\');
            $find[] = $expr . ' LIKE ?';
            $contains[] = '%' . $like . '%';
            $exact[] = $expr . ' = ?';
            $starts[] = $expr . ' LIKE ?';
            $starting[] = $like . '%';
        }
        return [
            implode(' OR ', $find),
            'CASE WHEN ' . implode(' OR ', $exact) . ' THEN 0 WHEN ' . implode(' OR ', $starts) . ' THEN 1 ELSE 2 END',
            $contains,
            array_merge(array_values($codes), $starting),
        ];
    }

    /**
     * The Lookup Type list from the OEMS table: column $by's values, every row
     * that has one (a value on two rows is listed twice), in id order, those
     * matching what is typed (capitals, spaces and hyphens aside). Each comes
     * as a plugdetails line: the first plugdetails row holding the same value in the
     * same column, with its plugs, or, when plugdetails has none, a line with no
     * plugs (`infam` false), which the form keeps as typed. Null when the
     * server has no OEMS table: the lookup then lists plugdetails itself.
     *
     * @return array<string, mixed>|null as famlineSearch()
     */
    private function oemsSearch(string $code, string $by, int $max, int $offset = 0, bool $distinct = false): ?array
    {
        $pdo = $this->db->pdo;
        if ($by !== 'oem_no' && preg_match('/^(?:NGK|DENSO|DEN)(.{2,})$/', $code, $mk) === 1) {
            $code = $mk[1];
        }
        [$find, $rank, $findParams, $rankParams] = self::rankSql([$by], [$code]);
        try {
            // A to Z (user, 2026-11-12), the same value's rows in id order -
            // by the column as stored, so its index (idx_oems_*, made by the
            // 2026-12-03 update) reads a page in order: nothing typed walks
            // the index from $offset, and a search reads the index alone (it
            // holds the value and the id) instead of the whole table. A page
            // at a time (FAMLINE_PAGE), the next one as the list is scrolled.
            // $distinct (the Plug Lookup tab, which lists a value once): each
            // value once, at its first row, so a page is 50 different values.
            $where = ' FROM `' . self::OEMS_TABLE . '` WHERE `' . $by . "` <> ''" . ($code !== '' ? ' AND (' . $find . ')' : '');
            $sql = $distinct
                ? 'SELECT MIN(`id`) AS `id`, TRIM(`' . $by . '`) AS v' . $where . ' GROUP BY `' . $by . '` ORDER BY ' . ($code !== '' ? 'MIN(' . $rank . '), ' : '') . '`' . $by . '`'
                : 'SELECT `id`, TRIM(`' . $by . '`) AS v' . $where . ' ORDER BY ' . ($code !== '' ? $rank . ', ' : '') . '`' . $by . '`, `id`';
            $sql .= ' LIMIT ' . max(0, $offset) . ', ' . ($max + 1);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($code !== '' ? array_merge($findParams, $rankParams) : []);
            $values = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;   // no OEMS table (or no such column) here
        }
        $more = count($values) > $max;
        $values = array_slice($values, 0, $max);
        $first = [];
        try {
            $codes = array_values(array_unique(array_filter(array_map(static fn (array $v): string => VinDetail::searchCode((string) $v['v']), $values))));
            $first = $this->firstFamRows($this->famCol($by), $codes);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->famError = self::famProblem($e);
        }
        $show = ['oem_no' => 'oem_no', 'plug_ngk_oem' => 'ngk_oem', 'plug_denso_oem' => 'denso_oem'][$by];
        $lines = [];
        foreach ($values as $v) {
            $value = (string) $v['v'];
            $row = $first[VinDetail::searchCode($value)] ?? null;
            if ($row !== null) {
                $line = self::famlineLine($row);
                $line['infam'] = true;
            } else {
                $line = ['id' => 0, 'oem_no' => '', 'order' => '', 'ngk_oem' => '', 'denso_oem' => '', 'vehicle' => '',
                    'year' => '', 'vin' => '', 'fields' => [], 'options' => [], 'plugs' => [], 'infam' => false];
            }
            // Listed as the OEMS table spells it.
            $line[$show] = $value;
            $line['oems_id'] = (int) $v['id'];
            $lines[] = $line;
        }
        $out = ['match' => $lines !== [], 'step' => 'oem', 'lines' => $lines, 'more' => $more, 'source' => 'oems',
            'offset' => $offset, 'next' => $more && $offset + $max <= self::FAMLINE_MAX_OFFSET ? $offset + $max : null];
        if ($this->famError !== '') {
            $out['error'] = $this->famError;
        }
        return $out;
    }

    /**
     * For each code, the first plugdetails row (by id) whose column $col holds it
     * and that has plugs - else its first row, which stands in. The rows are
     * found through the column's index (famMatch()) and only the ones kept are
     * read in full: reading every matching row whole took ~0.6 s for the OEM
     * No list's 100 codes (2,800 rows).
     *
     * @param list<string> $codes searchCode() forms
     * @return array<string, array<string, mixed>> code => row (canonFamRow())
     */
    private function firstFamRows(string $col, array $codes): array
    {
        $pdo = $this->db->pdo;
        $idCol = $this->famCol('id');
        $ids = [];   // code => its rows' ids, in order
        foreach (array_chunk($codes, 200) as $chunk) {
            [$where, $params] = $this->famMatch($col, $chunk);
            $stmt = $pdo->prepare('SELECT `' . $idCol . '` AS id, `' . $col . '` AS v FROM `' . self::FAMLINE_TABLE . '` WHERE ' . $where . ' ORDER BY `' . $idCol . '`');
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $ids[VinDetail::searchCode((string) $r['v'])][] = (int) $r['id'];
            }
        }
        $read = function (array $want) use ($pdo, $idCol): array {
            $rows = [];
            foreach (array_chunk(array_values(array_unique($want)), 500) as $chunk) {
                $stmt = $pdo->prepare('SELECT * FROM `' . self::FAMLINE_TABLE . '` WHERE `' . $idCol . '` IN ('
                    . implode(', ', array_fill(0, count($chunk), '?')) . ')');
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $row = self::canonFamRow($row);
                    $rows[(int) $row['id']] = $row;
                }
            }
            return $rows;
        };
        // Each code's first row; a code whose first row has no plugs then has
        // the rest of its rows read, in id order, for the first that has.
        $first = [];
        $rows = $read(array_map(static fn (array $list): int => $list[0], $ids));
        $more = [];
        foreach ($ids as $k => $list) {
            $row = $rows[$list[0]] ?? null;
            if ($row === null) {
                continue;
            }
            $first[$k] = $row;
            if (self::famlineOptions($row) === [] && count($list) > 1) {
                $more[$k] = array_slice($list, 1);
            }
        }
        if ($more !== []) {
            $rest = $read(array_merge(...array_values($more)));
            foreach ($more as $k => $list) {
                foreach ($list as $id) {
                    if (isset($rest[$id]) && self::famlineOptions($rest[$id]) !== []) {
                        $first[$k] = $rest[$id];
                        break;
                    }
                }
            }
        }
        return $first;
    }

    /** @return array<string, mixed>|null */
    private function famlineById(int $id): ?array
    {
        try {
            $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::FAMLINE_TABLE . '` WHERE `' . $this->famCol('id') . '` = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? null : self::canonFamRow($row);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * The row a Stage 2 save takes its plug details from: the one the lookup
     * picked, or for a save without a pick (Edit all, a stored plug) the row
     * offering the plug, this record's own OEM No first.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private static function pickFamlineRow(array $rows, string $cross, int $famId, string $oem, string $stored = ''): ?array
    {
        // The plug is the one stored and the record's OEM No is none of the
        // VIN's rows': it was picked by Lookup Type from another vehicle's row
        // (Switch to manual), so it keeps its own details - a VIN row offering
        // the same plug must not put its OEM No over the one picked (user,
        // 2026-11-13: JTDBR32E942032819 picked 9091901265 / DENSO-IK16TT; its
        // VFAM's 9091901218 row also has DENSO-IK16TT and took over on save).
        if ($famId <= 0 && $cross !== '' && $cross === $stored && self::code($oem) !== ''
            && !in_array(self::code($oem), array_map(static fn (array $r): string => self::code((string) ($r['oem_no'] ?? '')), $rows), true)) {
            return null;
        }
        // A row offers its plugs, and its own OEM number (Stage 2's Original
        // OEM Number, saved as the Cross Ref No - user, 2026-11-17).
        $offers = static fn (array $r): bool => in_array($cross, array_column(self::famlineOptions($r), 'value'), true)
            || ($cross !== '' && self::code($cross) === self::code((string) ($r['oem_no'] ?? '')));
        $same = null;
        foreach ($rows as $r) {
            if ($famId > 0) {
                if ((int) $r['id'] === $famId) {
                    return $r;
                }
                continue;
            }
            if ($offers($r)) {
                if (self::code((string) ($r['oem_no'] ?? '')) === self::code($oem)) {
                    return $r;
                }
                $same ??= $r;
            }
        }
        // No row of the VIN offers the plug: a stored plug picked by Lookup
        // Type (another vehicle's row) keeps its own details - the VIN's first
        // row must not put its OEM No over the one picked (user, 2026-11-13:
        // JTDBR32E942032819, picked 9091901265, was saved back as the VIN's
        // 9091901218). Only with no plug at all does the first row serve.
        return $famId > 0 ? null : ($same ?? ($cross === '' ? ($rows[0] ?? null) : null));
    }

    /**
     * Whether a plugdetails plug column holds a plug: not empty, and not one of
     * the stand-ins plugdetails uses for "none" (NA, N/A, D-NA, NA/US, DP, NP,
     * NONE, UNI, -, 0, ?). Only real plugs are listed, so a row with three
     * plugs lists three (user, 2026-11-12).
     */
    public static function isPlugValue(string $part): bool
    {
        $p = strtoupper(trim($part));
        return $p !== ''
            && preg_match('~^(?:N/?A|D-?NA|NA/.*|DP|NP|NONE|UNI|-+|0+|\?+)$~', $p) !== 1;
    }

    /**
     * A plug as the lookup lists it and a record saves it: plugdetails' value
     * without a "*" at either end - plugdetails' sheet holds VA6I980* (71 rows)
     * beside VA6I980, the same plug, and no plug is to show a star after it
     * (user, 2026-11-13). Only how it is read: plugdetails keeps what it holds,
     * and apref's VA6I980* is still found for it (autoplusRow()).
     */
    private static function plugPart(string $raw): string
    {
        return trim($raw, " \t*");
    }

    /**
     * A plugdetails row's plugs, each "<MAKER>-<plug>" from the FAMLINE_PLUGS
     * columns (empty ones and stand-ins left out - isPlugValue() - each plug
     * once).
     *
     * @param array<string, mixed> $row
     * @return list<array{value: string, part: string, family: string}>
     */
    public static function famlineOptions(array $row): array
    {
        $out = [];
        foreach (self::FAMLINE_PLUGS as $col => $maker) {
            $part = self::plugPart((string) ($row[$col] ?? ''));
            $value = $maker . '-' . $part;
            if (self::isPlugValue($part) && !in_array($value, array_column($out, 'value'), true)) {
                // column: the plugdetails header, which the plug pop-up lists it under.
                $out[] = ['value' => $value, 'part' => $part, 'family' => self::FAMLINE_PLUG_LABELS[$col] ?? '', 'column' => $col];
            }
        }
        return $out;
    }

    /**
     * A plugdetails row's plugs, one per plug column that holds one, in
     * FAMLINE_PLUGS order: {value, part, family, column, own}.
     *
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private static function famlinePlugsByColumn(array $row): array
    {
        $out = [];
        foreach (self::FAMLINE_PLUGS as $col => $maker) {
            $part = self::plugPart((string) ($row[$col] ?? ''));
            if (self::isPlugValue($part)) {
                $out[] = ['value' => $maker . '-' . $part, 'part' => $part, 'family' => self::FAMLINE_PLUG_LABELS[$col] ?? '',
                    'column' => $col, 'own' => self::isOemPlug($row, $part)];
            }
        }
        return $out;
    }

    /**
     * Stage 2's plug details for a plugdetails row and the Cross Ref No picked:
     * the FAMLINE_FIELDS as the row holds them, whatever plug is picked. Local
     * Ref is the row's `localref` without its maker (NGK-DILKAR7G11GS shows as
     * DILKAR7G11GS). Only OEM Flag follows the pick: "*" when the plug picked
     * is the OEM's own (isOemPlug()).
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function famlineFields(array $row, string $crossrefno): array
    {
        $f = [];
        foreach (self::FAMLINE_FIELDS as $col => $famCol) {
            $v = trim((string) ($row[$famCol] ?? ''));
            $f[$col] = in_array($col, self::CODES, true) ? self::code($v) : $v;
        }
        $f['localref'] = (string) preg_replace('/^(?:NGK|DENSO|DEN)-/i', '', $f['localref']);
        $part = '';
        foreach (self::famlineOptions($row) as $o) {
            if ($o['value'] === $crossrefno) {
                $part = $o['part'];
            }
        }
        $own = self::isOemPlug($row, $part);
        $f['crossrefno'] = $crossrefno;
        $f['oemflag'] = $own ? self::OEM_FLAG : '';
        return $f;
    }

    /** @param array<string, mixed> $row */
    private static function isOemPlug(array $row, string $part): bool
    {
        if ($part === '') {
            return false;
        }
        foreach (self::FAMLINE_OEM_COLUMNS as $col) {
            if (self::code(self::plugPart($part)) === self::code(self::plugPart((string) ($row[$col] ?? '')))) {
                return true;
            }
        }
        return false;
    }

    /**
     * One line of the Cross-Reference Lookup: a plugdetails row, what it fills once picked,
     * and its plugs. `own` marks the plugs that bring "*".
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function famlineLine(array $row): array
    {
        $fields = self::famlineFields($row, '');
        unset($fields['crossrefno'], $fields['oemflag']);
        $options = self::famlineOptions($row);
        foreach ($options as $i => $o) {
            $options[$i]['own'] = self::isOemPlug($row, $o['part']);
        }
        return [
            'id'      => (int) $row['id'],
            'oem_no'  => trim((string) ($row['oem_no'] ?? '')),
            'order'   => trim((string) ($row['order'] ?? '')),
            'ngk_oem' => trim((string) ($row['plug_ngk_oem'] ?? '')),
            'denso_oem' => trim((string) ($row['plug_denso_oem'] ?? '')),
            'vehicle' => trim(trim((string) ($row['make'] ?? '')) . ' ' . trim((string) ($row['model'] ?? ''))),
            'year'    => trim((string) ($row['vinyear'] ?? '')),
            'vin'     => trim((string) ($row['vin'] ?? '')),
            'fields'  => $fields,
            'options' => $options,
            // The plug pop-up: the row's six plug columns, each once, in
            // FAMLINE_PLUGS order - not merged by value, so every header
            // shows with its own plug.
            'plugs'   => self::famlinePlugsByColumn($row),
        ];
    }

    /**
     * The /famline endpoint's answer: the lines the Cross-Reference Lookup lists, and
     * `step`, what found them. No match is Step C: the form searches plugdetails by column.
     *
     * @return array<string, mixed>
     */
    public function famlineFor(string $vin, string $vfam = ''): array
    {
        $found = $this->famlineRows($vin, $vfam);
        $out = ['match' => $found['rows'] !== [], 'step' => $found['step'], 'lines' => array_map([self::class, 'famlineLine'], $found['rows'])];
        if ($this->famError !== '') {
            $out['error'] = $this->famError;
        }
        return $out;
    }

    // ------------------------------------------------- Stage 3: apref

    /**
     * The old table moves to its new name, rows and comment with it, so the
     * one-time fill below does not run again. This comes before anything can
     * create the new table, and a failure is not caught here: it stops the
     * set-up, which tries again next request. Carrying on would make an empty
     * table and leave the real rows behind under the old name.
     */
    private function renameAutoplus(\PDO $pdo): void
    {
        // Names as the server holds them (case matters on Linux).
        $stmt = $pdo->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND LOWER(TABLE_NAME) IN ('" . implode("', '", array_merge([self::AUTOPLUS_TABLE], self::AUTOPLUS_OLD_TABLES)) . "')"
        );
        $have = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $have[strtolower((string) $name)] = (string) $name;
        }
        if (isset($have[self::AUTOPLUS_TABLE])) {
            return;
        }
        foreach (self::AUTOPLUS_OLD_TABLES as $old) {
            if (isset($have[$old])) {
                $pdo->exec('RENAME TABLE `' . $have[$old] . '` TO `' . self::AUTOPLUS_TABLE . '`');
                return;
            }
        }
    }

    /**
     * The apref table, made when it is missing - with the rows of
     * doc/plugmaster design.xlsx's "autoplus" sheet, only then, so rows
     * removed later are not put back.
     */
    private function ensureAutoplus(\PDO $pdo): void
    {
        $this->renameAutoplus($pdo);
        $t = self::AUTOPLUS_TABLE;
        $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn() !== false;
        $cols = [];
        foreach (self::AUTOPLUS_COLUMNS as $c) {
            $cols[] = "`{$c}` VARCHAR(100) NOT NULL DEFAULT ''";
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS `{$t}` (
            `id` INT AUTO_INCREMENT PRIMARY KEY, " . implode(', ', $cols) . ",
            KEY `idx_crossrefno` (`crossrefno`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($exists) {
            $have = $pdo->query("SHOW COLUMNS FROM `{$t}`")->fetchAll(\PDO::FETCH_COLUMN);
            foreach (array_diff(self::AUTOPLUS_COLUMNS, $have) as $c) {
                $pdo->exec("ALTER TABLE `{$t}` ADD COLUMN `{$c}` VARCHAR(100) NOT NULL DEFAULT ''");
            }
        } else {
            $ins = $pdo->prepare("INSERT INTO `{$t}` (`" . implode('`, `', self::AUTOPLUS_COLUMNS) . '`) VALUES ('
                . implode(', ', array_fill(0, count(self::AUTOPLUS_COLUMNS), '?')) . ')');
            foreach (self::AUTOPLUS_SEED as $row) {
                $ins->execute($row);
            }
        }
        // Once per server (the table's comment remembers it): every plug
        // Stage 2 can pick gets its row.
        $status = $pdo->query("SHOW TABLE STATUS LIKE " . $pdo->quote($t))->fetch(\PDO::FETCH_ASSOC);
        if (($status['Comment'] ?? '') !== self::AUTOPLUS_FILLED) {
            $this->fillAutoplus($pdo);
            $pdo->exec("ALTER TABLE `{$t}` COMMENT = " . $pdo->quote(self::AUTOPLUS_FILLED));
        }
    }

    /**
     * Fills apref so every Cross Ref No Stage 2 offers has a row: each
     * plugdetails plug ("NGK-BKR6EIX-11" -> crossrefno BKR6EIX-11, brand NGK),
     * plus the AUTOPLUS_KNOWN plugs (BKR6E-11 and others that saved records
     * use). Pro Brand is Autoplus; Plug Type is the known one or the plugdetails
     * family's (Iridium IX / TT / Power -> IRIDIUM, Ruthenium HX ->
     * RUTHENIUM); AF Part No only where AUTOPLUS_KNOWN gives it.
     *
     * Additive only: a row is added when the plug has none, and a row that
     * exists gets only its empty columns filled - nothing typed is changed.
     */
    private function fillAutoplus(\PDO $pdo): void
    {
        $t = self::AUTOPLUS_TABLE;
        // plug code => [crossrefno, brand, afpartno, plugtype]
        $want = [];
        foreach (self::AUTOPLUS_KNOWN as $cross => [$brand, $af, $type]) {
            $want[self::code($cross)] = [$cross, $brand, $af, $type];
        }
        try {
            // Columns are read first: a server that has not imported the newer ones
            // still fills from those it has.
            $famCols = $pdo->query('SHOW COLUMNS FROM `' . self::FAMLINE_TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN);
            foreach (self::FAMLINE_PLUGS as $col => $maker) {
                if (!in_array(strtolower($col), array_map('strtolower', $famCols), true)) {
                    continue;
                }
                $type = self::FAMLINE_PLUG_TYPES[$col] ?? '';
                $rows = $pdo->query('SELECT DISTINCT TRIM(`' . $col . '`) FROM `' . self::FAMLINE_TABLE . '` WHERE TRIM(`' . $col . "`) <> ''")
                    ->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($rows as $part) {
                    $k = self::code((string) $part);
                    if (!isset($want[$k])) {
                        $want[$k] = [(string) $part, $maker, '', $type];
                    }
                }
            }
        } catch (\Throwable $e) {
            // No plugdetails table: the known plugs alone.
            Debug::record(__METHOD__, $e);
        }

        $have = [];
        foreach ($pdo->query("SELECT * FROM `{$t}` ORDER BY `id`")->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $have[self::code((string) $r['crossrefno'])] ??= $r;
        }
        $ins = $pdo->prepare("INSERT INTO `{$t}` (`crossrefno`, `crossrefbrand`, `afpartno`, `probrand`, `plugtype`) VALUES (?, ?, ?, ?, ?)");
        $upd = $pdo->prepare("UPDATE `{$t}` SET
            `crossrefbrand` = IF(`crossrefbrand` = '', ?, `crossrefbrand`),
            `afpartno` = IF(`afpartno` = '', ?, `afpartno`),
            `probrand` = IF(`probrand` = '', ?, `probrand`),
            `plugtype` = IF(`plugtype` = '', ?, `plugtype`)
            WHERE `id` = ?");
        foreach ($want as $k => [$cross, $brand, $af, $type]) {
            if (isset($have[$k])) {
                $upd->execute([$brand, $af, self::AUTOPLUS_PROBRAND, $type, (int) $have[$k]['id']]);
            } else {
                $ins->execute([$cross, $brand, $af, self::AUTOPLUS_PROBRAND, $type]);
            }
        }
    }

    /**
     * The apref row for a Cross Ref No as Stage 2 stores it - plugdetails'
     * "<MAKER>-<plug>" ("NGK-BKR6E-11") or a bare plug ("BKR6E-11"). The plug
     * is matched with capitals and spaces aside, a row of that maker's brand
     * first. Null when apref has no such plug.
     *
     * @return array<string, mixed>|null
     */
    public function autoplusRow(string $crossrefno): ?array
    {
        $cross = trim($crossrefno);
        if ($cross === '') {
            return null;
        }
        $maker = '';
        $part = $cross;
        if (preg_match('/^([^-]+)-(.+)$/', $cross, $m)) {
            $maker = self::code($m[1]);
            $part = $m[2];
        }
        // A plug is read without a star (plugPart()): DENSO-VA6I980 finds
        // apref's VA6I980 or VA6I980*, the one without first.
        $part = self::plugPart($part);
        $full = ($maker !== '' ? $maker . '-' : '') . $part;
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::AUTOPLUS_TABLE . '` WHERE ' . self::codeSql('crossrefno') . ' IN (?, ?, ?, ?)
                 ORDER BY (' . self::codeSql('crossrefno') . ' = ?) DESC, (' . self::codeSql('crossrefno') . ' = ?) DESC, ('
                 . self::codeSql('crossrefbrand') . ' = ?) DESC, `id` LIMIT 1'
            );
            $stmt->execute([self::code($part), self::code($full), self::code($part) . '*', self::code($full) . '*',
                self::code($part), self::code($full), $maker]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * Stage 3's automatic fields for a Cross Ref No: Cross Ref Brand, AF Part
     * No, Pro Brand and Plug Type from its apref row - AF Part No, when the
     * row has none, the Autoplus number the price history lists for the plug
     * (afPartFromPrices()); Price from the AF Part No's price history
     * (currentPrice()), whose Pro Brand also fills one apref left empty.
     * Stock is "Yes" whenever apref has the plug, even with no AF Part No,
     * Pro Brand or price found (the form shows AF Part No "Not available"),
     * and "No" only when apref has no row for it.
     *
     * @return array<string, string>
     */
    public function autoplusFields(string $crossrefno, ?array $stored = null): array
    {
        $row = $this->autoplusRow($crossrefno);
        $f = [
            'crossrefbrand' => trim((string) ($row['crossrefbrand'] ?? '')),
            'afpartno'      => self::code((string) ($row['afpartno'] ?? '')),
            'probrand'      => trim((string) ($row['probrand'] ?? '')),
            'plugtype'      => trim((string) ($row['plugtype'] ?? '')),
            'price'         => '',
        ];
        // $stored: the record, still on this same Cross Ref No. A value
        // apref leaves empty keeps what the record already holds, so a
        // half-filled apref row never wipes a record's AF Part No or Plug
        // Type. (Another Cross Ref No is another plug: nothing is kept.)
        $same = $stored !== null && self::code((string) ($stored['crossrefno'] ?? '')) === self::code($crossrefno);
        if ($same) {
            foreach (['crossrefbrand', 'afpartno', 'probrand', 'plugtype'] as $c) {
                if ($f[$c] === '') {
                    $v = trim((string) ($stored[$c] ?? ''));
                    $f[$c] = $c === 'afpartno' ? self::code($v) : $v;
                }
            }
        }
        // No AF Part No on the apref row (nor the record): the Autoplus
        // number the price history has for this plug. A save keeps it in
        // apref (learnAfPartNo(), from insert() / write()).
        if ($f['afpartno'] === '' && $row !== null) {
            $f['afpartno'] = $this->afPartFromPrices((string) $row['crossrefno'], $f['probrand']);
        }
        // By AF Part No and Pro Brand, at the latest effective date.
        $price = $f['afpartno'] !== '' ? $this->currentPrice($f['afpartno'], $f['probrand']) : null;
        if ($price !== null) {
            $f['price'] = $price['price'];
            if ($f['probrand'] === '') {
                $f['probrand'] = $price['probrand'];
            }
        } elseif ($same && self::code((string) ($stored['afpartno'] ?? '')) === $f['afpartno']) {
            $f['price'] = trim((string) ($stored['price'] ?? ''));
        }
        // The plug is in apref: Stock Yes, found in full or not (an AF Part No
        // or price not available leaves those boxes empty, not Stock No).
        $f['stock'] = $row !== null ? 'Yes' : 'No';
        return $f;
    }

    /**
     * The AF Part Nos a plug may sell under at Autoplus, by its numbering:
     * the letters of the plug's type moved on by one, as every pair on file
     * has it - IK16 -> IL16, IK20TT -> IL20TT, K16R-U11 -> K16R-V11,
     * BKR6E-11 -> BLR6F-11, BKR6EIX-11 -> BLR6FIY-11, BCPR5E-11 -> BDPR5F-11,
     * LTR5IX-11 -> LUR5IY-11, ZFR5FIX-11 -> ZGR5GIY-11, TR55IX -> TR55IY.
     * Only a guess until afPartFromPrices() finds it in the price history.
     *
     * @return list<string>
     */
    private static function afCandidates(string $plug): array
    {
        $p = self::code($plug);
        $next = static fn (string $c): string => $c === '' || $c === 'Z' ? $c : chr(ord($c) + 1);
        $out = [];
        if (preg_match('/^IK(.+)$/', $p, $m)) {
            $out[] = 'IL' . $m[1];
        }
        if (preg_match('/^(K\d+R)-U(\d*)$/', $p, $m)) {
            $out[] = $m[1] . '-V' . $m[2];
        }
        if (preg_match('/^([BDLZT])([A-Z]?)(P?)R(\d+)([A-Z]?)(IX)?(-\d+)?$/', $p, $m)) {
            $m += array_fill(0, 8, '');
            $out[] = $m[1] . $next($m[2]) . $m[3] . 'R' . $m[4] . $next($m[5]) . ($m[6] !== '' ? 'IY' : '') . $m[7];
        }
        return array_values(array_unique($out));
    }

    /**
     * A plug's AF Part No from the price history: the first afCandidates()
     * value it lists, for this Pro Brand when there is one. '' when none is
     * listed - nothing is made up.
     */
    private function afPartFromPrices(string $plug, string $probrand): string
    {
        $cands = self::afCandidates($plug);
        if ($cands === []) {
            return '';
        }
        $brand = strtoupper((string) preg_replace('/\s+/', '', $probrand));
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT DISTINCT ' . self::codeSql('afpartno') . ' FROM `' . self::PRICE_TABLE . '` WHERE ' . self::codeSql('afpartno')
                . ' IN (' . implode(', ', array_fill(0, count($cands), '?')) . ')'
                . ($brand !== '' ? " AND UPPER(REPLACE(TRIM(`probrand`), ' ', '')) = ?" : '')
            );
            $stmt->execute($brand !== '' ? array_merge($cands, [$brand]) : $cands);
            $listed = array_flip($stmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return '';
        }
        foreach ($cands as $c) {
            if (isset($listed[$c])) {
                return $c;
            }
        }
        return '';
    }

    /**
     * A saved record's AF Part No kept in apref: only on the plug's row,
     * only when that row has none, and only the one afPartFromPrices() works
     * out for it - a value typed or carried on a record never goes there.
     */
    private function learnAfPartNo(string $crossrefno, string $afpartno): void
    {
        $af = self::code($afpartno);
        $row = $af === '' || trim($crossrefno) === '' ? null : $this->autoplusRow($crossrefno);
        if ($row === null || trim((string) $row['afpartno']) !== '' || !in_array($af, self::afCandidates((string) $row['crossrefno']), true)) {
            return;
        }
        try {
            $stmt = $this->db->pdo->prepare('UPDATE `' . self::AUTOPLUS_TABLE . "` SET `afpartno` = ? WHERE `id` = ? AND TRIM(`afpartno`) = ''");
            $stmt->execute([$af, (int) $row['id']]);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /**
     * The /apref endpoint's answer: the row found (if any) and Stage 3's
     * automatic fields.
     *
     * @return array<string, mixed>
     */
    public function autoplusFor(string $crossrefno, int $recordId = 0): array
    {
        $row = $this->autoplusRow($crossrefno);
        // The record the form is on, so the answer is what its save would store.
        $stored = $recordId > 0 ? $this->find($recordId) : null;
        return [
            'match'  => $row !== null,
            'id'     => $row !== null ? (int) $row['id'] : null,
            'plug'   => $row !== null ? (string) $row['crossrefno'] : '',
            'fields' => $this->autoplusFields($crossrefno, $stored),
        ];
    }

    /**
     * Stage 2 for an OEM No + AF Part No: the 5_plugdetails row listing that
     * pair, as every Stage 2 field (a column the table does not have comes
     * back empty), with Pro Brand / Price from the part's latest price history
     * row when the row itself has none. Null when the pair is not listed.
     *
     * @return array<string, string>|null
     */
    public function partDetails(string $oemno, string $afpartno, string $crossrefno = ''): ?array
    {
        return $this->lookupPart($oemno, $afpartno, $crossrefno);
    }

    /**
     * Verifies that an AF Part Number exists in the AF Part master/mapping tables (5_plugdetails or 3P_priceshistory)
     * to enforce referential integrity.
     */
    public function isValidAfPartNo(string $afpartno): bool
    {
        $code = self::code($afpartno);
        if ($code === '') {
            return false;
        }
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT 1 FROM `' . self::DETAILS_TABLE . '` WHERE ' . self::codeSql('afpartno') . ' = ? LIMIT 1'
            );
            $stmt->execute([$code]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
            $stmt2 = $this->db->pdo->prepare(
                'SELECT 1 FROM `' . self::PRICE_TABLE . '` WHERE ' . self::codeSql('afpartno') . ' = ? LIMIT 1'
            );
            $stmt2->execute([$code]);
            return $stmt2->fetchColumn() !== false;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    /**
     * The price an AF Part No sells at today, for its Pro Brand: the
     * 3P_priceshistory row of that AF Part No and Pro Brand (both matched with
     * capitals and spaces aside; no Pro Brand given matches any) with the
     * latest effective date that has already come (effectivedate <= now).
     * A price dated in the future is not in effect yet, so it is skipped; a
     * row with no effective date counts as the oldest. On the same date the
     * last row entered wins.
     *
     * @return array{probrand: string, price: string, effectivedate: string}|null
     */
    public function currentPrice(string $afpartno, string $probrand = ''): ?array
    {
        $afpartno = self::code($afpartno);
        if ($afpartno === '') {
            return null;
        }
        $brand = strtoupper((string) preg_replace('/\s+/', '', $probrand));
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT `probrand`, `price`, `effectivedate` FROM `' . self::PRICE_TABLE . '`
                 WHERE ' . self::codeSql('afpartno') . ' = ?'
                 . ($brand !== '' ? " AND UPPER(REPLACE(TRIM(`probrand`), ' ', '')) = ?" : '') . '
                   AND (`effectivedate` IS NULL OR `effectivedate` <= NOW())
                 ORDER BY `effectivedate` IS NULL, `effectivedate` DESC, `id` DESC LIMIT 1'
            );
            $stmt->execute($brand !== '' ? [$afpartno, $brand] : [$afpartno]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            return [
                'probrand' => trim((string) $row['probrand']),
                'price' => trim((string) $row['price']),
                'effectivedate' => (string) ($row['effectivedate'] ?? ''),
            ];
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * The price of an AF Part No as typed on Edit: for its Pro Brand, or -
     * the price history lists it under no such brand (or none is given) -
     * for any brand. Null when the price history does not list it.
     *
     * @return array{probrand: string, price: string, effectivedate: string}|null
     */
    public function priceFor(string $afpartno, string $probrand = ''): ?array
    {
        $p = trim($probrand) !== '' ? $this->currentPrice($afpartno, $probrand) : null;
        return $p ?? $this->currentPrice($afpartno);
    }

    private function lookupPart(string $oemno, string $afpartno, string $crossrefno): ?array
    {
        $oemno = self::code($oemno);
        $afpartno = self::code($afpartno);
        $crossrefno = self::code($crossrefno);
        if ($oemno === '' || $afpartno === '') {
            return null;
        }
        try {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::DETAILS_TABLE . '` WHERE ' . self::codeSql('oemno') . ' = ? AND '
                . self::codeSql('afpartno') . ' = ? ORDER BY (' . self::codeSql('crossrefno') . ' = ?) DESC, `id` LIMIT 1'
            );
            $stmt->execute([$oemno, $afpartno, $crossrefno]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            $fields = ['oemno' => $oemno, 'afpartno' => $afpartno];
            foreach (self::AUTO_FIELDS as $c) {
                $fields[$c] = trim((string) ($row[$c] ?? ''));
            }
            // Price: the 3P_priceshistory row in effect today (latest effective
            // date not after today).
            $fields['price'] = '';
            if ($fields['probrand'] === '' || $fields['price'] === '') {
                $price = $this->currentPrice($afpartno, $fields['probrand']);
                if ($price !== null) {
                    if ($fields['probrand'] === '') {
                        $fields['probrand'] = trim((string) $price['probrand']);
                    }
                    if ($fields['price'] === '') {
                        $fields['price'] = trim((string) $price['price']);
                    }
                }
            }
            return $this->fillDetailGaps($fields, $oemno);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /**
     * No Stage 2 box is left empty. A gap in the picked 5_plugdetails row is
     * worked out where it can be: the OEM's maker and the plug's sizes from
     * another row of the same OEM No (one OEM part means one fitment), the
     * material from the plug type, the local ref from the brand and cross ref.
     * Whatever is still unknown is "n/a", as the notes fields are.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function fillDetailGaps(array $fields, string $oemno): array
    {
        $shared = ['oemman', 'SpannerSize', 'Diameter_mm', 'ThreadLength_mm', 'threadsize'];
        $missing = array_values(array_filter($shared, static fn (string $c): bool => ($fields[$c] ?? '') === ''));
        if ($missing) {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::DETAILS_TABLE . '` WHERE ' . self::codeSql('oemno') . ' = ? ORDER BY `id`'
            );
            $stmt->execute([$oemno]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                foreach ($missing as $c) {
                    $v = trim((string) ($row[$c] ?? ''));
                    if (($fields[$c] ?? '') === '' && $v !== '') {
                        $fields[$c] = $v;
                    }
                }
            }
        }

        if (($fields['material'] ?? '') === '') {
            $type = strtoupper($fields['plugtype'] ?? '');
            foreach (['IRIDIUM' => 'IRIDIUM', 'PLATINUM' => 'PLATINUM', 'RUTHENIUM' => 'RUTHENIUM',
                      'SILVER' => 'SILVER', 'COPPER' => 'NICKEL', 'NICKEL' => 'NICKEL'] as $word => $metal) {
                if (strpos($type, $word) !== false) {
                    $fields['material'] = $metal;
                    break;
                }
            }
        }

        if (($fields['localref'] ?? '') === '' && ($fields['crossrefno'] ?? '') !== '') {
            $brand = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $fields['crossrefbrand'] ?? ''), 0, 3));
            $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($fields['crossrefno']));
            $fields['localref'] = ($brand !== '' ? $brand . '-' : '') . $code;
        }

        foreach (self::AUTO_FIELDS as $c) {
            if (($fields[$c] ?? '') === '') {
                $fields[$c] = self::NOT_APPLICABLE;
            }
        }
        return $fields;
    }

    /**
     * Plug master records of a VIN or VFAM (capitals and spaces ignored),
     * newest first — how Stage 2 finds the record Stage 1 saved.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recordsByVin(string $q): array
    {
        $q = VinDetail::searchCode($q);   // hyphens, spaces and capitals aside
        if ($q === '') {
            return [];
        }
        try {
            [$byVin, $vinArgs] = VinDetail::codeMatch('vin', $q);
            [$byVfam, $vfamArgs] = VinDetail::codeMatch('vfam', $q);
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::MAIN_TABLE . "` WHERE {$byVin} OR {$byVfam} ORDER BY `id` DESC LIMIT 50"
            );
            $stmt->execute(array_merge($vinArgs, $vfamArgs));
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Plug master records of exactly this VIN (capitals and spaces ignored),
     * oldest first, every VFAM Ref. $exceptId leaves that record out (the
     * record being edited).
     *
     * @return array<int, array<string, mixed>>
     */
    public function recordsWithVin(string $vin, int $exceptId = 0): array
    {
        $vin = VinDetail::searchCode($vin);   // hyphens, spaces and capitals aside
        if ($vin === '') {
            return [];
        }
        try {
            [$match, $args] = VinDetail::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::MAIN_TABLE . "` WHERE {$match} AND `id` <> ? ORDER BY `id` LIMIT 50"
            );
            $stmt->execute(array_merge($args, [$exceptId]));
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /** @param array<string, mixed> $rec */
    private static function sameVinRef(array $rec, string $vin, string $vfamref): bool
    {
        return VinDetail::searchCode(VinDetail::bareVin((string) $rec['vin'])) === VinDetail::searchCode(VinDetail::bareVin($vin))
            && strtoupper(trim((string) ($rec['vfamref'] ?? ''))) === strtoupper(trim($vfamref));
    }

    /**
     * A plug master record is one VIN at one VFAM Ref: the same VIN may have
     * a record at ref 11 and another at ref 12, never two at the same ref.
     * Null when VIN + VFAM Ref is free; otherwise why not, with every record
     * of the VIN (`existing`, for the form's Edit / Use this popup).
     *
     * @return array{error: string, existing: array<int, array<string, mixed>>}|null
     */
    private function vinRefClash(string $vin, string $vfamref, int $exceptId = 0): ?array
    {
        $all = $this->recordsWithVin($vin, $exceptId);
        $ref = strtoupper(trim($vfamref));
        // A VIN that already has records needs its VFAM Ref, or there is no
        // telling the new record from the ones on file.
        if ($ref === '' && $all !== []) {
            return [
                'error' => "VIN {$vin} is already in Plug Master — choose the VFAM Ref the new record is for.",
                'existing' => $all,
            ];
        }
        foreach ($all as $r) {
            if (strtoupper(trim((string) ($r['vfamref'] ?? ''))) === $ref) {
                return [
                    'error' => "VIN already exists — VIN {$vin}" . ($ref !== '' ? " at VFAM Ref {$ref}" : '')
                        . " is plug master #{$r['id']}. Open it in Edit instead of creating it again.",
                    'existing' => $all,
                ];
            }
        }
        return null;
    }

    /**
     * Runs $fn holding a MySQL lock on the plugmaster VINs, so two saves of
     * the same new VIN at once cannot both pass the "already exists" check.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withVinLock(callable $fn)
    {
        $pdo = $this->db->pdo;
        $locked = false;
        try {
            $locked = (int) $pdo->query("SELECT GET_LOCK('plugmaster_vin', 10)")->fetchColumn() === 1;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        try {
            return $fn();
        } finally {
            if ($locked) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('plugmaster_vin')");
                } catch (\Throwable $e) {
                    Debug::record(__METHOD__, $e);
                }
            }
        }
    }

    // ------------------------------------------------- Stage 2: the supplier

    /**
     * Stock as it is stored: "Yes" or "No" (any case accepted), or null for
     * anything else — a number, a blank, "n/a" — which a save refuses.
     */
    public static function stockValue(string $v): ?string
    {
        $v = trim($v);
        foreach (self::STOCK_VALUES as $ok) {
            if (strcasecmp($v, $ok) === 0) {
                return $ok;
            }
        }
        return null;
    }

    /**
     * Suppliers whose ID or name contains what was typed (capitals and spaces
     * ignored).
     *
     * @return array<int, array{supplierid: string, suppliername: string}>
     */
    public function supplierSearch(string $q, int $limit = 50): array
    {
        $q = strtolower((string) preg_replace('/\s+/u', '', $q));
        $limit = max(1, min(200, $limit));
        try {
            $like = '%' . $q . '%';
            $stmt = $this->db->pdo->prepare(
                "SELECT `supplierid`, `suppliername` FROM `" . self::SUPPLIER_TABLE . "`
                 WHERE LOWER(REPLACE(`supplierid`, ' ', '')) LIKE ? OR LOWER(REPLACE(`suppliername`, ' ', '')) LIKE ?
                 ORDER BY CASE WHEN ? IN (LOWER(REPLACE(`supplierid`, ' ', '')), LOWER(REPLACE(`suppliername`, ' ', ''))) THEN 0
                   WHEN LOWER(REPLACE(`supplierid`, ' ', '')) LIKE ? OR LOWER(REPLACE(`suppliername`, ' ', '')) LIKE ? THEN 1 ELSE 2 END,
                   `suppliername`, `supplierid` LIMIT {$limit}"
            );
            $stmt->execute([$like, $like, $q, $q . '%', $q . '%']);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /** The supplier ID as `5v_supplier` stores it, or null when there is no such supplier. */
    public function supplierId(string $id): ?string
    {
        $id = strtolower((string) preg_replace('/\s+/u', '', $id));
        if ($id === '') {
            return null;
        }
        try {
            $stmt = $this->db->pdo->prepare(
                "SELECT `supplierid` FROM `" . self::SUPPLIER_TABLE . "` WHERE LOWER(REPLACE(`supplierid`, ' ', '')) = ? LIMIT 1"
            );
            $stmt->execute([$id]);
            $found = $stmt->fetchColumn();
            return $found === false ? null : (string) $found;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    // ---------------------------------------------------------------- Saving

    /**
     * Applies the form's rules to fields about to be written, whatever the
     * form sent: codes cleaned, Stage 2's plug details read from plugdetails
     * (never taken as sent), the supplier checked against `5v_supplier`, Stock
     * only "Yes" or "No", empty Notes fields "n/a". $current is the stored
     * record, for an update.
     *
     * $manual: a stored record changed on Edit, Edit all or Duplicate's grid
     * (user, 2026-11-24). Its plug details stay as stored, not read again
     * from plugdetails / apref, unless another Cross Ref No is picked or the same
     * one is picked again ($data's repick: plugdetails', repick_ap: apref's).
     * The MANUAL_FIELDS it names were typed over: each keeps what was typed.
     *
     * $typed: the same on Create (user, 2026-12-08): the automatic boxes the
     * user typed over, kept as typed whatever plugdetails or apref says.
     *
     * $data's by_hand: Stage 2's Lookup Type Manual (user, 2026-11-24), on
     * Create and Edit - the Cross Ref No and every plug box are typed, and
     * saved as typed: neither plugdetails nor apref is asked. An empty Stock
     * is No.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @param list<string>|null $manual
     * @param list<string> $typed
     * @return array{fields: array<string, string>, error: string|null}
     */
    public function prepare(array $data, ?array $current = null, ?array $manual = null, array $typed = []): array
    {
        $keep = $manual !== null && $current !== null;
        // The automatic boxes typed over: Edit's $manual, or Create's $typed.
        $over = $keep ? array_values($manual) : array_values($typed);
        $f = [];
        foreach (self::COLUMNS as $c) {
            if (!array_key_exists($c, $data)) {
                continue;
            }
            $v = trim((string) preg_replace('/\s+/u', ' ', (string) $data[$c]));
            $f[$c] = in_array($c, self::CODES, true) ? self::code($v) : $v;
        }
        // Read-only: insert() gives a new record its Plug Fam Ref (and famref,
        // its copy), and no form (Stage 1, Edit, Duplicate's copy) can send another.
        unset($f['plugfamref'], $f['famref'], $f['vfamlen'], $f['vinyear']);
        // VFAMLEN is never typed: it comes from 3v_supplementary.
        if (array_key_exists('vfam', $f) && !($keep && $f['vfam'] === self::code((string) ($current['vfam'] ?? '')))) {
            $f['vfamlen'] = $this->vfamlenFor($f['vin'] ?? (string) ($current['vin'] ?? ''), $f['vfam']);
        }
        // Nor is the VIN Year: the vehicle's, from 3v_supplementary. The same
        // VIN at the same VFAM Ref keeps the one saved: a new year reaches it
        // when its record is ticked for it (user, 2026-11-24: "only the
        // selected records should be synchronized"). A vehicle that table has
        // no year for keeps the one saved; another VIN has none.
        if (array_key_exists('vin', $f) || array_key_exists('vfamref', $f)) {
            $wasVin = (string) ($current['vin'] ?? '');
            $nowVin = $f['vin'] ?? self::code($wasVin);
            $nowRef = (string) ($f['vfamref'] ?? $current['vfamref'] ?? '');
            $moved = $current === null || !self::sameVin($nowVin, $wasVin)
                || strcasecmp(trim($nowRef), trim((string) ($current['vfamref'] ?? ''))) !== 0;
            // On Edit one without a year takes it from the pop-up, ticked (user, 2026-11-25).
            if ($moved || (!$keep && trim((string) ($current['vinyear'] ?? '')) === '')) {
                $year = $this->vinYearOf($nowVin, $nowRef, (string) ($f['vfam'] ?? $current['vfam'] ?? ''));
                if ($year !== '' || $current === null || !self::sameVin($nowVin, $wasVin)) {
                    $f['vinyear'] = $year;
                }
            }
        }
        // comment and note keep their line breaks.
        foreach (['comment', 'note'] as $c) {
            if (array_key_exists($c, $data)) {
                $f[$c] = trim((string) $data[$c]);
            }
        }

        if (array_key_exists('vin', $f) && $f['vin'] === '') {
            return ['fields' => [], 'error' => 'Enter the VIN — every plug master record needs one.'];
        }

        // Stage 2's plug details come from the plugdetails row picked, whatever
        // the form sent — only the Cross Ref No is picked, and only from that
        // row's plugs (or left as the record already holds it). OEM Flag
        // follows the pick (famlineFields()). A VIN plugdetails does not have
        // keeps the plug details it has: Stage 2 also carries the supplier
        // and Stock, and saving those must not wipe them.
        $plugCols = array_merge(array_keys(self::FAMLINE_FIELDS), ['crossrefno', 'oemflag']);
        $stored = trim((string) ($current['crossrefno'] ?? ''));
        // The plug is the stored one, not picked again: its details stay.
        $samePlug = $keep && (!array_key_exists('crossrefno', $f) || $f['crossrefno'] === $stored);
        $byHand = !empty($data['by_hand']);
        if ($byHand) {
            foreach (array_merge(['crossrefno'], self::MANUAL_FIELDS) as $c) {
                if (isset($f[$c]) && mb_strlen($f[$c]) > self::TEXT_MAX) {
                    return ['fields' => [], 'error' => "{$c} is longer than " . self::TEXT_MAX . ' characters.'];
                }
                if (isset($f[$c], self::MANUAL_COPIES[$c])) {
                    $f[self::MANUAL_COPIES[$c]] = $f[$c];
                }
            }
            if (array_key_exists('stock', $f) && $f['stock'] === '') {
                $f['stock'] = 'No';
            }
        }
        if ($samePlug && !$byHand && empty($data['repick'])) {
            foreach ($plugCols as $c) {
                unset($f[$c]);
            }
        }
        if ($samePlug && !$byHand && empty($data['repick_ap'])) {
            foreach (self::AUTOPLUS_FIELDS as $c) {
                unset($f[$c]);
            }
        }
        if (!$byHand && array_intersect($plugCols, array_keys($f))) {
            $cross = trim((string) ($f['crossrefno'] ?? ''));
            $typedOem = self::code((string) ($f['oemno'] ?? ''));
            foreach ($plugCols as $c) {
                unset($f[$c]);
            }
            $vin = $f['vin'] ?? self::code((string) ($current['vin'] ?? ''));
            $vfam = (string) ($f['vfam'] ?? ($current['vfam'] ?? ''));
            $famId = (int) ($data['famline_id'] ?? 0);
            // Typed by hand: the search found nothing, so the form sends the
            // number as both OEM No and Cross Ref No, from no row. It holds
            // only while plugdetails really does not have it.
            if ($famId === 0 && $cross !== '' && self::code($cross) === $typedOem) {
                if ($cross !== $stored && $this->famlineSearch($cross)['match']) {
                    return ['fields' => [], 'error' => "\"{$cross}\" is in plugdetails — pick it in the Original OEM Number box."];
                }
                $f = array_merge($f, self::famlineFields([], $cross), ['oemno' => $typedOem, 'oem_no' => $typedOem]);
                $famId = -1;
            }
            $rows = $famId === -1 ? [] : $this->famlineRows($vin, $vfam)['rows'];
            $row = $famId === -1 ? null : self::pickFamlineRow($rows, $cross, $famId, (string) ($current['oem_no'] ?? ''), $stored);
            // The search reaches every row, so the one picked may be another vehicle's.
            if ($row === null && $famId > 0) {
                $row = $this->famlineById($famId);
            }
            if ($famId > 0 && $row === null) {
                return ['fields' => [], 'error' => "That plug is not one of plugdetails' plugs for VIN {$vin} — pick one in the Original OEM Number box."];
            }
            if ($row !== null) {
                $choices = array_column(self::famlineOptions($row), 'value');
                // The row's own OEM number is a Cross Ref No too: Stage 2's
                // Original OEM Number (user, 2026-11-17).
                $ownOem = trim((string) ($row['oem_no'] ?? ''));
                if ($ownOem !== '' && self::code($cross) === self::code($ownOem)) {
                    $choices[] = $cross;
                }
                if ($cross !== '' && ($cross !== $stored || $famId > 0) && !in_array($cross, $choices, true)) {
                    return ['fields' => [], 'error' => "Cross Ref No \"{$cross}\" is not one of plugdetails' plugs for VIN {$vin} — pick one in the Original OEM Number box."];
                }
                // OEM No is the plugdetails row's oem_no, by whatever Lookup Type
                // the row was found (user, 2026-11-16): NGK OEM Lookup BPR6E-11
                // maps to its plugdetails row, whose oem_no 1881111061 is the OEM
                // No - not BPR6E-11 itself, nor the OEMS table's number. Read
                // from the row, not taken from the form.
                $f = array_merge($f, self::famlineFields($row, $cross));
            } elseif ($famId !== -1 && $cross !== $stored) {
                return ['fields' => [], 'error' => $rows === []
                    ? "VIN {$vin} is not in plugdetails. Pick the plug in Stage 2 by Lookup Type."
                    : "Cross Ref No \"{$cross}\" is not one of plugdetails' plugs for VIN {$vin} — pick it in the Original OEM Number box, or by Lookup Type (Switch to manual)."];
            }
        }

        // Stage 3's automatic fields come from the apref row of the Cross
        // Ref No, whatever the form sent: when Stage 3 is saved, and when a
        // Stage 2 save picks another Cross Ref No (so they never describe the
        // old plug). Specific Price and Preference are typed and kept. With no
        // Cross Ref No at all there is nothing to work from: what the record
        // holds stays (records saved before Stage 3 existed).
        $newCross = array_key_exists('crossrefno', $f) ? trim((string) $f['crossrefno']) : $stored;
        $crossMoved = $current !== null && array_key_exists('crossrefno', $f) && $newCross !== $stored;
        if (!$byHand && (array_intersect(self::AUTOPLUS_FIELDS, array_keys($f)) || $crossMoved)) {
            // What a gap apref leaves is filled from: the stored record on
            // the same plug, or - a new record (Duplicate's copy) - the values
            // it was sent with.
            $base = $current === null ? array_merge($f, ['crossrefno' => $newCross]) : ($crossMoved ? null : $current);
            foreach (self::AUTOPLUS_FIELDS as $c) {
                unset($f[$c]);
            }
            if ($newCross !== '') {
                $f = array_merge($f, $this->autoplusFields($newCross, $base));
            }
        }

        // Typed over on Create or Edit: kept as typed, whatever plugdetails or apref says.
        foreach (array_intersect(self::MANUAL_FIELDS, $over) as $c) {
            if (!array_key_exists($c, $data)) {
                continue;
            }
            $v = trim((string) preg_replace('/\s+/u', ' ', (string) $data[$c]));
            $v = in_array($c, self::CODES, true) ? self::code($v) : $v;
            if (mb_strlen($v) > self::TEXT_MAX) {
                return ['fields' => [], 'error' => "{$c} is longer than " . self::TEXT_MAX . ' characters.'];
            }
            $f[$c] = $v;
            if (isset(self::MANUAL_COPIES[$c])) {
                $f[self::MANUAL_COPIES[$c]] = $v;
            }
        }
        // An AF Part No typed on Edit (user, 2026-12-07: "when I enter the AF
        // Part No, e.g. BDPR5F-11, automatically fetch the price"): its own
        // price, not the one apref's AF Part No has - unless Price was typed
        // too. One the price history does not list keeps the price it has: the
        // box's, as the form shows it (user, 2026-12-10).
        $typedAf = in_array('afpartno', $over, true) && array_key_exists('afpartno', $data);
        if ($typedAf && !in_array('price', $over, true)) {
            $p = ($f['afpartno'] ?? '') !== '' ? $this->priceFor((string) $f['afpartno'], (string) ($f['probrand'] ?? '')) : null;
            if ($p !== null && $p['price'] !== '') {
                $f['price'] = $p['price'];
            } elseif (array_key_exists('price', $data)) {
                $f['price'] = trim((string) $data['price']);
                if (mb_strlen($f['price']) > self::TEXT_MAX) {
                    return ['fields' => [], 'error' => 'price is longer than ' . self::TEXT_MAX . ' characters.'];
                }
            } else {
                unset($f['price']);
            }
            if ($p !== null && trim((string) ($f['probrand'] ?? '')) === '' && !in_array('probrand', $over, true)) {
                $f['probrand'] = $p['probrand'];
            }
            // Found with its price: in stock, unless Stock was chosen too. Not
            // found, Stock stays as it is (user, 2026-12-10).
            if ($p !== null && $p['price'] !== '' && !in_array('stock', $over, true)) {
                $f['stock'] = 'Yes';
            }
        }

        if (isset($f['supplierid']) && $f['supplierid'] !== '') {
            $id = $this->supplierId($f['supplierid']);
            if ($id === null) {
                return ['fields' => [], 'error' => "There is no supplier \"{$f['supplierid']}\" in the 5v_supplier table."];
            }
            $f['supplierid'] = $id;
        }

        if (array_key_exists('stock', $f)) {
            $stock = self::stockValue($f['stock']);
            if ($stock === null) {
                return ['fields' => [], 'error' => $f['stock'] === ''
                    ? 'Choose Yes or No for Stock.'
                    : "Stock must be Yes or No — \"{$f['stock']}\" is not accepted."];
            }
            $f['stock'] = $stock;
        }

        foreach (self::STAGE_FIELDS[self::NOTES_STAGE] as $c) {
            if (array_key_exists($c, $f) && $f[$c] === '') {
                // Personnel, Note and Data Source emptied keep what is stored
                // (see stampFor()); the rest are n/a.
                if (in_array($c, self::STAMP_FIELDS, true)) {
                    unset($f[$c]);
                } else {
                    $f[$c] = self::NOTES_EMPTY;
                }
            }
        }
        return ['fields' => $f, 'error' => null];
    }

    /**
     * Personnel, Note and Data Source for a save: the ones blank or n/a
     * (in $fields if it sets them, else in the stored record) get the user
     * saving, $note and DATASOURCE_DEFAULT. A real value is never replaced.
     *
     * @param array<string, mixed>|null $current the stored record, null when new
     * @param array<string, mixed> $fields what the save sets
     * @return array<string, string> the fields to add
     */
    public static function stampFor(?array $current, array $fields, string $user, string $note = self::NOTE_ADDED): array
    {
        $want = ['personel' => trim($user), 'note' => $note, 'datasource' => self::DATASOURCE_DEFAULT];
        $out = [];
        foreach ($want as $c => $v) {
            $have = trim((string) ($fields[$c] ?? $current[$c] ?? ''));
            if ($v !== '' && ($have === '' || strcasecmp($have, self::NOT_APPLICABLE) === 0)) {
                $out[$c] = $v;
            }
        }
        return $out;
    }

    /**
     * A vehicle's VFAMLEN: its 3v_supplementary record's. A VIN that table does
     * not have (Stage 1 typed in) has nothing to fetch, so the VFAM's own length.
     */
    private function vfamlenFor(string $vin, string $vfam): string
    {
        if ($vfam === '') {
            return '';
        }
        $code = VinDetail::searchCode($vin);
        if ($code !== '') {
            try {
                [$match, $args] = VinDetail::codeMatch('vin', $code);
                $stmt = $this->db->pdo->prepare("SELECT `vfam`, `vfamlen` FROM `3v_supplementary` WHERE {$match} ORDER BY `id` DESC LIMIT 100");
                $stmt->execute($args);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $len = trim((string) ($row['vfamlen'] ?? ''));
                    if ($len !== '' && self::code((string) ($row['vfam'] ?? '')) === self::code($vfam)) {
                        return $len;
                    }
                }
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
            }
        }
        return (string) mb_strlen($vfam);
    }

    /**
     * One stage's Save on the Create form (and an Edit section's). Stage 1
     * creates the record (or updates it, once it has an id); stages 2-3
     * update a record that exists, so nothing past Stage 1 can be saved first.
     *
     * Stage 2 is the plug from the VIN's plugdetails row: it needs a Cross Ref No.
     *
     * Stage 1 never saves a VIN another record already has: `existing` then
     * lists those records, for the "VIN already exists" popup.
     *
     * $edit (the Edit form, user 2026-11-24; null on Create): manual, the
     * automatic boxes typed over (prepare()); sync, the other records ticked
     * to take Stage 1's changes ({plugmaster: [{id, sig}], supplementary:
     * [{id, sig}]}); supp_ok, whether this user may change Supplementary.
     * The record and the ticked ones are written together, or none of them;
     * one changed by someone else since it was listed is left and reported.
     *
     * $typed (Create only): the automatic boxes typed over (prepare()).
     *
     * @param array<string, mixed> $data
     * @param array{manual?: list<string>, sync?: array<string, mixed>, supp_ok?: bool}|null $edit
     * @param list<string> $typed
     * @return array{ok: bool, id: int|null, created: bool, record: array<string, mixed>|null, error: string|null, existing?: array<int, array<string, mixed>>, synced?: array<string, mixed>}
     */
    public function saveStage(int $stage, int $id, array $data, string $user = '', ?array $edit = null, array $typed = []): array
    {
        $fail = static fn (string $msg, array $existing = []): array => ['ok' => false, 'id' => null, 'created' => false, 'record' => null, 'error' => $msg]
            + ($existing ? ['existing' => $existing] : []);
        if (!isset(self::STAGE_FIELDS[$stage])) {
            return $fail('Unknown stage — Plug Master has stages 1 (Vehicle) and 2 (Plug Details).');
        }
        $current = $id > 0 ? $this->find($id) : null;
        if ($id > 0 && $current === null) {
            return $fail("Plug master #{$id} no longer exists — start again from Stage 1.");
        }
        if ($stage > 1 && $current === null) {
            return $fail('Save Stage 1 (Vehicle) first — the later stages are added to the record it creates.');
        }

        // Only this stage's fields; every one of them is written, empty or not.
        $mine = [];
        foreach (self::STAGE_FIELDS[$stage] as $c) {
            $mine[$c] = (string) ($data[$c] ?? '');
        }
        // Which line of the Cross-Reference Lookup was picked: a plug can be on several.
        if ($stage === 2) {
            $mine['famline_id'] = (string) ($data['famline_id'] ?? '');
            $mine['repick'] = !empty($data['repick']);
            $mine['repick_ap'] = !empty($data['repick_ap']);
            $mine['by_hand'] = !empty($data['by_hand']);
        }
        if ($stage === 1 && self::code($mine['vin']) === '') {
            return $fail('Enter the VIN before saving Stage 1.');
        }
        // Create, a vehicle 3v_supplementary has no year for: the VIN Year typed.
        $typedYear = $stage === 1 && $edit === null ? trim((string) ($data['vinyear'] ?? '')) : '';
        if ($typedYear !== '' && preg_match('/^(19|20)\d{2}$/', $typedYear) !== 1) {
            return $fail('VIN Year must be a 4-digit year, such as 2015.');
        }
        // Edit, a record that never had a plug: its other boxes are saved without one.
        $noPlugYet = $edit !== null && $current !== null && trim((string) ($current['crossrefno'] ?? '')) === '';
        if ($stage === 2 && trim($mine['crossrefno']) === '' && !$noPlugYet) {
            return $fail(!empty($mine['by_hand'])
                ? 'Type the number in the Manual box before saving Stage 2.'
                : 'Pick a plug in the Original OEM Number box before saving Stage 2.');
        }

        $edit = $current === null ? null : $edit;
        $prep = $this->prepare($mine, $current, $edit === null ? null : array_values((array) ($edit['manual'] ?? [])), $edit === null ? $typed : []);
        if ($prep['error'] !== null) {
            return $fail($prep['error']);
        }
        // Supplementary's year, when it has one, is the one kept.
        if ($typedYear !== '' && trim((string) ($prep['fields']['vinyear'] ?? '')) === '') {
            $prep['fields']['vinyear'] = $typedYear;
        }
        $sync = $edit !== null && $stage === 1 ? (array) ($edit['sync'] ?? []) : [];
        $vin = (string) ($prep['fields']['vin'] ?? '');
        $ref = (string) ($prep['fields']['vfamref'] ?? '');
        // Only a new record, or a Stage 1 that changes its VIN or VFAM Ref, can clash.
        $checkVin = $stage === 1 && ($current === null || !self::sameVinRef($current, $vin, $ref));
        $prep['fields'] = self::stampFor($current, $prep['fields'], $user) + $prep['fields'];
        // Both before the transaction: they may read or align tables of their own.
        $supp = $sync !== [] ? new VinDetail() : null;
        return $this->withVinLock(function () use ($fail, $checkVin, $vin, $ref, $current, $id, $prep, $edit, $sync, $supp): array {
            if ($checkVin) {
                // Edit moving a record to another VIN: one of its Duplicate
                // copies may be there already, under another FamRef.
                $clash = $edit !== null && !self::sameVin((string) $current['vin'], $vin)
                    ? $this->famRefClash($vin, $ref, (string) $current['plugfamref'], $id)
                    : $this->vinRefClash($vin, $ref, $current === null ? 0 : $id);
                if ($clash !== null) {
                    return $fail($clash['error'], $clash['existing']);
                }
            }
            if ($current === null) {
                $newId = $this->insert($prep['fields'] + array_fill_keys(self::STAGE_FIELDS[self::NOTES_STAGE], self::NOTES_EMPTY));
                return $newId === null
                    ? $fail('The record could not be saved.')
                    : ['ok' => true, 'id' => $newId, 'created' => true, 'record' => $this->find($newId), 'error' => null];
            }
            if ($supp === null) {
                return $this->write($id, $prep['fields'])
                    ? ['ok' => true, 'id' => $id, 'created' => false, 'record' => $this->find($id), 'error' => null]
                    : $fail('The record could not be saved.');
            }
            $res = $this->writeWithTicks($current, $prep['fields'], $id, $sync, !empty($edit['supp_ok']), $supp);
            return $res['error'] !== null
                ? $fail($res['error'])
                : ['ok' => true, 'id' => $id, 'created' => false, 'record' => $this->find($id), 'error' => null, 'synced' => $res['synced']];
        });
    }

    /**
     * A plug master record and the records ticked to take its changes,
     * written together or not at all (applySync()).
     *
     * @param array<string, mixed> $current the record before the save
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $sync
     * @return array{error: string|null, synced: array<string, mixed>|null}
     */
    private function writeWithTicks(array $current, array $fields, int $id, array $sync, bool $suppOk, VinDetail $vd): array
    {
        $pdo = $this->db->pdo;
        try {
            $pdo->beginTransaction();
            if (!$this->write($id, $fields)) {
                throw new \RuntimeException('The record could not be saved.');
            }
            $synced = $this->applySync($current, $fields, $id, $sync, $suppOk, $vd);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            return ['error' => 'Nothing was saved: ' . ($e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage() : 'the records could not be updated together.'), 'synced' => null];
        }
        // New makes and models reach the lookup lists, as Supplementary's own save does.
        foreach ($synced['learn'] as $sid => $row) {
            LookupLearner::learn($row, (int) $sid);
        }
        unset($synced['learn']);
        return ['error' => null, 'synced' => $synced];
    }

    // ------------------------------------- Edit: the vehicle's other records

    /** The same VIN, a mark around it, hyphens, spaces and capitals aside. */
    private static function sameVin(string $a, string $b): bool
    {
        return VinDetail::searchCode(VinDetail::bareVin($a)) === VinDetail::searchCode(VinDetail::bareVin($b));
    }

    /**
     * Another record of this VIN at this VFAM Ref with this very FamRef.
     *
     * @return array{error: string, existing: array<int, array<string, mixed>>}|null
     */
    private function famRefClash(string $vin, string $vfamref, string $famref, int $exceptId): ?array
    {
        $all = $this->recordsWithVin($vin, $exceptId);
        foreach ($all as $r) {
            if (strcasecmp(trim((string) $r['vfamref']), trim($vfamref)) === 0 && trim((string) $r['plugfamref']) === trim($famref)) {
                return [
                    'error' => "VIN already exists — VIN {$vin} at VFAM Ref {$vfamref}, FamRef {$famref} is plug master #{$r['id']}.",
                    'existing' => $all,
                ];
            }
        }
        return null;
    }

    /** A mapped field as it is compared. */
    private static function syncNorm(string $field, string $v): string
    {
        if ($field === 'vin') {
            return VinDetail::searchCode(VinDetail::bareVin($v));
        }
        return $field === 'vfam' ? self::code($v) : trim($v);
    }

    /**
     * Stage 1's mapped fields that differ from the stored record's.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $new
     * @return array<string, array{from: string, to: string}>
     */
    private static function syncChanges(array $current, array $new): array
    {
        $out = [];
        foreach (array_keys(self::SYNC_FIELDS) as $f) {
            if (!array_key_exists($f, $new)) {
                continue;
            }
            $from = trim((string) ($current[$f] ?? ''));
            $to = trim((string) $new[$f]);
            if (self::syncNorm($f, $from) !== self::syncNorm($f, $to)) {
                $out[$f] = ['from' => $from, 'to' => $to];
            }
        }
        return $out;
    }

    /** Whether a VIN starts with a VFAM; `*` / `#` in it stand for any character. */
    private static function vinFits(string $vin, string $vfam): bool
    {
        $v = VinDetail::searchCode(VinDetail::bareVin($vin));
        $f = VinDetail::searchCode($vfam);
        if ($v === '' || $f === '') {
            return true;
        }
        for ($i = 0, $n = strlen($f); $i < $n; $i++) {
            if ($f[$i] !== '*' && $f[$i] !== '#' && ($v[$i] ?? '') !== $f[$i]) {
                return false;
            }
        }
        return true;
    }

    /**
     * A record of either table as the list compares it: the mapped fields
     * under 3P_plugmaster's names, its id and (Plug Master) its FamRef.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function syncRow(array $row, bool $supp): array
    {
        $out = ['id' => (string) $row['id'], 'plugfamref' => $supp ? '' : trim((string) $row['plugfamref'])];
        foreach (self::SYNC_FIELDS as $f => $col) {
            $out[$f] = trim((string) ($row[$supp ? $col : $f] ?? ''));
        }
        // Read-only on Plug Master: only offered from Supplementary (suppSet()).
        $out['vinyear'] = trim((string) ($row['vinyear'] ?? ''));
        return $out;
    }

    /** What a listed record held, so one changed since is noticed on save. */
    private static function syncSig(array $row): string
    {
        return md5((string) json_encode(array_intersect_key($row, self::SYNC_FIELDS + ['vinyear' => ''])));
    }

    /**
     * What a record would take of the changes: never an empty value; the VIN
     * only where the record has the old one; the VFAM Ref only where it has
     * the old one; a VFAM only where its VIN starts with it (or did not with
     * the VFAM it has, so there is no telling).
     *
     * @param array<string, string> $row
     * @param array<string, string> $from the edited record as stored
     * @param array<string, array{from: string, to: string}> $changes
     * @return array<string, array{from: string, to: string}>
     */
    private static function syncSet(array $row, array $from, array $changes): array
    {
        $ownVin = self::sameVin($row['vin'], $from['vin']);
        $out = [];
        foreach ($changes as $f => $c) {
            if ($c['to'] === '' || self::syncNorm($f, $row[$f]) === self::syncNorm($f, $c['to'])) {
                continue;
            }
            if ($f === 'vin' && !$ownVin) {
                continue;
            }
            if ($f === 'vfamref' && strcasecmp($row['vfamref'], $from['vfamref']) !== 0) {
                continue;
            }
            $out[$f] = ['from' => $row[$f], 'to' => $c['to']];
        }
        if (isset($out['vfam'])) {
            $vin = $out['vin']['to'] ?? $row['vin'];
            if (!self::vinFits($vin, $out['vfam']['to']) && self::vinFits($row['vin'], $row['vfam'])) {
                unset($out['vfam'], $out['vfamlen']);
            }
        }
        return $out;
    }

    /**
     * Why a record cannot take its change ('' when it can): another record
     * is already that VIN at that VFAM Ref (and, in Plug Master, FamRef).
     *
     * @param array<string, string> $row
     * @param array<string, array{from: string, to: string}> $set
     * @param array<string, string>|null $main the edited record as it will be
     */
    private function syncBlock(array $row, array $set, bool $supp, ?array $main = null): string
    {
        if (!isset($set['vin']) && !isset($set['vfamref'])) {
            return '';
        }
        $vin = $set['vin']['to'] ?? $row['vin'];
        $ref = $set['vfamref']['to'] ?? $row['vfamref'];
        if (!$supp) {
            if ($main !== null && self::sameVin($main['vin'], $vin) && strcasecmp($main['vfamref'], $ref) === 0 && $main['plugfamref'] === $row['plugfamref']) {
                return "the record being edited is that VIN at Ref {$ref}, FamRef {$row['plugfamref']}";
            }
            $clash = $this->famRefClash($vin, $ref, $row['plugfamref'], (int) $row['id']);
            if ($clash === null) {
                return '';
            }
            foreach ($clash['existing'] as $r) {
                // The record being edited moves away in the same save.
                if (($main === null || (string) $r['id'] !== $main['id'])
                    && strcasecmp(trim((string) $r['vfamref']), $ref) === 0 && trim((string) $r['plugfamref']) === $row['plugfamref']) {
                    return "plug master #{$r['id']} is already that VIN at Ref {$ref}, FamRef {$row['plugfamref']}";
                }
            }
            return '';
        }
        [$match, $args] = VinDetail::codeMatch('vin', VinDetail::searchCode($vin));
        $stmt = $this->db->pdo->prepare("SELECT `id`, `vfamref` FROM `3V_supplementary` WHERE {$match} AND `id` <> ? LIMIT 50");
        $stmt->execute(array_merge($args, [(int) $row['id']]));
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (strcasecmp(trim((string) $r['vfamref']), $ref) === 0) {
                return "Supplementary #{$r['id']} is already that VIN at Ref {$ref}";
            }
        }
        return '';
    }

    /**
     * One table's records of the edited record's vehicle: those of its old
     * VIN and of its new one (first), then the others of its old VFAM.
     *
     * @param array<string, string> $from
     * @return array{rows: list<array<string, string>>, more: bool}
     */
    private function syncRows(bool $supp, array $from, string $newVin, int $id): array
    {
        $table = $supp ? '3V_supplementary' : self::MAIN_TABLE;
        $not = $supp ? 0 : $id;
        $rows = [];
        $more = false;
        $read = function (string $where, array $args, string $by) use (&$rows, &$more, $table, $supp, $not): void {
            $stmt = $this->db->pdo->prepare("SELECT * FROM `{$table}` WHERE ({$where}) AND `id` <> ? ORDER BY `id` LIMIT " . (self::SYNC_MAX + 1));
            $stmt->execute(array_merge($args, [$not]));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                if (isset($rows[$r['id']])) {
                    continue;
                }
                if (count($rows) >= self::SYNC_MAX) {
                    $more = true;
                    return;
                }
                $rows[$r['id']] = self::syncRow($r, $supp) + ['by' => $by];
            }
        };
        foreach (array_unique([$from['vin'], $newVin]) as $i => $v) {
            $code = VinDetail::searchCode(VinDetail::bareVin($v));
            if ($code !== '') {
                [$match, $args] = VinDetail::codeMatch('vin', $code);
                $read($match, $args, $i === 0 ? 'vin' : 'newvin');
            }
        }
        $vfam = VinDetail::searchCode($from['vfam']);
        if ($vfam !== '') {
            [$match, $args] = VinDetail::codeMatch('vfam', $vfam);
            $read($match, $args, 'vfam');
        }
        return ['rows' => array_values($rows), 'more' => $more];
    }

    /**
     * Edit, before Stage 1 is saved (user, 2026-11-24: "display all affected
     * PlugMaster records that may require updating"): what changes on the
     * record, and the records of its vehicle - Plug Master's and
     * 3V_supplementary's - that hold something else, each with what it would
     * take. Writes nothing.
     *
     * @param array<string, mixed> $data Stage 1 as on the form
     * @param list<string> $manual
     * @return array<string, mixed>
     */
    public function syncPreview(int $id, array $data, array $manual): array
    {
        $current = $this->find($id);
        if ($current === null) {
            return ['error' => "Plug master #{$id} no longer exists."];
        }
        $mine = [];
        foreach (self::STAGE_FIELDS[1] as $c) {
            $mine[$c] = (string) ($data[$c] ?? '');
        }
        $prep = $this->prepare($mine, $current, $manual);
        if ($prep['error'] !== null) {
            return ['error' => $prep['error']];
        }
        $changes = self::syncChanges($current, $prep['fields']);
        $out = ['error' => null, 'changes' => $changes, 'plugmaster' => [], 'supplementary' => [], 'more' => false];
        if (array_filter($changes, static fn (array $c): bool => $c['to'] !== '') === []) {
            return $out;
        }
        $from = self::syncRow($current, false);
        $main = $from;
        foreach ($changes as $f => $c) {
            $main[$f] = $c['to'];
        }
        foreach (['plugmaster' => false, 'supplementary' => true] as $key => $supp) {
            $found = $this->syncRows($supp, $from, $main['vin'], $id);
            $out['more'] = $out['more'] || $found['more'];
            foreach ($found['rows'] as $row) {
                $set = self::syncSet($row, $from, $changes);
                if ($set !== []) {
                    $out[$key][] = $row + ['set' => $set, 'sig' => self::syncSig($row), 'blocked' => $this->syncBlock($row, $set, $supp, $supp ? null : $main)];
                }
            }
        }
        return $out;
    }

    /**
     * The ticked records take the changes, inside saveStage()'s transaction.
     * Each is read again, locked, and worked out anew: one no longer of this
     * vehicle, changed since it was listed, or clashing with another record
     * is left as it is and named in `skipped`. A write that fails undoes the
     * whole save.
     *
     * @param array<string, mixed> $current the edited record before the save
     * @param array<string, mixed> $fields  what the save wrote on it
     * @param array<string, mixed> $sync
     * @return array{plugmaster: array<int, array<string, mixed>>, supplementary: array<int, array<string, mixed>>, skipped: list<array{table: string, id: int, why: string}>, learn: array<int, array<string, mixed>>}
     */
    private function applySync(array $current, array $fields, int $id, array $sync, bool $suppOk, VinDetail $vd): array
    {
        $changes = self::syncChanges($current, $fields);
        $from = self::syncRow($current, false);
        $newVin = $changes['vin']['to'] ?? $from['vin'];
        $setOf = static function (array $row) use ($from, $newVin, $changes): array {
            return self::ofVehicle($row, $from, $newVin) ? self::syncSet($row, $from, $changes) : [];
        };
        $out = self::NOTHING_SYNCED;
        $this->takeTicks($out, 'plugmaster', (array) ($sync['plugmaster'] ?? []), $setOf, $id);
        $this->takeTicks($out, 'supplementary', (array) ($sync['supplementary'] ?? []), $setOf, 0,
            $suppOk ? '' : 'your access does not include Supplementary Edit', $vd);
        return $out;
    }

    /** What applySync() and takeSupplementary() start from. */
    private const NOTHING_SYNCED = ['plugmaster' => [], 'supplementary' => [], 'skipped' => [], 'learn' => []];

    /** A record of the edited record's old or new VIN, or of its old VFAM. */
    private static function ofVehicle(array $row, array $from, string $newVin): bool
    {
        return self::sameVin($row['vin'], $from['vin']) || self::sameVin($row['vin'], $newVin)
            || ($from['vfam'] !== '' && VinDetail::searchCode($row['vfam']) === VinDetail::searchCode($from['vfam']));
    }

    /**
     * One table's ticked records, each read again, locked, and worked out
     * anew by $setOf. A tick's `fields` are the values ticked on it; without
     * them it takes all it was offered. Inside the caller's transaction.
     *
     * @param array<string, mixed> $out  added to
     * @param array<int, mixed> $ticks   [{id, sig, fields?}]
     * @param callable(array<string, string>): array<string, array{from: string, to: string}> $setOf
     */
    private function takeTicks(array &$out, string $key, array $ticks, callable $setOf, int $exceptId, string $noAccess = '', ?VinDetail $vd = null): void
    {
        $supp = $key === 'supplementary';
        $seen = [];
        foreach ($ticks as $t) {
            $tid = is_array($t) ? (int) ($t['id'] ?? 0) : 0;
            if ($tid <= 0 || isset($seen[$tid]) || ($exceptId > 0 && $tid === $exceptId) || count($seen) >= self::SYNC_MAX) {
                continue;
            }
            $seen[$tid] = true;
            $skip = static function (string $why) use (&$out, $key, $tid): void {
                $out['skipped'][] = ['table' => $key, 'id' => $tid, 'why' => $why];
            };
            if ($noAccess !== '') {
                $skip($noAccess);
                continue;
            }
            $stmt = $this->db->pdo->prepare('SELECT * FROM `' . ($supp ? '3V_supplementary' : self::MAIN_TABLE) . '` WHERE `id` = ? FOR UPDATE');
            $stmt->execute([$tid]);
            $raw = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($raw === false) {
                $skip('it was deleted meanwhile');
                continue;
            }
            $row = self::syncRow($raw, $supp);
            if (!hash_equals(self::syncSig($row), (string) ($t['sig'] ?? ''))) {
                $skip('it was changed meanwhile');
                continue;
            }
            $set = self::tickedFields($setOf($row), $row, is_array($t['fields'] ?? null) ? $t['fields'] : null);
            if ($set === []) {
                $skip('it has nothing to take');
                continue;
            }
            $why = $this->syncBlock($row, $set, $supp);
            if ($why !== '') {
                $skip($why);
                continue;
            }
            $values = array_map(static fn (array $c): string => $c['to'], $set);
            if (!$supp) {
                if (isset($values['vin']) || isset($values['vfamref'])) {
                    $year = $this->vinYearOf($values['vin'] ?? $row['vin'], $values['vfamref'] ?? $row['vfamref'], $values['vfam'] ?? $row['vfam']);
                    if ($year !== '' || isset($values['vin'])) {
                        $values['vinyear'] = $year;
                    }
                }
                if (!$this->write($tid, $values)) {
                    throw new \RuntimeException("plug master #{$tid} could not be updated.");
                }
            } else {
                $learn = $this->writeSupplementary($raw, $values, $vd ?? new VinDetail());
                if ($learn !== null) {
                    $out['learn'][$tid] = $learn;
                }
            }
            $out[$key][$tid] = $set;
        }
    }

    /**
     * The values ticked on a record. VFAM and VFAMLEN go together, and a VFAM
     * its VIN (ticked or kept) does not start with is not taken.
     *
     * @param array<string, array{from: string, to: string}> $set
     * @param array<string, string> $row
     * @param array<int, mixed>|null $fields null: all of them
     * @return array<string, array{from: string, to: string}>
     */
    private static function tickedFields(array $set, array $row, ?array $fields): array
    {
        if ($fields === null) {
            return $set;
        }
        $out = array_intersect_key($set, array_flip(array_filter($fields, 'is_string')));
        if (isset($set['vfam'], $set['vfamlen'])) {
            if (isset($out['vfam'])) {
                $out['vfamlen'] = $set['vfamlen'];
            } else {
                unset($out['vfamlen']);
            }
        }
        if (isset($out['vfam']) && !self::vinFits($out['vin']['to'] ?? $row['vin'], $out['vfam']['to']) && self::vinFits($row['vin'], $row['vfam'])) {
            unset($out['vfam'], $out['vfamlen']);
        }
        return $out;
    }

    // ------------------------------- Edit: what Supplementary holds by now

    /**
     * The Supplementary record a plug master record is mapped to: its VIN's
     * at its VFAM Ref; a record with no VFAM Ref, the VIN's first.
     *
     * @param array<string, mixed> $rec
     * @return array<string, mixed>|null
     */
    private function suppOf(array $rec): ?array
    {
        $vin = VinDetail::searchCode(VinDetail::bareVin((string) ($rec['vin'] ?? '')));
        if ($vin === '') {
            return null;
        }
        $ref = trim((string) ($rec['vfamref'] ?? ''));
        foreach ($this->vinRecords($vin) as $row) {
            if ($ref === '' || strcasecmp(trim((string) $row['vfamref']), $ref) === 0) {
                return $row;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    private function suppById(int $id): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `id` = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * suppSet(), with the VIN Year of a record that has none: the one
     * Supplementary has for its vehicle (yearFrom()) - on another record of the
     * VIN, or its VFAM's, when not on the one it is mapped to (user,
     * 2026-11-25: "add to the pop").
     *
     * @param array<string, string> $row
     * @param array<string, string> $to the Supplementary record (syncRow())
     * @return array<string, array{from: string, to: string}>
     */
    private function suppSetOf(array $row, array $to): array
    {
        $set = self::suppSet($row, $to);
        if ($row['vinyear'] === '') {
            unset($set['vinyear']);
            $year = $this->vinYearOf($row['vin'], $row['vfamref'], $row['vfam']);
            if ($year !== '') {
                $set['vinyear'] = ['from' => '', 'to' => $year];
            }
        }
        return $set;
    }

    /**
     * The mapped fields, VIN Year among them, in which a plug master record
     * differs from its Supplementary record; nothing for another record. Never
     * an empty value or n/a, and other capitals are no difference.
     *
     * @param array<string, string> $row
     * @param array<string, string> $to the Supplementary record (syncRow())
     * @return array<string, array{from: string, to: string}>
     */
    private static function suppSet(array $row, array $to): array
    {
        if (!self::sameVin($row['vin'], $to['vin']) || ($row['vfamref'] !== '' && strcasecmp($row['vfamref'], $to['vfamref']) !== 0)) {
            return [];
        }
        $out = [];
        foreach (array_merge(array_keys(self::SYNC_FIELDS), ['vinyear']) as $f) {
            $v = $to[$f];
            if ($v === '' || in_array(strtolower($v), ['n/a', 'n/ap', 'na'], true)
                || strcasecmp(self::syncNorm($f, $row[$f]), self::syncNorm($f, $v)) === 0) {
                continue;
            }
            $out[$f] = ['from' => $row[$f], 'to' => $v];
        }
        return $out;
    }

    /**
     * Edit and Edit all, on opening (user, 2026-11-24): Supplementary's
     * records of the vehicles opened that hold other values than Plug Master
     * - a year, a make, a VFAM changed there since - and the plug master
     * records that differ, each with what it would take. Writes nothing.
     *
     * @param list<int> $ids plug master records
     * @return list<array<string, mixed>>
     */
    public function suppChanges(array $ids): array
    {
        $out = [];
        $seen = [];
        foreach ($this->findMany(array_values(array_map('intval', $ids))) as $rec) {
            $vin = (string) $rec['vin'];
            // Records of one VIN + VFAM Ref (its FamRefs) ask the same.
            $same = self::vinKey($vin) . '|' . strtoupper(trim((string) $rec['vfamref'])) . '|' . trim((string) ($rec['vinyear'] ?? ''));
            if (isset($seen[$same])) {
                continue;
            }
            $seen[$same] = true;
            $supp = $this->suppOf($rec);
            if ($supp === null && trim((string) ($rec['vinyear'] ?? '')) === '') {
                // No record at its VFAM Ref: the one its VIN Year is on.
                $from = 0;
                $this->vinYearOf($vin, (string) $rec['vfamref'], (string) $rec['vfam'], $from);
                $supp = $from > 0 ? $this->suppById($from) : null;
            }
            $key = $supp === null ? '' : $supp['id'] . '|' . self::vinKey($vin);
            if ($supp === null || isset($out[$key])) {
                continue;
            }
            $to = self::syncRow($supp, true);
            $own = self::sameVin($vin, $to['vin']);
            $found = $this->syncRows(false, $own ? $to : ['vin' => $vin, 'vfam' => ''], $vin, 0);
            $rows = [];
            foreach ($found['rows'] as $row) {
                $set = self::sameVin($row['vin'], $vin) ? $this->suppSetOf($row, $to) : [];
                if ($set !== []) {
                    $rows[] = ['by' => 'vehicle'] + $row + ['set' => $set, 'sig' => self::syncSig($row), 'blocked' => $this->syncBlock($row, $set, false)];
                }
            }
            $out[$key] = ['supp_id' => (int) $supp['id'], 'supp_sig' => self::syncSig($to), 'vin' => $own ? $to['vin'] : $vin, 'vfamref' => $own ? $to['vfamref'] : trim((string) $rec['vfamref']), 'plugmaster' => $rows, 'more' => $found['more']];
        }
        return array_values(array_filter($out, static fn (array $e): bool => $e['plugmaster'] !== []));
    }

    /**
     * The ticked plug master records take their Supplementary record's
     * values, all together or none. One changed since it was listed is left
     * as it is and named in `skipped`; a Supplementary record changed since
     * is not taken at all.
     *
     * @param array<int, mixed> $list [{supp_id, supp_sig, plugmaster: [{id, sig, fields?}]}]
     * @return array{error: string|null, synced: array<string, mixed>|null, from: array<int, int>} from: plug master id => Supplementary id
     */
    public function takeSupplementary(array $list): array
    {
        return $this->withVinLock(function () use ($list): array {
            $pdo = $this->db->pdo;
            $synced = self::NOTHING_SYNCED;
            $from = [];
            try {
                $pdo->beginTransaction();
                foreach (array_slice($list, 0, 100) as $e) {
                    $sid = is_array($e) ? (int) ($e['supp_id'] ?? 0) : 0;
                    $stmt = $pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `id` = ? FOR UPDATE');
                    $stmt->execute([$sid]);
                    $supp = $stmt->fetch(\PDO::FETCH_ASSOC);
                    $to = $supp === false ? null : self::syncRow($supp, true);
                    if ($to === null || !hash_equals(self::syncSig($to), (string) ($e['supp_sig'] ?? ''))) {
                        throw new \RuntimeException("Supplementary #{$sid} was changed meanwhile. Open the record again.");
                    }
                    $had = $synced['plugmaster'];
                    $this->takeTicks($synced, 'plugmaster', (array) ($e['plugmaster'] ?? []), fn (array $row): array => $this->suppSetOf($row, $to), 0);
                    foreach (array_keys(array_diff_key($synced['plugmaster'], $had)) as $pid) {
                        $from[(int) $pid] = $sid;
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                Debug::record(__METHOD__, $e);
                return ['error' => 'Nothing was updated: ' . ($e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage() : 'the records could not be updated together.'), 'synced' => null, 'from' => []];
            }
            unset($synced['learn']);
            return ['error' => null, 'synced' => $synced, 'from' => $from];
        });
    }

    /**
     * One 3V_supplementary record's mapped columns, with what follows from
     * them as Supplementary's own save works it out: Make / Model Code, the
     * Engine Description and Displacement (cylinders), Generation Length.
     * Nothing else of the record is touched.
     *
     * @param array<string, mixed> $raw
     * @param array<string, string> $values by 3P_plugmaster's names
     * @return array<string, mixed>|null what the lookup lists learn (a make or model changed)
     */
    private function writeSupplementary(array $raw, array $values, VinDetail $vd): ?array
    {
        $set = [];
        foreach ($values as $f => $v) {
            $set[self::SYNC_FIELDS[$f]] = $v;
        }
        $names = isset($set['make']) || isset($set['model']);
        if ($names) {
            // A model is matched within its make, so both are looked up.
            $canon = LookupLearner::canonicalize(['make' => $set['make'] ?? $raw['make'], 'model' => $set['model'] ?? $raw['model']]);
            $set = array_merge($set, array_intersect_key($canon, $set));
        }
        if (isset($set['genfr']) || isset($set['gento'])) {
            $lo = trim((string) ($set['genfr'] ?? $raw['genfr']));
            $hi = trim((string) ($set['gento'] ?? $raw['gento']));
            if (preg_match('/^\d{4}$/', $lo) && preg_match('/^\d{4}$/', $hi) && (int) $hi >= (int) $lo) {
                $set['genlen'] = (string) ((int) $hi - (int) $lo + 1);
            }
        }
        [, $auto] = LookupLearner::applyAuto($set, array_merge($raw, $set), (int) $raw['id'], 's', []);
        $follow = array_merge($names ? ['makecode', 'modelcode'] : [],
            isset($set['engineCylinders']) ? ['engdesc', 'DisplacementCC', 'displacementL'] : []);
        $set += array_intersect_key($auto, array_flip($follow));
        if (!$vd->updateSupplementary((int) $raw['id'], $set)) {
            throw new \RuntimeException("Supplementary #{$raw['id']} could not be updated.");
        }
        return !$names ? null : array_intersect_key(array_merge($raw, $set), array_flip(['make', 'model', 'makecode', 'modelcode']));
    }

    /**
     * One box searches VIN, VFAM, OEM No and AF Part No (partial matches).
     * Empty lists the newest records. Newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $q, int $limit = 50): array
    {
        $in = VinDetail::vinInput($q);
        $q = self::code($q);
        $limit = max(1, min(500, $limit));
        // Nothing searched for, nothing returned: no unfiltered "every
        // record" list, for Reports or anything else.
        if ($q === '') {
            return [];
        }
        try {
            // One whole VIN or several: exactly those VINs, never "contains"
            // (VinDetail::vinInput(), user 2026-11-17).
            if ($in['exact']) {
                if ($in['ids'] === []) {
                    return [];
                }
                [$match, $args] = VinDetail::exactVinsSql('vin', $in['ids']);
                $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::MAIN_TABLE . "` WHERE {$match} ORDER BY `id` DESC LIMIT {$limit}");
                $stmt->execute($args);
                return $stmt->fetchAll(\PDO::FETCH_ASSOC);
            }
            $like = '%' . $q . '%';
            // VIN and VFAM: one family, as every VIN / VFAM box (user,
            // 2026-11-19; VinDetail::familySql()) - no "contains", which
            // listed VINs of other VFAMs. Part numbers: as written, partly.
            [$family, $familyArgs] = VinDetail::familySql($q, ['vin'], 'vfam', self::MAIN_TABLE);
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::MAIN_TABLE . "` WHERE {$family} OR " . self::codeSql('oemno') . ' LIKE ? OR ' . self::codeSql('afpartno') . " LIKE ?
                 ORDER BY `id` DESC LIMIT {$limit}"
            );
            $stmt->execute(array_merge($familyArgs, [$like, $like]));
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Edit / Duplicate: records by VIN and/or VFAM (both given = both must
     * match), ignoring case and spaces — the rule
     * VinDetail::searchSupplementary() follows. A whole VIN or chassis number
     * (VinDetail::isVehicleId()) finds only that vehicle's own records, never
     * others of its family, and nothing when it has none; anything else finds
     * the family (VinDetail::familySql()).
     *
     * @return list<array<string, mixed>>
     */
    public function searchVehicle(string $vin, string $vfam, int $limit = 50): array
    {
        // A whole VIN pasted into the VFAM box is that vehicle, as typed in
        // the VIN box would be.
        if (trim($vin) === '' && VinDetail::vinInput($vfam)['ids'] !== [] && VinDetail::vinInput($vfam)['others'] === []) {
            $vin = $vfam;
            $vfam = '';
        }
        $in = VinDetail::vinInput($vin);
        $vin = self::code($vin);
        $vfam = self::code($vfam);
        $limit = max(1, min(500, $limit));
        if ($vin === '' && $vfam === '') {
            return [];
        }
        $where = [];
        $args = [];
        if ($vfam !== '') {
            [$where[], $p] = VinDetail::familySql($vfam, [], 'vfam', self::MAIN_TABLE);
            array_push($args, ...$p);
        }
        $run = function (array $where, array $args) use ($limit): array {
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM `' . self::MAIN_TABLE . '` WHERE ' . implode(' AND ', $where) . " ORDER BY `id` DESC LIMIT {$limit}"
            );
            $stmt->execute($args);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        };
        try {
            if ($vin === '') {
                return $run($where, $args);
            }
            // One whole VIN or several: exactly those, never the family or a
            // prefix (VinDetail::vinInput(), user 2026-11-17). The VIN alone
            // decides (user, 2026-12-03): each of its records shows whatever
            // its VFAM is now - one changed after a duplicate (VFAM Ref 11, 12,
            // 133 ...) included - so a VFAM sent beside it narrows nothing.
            if ($in['exact']) {
                if ($in['ids'] === []) {
                    return [];
                }
                [$exactAll, $codes] = VinDetail::exactVinsSql('vin', $in['ids']);
                return $run([$exactAll], $codes);
            }
            // The VIN with hyphens, spaces and capitals set aside.
            [$exact, $code] = VinDetail::codeMatch('vin', VinDetail::searchCode($vin));
            // Some record's whole VIN, hyphens aside: that vehicle only.
            $rows = $run(array_merge([$exact], $where), array_merge($code, $args));
            if ($rows !== []) {
                return $rows;
            }
            [$family, $p] = VinDetail::familySql($vin, ['vin'], 'vfam', self::MAIN_TABLE);
            return $run(array_merge([$family], $where), array_merge($p, $args));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return [];
        }
    }

    /**
     * Records by id, in one read, in the order asked; ids with none are left out.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::MAIN_TABLE . '` WHERE `id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        return array_values(array_filter(array_map(static fn (int $id): ?array => $rows[$id] ?? null, $ids)));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->db->pdo->prepare('SELECT * FROM `' . self::MAIN_TABLE . '` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * A whole record at once, under the same rules as the stages.
     *
     * $source: Duplicate's copy of that record (user, 2026-11-13). The copy
     * keeps the source's VIN (without a mark: *KMHDU46D68U489026 copies as
     * KMHDU46D68U489026) and its VFAM Ref, and takes the next Plug Fam Ref
     * of that VIN + VFAM Ref (nextFamRef(): the record is 101, its copies
     * 102, 103 ...). So one VFAM Ref holds many FamRefs; a record is one VIN
     * at one VFAM Ref and one FamRef.
     * Without one, a VIN + VFAM Ref already on file is refused, as Create does.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $source
     * @return array{id: int|null, error: string|null, existing?: array<int, array<string, mixed>>}
     */
    public function create(array $data, string $user = '', string $note = self::NOTE_ADDED, ?array $source = null): array
    {
        if ($source !== null) {
            $data['vin'] = VinDetail::bareVin((string) ($source['vin'] ?? ''));
            $data['vfamref'] = trim((string) ($source['vfamref'] ?? ''));
        }
        $data['vin'] = (string) ($data['vin'] ?? '');
        foreach (self::STAGE_FIELDS[self::NOTES_STAGE] as $c) {
            $data[$c] = (string) ($data[$c] ?? '');
        }
        // A copy is checked as its source with these changes, the way Edit
        // checks a change: a plug left as the source has it keeps its details
        // - typed by hand or over included (user, 2026-11-24), or where
        // plugdetails cannot give them again (a VIN not in plugdetails, its
        // plug picked by Lookup Type - MAT614038G1123456, #231); another plug
        // comes from plugdetails as usual.
        $prep = $this->prepare($data, $source, $source === null ? null : []);
        if ($prep['error'] !== null) {
            return ['id' => null, 'error' => $prep['error']];
        }
        // What the copy was not sent, or the checks left to the stored
        // record, comes from the source as stored - a copy is the whole
        // record. Its id and FamRef are its own (insert()).
        if ($source !== null) {
            foreach ($source as $c => $v) {
                if (!array_key_exists($c, $prep['fields']) && !in_array($c, ['id', 'plugfamref', 'famref'], true)) {
                    $prep['fields'][$c] = $v === null ? '' : (string) $v;
                }
            }
        }
        // A new record takes its vehicle's VIN Year, its source without one or not.
        if (trim((string) ($prep['fields']['vinyear'] ?? '')) === '') {
            $prep['fields']['vinyear'] = $this->vinYearOf((string) ($prep['fields']['vin'] ?? ''), (string) ($prep['fields']['vfamref'] ?? ''), (string) ($prep['fields']['vfam'] ?? ''));
        }
        // The copy was added by whoever saves it: Personnel is theirs.
        if (trim($user) !== '') {
            $prep['fields']['personel'] = trim($user);
        }
        $prep['fields'] = self::stampFor(null, $prep['fields'], $user, $note) + $prep['fields'];
        $vin = $prep['fields']['vin'];
        $ref = (string) ($prep['fields']['vfamref'] ?? '');
        $copy = $source !== null;
        return $this->withVinLock(function () use ($vin, $ref, $prep, $copy): array {
            // A copy is never a clash: it goes on its source's VIN + VFAM Ref
            // under a FamRef no record there has (worked out inside the lock,
            // so two copies saved at once cannot take the same one).
            if ($copy) {
                $famref = $this->nextFamRef($vin, $ref);
                $id = $famref === null ? null : $this->insert($prep['fields'], $famref);
                return ['id' => $id, 'error' => $id === null ? 'The copy could not be saved.' : null];
            }
            $clash = $this->vinRefClash($vin, $ref);
            if ($clash !== null) {
                return ['id' => null, 'error' => $clash['error'], 'existing' => $clash['existing']];
            }
            $id = $this->insert($prep['fields']);
            return ['id' => $id, 'error' => $id === null ? 'The record could not be saved.' : null];
        });
    }

    /**
     * The Plug Fam Ref the next copy of VIN + VFAM Ref takes: one above the
     * highest its records hold (every record starts at 101, the default),
     * so the first copy of a record is 102, then 103 ... - numbering goes on
     * from the last one used. 101 when the VIN has no record at that ref.
     * Null when the records cannot be read.
     */
    private function nextFamRef(string $vin, string $vfamref): ?string
    {
        try {
            [$match, $args] = VinDetail::codeMatch('vin', $vin);
            $stmt = $this->db->pdo->prepare(
                'SELECT `plugfamref` FROM `' . self::MAIN_TABLE . "` WHERE {$match} AND UPPER(TRIM(`vfamref`)) = ?"
            );
            $stmt->execute(array_merge($args, [strtoupper(trim($vfamref))]));
            $refs = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
        if ($refs === []) {
            return self::PLUGFAMREF_DEFAULT;
        }
        $top = (int) self::PLUGFAMREF_DEFAULT;
        foreach ($refs as $r) {
            $r = trim((string) $r);
            if (preg_match('/^\d+$/', $r)) {
                $top = max($top, (int) $r);
            }
        }
        return (string) ($top + 1);
    }

    /**
     * Some fields of a stored record (Edit all, Duplicate's grid), under the
     * same rules as the stages. $sync: the records ticked to take its Stage 1
     * changes (saveStage()); $synced then says what was done with them.
     * $typed: the automatic boxes typed over in Edit all, kept as typed.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $sync
     * @param array<string, mixed>|null $synced
     * @return string|null the reason it was refused, or null once saved
     */
    public function update(int $id, array $data, string $user = '', array $sync = [], bool $suppOk = false, ?array &$synced = null, array $typed = []): ?string
    {
        $current = $this->find($id);
        if ($current === null) {
            return 'The record could not be updated — it may have been deleted.';
        }
        // A plug not picked again keeps its details, typed over on Edit or not.
        $prep = $this->prepare($data, $current, $typed);
        if ($prep['error'] !== null) {
            return $prep['error'];
        }
        $prep['fields'] = self::stampFor($current, $prep['fields'], $user) + $prep['fields'];
        $vin = (string) ($prep['fields']['vin'] ?? self::code((string) $current['vin']));
        $ref = (string) ($prep['fields']['vfamref'] ?? $current['vfamref']);
        $supp = array_filter($sync) !== [] ? new VinDetail() : null;
        return $this->withVinLock(function () use ($id, $vin, $ref, $current, $prep, $sync, $suppOk, $supp, &$synced): ?string {
            // Moving the record onto a VIN + VFAM Ref another record has is refused.
            if (!self::sameVinRef($current, $vin, $ref)) {
                $clash = $this->vinRefClash($vin, $ref, $id);
                if ($clash !== null) {
                    return $clash['error'];
                }
            }
            if ($supp !== null) {
                $res = $this->writeWithTicks($current, $prep['fields'], $id, $sync, $suppOk, $supp);
                $synced = $res['synced'];
                return $res['error'];
            }
            return $this->write($id, $prep['fields']) ? null : 'The record could not be updated.';
        });
    }

    /**
     * @param array<string, string> $data
     * @param string $famref the Plug Fam Ref it is given: 101 for a new
     *        record, the next free one for a Duplicate copy (nextFamRef())
     */
    private function insert(array $data, string $famref = self::PLUGFAMREF_DEFAULT): ?int
    {
        if ($data === []) {
            return null;
        }
        // Generated, not typed: every new record starts at 101, a copy has
        // the next one (famref is the same, under the design workbook's name).
        $data['plugfamref'] = $famref;
        $data['famref'] = $famref;
        try {
            $cols = array_keys($data);
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO `' . self::MAIN_TABLE . '` (`' . implode('`, `', $cols) . '`) VALUES ('
                . implode(', ', array_fill(0, count($cols), '?')) . ')'
            );
            $stmt->execute(array_values($data));
            $newId = (int) $this->db->pdo->lastInsertId();
            $this->learnAfPartNo((string) ($data['crossrefno'] ?? ''), (string) ($data['afpartno'] ?? ''));
            return $newId;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return null;
        }
    }

    /** @param array<string, string> $data */
    private function write(int $id, array $data): bool
    {
        if ($data === []) {
            return true;
        }
        try {
            $set = array_map(static fn ($c) => "`{$c}` = ?", array_keys($data));
            $stmt = $this->db->pdo->prepare('UPDATE `' . self::MAIN_TABLE . '` SET ' . implode(', ', $set) . ' WHERE `id` = ?');
            $stmt->execute([...array_values($data), $id]);
            $this->learnAfPartNo((string) ($data['crossrefno'] ?? ''), (string) ($data['afpartno'] ?? ''));
            return true;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }

    public function delete(int $id): bool
    {
        try {
            $stmt = $this->db->pdo->prepare('DELETE FROM `' . self::MAIN_TABLE . '` WHERE `id` = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            return false;
        }
    }
}
