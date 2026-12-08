<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/IncompleteVin.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * JSON API for the Incomplete VINs tab (Input, Report) — the rules are in
 * models/IncompleteVin.php, the rows in 5_vin_process_tracking — gated on
 * its own section (Permissions & Roles: app_section:incomplete). Input adds
 * VINs with the processes not done ticked, or changes one already on the
 * list; Report finds them by VIN and period. Delete hides a record and Restore
 * brings it back (user, 2026-11-25): nothing is erased.
 * Staff is always the signed-in user. Every write is in the activity log.
 */
final class IncompleteVinController
{
    private IncompleteVin $list;

    public function __construct()
    {
        AppGuard::requireAuth();
        AppGuard::requireSection('app_section:incomplete');
        $this->list = new IncompleteVin();
    }

    /**
     * The VINs typed (one or several), exactly, and / or the ones saved in a
     * period (user, 2026-11-25): from / to days, saved=1 for a period without
     * VINs - with neither day, every VIN. Hidden ones are in neither; `deleted`
     * names the VINs typed that have one, for Restore.
     */
    public function search(): void
    {
        AppGuard::requireAnyTab(['incomplete:report', 'incomplete:input']);
        $vin = trim((string) ($_GET['vin'] ?? ''));
        $from = trim((string) ($_GET['from'] ?? ''));
        $to = trim((string) ($_GET['to'] ?? ''));
        $res = $vin === '' && !empty($_GET['saved']) ? $this->list->saved($from, $to) : $this->list->search($vin, $from, $to);
        $this->json(['success' => $res['error'] === null] + $res, $res['error'] === null ? 200 : 422);
    }

    /**
     * Input: the VINs, the processes not done (not_done: e.g. ["Plug","MAYT"]),
     * and the complaint. A VIN not on the list is added; one on it is changed
     * in place. exact: its record was on screen, so the ticks and the
     * complaint are its whole state from now.
     */
    public function save(): void
    {
        AppGuard::requireAnyTab(['incomplete:input']);
        $input = $this->input();
        $this->requireCurrentPage($input);
        $notDone = IncompleteVin::processList($input['not_done'] ?? []);
        $res = $this->list->add(
            (string) ($input['vin'] ?? ''),
            $notDone,
            isset($input['complain']) ? (string) $input['complain'] : null,
            $this->user(),
            !empty($input['exact'])
        );
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']] + $res, 422);
        }
        $written = array_merge($res['added'], $res['updated']);
        if ($written !== []) {
            $vins = array_map(static fn (array $r): string => (string) $r['vin'], $written);
            $what = [];
            foreach ($written as $r) {
                $what[(string) $r['vin']] = ['not_done' => $r['open'], 'done_now' => $r['done_now'], 'reopened' => $r['reopened']];
            }
            ActivityLog::record('incomplete_vin_save', IncompleteVin::TABLE, implode(',', array_map(static fn (array $r): string => (string) $r['id'], $written)), [
                'vins' => $vins, 'ticked_not_done' => $notDone, 'rows' => $what,
                'added' => count($res['added']), 'updated' => count($res['updated']),
            ]);
            $this->announce('Incomplete VINs Saved', 'saved ' . count($vins) . ' incomplete VIN' . (count($vins) === 1 ? '' : 's')
                . (count($vins) <= 3 ? ': ' . implode(', ', $vins) : ''), 'incomplete_vin_save', (int) $written[0]['id']);
        }
        $this->json(['success' => true] + $res);
    }

    /**
     * Report's Edit: {id, vin, not_done, complain, remarks, stamp}. stamp
     * is the row's updated_at (or created_at) as the screen saw it.
     */
    public function update(): void
    {
        AppGuard::requireAnyTab(['incomplete:report', 'incomplete:input']);
        $input = $this->input();
        $this->requireCurrentPage($input);
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Which VIN? Open it again from the list.'], 422);
        }
        $res = $this->list->update(
            $id,
            (string) ($input['vin'] ?? ''),
            IncompleteVin::processList($input['not_done'] ?? []),
            isset($input['complain']) ? (string) $input['complain'] : null,
            isset($input['remarks']) ? (string) $input['remarks'] : null,
            $this->user(),
            isset($input['stamp']) && $input['stamp'] !== '' ? (string) $input['stamp'] : null
        );
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']] + $res, $res['conflict'] ? 409 : ($res['gone'] ? 404 : 422));
        }
        if ($res['changed'] && $res['row'] !== null && $res['before'] !== null) {
            $b = $res['before'];
            $a = $res['row'];
            $diff = [];
            foreach (['vin', 'complain', 'remarks'] as $k) {
                if ((string) $b[$k] !== (string) $a[$k]) {
                    $diff[$k] = ['from' => $b[$k], 'to' => $a[$k]];
                }
            }
            if ($b['open'] !== $a['open']) {
                $diff['not_done'] = ['from' => $b['open'], 'to' => $a['open']];
            }
            ActivityLog::record('incomplete_vin_update', IncompleteVin::TABLE, (string) $id, [
                'vin' => $a['vin'], 'changes' => $diff, 'done_now' => $res['done_now'], 'reopened' => $res['reopened'],
            ]);
            $this->announce('Incomplete VIN Updated', 'updated incomplete VIN ' . $a['vin'], 'incomplete_vin_update', $id);
        }
        $this->json(['success' => true, 'changed' => $res['changed'], 'row' => $res['row'], 'done_now' => $res['done_now'], 'reopened' => $res['reopened']]);
    }

    /** Delete: {id} - in Input only (user, 2026-11-25). The record is hidden, not erased; as it was, it goes into the activity log too. */
    public function delete(): void
    {
        AppGuard::requireAnyTab(['incomplete:input']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Which VIN? Open it again from the list.'], 422);
        }
        $res = $this->list->delete($id, $this->user());
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 500);
        }
        if ($res['gone']) {
            // Already gone - what the user wanted.
            $this->json(['success' => true, 'gone' => true, 'id' => $id]);
        }
        $row = $res['row'];
        unset($row['vehicle']);
        ActivityLog::record('incomplete_vin_delete', IncompleteVin::TABLE, (string) $id, ['vin' => $row['vin'], 'hidden' => true, 'deleted_row' => $row]);
        $this->announce('Incomplete VIN Deleted', 'deleted incomplete VIN ' . $row['vin'], 'incomplete_vin_delete', $id);
        $this->json(['success' => true, 'id' => $id, 'vin' => $row['vin']]);
    }

    /** Restore: {id} of a hidden record, back on the list as it was. */
    public function restore(): void
    {
        AppGuard::requireAnyTab(['incomplete:report', 'incomplete:input']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Which VIN? Search it again.'], 422);
        }
        $res = $this->list->restore($id);
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 409);
        }
        if ($res['gone']) {
            $this->json(['success' => true, 'gone' => true, 'id' => $id]);
        }
        $vin = (string) ($res['row']['vin'] ?? '');
        ActivityLog::record('incomplete_vin_restore', IncompleteVin::TABLE, (string) $id, ['vin' => $vin] + (array) $res['was']);
        $this->announce('Incomplete VIN Restored', 'restored incomplete VIN ' . $vin, 'incomplete_vin_restore', $id);
        $this->json(['success' => true, 'id' => $id, 'vin' => $vin, 'row' => $res['row']]);
    }
    /**
     * A page loaded before 2026-11-19 sends plug / duty ticked as DONE; read
     * now, every tick would mean the opposite. It is asked to reload instead.
     *
     * @param array<string, mixed> $input
     */
    private function requireCurrentPage(array $input): void
    {
        if (!array_key_exists('not_done', $input)) {
            $this->json(['success' => false, 'message' => 'This page is out of date: reload it (Ctrl+F5), then save again. Nothing was saved.'], 409);
        }
    }

    private function announce(string $title, string $what, string $action, int $id): void
    {
        EventBroadcaster::publish('admin_activity', $title, $this->user() . ' ' . $what . '.', [
            'action' => $action, 'table_name' => IncompleteVin::TABLE, 'record_id' => $id,
        ]);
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

    /** The signed-in user: the VIN's staff. */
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
