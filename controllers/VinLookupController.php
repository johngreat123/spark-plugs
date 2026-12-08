<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/VinDetail.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/SheetReader.php';
require_once __DIR__ . '/../models/LookupLearner.php';
require_once __DIR__ . '/../models/Trim.php';
require_once __DIR__ . '/../models/VfamRecords.php';

/**
 * JSON API for the Vehicle Details VIN decode, search, and autofill widgets.
 *
 * Every method here requires a signed-in session — see AppGuard. This whole
 * controller only ever exists to serve the console at /dashboard, so nothing
 * in it has a legitimate unauthenticated caller.
 */
final class VinLookupController
{
    private VinDetail $vinDetail;

    public function __construct()
    {
        AppGuard::requireAuth();
        $this->vinDetail = new VinDetail();
    }

    public function resolve(): void
    {
        $vin = trim((string) ($_GET['vin'] ?? $_GET['cod'] ?? $_GET['query'] ?? $_POST['vin'] ?? ''));

        if ($vin === '') {
            $this->json(['match' => false, 'message' => 'Empty VIN query provided']);
        }

        $row = $this->vinDetail->resolveByVin($vin);

        $this->json($this->formatMatch($row, $vin));
    }

    public function resolveModuleSub(): void
    {
        $modulesub = trim((string) ($_GET['modulesub'] ?? $_POST['modulesub'] ?? ''));

        if ($modulesub === '') {
            $this->json(['match' => false, 'message' => 'Empty module sub query provided']);
        }

        $row = $this->vinDetail->resolveByModuleSub($modulesub);

        $this->json($this->formatMatch($row));
    }

    public function modules(): void
    {
        $this->json(['modules' => $this->vinDetail->listModules()]);
    }

    public function vins(): void
    {
        $this->json(['vins' => $this->vinDetail->listVins()]);
    }

    public function moduleSubs(): void
    {
        $module = isset($_GET['module']) ? trim((string) $_GET['module']) : (isset($_POST['module']) ? trim((string) $_POST['module']) : null);

        $this->json(['moduleSubs' => $this->vinDetail->listModuleSubs($module)]);
    }

    /** Each module sub's VFAM rule (length, and P or ch), from 5_vdetails. */
    public function vfamRules(): void
    {
        $this->json(['rules' => $this->vinDetail->vfamRules()]);
    }

    public function makes(): void
    {
        $this->json(['makes' => $this->vinDetail->listMakes()]);
    }

    public function models(): void
    {
        $make = isset($_GET['make']) ? trim((string) $_GET['make']) : null;
        $this->json(['models' => $this->vinDetail->listModels($make)]);
    }

    /**
     * The calculated fields (Make Code, Model Code, Displacement CC / L,
     * Engine Description) and the F Type lock for the values on a form — the
     * same LookupLearner::autoFields() every save enforces, so what the form
     * shows is what will be stored.
     */
    public function autoFields(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        $rec = [];
        foreach (['make', 'model', 'engine', 'englayout', 'engineCylinders', 'FuelTypePrimary', 'category', 'description', 'ftype'] as $f) {
            $rec[$f] = (string) ($_GET[$f] ?? '');
        }
        // record_id: the record on the form, whose own just-added pair does
        // not lock F Type yet (see autoFields()).
        $recordId = (int) ($_GET['record_id'] ?? 0);
        $this->json(['success' => true] + LookupLearner::autoFields(LookupLearner::canonicalize($rec), $recordId > 0 ? 'auto s' . $recordId : null));
    }

    public function makeLookup(): void
    {
        $make = trim((string) ($_GET['make'] ?? ''));
        $model = trim((string) ($_GET['model'] ?? ''));
        $codes = ($make !== '' && $model !== '') ? $this->vinDetail->lookupMakeModelCodes($make, $model) : null;

        if ($codes === null) {
            $this->json(['match' => false]);
        }

        $this->json(['match' => true, 'makecode' => $codes['makecode'], 'modelcode' => $codes['modelcode']]);
    }

    public function engines(): void
    {
        // Scoped to `make`: its own engines where `5_engine` has any, otherwise the
        // full list, so a make `5_engine` doesn't cover still has options to offer.
        $make = trim((string) ($_GET['make'] ?? ''));
        $this->json(['engines' => $this->vinDetail->listEngines($make)]);
    }

    /**
     * Everything `5_engine` holds for one engine. `displacementcc` is unchanged from
     * when this endpoint returned only that; `enginelayout`,
     * `numberofcylinders`, `primaryfuel` and `secondaryfuel` are additional. An
     * empty string means the table has no value for that field, so the form
     * leaves it to be filled in by hand. A `secondaryfuel` of "n/a" is a real
     * value, not a blank — it says the engine has no second fuel.
     */
    public function engineDisplacement(): void
    {
        $make = trim((string) ($_GET['make'] ?? ''));
        $engine = trim((string) ($_GET['engine'] ?? ''));
        $d = $this->vinDetail->lookupEngineDetails($make, $engine);

        $this->json([
            'displacementcc'    => $d['displacementcc'] ?? '',
            'enginelayout'      => $d['enginelayout'] ?? '',
            'numberofcylinders' => $d['numberofcylinders'] ?? '',
            'primaryfuel'       => $d['primaryfuel'] ?? '',
            'secondaryfuel'     => $d['secondaryfuel'] ?? '',
        ]);
    }

    public function fuelTypes(): void
    {
        $this->json(['fuelTypes' => $this->vinDetail->listFuelTypes()]);
    }

    public function engineLayouts(): void
    {
        $this->json(['engineLayouts' => $this->vinDetail->listEngineLayouts()]);
    }

    public function cylindersByLayout(): void
    {
        $this->json(['cylindersByLayout' => $this->vinDetail->listCylindersByLayout()]);
    }

    public function bodyTypes(): void
    {
        $this->json(['bodyTypes' => $this->vinDetail->listBodyTypes()]);
    }

    public function currencies(): void
    {
        $this->json(['currencies' => $this->vinDetail->listCurrencies()]);
    }

    /**
     * Country of manufacture *and* manufacturer/company name for a WMI, from
     * the `5_m_countries` reference table. `match: false` (with both fields 'n/a')
     * covers both an empty query and a WMI the table has no row for — the
     * frontend shows the same "n/a" either way rather than distinguishing
     * "not looked up" from "not found".
     */
    public function country(): void
    {
        $wmi = trim((string) ($_GET['wmi'] ?? ''));
        $info = $wmi !== '' ? $this->vinDetail->lookupCountryInfoByWmi($wmi) : ['country' => null, 'manufacturer' => null, 'reference' => null];

        $this->json([
            'match'        => ($info['reference'] ?? null) !== null,
            'country'      => $info['country'] ?? 'n/a',
            'manufacturer' => $info['manufacturer'] ?? 'n/a',
            // The 5_m_countries code that matched (first two of the VIN, or
            // the last two of its first three) — shown in VMI.
            'reference'    => $info['reference'] ?? '',
        ]);
    }

    public function categoCats(): void
    {
        $this->json(['cats' => $this->vinDetail->listCategoCats()]);
    }

    public function categoTypes(): void
    {
        $cat = isset($_GET['cat']) ? trim((string) $_GET['cat']) : null;
        $this->json(['types' => $this->vinDetail->listCategoTypes($cat)]);
    }

    public function categoFtypes(): void
    {
        $cat = isset($_GET['cat']) ? trim((string) $_GET['cat']) : null;
        $this->json(['ftypes' => $this->vinDetail->listCategoFtypes($cat)]);
    }

    public function categoFtypeByDescription(): void
    {
        $cat = isset($_GET['cat']) ? trim((string) $_GET['cat']) : '';
        $description = isset($_GET['description']) ? trim((string) $_GET['description']) : '';

        if ($cat === '' || $description === '') {
            $this->json(['ftype' => '']);
            return;
        }

        $ftype = $this->vinDetail->lookupFtypeByDescription($cat, $description);
        $this->json(['ftype' => $ftype ?? '']);
    }

    /**
     * The `3v_supplementary` record for a VIN.
     *
     * The response keeps its old shape — `match` plus the row's columns at the
     * top level — because every caller reads it that way. What is new is that a
     * VIN with more than one row now says so: `ambiguous` is true and
     * `candidates` carries all of them, so a caller can ask which one rather
     * than accept the newest silently. The top-level row stays the newest, so
     * nothing that ignores the new keys changes behaviour.
     */
    public function suppByVin(): void
    {
        $vin = trim((string) ($_GET['vin'] ?? ''));
        if ($vin === '') {
            $this->json(['match' => false]);
        }

        $rows = $this->vinDetail->findSupplementaryRowsByVin($vin);
        if (!$rows) {
            $this->json(['match' => false]);
        }

        // Oldest first from the model; the flat row has always been the newest.
        $newest = $rows[count($rows) - 1];

        $payload = array_merge(['match' => true], $newest);

        if (count($rows) > 1) {
            $payload['ambiguous']  = true;
            $payload['candidates'] = $rows;
        }

        $this->json($payload);
    }

    /**
     * One `3v_supplementary` record by its id.
     *
     * suppByVin() cannot serve the record picker: where a VIN has two rows it
     * answers with the newest, which is exactly the guess the picker exists to
     * replace. Once the operator has named a row, it has to be fetched by the
     * only thing that identifies it uniquely.
     */
    public function suppById(): void
    {
        $id = (int) ($_GET['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['match' => false]);
        }

        $row = $this->vinDetail->findSupplementaryById($id);
        if ($row === null) {
            $this->json(['match' => false]);
        }

        $this->json(array_merge(['match' => true], $row));
    }

    /**
     * Several records by id, in one request — Edit all opens every record a
     * search found, and asking for each one on its own cost a request per
     * row (each with its own sign-in check). Same record shape as suppById(),
     * in the order asked; ids with no record are left out.
     */
    public function suppByIds(): void
    {
        $records = [];
        $ids = self::idList((string) ($_GET['ids'] ?? ''));
        $rows = $this->vinDetail->findSupplementaryByIds($ids);
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $records[] = array_merge(['match' => true], $rows[$id]);
            }
        }
        $this->json(['records' => $records]);
    }

    /**
     * "1,2,3" as up to 100 distinct positive ids.
     *
     * @return array<int, int>
     */
    private static function idList(string $raw): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn(int $i): bool => $i > 0)));
        return array_slice($ids, 0, 100);
    }

    /**
     * Is a VFAM Ref already taken within a family? The Duplicate screen asks
     * before it offers to copy, so "already duplicated" is answered before the
     * work rather than after it.
     */
    public function suppAtRef(): void
    {
        $vfam = trim((string) ($_GET['vfam'] ?? ''));
        $ref = trim((string) ($_GET['vfamref'] ?? ''));
        $except = (int) ($_GET['except'] ?? 0);

        $row = $this->vinDetail->findSupplementaryByVfamRef($vfam, $ref, $except);

        if ($row === null) {
            $this->json(['match' => false]);
        }

        $this->json([
            'match'   => true,
            'id'      => $row['id'] ?? null,
            'vin'     => $row['vin'] ?? '',
            'vfam'    => $row['vfam'] ?? '',
            'vfamref' => $row['vfamref'] ?? '',
        ]);
    }

    /**
     * Was Reports' "View All" (every 3V_supplementary row). Reports now only
     * shows what a VIN / VFAM search finds (search-records), so this lists
     * nothing — no unfiltered "every record" answer from the server.
     */
    public function suppAll(): void
    {
        $this->json(['records' => []]);
    }

    public function searchRecords(): void
    {
        $vin = trim((string) ($_GET['vin'] ?? ''));
        $vfam = trim((string) ($_GET['vfam'] ?? ''));

        // create=1: the Create tabs, by the first 8 characters of either box.
        if ((string) ($_GET['create'] ?? '') === '1') {
            $this->json(['records' => $this->vinDetail->searchForCreate($vin !== '' ? $vin : $vfam)]);
        }

        $out = ['records' => $this->vinDetail->searchSupplementary($vin, $vfam)];
        // full=1 (Edit, Duplicate): a few records come whole as well, so the one
        // opened needs no second request (suppById()'s shape).
        if ((string) ($_GET['full'] ?? '') === '1' && $out['records'] !== [] && count($out['records']) <= 12) {
            foreach ($this->vinDetail->findSupplementaryByIds(array_column($out['records'], 'id')) as $row) {
                $out['full'][] = ['match' => true] + $row;
            }
        }
        $this->json($out);
    }

    /**
     * A search tab's VFAM box (user, 2026-11-23): the VFAM records matching what
     * was typed, with the trims and details its pop-up shows to choose by - see
     * VfamRecords. `in`: the tab's table. Each is read by those who may use that
     * tab's own search.
     */
    public function vfamRecords(): void
    {
        $in = (string) ($_GET['in'] ?? '');
        if (!VfamRecords::has($in)) {
            $this->json(['success' => false, 'message' => 'Unknown search.'], 400);
        }
        if ($in === 'prefix') {
            AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        } elseif ($in === 'plugmaster' || $in === 'mayt') {
            AppGuard::requireSection('app_section:' . $in);
        }
        $this->json((new VfamRecords())->find(mb_substr(trim((string) ($_GET['vfam'] ?? '')), 0, 64), $in));
    }


    /**
     * Copy an existing record into a new one. Unlike save(), this deliberately
     * allows a second row for a VIN that already has one — that is the whole
     * point of a duplicate — so it does not share save()'s existing-VIN guard.
     */
    public function duplicate(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        AppGuard::requireAnyTab(['supplementary:duplicate']);

        $input = [];
        $rawJson = file_get_contents('php://input');
        if (!empty($rawJson)) {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        }
        if (empty($input)) {
            $input = $_POST;
        }

        $sourceId = (int) ($input['id'] ?? 0);
        if ($sourceId <= 0) {
            $this->json(['success' => false, 'message' => 'Source record id is required.'], 400);
        }

        $source = $this->vinDetail->findSupplementaryById($sourceId);
        if ($source === null) {
            $this->json(['success' => false, 'message' => "Record #{$sourceId} no longer exists."], 404);
        }

        $fields = isset($input['fields']) && is_array($input['fields']) ? $input['fields'] : [];

        // A family holds one record per VFAM Ref - that is what a ref is - so a
        // copy landing on a ref the family already uses is not a duplicate of
        // the record, it is a collision with a different one. Refused here and
        // not only in the browser, because this endpoint is reachable without
        // the screen that guards it.
        $vfam = trim((string) ($fields['vfam'] ?? $source['vfam'] ?? ''));
        $ref  = trim((string) ($fields['vfamref'] ?? ''));

        if ($vfam !== '' && $ref !== '') {
            $clash = $this->vinDetail->findSupplementaryByVfamRef($vfam, $ref, $sourceId);
            if ($clash !== null) {
                $this->json([
                    'success' => false,
                    'message' => "VFAM {$vfam} already has a record at VFAM Ref {$ref}"
                        . " — #{$clash['id']} (VIN {$clash['vin']}). It has already been duplicated.",
                    'clashId' => $clash['id'],
                ], 409);
            }
        }

        // Lookups typed with other capitals or spacing take the stored
        // spelling; new ones are added to their lists once the copy exists.
        $fields = LookupLearner::canonicalize($fields);
        [$fields] = LookupLearner::applyAuto($fields, array_merge($source, $fields));
        $newId = $this->vinDetail->duplicateSupplementary($sourceId, $fields);
        if ($newId !== false) {
            LookupLearner::learn($fields, (int) $newId);
        }

        if ($newId === false) {
            $this->json(['success' => false, 'message' => 'Record could not be duplicated.'], 500);
        }

        $new = $this->vinDetail->findSupplementaryById($newId);
        $vin = (string) ($new['vin'] ?? $source['vin'] ?? '');
        $vfamref = (string) ($new['vfamref'] ?? '');
        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');

        require_once __DIR__ . '/../core/EventBroadcaster.php';
        EventBroadcaster::publish(
            'record_saved',
            'Vehicle Record Duplicated',
            "VIN {$vin} was duplicated from record #{$sourceId} into #{$newId}"
                . ($vfamref !== '' ? " with VFAM Ref {$vfamref}" : '') . " by {$user}.",
            [
                'vin'      => $vin,
                'id'       => $newId,
                'sourceId' => $sourceId,
                'vfamref'  => $vfamref,
                'section'  => 'duplicate',
                'user'     => $user,
            ]
        );

        ActivityLog::record('vin_duplicate', '3v_supplementary', (string) $newId, ['sourceId' => $sourceId, 'vin' => $vin]);

        // Real-time admin-console feed — same 'admin_activity' event type the
        // admin console's own actions publish, so the Activity Log tab and
        // toast listener there pick up main-app data changes live too.
        EventBroadcaster::publish(
            'admin_activity',
            'Record Duplicated',
            "{$user} duplicated VIN {$vin} (record #{$sourceId} -> #{$newId}).",
            ['action' => 'vin_duplicate', 'table_name' => '3v_supplementary', 'record_id' => $newId]
        );

        $this->json([
            'success'  => true,
            'id'       => $newId,
            'vin'      => $vin,
            'vfamref'  => $vfamref,
            'sourceId' => $sourceId,
            'message'  => "Record #{$sourceId} duplicated into new record #{$newId}.",
        ]);
    }

    /**
     * Supplementary's MSRP (a text column, kept as "41,300"): a whole number
     * is saved in that form, "n/a" and blank as they are; anything else -
     * "2.5", "2,5" - is refused before the save.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function cleanMsrp(array $input): array
    {
        if (!array_key_exists('msrp', $input)) {
            return $input;
        }
        $raw = trim((string) $input['msrp']);
        if ($raw === '' || strcasecmp($raw, 'n/a') === 0) {
            return $input;
        }
        $whole = Trim::wholeMsrp($raw);
        if ($whole === null) {
            $this->json(['success' => false, 'message' => Trim::MSRP_WHOLE_MESSAGE], 400);
        }
        $input['msrp'] = number_format((float) $whole, 0, '.', ',');
        return $input;
    }

    public function update(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        AppGuard::requireAnyTab(AppGuard::WRITE_TABS['supplementary']);
        $this->requirePost();

        $input = [];
        $rawJson = file_get_contents('php://input');
        if (!empty($rawJson)) {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        }
        if (empty($input)) {
            $input = $_POST;
        }

        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Record id is required.'], 400);
        }

        $vin = trim((string) ($input['vin'] ?? ''));
        if ($vin === '') {
            $this->json(['success' => false, 'message' => 'VIN is required.'], 400);
        }
        $input = $this->cleanMsrp($input);

        // The calculated fields typed by hand on the Edit form (_typed): they
        // keep what was typed. The rest are worked out as before, but one the
        // lookups have nothing for keeps its value (see applyAuto()).
        $handTyped = array_values(array_filter(
            is_array($input['_typed'] ?? null) ? $input['_typed'] : [],
            static fn ($k): bool => is_string($k) && $k !== ''
        ));
        unset($input['_typed']);

        $typed = $input;
        $input = LookupLearner::canonicalize($input);
        // Make Code, Model Code, Displacement and Engine Description are the
        // system's to work out unless typed by hand (and F Type of an
        // existing Category + Description is its stored one).
        $stored = $this->vinDetail->findSupplementaryById($id) ?? [];
        [$input, $auto] = LookupLearner::applyAuto($input, array_merge($stored, $input), $id, 's', $handTyped);
        $ok = $this->vinDetail->updateSupplementary($id, $input);

        if ($ok) {
            LookupLearner::learn($input, $id);
            $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
            // With what changed (from -> to), for the Activity History.
            $changes = ActivityLog::changes($stored, $this->vinDetail->findSupplementaryById($id) ?? []);
            ActivityLog::record('vin_update', '3v_supplementary', (string) $id, array_filter([
                'vin' => $vin, 'vfam' => (string) ($stored['vfam'] ?? ''), 'changes' => $changes,
            ], static fn ($v): bool => $v !== '' && $v !== []));
            EventBroadcaster::publish(
                'admin_activity',
                'Record Updated',
                "{$user} updated VIN {$vin} (record #{$id}).",
                ['action' => 'vin_update', 'table_name' => '3v_supplementary', 'record_id' => $id]
            );
            $this->json([
                'success'   => true,
                'message'   => 'Record updated successfully.',
                'canonical' => self::changedLookups($typed, $input),
                'auto'      => $auto,
            ]);
        } else {
            $this->json(['success' => false, 'message' => 'Failed to update record.'], 500);
        }
    }

    /**
     * Import an uploaded .csv/.xlsx (Sheet1) into `prefixes` (the default) or
     * 3V_supplementary (table=3V_supplementary) — the Prefixes tab's import.
     * Headers that match a column are imported, the rest reported. dry_run=1
     * only checks the file and writes nothing.
     */
    public function importSupplementary(): void
    {
        // The section that owns the table being written: Prefixes for
        // `prefixes`, Supplementary for 3V_supplementary.
        $table = (string) ($_POST['table'] ?? '') === '3V_supplementary' ? '3V_supplementary' : 'prefixes';
        AppGuard::requireSection($table === 'prefixes' ? 'app_section:prefix' : 'app_section:supplementary');
        AppGuard::requireAnyTab([$table === 'prefixes' ? 'prefix:create' : 'supplementary:create']);
        $this->requirePost();

        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $this->json(['success' => false, 'message' => 'Choose a .csv or .xlsx file to import.'], 400);
        }
        $dryRun = (string) ($_POST['dry_run'] ?? '') === '1';
        $name = (string) $file['name'];

        try {
            $grid = SheetReader::read((string) $file['tmp_name'], $name);
            // Every cell against its column's format before any row is
            // checked or written (core/InputPolicy.php): one bad cell and
            // nothing is imported - refused and logged, never cleaned.
            $route = $table === 'prefixes' ? '/api/prefixes/import' : '/api/supplementary/import';
            $bad = InputPolicy::checkGrid($route, $grid);
            if ($bad !== null) {
                InputPolicy::log($route, $bad['field'], $bad['reason'], 'import', $bad['row']);
                $this->json(['success' => false,
                    'message' => InputPolicy::MESSAGE . " Row {$bad['row']}, {$bad['field']}: {$bad['reason']}. Nothing was imported.",
                    'invalid' => $bad], 422);
            }
            $result = $this->vinDetail->importRows($table, $grid, $dryRun);
        } catch (RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The import failed and nothing was saved.'], 500);
        }

        $count = count($result['inserted']);
        if (!$dryRun && $count > 0) {
            $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
            ActivityLog::record('sheet_import', strtolower($table), null, ['file' => $name, 'rows' => $count]);
            EventBroadcaster::publish(
                'admin_activity',
                'Records Imported',
                "{$user} imported {$count} row(s) into {$table} from {$name}.",
                ['action' => 'sheet_import', 'table_name' => strtolower($table)]
            );
        }

        $this->json(['success' => true, 'dry_run' => $dryRun, 'file' => $name] + $result);
    }

    // -------- Prefixes tab: search, open, update, delete `prefixes` rows --------
    // Same shape as Edit's search-records / supp-by-id / update / delete,
    // gated on the Prefixes section (Permissions & Roles: app_section:prefix).

    private const PREFIX_SECTIONS = ['app_section:prefix'];

    public function searchPrefixes(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        $vin = trim((string) ($_GET['vin'] ?? ''));
        $vfam = trim((string) ($_GET['vfam'] ?? ''));
        $this->json(['records' => $this->vinDetail->searchPrefixes($vin, $vfam)]);
    }

    public function prefixById(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        $row = $this->vinDetail->findPrefixById((int) ($_GET['id'] ?? 0));
        $this->json($row === null ? ['match' => false] : ['match' => true, 'record' => $row]);
    }

    /**
     * What an open prefix's empty fields can be filled with — from the
     * 3V_supplementary record of the same VFAM, plus VINs generated from the
     * VFAM. Read-only: the form shows them, Update record saves them.
     */
    public function prefixSuggest(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        // supp_id: Create, from the 3V_supplementary record the user chose.
        $suppId = (int) ($_GET['supp_id'] ?? 0);
        if ($suppId > 0) {
            $res = $this->vinDetail->prefixSuggestionsFromRecord($suppId);
            $this->json($res === null ? ['match' => false, 'fields' => []] : ['match' => true] + $res);
        }
        $row = $this->vinDetail->findPrefixById((int) ($_GET['id'] ?? 0));
        if ($row === null) {
            $this->json(['match' => false, 'fields' => []]);
        }
        $this->json(['match' => true] + $this->vinDetail->prefixSuggestions($row));
    }

    public function updatePrefix(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        AppGuard::requireAnyTab(['prefix:edit']);
        $this->requirePost();
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Record id is required.'], 400);
        }
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $typedFields = $fields;
        $fields = LookupLearner::canonicalize($fields);

        if (!$this->vinDetail->updatePrefix($id, $fields)) {
            $this->json(['success' => false, 'message' => 'Failed to update the prefix — it may have been deleted.'], 500);
        }
        $record = $this->vinDetail->findPrefixById($id);
        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
        $label = (string) ($record['uservin'] ?? '') !== '' ? (string) $record['uservin'] : (string) ($record['vfam'] ?? '');
        ActivityLog::record('prefix_update', 'prefixes', (string) $id, ['fields' => array_keys($fields)]);
        EventBroadcaster::publish(
            'admin_activity',
            'Prefix Updated',
            "{$user} updated prefix {$label} (record #{$id}).",
            ['action' => 'prefix_update', 'table_name' => 'prefixes', 'record_id' => $id]
        );
        LookupLearner::learn($fields, $id, 'p');
        $this->json([
            'success'   => true,
            'message'   => 'Prefix updated.',
            'record'    => $record,
            'canonical' => self::changedLookups($typedFields, $fields),
        ]);
    }

    /** Create and Duplicate: a new `prefixes` row from the form's fields. */
    public function createPrefix(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        AppGuard::requireAnyTab(['prefix:create', 'prefix:duplicate']);
        $this->requirePost();
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        if (trim((string) ($fields['uservin'] ?? '')) === '' && trim((string) ($fields['vfam'] ?? '')) === '') {
            $this->json(['success' => false, 'message' => 'Enter a VIN or a VFAM for the prefix.'], 400);
        }
        $fields = LookupLearner::canonicalize($fields);

        $id = $this->vinDetail->createPrefix($fields);
        if ($id === false) {
            $this->json(['success' => false, 'message' => 'Failed to save the prefix.'], 500);
        }
        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
        $label = trim((string) ($fields['uservin'] ?? '')) !== '' ? (string) $fields['uservin'] : (string) ($fields['vfam'] ?? '');
        ActivityLog::record('prefix_create', 'prefixes', (string) $id, ['fields' => array_keys($fields)]);
        EventBroadcaster::publish(
            'admin_activity',
            'Prefix Added',
            "{$user} added prefix {$label} (record #{$id}).",
            ['action' => 'prefix_create', 'table_name' => 'prefixes', 'record_id' => $id]
        );
        LookupLearner::learn($fields, $id, 'p');
        $this->json(['success' => true, 'message' => 'Prefix saved.', 'id' => $id]);
    }

    public function deletePrefix(): void
    {
        AppGuard::requireAnySection(self::PREFIX_SECTIONS);
        AppGuard::requireAnyTab(['prefix:edit']);
        $this->requirePost();
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Record id is required.'], 400);
        }
        if (!$this->vinDetail->deletePrefix($id)) {
            $this->json(['success' => false, 'message' => 'Failed to delete the prefix — it may already be gone.'], 500);
        }
        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
        ActivityLog::record('prefix_delete', 'prefixes', (string) $id, []);
        EventBroadcaster::publish(
            'admin_activity',
            'Prefix Deleted',
            "{$user} deleted prefix record #{$id}.",
            ['action' => 'prefix_delete', 'table_name' => 'prefixes', 'record_id' => $id]
        );
        $this->json(['success' => true, 'message' => 'Prefix deleted.']);
    }

    public function delete(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        AppGuard::requireAnyTab(['supplementary:edit', 'supplementary:duplicate']);
        $this->requirePost();

        $input = [];
        $rawJson = file_get_contents('php://input');
        if (!empty($rawJson)) {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        }
        if (empty($input)) {
            $input = $_POST;
        }

        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Record id is required.'], 400);
        }

        $vin = trim((string) ($input['vin'] ?? ''));

        $ok = $this->vinDetail->deleteSupplementary($id);

        if ($ok) {
            $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
            ActivityLog::record('vin_delete', '3v_supplementary', (string) $id, ['vin' => $vin]);
            EventBroadcaster::publish(
                'admin_activity',
                'Record Deleted',
                "{$user} deleted VIN {$vin} (record #{$id}).",
                ['action' => 'vin_delete', 'table_name' => '3v_supplementary', 'record_id' => $id]
            );
            $this->json(['success' => true, 'message' => 'Record deleted successfully.']);
        } else {
            $this->json(['success' => false, 'message' => 'Failed to delete record — it may already be gone.'], 500);
        }
    }

    public function save(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        AppGuard::requireAnyTab(['supplementary:create']);
        $this->requirePost();

        // Support JSON payload or standard form post
        $input = [];
        $rawJson = file_get_contents('php://input');
        if (!empty($rawJson)) {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        }
        if (empty($input)) {
            $input = $_POST;
        }

        $vin = trim((string) ($input['vin'] ?? ''));
        if ($vin === '') {
            $this->json(['success' => false, 'message' => 'VIN is required to save record.'], 400);
        }
        $input = $this->cleanMsrp($input);

        $section = (string) ($input['section'] ?? '');

        // Vehicle Details only ever creates a new 3v_supplementary row (Vehicle Description
        // always updates one instead) — block a second row for a VIN that already
        // has one, so the same VIN never ends up duplicated in the table.
        if ($section === 'vehicle-details' && $this->vinDetail->findSupplementaryByVin($vin) !== null) {
            $this->json([
                'success' => false,
                'message' => "VIN {$vin} already has a record. Use Vehicle Description to update it instead of adding a duplicate.",
            ], 409);
        }

        // No VFAM, no record (user, 2026-11-24): the VIN, Module and Module
        // Sub must give one. The VFAM saved is the one they give.
        $vfam = $this->vinDetail->vfamFor($vin, (string) ($input['module'] ?? ''), (string) ($input['modulesub'] ?? ''));
        if ($vfam['error'] !== '') {
            $this->json([
                'success' => false,
                'code' => 'vfam_invalid',
                'message' => 'The VIN, Module and Module Sub combination cannot produce a valid VFAM and needs to be corrected before submission. ' . $vfam['error'],
            ], 422);
        }
        $input['vfam'] = $vfam['vfam'];
        $input['vfamlen'] = (string) $vfam['vfamlen'];

        $typed = $input;
        $input = LookupLearner::canonicalize($input);
        [$input, $auto] = LookupLearner::applyAuto($input, $input);
        $res = $this->vinDetail->saveSupplementary($input);

        if ($res !== false) {
            LookupLearner::learn($input, is_int($res) ? $res : null);
            $vin = strtoupper((string) ($input['vin'] ?? ''));
            $module = (string) ($input['module'] ?? $input['make'] ?? 'Vehicle');
            $modulesub = (string) ($input['modulesub'] ?? $input['model'] ?? '');
            $yearpos = (string) ($input['yearpos'] ?? '10');
            $section = (string) ($input['section'] ?? 'vehicle-details');
            $user = (string) ($_SESSION['user']['username'] ?? 'Console User');

            // If this VIN's pattern isn't already known, learn it into `5_vdetails`
            // so future VINs from the same family auto-match. Not from an N/A
            // Module or Module Sub: that says the pattern is unknown, and would
            // be handed to every later VIN of the family as if it were one.
            $learned = LookupLearner::isNa($module) || LookupLearner::isNa($modulesub)
                ? false
                : $this->vinDetail->learnPattern($vin, $module, $modulesub, $yearpos, is_int($res) ? $res : null);

            // Broadcast real-time SSE event
            require_once __DIR__ . '/../core/EventBroadcaster.php';
            EventBroadcaster::publish(
                'record_saved',
                'Vehicle Record Submitted',
                "VIN {$vin} ({$module}" . ($modulesub ? " — {$modulesub}" : '') . ") saved successfully by {$user}.",
                [
                    'vin'       => $vin,
                    'module'    => $module,
                    'modulesub' => $modulesub,
                    'section'   => $section,
                    'user'      => $user,
                    'id'        => is_int($res) ? $res : null,
                ]
            );

            ActivityLog::record('vin_save', '3v_supplementary', is_int($res) ? (string) $res : null, ['vin' => $vin, 'section' => $section]);
            EventBroadcaster::publish(
                'admin_activity',
                'Record Saved',
                "{$user} saved VIN {$vin}" . ($module ? " ({$module}" . ($modulesub ? " — {$modulesub}" : '') . ')' : '') . '.',
                ['action' => 'vin_save', 'table_name' => '3v_supplementary', 'record_id' => is_int($res) ? $res : null]
            );

            $this->json([
                'success' => true,
                'message' => 'Vehicle details record saved successfully.',
                'id'      => is_int($res) ? $res : null,
                'learned' => $learned !== false,
                'reference' => $learned !== false ? $learned : null,
                'canonical' => self::changedLookups($typed, $input),
                'auto'      => $auto,
            ]);
        } else {
            $this->json(['success' => false, 'message' => 'Failed to save record into database.'], 500);
        }
    }

    /**
     * Saves and updates carry their data in the request body, which only a
     * POST has. A request that arrives as anything else was almost always
     * redirected on the way (http -> https, or to/from www): the browser
     * follows a 301/302 by re-sending it as a GET with the body dropped,
     * which used to surface as a baffling "VIN is required".
     */
    private function requirePost(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
        if ($method !== 'POST') {
            $this->json([
                'success' => false,
                'message' => "The save reached the server as {$method} with no data, so nothing was saved. "
                    . 'This happens when the site redirects the request (http to https, or www). '
                    . 'Open the console at its final address (the one shown after any redirect) and try again.',
            ], 405);
        }
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function formatMatch(?array $row, string $originalQuery = ''): array
    {
        if ($row === null) {
            // Even when no pattern is stored, provide the VMI and lengths
            $wmi = VinDetail::vmiOf($originalQuery);
            return [
                'match'     => false,
                'wmi'       => $wmi,
                'vlen'      => strlen($originalQuery),
                'seriallen' => '0',
                'yearpos'   => '10',
            ];
        }

        $vfamRaw = (string) ($row['vfam'] ?? '');
        $vfamLen = (int) ($row['vfamlen'] ?? strlen($vfamRaw));
        $serialLen = max(0, 17 - $vfamLen);
        // The VIN's own first VMI_LENGTH (3) characters — what the Country
        // Reference(VMI) box shows — not the stored pattern's.
        $wmi = VinDetail::vmiOf($originalQuery !== '' ? $originalQuery : (string) ($row['wmi'] ?? $row['vmi'] ?? ''));

        return [
            'match'      => true,
            'wmi'        => $wmi,
            'module'     => $row['module'] ?? '',
            'modulesub'  => $row['modulesub'] ?? '',
            'vfam'       => $vfamRaw,
            'vfam_raw'   => $vfamRaw,
            'vfamlen'    => $vfamLen,
            'yearpos'    => (string) ($row['yearpos'] ?? '10'),
            'seriallen'  => (string) $serialLen,
            'cod'        => $row['cod'] ?? '',
            'make'       => $row['make'] ?? $row['module'] ?? '',
            'model'      => $row['model'] ?? $row['modulesub'] ?? '',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): void
    {
        $data = Debug::attach($data);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }

    /**
     * The lookup fields whose typed value was replaced by the stored
     * spelling ("honda" -> "Honda"), so the form can show what was saved.
     *
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $saved
     * @return array<string, string>
     */
    private static function changedLookups(array $typed, array $saved): array
    {
        $out = [];
        foreach ($saved as $k => $v) {
            if (is_string($v) && array_key_exists($k, $typed) && (string) $typed[$k] !== $v) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
