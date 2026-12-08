<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/Mayt.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * JSON API for the MAYT tab (Create, Edit, Duplicate, Report) — the rules are
 * applied in models/Mayt.php — gated on its own section (Permissions & Roles:
 * app_section:mayt). Create finds its vehicle through /api/vin/search-records
 * and /api/vin/supp-by-id, as Trim's Create does.
 */
final class MaytController
{
    private Mayt $mayt;

    public function __construct()
    {
        AppGuard::requireAuth();
        AppGuard::requireSection('app_section:mayt');
        $this->mayt = new Mayt();
    }

    /** Edit / Duplicate / Report: lines by VIN and/or VFAM. */
    public function search(): void
    {
        $this->json(['records' => $this->mayt->search(
            (string) ($_GET['vin'] ?? ''),
            (string) ($_GET['vfam'] ?? ''),
            (int) ($_GET['limit'] ?? 200)
        )]);
    }

    /** Create: the lines a record (VFAM at a VFAM Ref) already has. */
    public function existing(): void
    {
        $this->json(['records' => $this->mayt->linesOf(
            (string) ($_GET['vfam'] ?? ''),
            (string) ($_GET['vfamref'] ?? '')
        )]);
    }

    public function byId(): void
    {
        $row = $this->mayt->find((int) ($_GET['id'] ?? 0));
        $this->json($row === null ? ['match' => false] : ['match' => true, 'record' => $row]);
    }

    /**
     * Create: the lines of one 3V_supplementary record. adopt (user,
     * 2026-11-19): the new years of a record whose years changed in
     * Supplementary - its lines on file inside the new years take the new
     * Gen From / Gen To in the same go (Mayt::createLines()).
     */
    public function save(): void
    {
        AppGuard::requireAnyTab(['mayt:create']);
        $input = $this->input();
        $lines = is_array($input['lines'] ?? null) ? $input['lines'] : [];
        $suppId = (int) ($input['suppId'] ?? 0);
        $res = $this->mayt->createLines($suppId, $lines, $this->user(), !empty($input['adopt']));
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        $ids = $res['ids'];
        $adopted = $res['adopted'];
        if ($ids === [] && $adopted === 0) {
            // Every line was already on file: nothing written, nothing to announce.
            $this->json(['success' => true, 'ids' => [], 'skipped' => $res['skipped'], 'adopted' => 0]);
        }
        $first = $ids !== [] ? $this->mayt->find($ids[0]) : null;
        $vin = (string) ($first['vin'] ?? '');
        ActivityLog::record('mayt_save', Mayt::TABLE, implode(',', $ids), ['vin' => $vin, 'suppId' => $suppId, 'lines' => count($ids), 'adopted_new_range' => $adopted]);
        $words = [];
        if ($ids !== []) {
            $words[] = 'saved ' . count($ids) . ' MAYT line' . (count($ids) === 1 ? '' : 's') . ($vin !== '' ? " for {$vin}" : '');
        }
        if ($adopted > 0) {
            $words[] = 'moved ' . $adopted . ' line' . ($adopted === 1 ? '' : 's') . ' on file to the record\'s new years';
        }
        EventBroadcaster::publish(
            'admin_activity',
            'MAYT Created',
            $this->user() . ' ' . implode(' and ', $words) . '.',
            ['action' => 'mayt_save', 'table_name' => Mayt::TABLE, 'record_id' => $ids[0] ?? $suppId]
        );
        $this->json(['success' => true, 'ids' => $ids, 'skipped' => $res['skipped'], 'adopted' => $adopted]);
    }

    public function update(): void
    {
        AppGuard::requireAnyTab(['mayt:edit']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        $fields = is_array($input['fields'] ?? null) ? array_intersect_key($input['fields'], array_flip(Mayt::EDITABLE)) : [];
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Line id is required.'], 400);
        }
        $before = $this->mayt->find($id) ?? [];
        $error = $this->mayt->update($id, $fields);
        if ($error !== null) {
            $this->json(['success' => false, 'message' => $error], 422);
        }
        $after = $this->mayt->find($id) ?? [];
        ActivityLog::record('mayt_update', Mayt::TABLE, (string) $id, array_filter([
            'vin' => (string) ($after['vin'] ?? $before['vin'] ?? ''),
            'changes' => ActivityLog::changes($before, $after),
        ], static fn ($v): bool => $v !== '' && $v !== []));
        EventBroadcaster::publish(
            'admin_activity',
            'MAYT Updated',
            $this->user() . " updated MAYT #{$id}.",
            ['action' => 'mayt_update', 'table_name' => Mayt::TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true, 'record' => $this->mayt->find($id)]);
    }

    /**
     * Edit's +: a new line for the vehicle of a stored one (sourceId), at the
     * year and serials typed — saved the way Duplicate saves a copy.
     */
    public function addLine(): void
    {
        AppGuard::requireAnyTab(['mayt:edit']);
        $input = $this->input();
        $sourceId = (int) ($input['sourceId'] ?? 0);
        $fields = is_array($input['fields'] ?? null) ? array_intersect_key($input['fields'], array_flip(['year', 'serialfr', 'serialto'])) : [];
        if (Mayt::untouched((string) ($fields['serialfr'] ?? ''), (string) ($fields['serialto'] ?? ''))) {
            $this->json(['success' => false, 'message' => 'Fill in Serial From / Serial To on the new line.'], 422);
        }
        $res = $this->mayt->duplicate($sourceId, $fields, $this->user());
        if ($res['id'] === null) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        $id = $res['id'];
        ActivityLog::record('mayt_add_line', Mayt::TABLE, (string) $id, ['sourceId' => $sourceId]);
        EventBroadcaster::publish(
            'admin_activity',
            'MAYT Line Added',
            $this->user() . " added MAYT #{$id}.",
            ['action' => 'mayt_add_line', 'table_name' => Mayt::TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true, 'id' => $id, 'record' => $this->mayt->find($id)]);
    }

    /** Duplicate: a line saved again as a new one; the source stays as it is. */
    public function duplicate(): void
    {
        AppGuard::requireAnyTab(['mayt:duplicate']);
        $input = $this->input();
        $sourceId = (int) ($input['sourceId'] ?? 0);
        $fields = is_array($input['fields'] ?? null) ? array_intersect_key($input['fields'], array_flip(Mayt::EDITABLE)) : [];
        $res = $this->mayt->duplicate($sourceId, $fields, $this->user());
        if ($res['id'] === null) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        $id = $res['id'];
        ActivityLog::record('mayt_duplicate', Mayt::TABLE, (string) $id, ['sourceId' => $sourceId]);
        EventBroadcaster::publish(
            'admin_activity',
            'MAYT Duplicated',
            $this->user() . " copied MAYT #{$sourceId} to #{$id}.",
            ['action' => 'mayt_duplicate', 'table_name' => Mayt::TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true, 'id' => $id, 'record' => $this->mayt->find($id)]);
    }

    /**
     * End to End and Create (user, 2026-11-25): what lines would take from
     * Supplementary. ids: lines (End to End); supp: Supplementary records
     * (Create), which also answers `moved`, the lines of a record whose VFAM
     * or Ref was changed there. Reads only.
     */
    public function suppChanges(): void
    {
        AppGuard::requireAnyTab(['mayt:edit', 'mayt:create']);
        $list = static fn (string $k): array => array_filter(explode(',', (string) ($_GET[$k] ?? '')), 'ctype_digit');
        $moved = [];
        if (isset($_GET['supp'])) {
            $of = $this->mayt->linesOfRecords(array_map('intval', $list('supp')));
            $lines = $of['lines'];
            $moved = $of['moved'];
        } else {
            $lines = $this->mayt->byIds(array_map('intval', $list('ids')));
        }
        $this->json(['success' => true, 'rows' => $this->mayt->suppChanges($lines), 'moved' => (object) $moved]);
    }

    /**
     * The ticked values of Supplementary taken by the lines, and the new
     * years added to them (Mayt::takeSupplementary()). Nothing is deleted.
     */
    public function takeSupplementary(): void
    {
        AppGuard::requireAnyTab(['mayt:edit', 'mayt:create']);
        $input = $this->input();
        $res = $this->mayt->takeSupplementary(is_array($input['list'] ?? null) ? $input['list'] : [], $this->user());
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 409);
        }
        foreach ($res['taken'] as $t) {
            ActivityLog::record('mayt_update', Mayt::TABLE, implode(',', $t['ids']), [
                'vin' => $t['now']['vin'], 'synced_from' => 'supplementary #' . $t['supp_id'], 'changes' => $t['changes'], 'added_lines' => $t['added'],
            ]);
            EventBroadcaster::publish(
                'admin_activity',
                'MAYT Updated',
                $this->user() . ' updated the MAYT lines of ' . ($t['now']['vin'] !== '' ? $t['now']['vin'] : $t['now']['vfam']) . ' with Supplementary\'s values'
                    . ($t['added'] !== [] ? ' and added ' . count($t['added']) . ' line' . (count($t['added']) === 1 ? '' : 's') . ' (' . $t['years'] . ')' : '') . '.',
                ['action' => 'mayt_update', 'table_name' => Mayt::TABLE, 'record_id' => $t['ids'][0]]
            );
        }
        $this->json(['success' => true, 'taken' => $res['taken'], 'skipped' => $res['skipped']]);
    }

    public function delete(): void
    {
        // Deleting is on Edit's lines.
        AppGuard::requireAnyTab(['mayt:edit']);
        $input = $this->input();
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0 || !$this->mayt->delete($id)) {
            $this->json(['success' => false, 'message' => 'The line could not be deleted — it may already be gone.'], 404);
        }
        ActivityLog::record('mayt_delete', Mayt::TABLE, (string) $id, []);
        EventBroadcaster::publish(
            'admin_activity',
            'MAYT Deleted',
            $this->user() . " deleted MAYT #{$id}.",
            ['action' => 'mayt_delete', 'table_name' => Mayt::TABLE, 'record_id' => $id]
        );
        $this->json(['success' => true]);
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
