<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/DataSheet.php';
require_once __DIR__ . '/../models/FamlineFill.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * JSON API for the plugdetails and Apref tabs (user, 2026-11-20) - the rules are
 * in models/DataSheet.php. ?sheet=famline | apref names the table; each is
 * its own module in Permissions & Roles (app_section:famline / :apref), with
 * Create (app_tab:<sheet>:create - new rows) and Edit (app_tab:<sheet>:edit -
 * find rows and change them). Every write is in the activity log.
 *
 *   GET  /api/sheet/columns?sheet=   the table's columns, in its order
 *   POST /api/sheet/add?sheet=       {rows: [{column: value}, ...]}
 *   GET  /api/sheet/fill?sheet=famline&vin=|&vfam=   a vehicle's details for Create (FamlineFill)
 *   GET  /api/sheet/choices?sheet=apref[&crossrefno=]   the lookups' lists, and plugdetails' brand / type of a plug
 *   GET  /api/sheet/find?sheet=      by=vin|vfam|oem_no&q= the rows found (plugdetails' Edit), or ids=1,2,3
 *   GET  /api/sheet/search?sheet=    the rows its columns' boxes find (Edit, Duplicate): vin=&vfam=&oem_no= ...
 *   GET  /api/sheet/all?sheet=       every row, the newest first (no longer used by a screen)
 *   POST /api/sheet/supp-changes?sheet=famline   {ids, own} or {row}: in what they differ from Supplementary (FamlineFill::suppEdits())
 *   POST /api/sheet/update?sheet=    {changes: [{id, set: {...}, was: {...}}]}
 *   POST /api/sheet/delete?sheet=    {id}
 */
final class DataSheetController
{
    private DataSheet $sheet;
    private string $id;

    public function __construct()
    {
        AppGuard::requireAuth();
        $id = strtolower((string) ($_GET['sheet'] ?? ''));
        if (!isset(DataSheet::SHEETS[$id])) {
            $this->json(['success' => false, 'message' => 'Which table? (plugdetails or apref)'], 400);
        }
        AppGuard::requireSection('app_section:' . $id);
        $this->id = $id;
        $this->sheet = new DataSheet($id);
    }

    /** The table's columns, for Create's heads and Edit's grid. */
    public function columns(): void
    {
        AppGuard::requireAnyTab([$this->id . ':create', $this->id . ':edit', $this->id . ':duplicate']);
        try {
            $cols = $this->sheet->columns();
            $this->json(['success' => true, 'sheet' => $this->id, 'label' => $this->sheet->label(), 'table' => $this->sheet->table(),
                'columns' => $cols, 'search' => $this->sheet->searchWords(), 'max_add' => DataSheet::MAX_ADD]);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => $e instanceof \RuntimeException ? $e->getMessage() : 'The columns could not be read.'], 500);
        }
    }

    /** Create's Save. */
    public function add(): void
    {
        // Duplicate saves its copy as a new row, as Create saves a record.
        AppGuard::requireAnyTab([$this->id . ':create', $this->id . ':duplicate']);
        $input = $this->input();
        $res = $this->sheet->add($input['rows'] ?? null, $this->user());
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']] + $res, 422);
        }
        $ids = array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $res['added']);
        $keys = array_map(fn (array $r): string => $this->keyOf($r), $res['added']);
        ActivityLog::record($this->id . '_add', $this->sheet->table(), implode(',', array_filter($ids)), [
            'rows' => count($res['added']), 'keys' => array_slice($keys, 0, 50),
        ]);
        $this->announce($this->sheet->label() . ' Rows Added', 'added ' . count($res['added']) . ' ' . $this->sheet->label() . ' row'
            . (count($res['added']) === 1 ? '' : 's') . (count($keys) <= 3 ? ': ' . implode(', ', $keys) : ''), $this->id . '_add', (int) ($ids[0] ?? 0));
        $this->json(['success' => true] + $res);
    }

    /**
     * plugdetails' Create (user, 2026-11-23: "when VIN or VFAM is entered,
     * automatically autofill"): the vehicle's details on file - see FamlineFill.
     */
    public function fill(): void
    {
        AppGuard::requireAnyTab([$this->id . ':create']);
        if ($this->id !== 'famline') {
            $this->json(['success' => false, 'message' => 'Only plugdetails fills itself in.'], 400);
        }
        $vin = mb_substr(trim((string) ($_GET['vin'] ?? '')), 0, 64);
        $vfam = mb_substr(trim((string) ($_GET['vfam'] ?? '')), 0, 64);
        $this->json(['success' => true] + (new FamlineFill())->find($vin, $vfam));
    }

    /**
     * Apref's lookups (user, 2026-12-07): the lists Cross Ref Brand, Pro
     * Brand and Plug Type are picked from (DataSheet::choices()) and, with
     * ?crossrefno=, what plugdetails says that plug's brand and type are
     * (DataSheet::suggest()). Reads only.
     */
    public function choices(): void
    {
        AppGuard::requireAnyTab([$this->id . ':create', $this->id . ':edit', $this->id . ':duplicate']);
        try {
            $out = ['success' => true, 'choices' => $this->sheet->choices()];
            $cross = mb_substr(trim((string) ($_GET['crossrefno'] ?? '')), 0, 100);
            if ($cross !== '') {
                $out['suggest'] = $this->sheet->suggest($cross);
            }
            // ?check=<column>&q=: the rows already holding it (DataSheet::onFile()) -
            // Create's "already on file, open it in Edit".
            $check = trim((string) ($_GET['check'] ?? ''));
            if ($check !== '') {
                $out['onfile'] = $this->sheet->onFile($check, mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
            }
            $this->json($out);
        } catch (\InvalidArgumentException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The ' . $this->sheet->label() . ' lists could not be read.'], 500);
        }
    }

    /**
     * plugdetails' Edit and Create (user, 2026-11-25): in what rows differ from
     * their VIN's Supplementary record. {ids}: rows on file (the ones found);
     * {own}: the one open in the form, and the other rows of its VIN; {row}:
     * the form as typed. Reads only; what is ticked goes through update().
     */
    public function suppChanges(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit', $this->id . ':create']);
        if ($this->id !== 'famline') {
            $this->json(['success' => false, 'message' => 'Only plugdetails is compared with Supplementary.'], 400);
        }
        $input = $this->input();
        try {
            $fill = new FamlineFill();
            $own = (int) ($input['own'] ?? 0);
            if (is_array($input['row'] ?? null)) {
                $row = ['id' => 0];
                foreach (['vin', ...FamlineFill::FIELDS] as $f) {
                    $v = $input['row'][$f] ?? '';
                    $row[$f] = is_scalar($v) ? mb_substr(trim((string) $v), 0, 100) : '';
                }
                $this->json(['success' => true] + $fill->suppEdits([$row]));
            }
            if ($own > 0) {
                $mine = $this->sheet->findIds([$own]);
                $rows = $mine;
                foreach ($mine === [] ? [] : $fill->sameVin((string) $mine[0]['vin']) as $r) {
                    if ((int) $r['id'] !== $own) {
                        $rows[] = $r;
                    }
                }
                $this->json(['success' => true] + $fill->suppEdits($rows, $own));
            }
            $ids = is_array($input['ids'] ?? null) ? array_map(static fn ($i): int => is_scalar($i) ? (int) $i : 0, $input['ids']) : [];
            $this->json(['success' => true] + $fill->suppEdits($this->sheet->findIds($ids)));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Supplementary could not be compared.'], 500);
        }
    }

    /**
     * Edit and Duplicate: the rows the boxes filled in find, every one ANDed
     * (DataSheet::search()).
     */
    public function search(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit', $this->id . ':duplicate']);
        $criteria = [];
        try {
            foreach ($this->sheet->columns() as $col) {
                if ($col['search']) {
                    $criteria[$col['name']] = mb_substr(trim((string) ($_GET[$col['name']] ?? '')), 0, 500);
                }
            }
            foreach (array_keys((array) (DataSheet::SHEETS[$this->id]['combine'] ?? [])) as $key) {
                $criteria[$key] = mb_substr(trim((string) ($_GET[$key] ?? '')), 0, 500);
            }
            $this->json(['success' => true] + $this->sheet->search($criteria));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The ' . $this->sheet->label() . ' rows could not be read.'], 500);
        }
    }

    /**
     * plugdetails' Edit (user, 2026-11-23: "all data must not show"): the rows
     * whose `by` column holds `q`, or the ones with these ids.
     */
    public function find(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit']);
        try {
            $ids = trim((string) ($_GET['ids'] ?? ''));
            if ($ids !== '') {
                $rows = $this->sheet->findIds(array_map('intval', explode(',', $ids)));
                $this->json(['success' => true, 'rows' => $rows, 'total' => count($rows), 'more' => false, 'short' => false]);
            }
            $q = mb_substr((string) ($_GET['q'] ?? ''), 0, 2000);
            $this->json(['success' => true] + $this->sheet->find((string) ($_GET['by'] ?? ''), $q));
        } catch (\InvalidArgumentException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The ' . $this->sheet->label() . ' rows could not be read.'], 500);
        }
    }

    /**
     * Edit: every row of the table, the newest first (user, 2026-11-20: "make
     * sure in Edit all data is fetched, no matter how long it is") - written
     * out one row at a time, each as its values in `columns` order, so the
     * whole of plugdetails (23,000 rows and more) is never held in memory. The
     * screen then searches them as the user types.
     *   {"success":true,"columns":[...],"rows":[[...],[...]],"total":n}
     */
    public function all(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit']);
        try {
            $names = array_map(static fn (array $c): string => $c['name'], $this->sheet->columns());
            $stmt = $this->sheet->allRows();
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The ' . $this->sheet->label() . ' rows could not be read.'], 500);
        }
        @set_time_limit(300);
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        echo '{"success":true,"sheet":', json_encode($this->id), ',"columns":', json_encode($names, $flags), ',"rows":[';
        $n = 0;
        $broke = false;
        try {
            while (($r = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                echo $n ? ',' : '', json_encode(array_map(static fn ($v): string => $v === null ? '' : (string) $v, $r), $flags);
                $n++;
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $broke = true;
        }
        // A read that stopped part way says so: the screen shows what came and warns.
        echo '],"total":', $n, $broke ? ',"partial":true' : '', '}';
        exit;
    }

    /** Edit's Save changes. */
    public function update(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit']);
        $input = $this->input();
        $res = $this->sheet->update($input['changes'] ?? null);
        if ($res['error'] !== null) {
            $status = $res['conflicts'] !== [] || $res['gone'] !== [] ? 409 : 422;
            $this->json(['success' => false, 'message' => $res['error']] + $res, $status);
        }
        $changed = array_keys($res['diffs']);
        if ($changed !== []) {
            $byId = [];
            foreach ($res['rows'] as $r) {
                $byId[(int) ($r['id'] ?? 0)] = $r;
            }
            $keys = array_map(fn (int $id): string => isset($byId[$id]) ? $this->keyOf($byId[$id]) : (string) $id, $changed);
            ActivityLog::record($this->id . '_update', $this->sheet->table(), implode(',', $changed), [
                'rows' => count($changed), 'changes' => array_slice($res['diffs'], 0, 50, true),
            ] + (($input['source'] ?? '') === 'supplementary' ? ['synced_from' => 'supplementary'] : []));
            $this->announce($this->sheet->label() . ' Rows Updated', 'changed ' . count($changed) . ' ' . $this->sheet->label() . ' row'
                . (count($changed) === 1 ? '' : 's') . (count($keys) <= 3 ? ': ' . implode(', ', $keys) : ''), $this->id . '_update', $changed[0]);
        }
        $this->json(['success' => true, 'rows' => $res['rows'], 'changed' => count($changed)]);
    }

    /**
     * Edit's Delete: {id}. Part of Edit, as Incomplete VINs' Delete is part of
     * its tabs. The row as it was - every column - goes into the activity log.
     */
    public function delete(): void
    {
        AppGuard::requireAnyTab([$this->id . ':edit']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        $res = $this->sheet->delete($id);
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']] + $res, 422);
        }
        if ($res['gone']) {
            $this->json(['success' => true, 'gone' => true, 'id' => $id]);
        }
        $row = (array) $res['row'];
        $key = $this->keyOf($row);
        ActivityLog::record($this->id . '_delete', $this->sheet->table(), (string) $id, ['key' => $key, 'deleted_row' => $row]);
        $this->announce($this->sheet->label() . ' Row Deleted', 'deleted ' . $this->sheet->label() . ' row ' . $key, $this->id . '_delete', $id);
        $this->json(['success' => true, 'gone' => false, 'id' => $id, 'key' => $key]);
    }

    /** A row as the log names it: its VIN (plugdetails) or Cross Ref No (Apref), else its id. */
    private function keyOf(array $r): string
    {
        $k = $this->id === 'famline' ? ($r['vin'] ?? '') : ($r['crossrefno'] ?? '');
        return $k !== '' ? (string) $k : 'id ' . ($r['id'] ?? '?');
    }

    private function announce(string $title, string $what, string $action, int $id): void
    {
        try {
            EventBroadcaster::publish('admin_activity', $title, $this->user() . ' ' . $what . '.', [
                'action' => $action, 'table_name' => $this->sheet->table(), 'record_id' => $id,
            ]);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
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

    /** The signed-in user: plugdetails' personnel on a new row left without one. */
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
