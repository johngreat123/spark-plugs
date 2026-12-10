<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/PlugMaster.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * JSON API for the Plug Master tab (Create stage by stage, Edit, Duplicate,
 * Reports) — the form's rules are applied in models/PlugMaster.php —
 * gated on its own section (Permissions & Roles: app_section:plugmaster).
 */
final class PlugMasterController
{
    private PlugMaster $plugs;

    public function __construct()
    {
        AppGuard::requireAuth();
        AppGuard::requireSection('app_section:plugmaster');
        $this->plugs = new PlugMaster();
    }

    /** Stage 1: the 3V_supplementary records a VIN matches, as Stage 1 values. */
    public function vinMatches(): void
    {
        $this->json(['matches' => $this->plugs->withVehicleDetails($this->plugs->vinMatches(
            (string) ($_GET['vin'] ?? ''),
            (string) ($_GET['create'] ?? '') === '1'
        ))]);
    }

    /** Stage 1: the VIN Year Supplementary has for a VIN, its VFAM Ref and VFAM; '' when none. */
    public function vinYear(): void
    {
        $this->json(['vinyear' => $this->plugs->vinYearOf(
            (string) ($_GET['vin'] ?? ''),
            (string) ($_GET['vfamref'] ?? ''),
            (string) ($_GET['vfam'] ?? '')
        )]);
    }

    /** Stage 2: the plug master records of a VIN or VFAM. */
    public function records(): void
    {
        $this->json(['records' => $this->plugs->withVehicleDetails($this->plugs->recordsByVin((string) ($_GET['q'] ?? '')))]);
    }

    /** Create: the plug master records that already have exactly this VIN. */
    public function vinExists(): void
    {
        $records = $this->plugs->withVehicleDetails($this->plugs->recordsWithVin((string) ($_GET['vin'] ?? '')));
        $this->json(['exists' => $records !== [], 'records' => $records]);
    }

    public function oemSearch(): void
    {
        $this->json(['options' => $this->plugs->oemSearch((string) ($_GET['q'] ?? ''))]);
    }

    public function parts(): void
    {
        $this->json(['options' => $this->plugs->partsForOem((string) ($_GET['oemno'] ?? ''))]);
    }

    public function part(): void
    {
        $oem = (string) ($_GET['oemno'] ?? '');
        $af = (string) ($_GET['afpartno'] ?? '');
        $cross = (string) ($_GET['crossrefno'] ?? '');
        $fields = $this->plugs->partDetails($oem, $af, $cross);
        $this->json([
            'match' => $fields !== null,
            'fields' => $fields ?? [],
        ]);
    }

    /** Stage 2, Steps A and B: the Cross-Reference Lookup's lines for a VIN, or its VFAM. */
    public function famline(): void
    {
        $this->json($this->plugs->famlineFor((string) ($_GET['vin'] ?? ''), (string) ($_GET['vfam'] ?? '')));
    }

    /** Stage 2, Step C: the same lines, found by an OEM number. */
    public function famlineSearch(): void
    {
        // src=oems: the vehicle is not in plugdetails, so a Lookup Type lists the OEMS table.
        // offset: a Lookup Type's next page, as its list is scrolled.
        // distinct=1: each value once (the Plug Lookup tab).
        $this->json($this->plugs->famlineSearch((string) ($_GET['oem'] ?? ''), (string) ($_GET['by'] ?? ''), ($_GET['src'] ?? '') === 'oems',
            (int) ($_GET['offset'] ?? 0), (string) ($_GET['distinct'] ?? '') === '1'));
    }

    /** Stage 2 on Create, a VIN plugdetails does not have: the details of an OEM No pasted or typed. */
    public function oemLookup(): void
    {
        $this->json($this->plugs->oemLookup((string) ($_GET['oem'] ?? '')));
    }

    /** Stage 3: the apref row of a Cross Ref No, and the fields it fills. */
    public function autoplus(): void
    {
        $this->json($this->plugs->autoplusFor((string) ($_GET['crossrefno'] ?? ''), (int) ($_GET['id'] ?? 0)));
    }

    /**
     * Edit (user, 2026-12-07): the price of an AF Part No as it is typed -
     * today's in the price history, for the Pro Brand given, else any brand.
     */
    public function price(): void
    {
        $af = mb_substr(trim((string) ($_GET['afpartno'] ?? '')), 0, 100);
        $p = $af === '' ? null : $this->plugs->priceFor($af, mb_substr(trim((string) ($_GET['probrand'] ?? '')), 0, 100));
        $this->json(['found' => $p !== null, 'afpartno' => PlugMaster::code($af)] + ($p ?? ['price' => '', 'probrand' => '', 'effectivedate' => '']));
    }

    public function supplierSearch(): void
    {
        $this->json(['suppliers' => $this->plugs->supplierSearch((string) ($_GET['q'] ?? ''))]);
    }

    public function search(): void
    {
        $limit = (int) ($_GET['limit'] ?? 50);
        if (isset($_GET['vin']) || isset($_GET['vfam'])) {
            // Edit / Duplicate's "which one?" pop-up lists Module Sub, Engine
            // and Year too (withVehicleDetails()).
            $out = ['records' => $this->plugs->withVehicleDetails($this->plugs->searchVehicle(
                (string) ($_GET['vin'] ?? ''),
                (string) ($_GET['vfam'] ?? ''),
                $limit
            ))];
            // edits=1 (the Edit tab): one record found opens at once, so what
            // its pop-up asks (suppChanges()) comes with it.
            if ((string) ($_GET['edits'] ?? '') === '1' && count($out['records']) === 1 && $this->mayEdit()) {
                $out['edits'] = $this->plugs->suppChanges([(int) $out['records'][0]['id']]);
            }
            $this->json($out);
        }
        $this->json(['records' => $this->plugs->search(
            (string) ($_GET['q'] ?? ''),
            (int) ($_GET['limit'] ?? 50)
        )]);
    }

    public function byId(): void
    {
        $row = $this->plugs->find((int) ($_GET['id'] ?? 0));
        // With the vehicle's Year (vinyear, from 3V_supplementary): Edit shows it.
        $this->json($row === null ? ['match' => false] : ['match' => true, 'record' => $this->plugs->withVehicleDetails([$row])[0]]);
    }

    /**
     * Edit, before Stage 1 is saved: what changed on the record, and the
     * vehicle's other records - Plug Master's and 3V_supplementary's - the
     * user may tick to take it (PlugMaster::syncPreview()). Reads only; a POST
     * so that InputPolicy checks each field by its own name.
     */
    public function syncPreview(): void
    {
        // Duplicate's grid may change records on file too (update()).
        AppGuard::requireAnyTab(['plugmaster:edit', 'plugmaster:duplicate']);
        $input = $this->input();
        $fields = $input['fields'] ?? null;
        try {
            $res = $this->plugs->syncPreview((int) ($input['id'] ?? 0), is_array($fields) ? $fields : [], $this->typedNames($input['typed'] ?? []));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $res = ['error' => 'The related records could not be read.'];
        }
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        $this->json(['success' => true, 'supp_ok' => $this->maySupplementary()] + $res);
    }

    /** Edit and Edit all, on opening: what Supplementary holds otherwise by now (PlugMaster::suppChanges()). */
    public function suppChanges(): void
    {
        AppGuard::requireAnyTab(['plugmaster:edit']);
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))), static fn (int $i): bool => $i > 0)));
        $this->json(['success' => true, 'edits' => $this->plugs->suppChanges(array_slice($ids, 0, 100))]);
    }

    /** The plug master records ticked there take Supplementary's values. */
    public function takeSupplementary(): void
    {
        AppGuard::requireAnyTab(['plugmaster:edit']);
        $input = $this->input();
        $res = $this->plugs->takeSupplementary(is_array($input['list'] ?? null) ? $input['list'] : []);
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 409);
        }
        $done = $res['synced']['plugmaster'];
        foreach ($done as $id => $set) {
            ActivityLog::record('plugmaster_update', PlugMaster::MAIN_TABLE, (string) $id, ['synced_from' => 'supplementary #' . ($res['from'][$id] ?? 0), 'changes' => $set]);
        }
        if ($done !== []) {
            EventBroadcaster::publish(
                'admin_activity',
                'Plug Master Updated',
                $this->user() . ' updated ' . count($done) . ' plug master record' . (count($done) === 1 ? '' : 's') . ' with Supplementary\'s values.',
                ['action' => 'plugmaster_update', 'table_name' => PlugMaster::MAIN_TABLE, 'record_id' => array_key_first($done)]
            );
        }
        $this->json(['success' => true, 'synced' => self::syncedIds($res['synced'])]);
    }

    /** This user has Plug Master's Edit tab (suppChanges() asks it). */
    private function mayEdit(): bool
    {
        $user = $_SESSION['user'] ?? [];
        return Permission::can((string) ($user['role'] ?? ''), 'app_tab:plugmaster:edit', isset($user['id']) ? (int) $user['id'] : null);
    }

    /** This user may change Supplementary records (its section and its Edit tab). */
    private function maySupplementary(): bool
    {
        $user = $_SESSION['user'] ?? [];
        $role = (string) ($user['role'] ?? '');
        $uid = isset($user['id']) ? (int) $user['id'] : null;
        return Permission::can($role, 'app_section:supplementary', $uid) && Permission::can($role, 'app_tab:supplementary:edit', $uid);
    }

    /** @return list<string> the automatic boxes named as typed over */
    private function typedNames(mixed $names): array
    {
        $list = is_array($names) ? $names : explode(',', (string) $names);
        return array_values(array_intersect(PlugMaster::MANUAL_FIELDS, array_filter($list, 'is_string')));
    }

    /**
     * Several records by id, in one request (Edit all opens every match at
     * once — one request per row used to be the slow part). In the order
     * asked; at most 100; ids with no record are left out.
     */
    public function byIds(): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))),
            static fn(int $i): bool => $i > 0
        )));
        $records = $this->plugs->findMany(array_slice($ids, 0, 100));

        // With each vehicle's VIN Year as 3V_supplementary has it now.
        $this->json(['records' => $this->plugs->withVehicleDetails($records)]);
    }

    /**
     * One stage of the Create form: Stage 1 (Vehicle) creates the record,
     * 2 (Plug Details), 3 (Autoplus) and 4 (Notes) add to it. Any other stage
     * number is refused, as is a Stock other than Yes / No (PlugMaster::prepare()).
     */
    public function saveStage(): void
    {
        $input = $this->input();
        $stage = (int) ($input['stage'] ?? 0);
        $id = (int) ($input['id'] ?? 0);
        // No id: Create's first save, which makes the record. An id: Create's
        // later stages, or Edit's sections saving themselves.
        // edit: the Edit form (user, 2026-11-24) - boxes typed over, and the
        // other records ticked to take Stage 1's changes.
        $isEdit = $id > 0 && !empty($input['edit']);
        AppGuard::requireAnyTab($isEdit ? ['plugmaster:edit'] : ($id > 0 ? ['plugmaster:create', 'plugmaster:edit'] : ['plugmaster:create']));
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        // The record as it was, so the log can say what this save changed.
        $before = $id > 0 ? ($this->plugs->find($id) ?? []) : [];
        $res = $this->plugs->saveStage($stage, $id, $fields, $this->user(), !$isEdit ? null : [
            'manual'  => $this->typedNames($input['typed'] ?? []),
            'sync'    => is_array($input['sync'] ?? null) ? $input['sync'] : [],
            'supp_ok' => $this->maySupplementary(),
        ], $isEdit ? [] : $this->typedNames($input['typed'] ?? []));
        if (!$res['ok']) {
            $this->refuse($res);
        }
        $newId = (int) $res['id'];
        $action = $res['created'] ? 'plugmaster_save' : 'plugmaster_update';
        $changes = (!$res['created'] && is_array($res['record'] ?? null)) ? ActivityLog::changes($before, $res['record']) : [];
        ActivityLog::record($action, PlugMaster::MAIN_TABLE, (string) $newId, array_filter([
            'stage' => $stage, 'vin' => $res['record']['vin'] ?? '', 'changes' => $changes,
        ], static fn ($v): bool => $v !== []));
        $this->logSynced($res['synced'] ?? null, $newId);
        EventBroadcaster::publish(
            'admin_activity',
            $res['created'] ? 'Plug Master Created' : 'Plug Master Updated',
            $res['created']
                ? $this->user() . " created plug master #{$newId}."
                : $this->user() . " saved stage {$stage} of plug master #{$newId}.",
            ['action' => $action, 'table_name' => PlugMaster::MAIN_TABLE, 'record_id' => $newId]
        );
        $this->json(['success' => true, 'id' => $newId, 'created' => $res['created'],
            'record' => $res['record'] === null ? null : $this->plugs->withVehicleDetails([$res['record']])[0],
            'synced' => self::syncedIds($res['synced'] ?? null)]);
    }

    /**
     * What a save with ticked records did, for the page.
     *
     * @param array<string, mixed>|null $synced
     * @return array<string, mixed>|null
     */
    private static function syncedIds(?array $synced): ?array
    {
        return $synced === null ? null : [
            'plugmaster' => array_keys($synced['plugmaster']), 'supplementary' => array_keys($synced['supplementary']), 'skipped' => $synced['skipped'],
        ];
    }

    /**
     * Each record updated with another's Stage 1 changes: its own line in the
     * activity log with the old and new values, and one notice per table, so
     * every open console reads it afresh.
     *
     * @param array<string, mixed>|null $synced
     */
    private function logSynced(?array $synced, int $fromId): void
    {
        foreach (['plugmaster' => ['plugmaster_update', PlugMaster::MAIN_TABLE, 'plug master'],
            'supplementary' => ['vin_update', '3v_supplementary', 'Supplementary']] as $key => [$action, $table, $name]) {
            $done = $synced[$key] ?? [];
            foreach ($done as $id => $set) {
                ActivityLog::record($action, $table, (string) $id, ['synced_from' => 'plug master #' . $fromId, 'changes' => $set]);
            }
            if ($done !== []) {
                $ids = array_keys($done);
                EventBroadcaster::publish(
                    'admin_activity',
                    $key === 'plugmaster' ? 'Plug Master Updated' : 'Record Updated',
                    $this->user() . ' updated ' . count($ids) . " {$name} record" . (count($ids) === 1 ? '' : 's') . " with plug master #{$fromId}'s changes.",
                    ['action' => $action, 'table_name' => $table, 'record_id' => $ids[0]]
                );
            }
        }
    }

    /** Duplicate: a whole record saved as a new one. */
    public function save(): void
    {
        // A whole record at once: Duplicate's copy.
        AppGuard::requireAnyTab(['plugmaster:duplicate']);
        $input = $this->input();
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $sourceId = (int) ($input['sourceId'] ?? 0);
        // A copy keeps the source's TH No and Comment, which are not on the form.
        $source = $sourceId > 0 ? $this->plugs->find($sourceId) : null;
        if ($source !== null) {
            foreach (['thno', 'comment'] as $c) {
                if (!array_key_exists($c, $fields)) {
                    $fields[$c] = (string) ($source[$c] ?? '');
                }
            }
        }
        // A copy: whoever duplicates it is its Personnel, and its Note says
        // where it came from unless the source had a note of its own.
        $note = trim((string) ($fields['note'] ?? ''));
        if ($sourceId > 0 && ($note === '' || strcasecmp($note, PlugMaster::NOT_APPLICABLE) === 0 || $note === PlugMaster::NOTE_ADDED)) {
            $fields['note'] = 'Plug duplicated from #' . $sourceId;
        }
        // A copy keeps the source's VIN and VFAM Ref and takes the next FamRef
        // (PlugMaster::create()). A source that is gone is refused, not saved
        // as a record of its own.
        if ($sourceId > 0 && $source === null) {
            $this->json(['success' => false, 'message' => "Plug master #{$sourceId} no longer exists — search the VIN again."], 404);
        }
        $res = $this->plugs->create($fields, $this->user(), PlugMaster::NOTE_ADDED, $source);
        if ($res['id'] === null) {
            $this->refuse($res);
        }
        $id = $res['id'];
        $action = $sourceId > 0 ? 'plugmaster_duplicate' : 'plugmaster_save';
        ActivityLog::record($action, PlugMaster::MAIN_TABLE, (string) $id, ['vin' => $fields['vin'] ?? '', 'sourceId' => $sourceId ?: null]);
        EventBroadcaster::publish(
            'admin_activity',
            $sourceId > 0 ? 'Plug Master Duplicated' : 'Plug Master Created',
            $this->user() . ($sourceId > 0 ? " copied plug master #{$sourceId} to #{$id}." : " created plug master #{$id}."),
            ['action' => $action, 'table_name' => PlugMaster::MAIN_TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true, 'id' => $id, 'record' => $this->plugs->find($id)]);
    }

    public function update(): void
    {
        // Edit's grid, and Duplicate's (which may change the source record too).
        AppGuard::requireAnyTab(['plugmaster:edit', 'plugmaster:duplicate']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Record id is required.'], 400);
        }
        $sync = is_array($input['sync'] ?? null) ? $input['sync'] : [];
        $synced = null;
        $before = $this->plugs->find($id) ?? [];
        $error = $this->plugs->update($id, $fields, $this->user(), $sync, $this->maySupplementary(), $synced, $this->typedNames($input['typed'] ?? []));
        if ($error !== null) {
            $this->json(['success' => false, 'message' => $error], 422);
        }
        $after = $this->plugs->find($id);
        ActivityLog::record('plugmaster_update', PlugMaster::MAIN_TABLE, (string) $id, array_filter([
            'vin' => (string) ($after['vin'] ?? $before['vin'] ?? ''),
            'changes' => ActivityLog::changes($before, $after ?? []),
        ], static fn ($v): bool => $v !== '' && $v !== []));
        $this->logSynced($synced, $id);
        EventBroadcaster::publish(
            'admin_activity',
            'Plug Master Updated',
            $this->user() . " updated plug master #{$id}.",
            ['action' => 'plugmaster_update', 'table_name' => PlugMaster::MAIN_TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true, 'record' => $after, 'synced' => self::syncedIds($synced)]);
    }

    public function delete(): void
    {
        // Deleting is on Edit's grid and on Duplicate's results.
        AppGuard::requireAnyTab(['plugmaster:edit', 'plugmaster:duplicate']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0 || !$this->plugs->delete($id)) {
            $this->json(['success' => false, 'message' => 'The record could not be deleted — it may already be gone.'], 404);
        }
        ActivityLog::record('plugmaster_delete', PlugMaster::MAIN_TABLE, (string) $id, []);
        EventBroadcaster::publish(
            'admin_activity',
            'Plug Master Deleted',
            $this->user() . " deleted plug master #{$id}.",
            ['action' => 'plugmaster_delete', 'table_name' => PlugMaster::MAIN_TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true]);
    }

    /**
     * A refused save. A VIN that is already on file answers 409 with code
     * "vin_exists" and the records holding it, so the form can offer Edit.
     *
     * @param array<string, mixed> $res
     */
    private function refuse(array $res): void
    {
        if (!empty($res['existing'])) {
            $this->json([
                'success' => false,
                'code' => 'vin_exists',
                'message' => $res['error'],
                'existing' => $res['existing'],
            ], 409);
        }
        $this->json(['success' => false, 'message' => $res['error']], 422);
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->json(['success' => false, 'message' => 'This request must be a POST.'], 405);
        }
        $input = json_decode((string) file_get_contents('php://input'), true);
        return is_array($input) ? $input : $_POST;
    }

    private function user(): string
    {
        return (string) ($_SESSION['user']['username'] ?? 'Console User');
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): void
    {
        $data = Debug::attach($data);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
