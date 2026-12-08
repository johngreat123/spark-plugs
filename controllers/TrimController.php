<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/Trim.php';
require_once __DIR__ . '/../models/VinDetail.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * JSON API behind Add — Trim: writes a year's worth of trim/MSRP rows for
 * one vehicle family in a single call.
 *
 * Every method here requires a signed-in session — see AppGuard. This whole
 * controller only ever exists to serve the console at /dashboard, so nothing
 * in it has a legitimate unauthenticated caller.
 */
final class TrimController
{
    private Trim $trim;
    private VinDetail $vinDetail;

    public function __construct()
    {
        AppGuard::requireAuth();
        $this->trim = new Trim();
        $this->vinDetail = new VinDetail();
    }

    /**
     * Was Create Trim's save of trim rows. Create Trim now only creates years
     * (createYears()), and trims are added on Add Trim (replicate()), where a
     * trim goes only into a year that exists (user, 2026-11-16). So this
     * endpoint, which could write a trim into any year, writes nothing.
     */
    public function save(): void
    {
        AppGuard::requireSection('app_section:trim');
        AppGuard::requireAnyTab(['trim:create']);

        $this->json([
            'success' => false,
            'message' => 'Create Trim creates years only, each saved as Incomplete. Add the trims on Add Trim.',
        ], 410);
    }

    /**
     * Create Trim's Create, and Add Trim's "not created yet" years: the years
     * chosen, each as one 'Incomplete' row (Trim::createYearPlaceholders(), one
     * transaction with the record locked). A year that already has a row is
     * skipped. The answer carries the record's rows and how its years stand.
     */
    public function createYears(): void
    {
        AppGuard::requireSection('app_section:trim');
        // Create Trim; Add Trim creates the years a record's range is missing.
        AppGuard::requireAnyTab(['trim:create', 'trim:rows']);

        $input = $this->readInput();
        $record = $this->recordFrom($input);
        $years = $input['years'] ?? [];
        if (!is_array($years)) {
            $years = [];
        }

        try {
            $out = $this->trim->createYearPlaceholders($this->trim->pdo(), $record, $years);
        } catch (TrimRuleError $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Failed to create the years: ' . $e->getMessage()], 500);
        }

        $label = $record['vfam'] . ' · Ref ' . ($record['vfamref'] !== '' ? $record['vfamref'] : '(blank)');
        $created = array_map('intval', $out['created']);
        $skipped = array_map('intval', $out['skipped']);
        $message = $created !== []
            ? count($created) . ' year' . (count($created) === 1 ? '' : 's') . ' created for ' . $label
                . ' (' . self::describeYears($created) . '), each as Incomplete'
            : 'Nothing new to create for ' . $label;
        if ($skipped !== []) {
            $message .= '. ' . self::describeYears($skipped) . (count($skipped) === 1 ? ' already had a row and was' : ' already had rows and were')
                . ' left as ' . (count($skipped) === 1 ? 'it is' : 'they are');
        }
        $message .= '.';

        if ($created !== []) {
            EventBroadcaster::publish(
                'admin_activity',
                'Trim Years Created',
                (string) ($_SESSION['user']['username'] ?? 'Console User') . ' created ' . count($created) . ' Incomplete year'
                    . (count($created) === 1 ? '' : 's') . ' for ' . $label . ' (' . self::describeYears($created) . ').',
                ['action' => 'trim_years_created', 'table_name' => 'vehicleprices']
            );
        }

        $state = $this->trim->recordState($record['vfam'], $record['vfamref'], $record['genfr'], $record['gento']);
        $this->json([
            'success'    => true,
            'nothingNew' => $created === [],
            'created'    => $out['created'],
            'skipped'    => $out['skipped'],
            'ids'        => $out['ids'],
            'rows'       => $state['rows'],
            'incomplete' => $state['incomplete'],
            'missing'    => $state['missing'],
            'message'    => $message,
        ]);
    }

    /**
     * The record a write is about. Named by its 3v_supplementary id when the
     * client has one, and then read from that table - the range is the one on
     * file, not one sent with the request. Otherwise (a ref whose rows have no
     * record behind them) the fields sent.
     *
     * @param array<string, mixed> $input
     * @return array{vin:string, vfam:string, make:string, model:string, vfamref:string, genfr:string, gento:string}
     */
    private function recordFrom(array $input): array
    {
        $src = $input;
        $id = (int) ($input['id'] ?? 0);
        if ($id > 0) {
            $row = $this->vinDetail->findSupplementaryById($id);
            if ($row === null) {
                $this->json(['success' => false, 'message' => 'That vehicle record is no longer on file. Search again.'], 409);
            }
            $src = $row;
        }
        $out = [];
        foreach (['vin', 'vfam', 'make', 'model', 'vfamref', 'genfr', 'gento'] as $k) {
            $out[$k] = trim((string) ($src[$k] ?? ''));
        }
        // A record with no VIN of its own (a VFAM-only record, #47173
        // JTDDPMAE): the VIN it was searched by, when that VIN is of its family
        // (user, 2026-11-16). Otherwise the rows' own VIN is used (Trim).
        if ($id > 0 && $out['vin'] === '') {
            $sent = trim((string) ($input['vin'] ?? ''));
            if (Trim::vinOfFamily($sent, $out['vfam'])) {
                $out['vin'] = $sent;
            }
        }
        return $out;
    }

    /**
     * Give the record the years it is missing.
     *
     * Create cannot price a trim without a year, and every year it could offer
     * comes off the record: vinyear for the model year, genfr/gento for the
     * generation the year dropdown is built from. A record with none of the
     * three is a real record - the VIN is on file, the family is on file - but
     * it has nothing to price against, so the pane locks the count and the
     * year and can only say so.
     *
     * Leaving it there means the fix is a trip to another screen, and the only
     * way to find it is to know that is where it lives. This is that fix, in
     * place: three boxes, and the years go onto the record.
     *
     * Only those three columns are written, by id, so this cannot be used to
     * reach anything else on the row - the rest of the record belongs to the
     * Vehicle Details / Vehicle Description screens and is not this screen's to
     * change. Refusing a write that would leave no year behind is the point:
     * the pane would still be locked afterwards, and the operator would have
     * been told it was fixed.
     *
     * Guarded on the trim section rather than the supplementary one, because
     * the screen asking is the trim screen, and a role that may price trims is
     * a role that must be able to give it a year to price.
     */
    public function yearSpan(): void
    {
        // Reached from two screens, not one. Trim's "Edit years" sends the
        // operator here by way of Supplementary -> Edit, because the years live
        // on the vehicle's own record and that is where they are edited; but the
        // call is made from the Trim pane that sent them. Either section is
        // enough - see AppGuard::requireAnySection().
        AppGuard::requireAnySection(['app_section:trim', 'app_section:supplementary']);
        // A write to the record: any tab that writes may give it its years.
        AppGuard::requireAnyTab(array_merge(AppGuard::WRITE_TABS['trim'], AppGuard::WRITE_TABS['supplementary']));

        $input = $this->readInput();

        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Which record? Search a VIN first.'], 400);
        }

        // Named rather than positional: the three are independent, any one of
        // them alone opens the year boxes, and a client that sends one must not
        // have the other two blanked by omission.
        $labels = ['vinyear' => 'VIN Year', 'genfr' => 'Year From', 'gento' => 'Year To'];
        $cols = [];
        foreach ($labels as $col => $label) {
            if (!array_key_exists($col, $input)) {
                continue;
            }
            $v = trim((string) $input[$col]);
            if ($v !== '' && !preg_match('/^\d{4}$/', $v)) {
                $this->json([
                    'success' => false,
                    'message' => $label . ' has to be four digits, or left blank.',
                ], 400);
            }
            $n = (int) $v;
            if ($n !== 0 && ($n < 1900 || $n > 2100)) {
                $this->json([
                    'success' => false,
                    'message' => $label . ' has to be a year between 1900 and 2100.',
                ], 400);
            }
            $cols[$col] = $v;
        }

        if ($cols === []) {
            $this->json(['success' => false, 'message' => 'Nothing to change.'], 400);
        }

        $any = false;
        foreach ($cols as $v) {
            if ($v !== '') {
                $any = true;
                break;
            }
        }
        if (!$any) {
            $this->json([
                'success' => false,
                'message' => 'Fill in at least one of VIN Year, Year From or Year To.',
            ], 400);
        }

        // A span written backwards is not a span. Only judged when both ends
        // are present, so a lone Year From is still allowed - a record may
        // carry one end today and never get the other.
        $fr = $cols['genfr'] ?? '';
        $to = $cols['gento'] ?? '';
        if ($fr !== '' && $to !== '' && (int) $fr > (int) $to) {
            $this->json([
                'success' => false,
                'message' => 'Year From (' . $fr . ') is after Year To (' . $to . ').',
            ], 400);
        }

        // A VIN Year outside the generation it claims to belong to.
        //
        // The client clears it before it sends, so this is the backstop for the
        // paths that do not go through that pop-up - the Supplementary Edit
        // form, a hand-rolled POST - and not a second opinion on it. The span
        // is the one that stands: two ends are a statement about a run, while a
        // single year is easily carried over from another record, and a record
        // whose range is right and whose year is missing is still priceable.
        //
        // Judged only when both ends are present, so a record carrying one end
        // keeps its year unchallenged until the other end exists.
        $clearedYear = null;
        $vy = $cols['vinyear'] ?? '';
        if ($vy !== '' && $fr !== '' && $to !== '' && (int) $fr <= (int) $to) {
            $n = (int) $vy;
            if ($n < (int) $fr || $n > (int) $to) {
                $clearedYear = $vy;
                $cols['vinyear'] = '';
            }
        }

        if (!$this->vinDetail->updateSupplementary($id, $cols)) {
            $this->json([
                'success' => false,
                'message' => 'Could not save the years onto that record.',
            ], 500);
        }

        $user = (string) ($_SESSION['user']['username'] ?? 'Console User');
        $said = [];
        foreach ($cols as $col => $v) {
            $said[] = $labels[$col] . ' = ' . ($v === '' ? '(cleared)' : $v);
        }
        ActivityLog::record('trim_year_span', '3v_supplementary', (string) $id, $cols);
        EventBroadcaster::publish(
            'admin_activity',
            'Vehicle Years Set',
            $user . ' set ' . implode(', ', $said) . ' on vehicle record #' . $id . '.',
            ['action' => 'trim_year_span', 'table_name' => '3v_supplementary', 'record_id' => $id]
        );

        // The record back, not just an acknowledgement: the caller re-reads it
        // through the same path a search would, so the year range it rebuilds is
        // the one the table now holds rather than the one that was typed.
        // Carries the same `match: true` envelope /api/vin/supp-by-id uses, so
        // the client can take either answer through one code path.
        $row = $this->vinDetail->findSupplementaryById($id);
        $message = 'Years saved to this record.';
        if ($clearedYear !== null) {
            // Said plainly, because the box on screen emptied itself and the
            // reason has to travel with the answer - otherwise a record that
            // lost its model year looks like one that never had one.
            $message = 'Years saved. VIN Year ' . $clearedYear . ' was outside '
                . $fr . '-' . $to . ' and was cleared: a model year has to sit inside its own generation.';
        }
        $this->json([
            'success' => true,
            'updated' => array_keys($cols),
            'clearedVinYear' => $clearedYear,
            'record'  => $row === null ? ['match' => false] : array_merge(['match' => true], $row),
            'message' => $message,
        ]);
    }

    /**
     * Add Trim's save (user, 2026-11-16): new trims into years the record
     * already has, and edits to its rows by id - Trim::saveRecordTrims(), one
     * transaction with the record locked, every rule checked before anything is
     * written. Each line names its own year; a year with no row (not created on
     * Create Trim) is refused whole, whoever sends the request.
     *
     * The answer: the touched years' rows, the new and changed ones flagged,
     * and the years of the record still Incomplete (and not created at all).
     */
    public function replicate(): void
    {
        AppGuard::requireSection('app_section:trim');
        $input = $this->readInput();
        // Add Trim - and a row's Year box on Edit Trim, which adds a copy of
        // one trim under another year (yearCopy, user 2026-11-17).
        $yearCopy = !empty($input['yearCopy']);
        AppGuard::requireAnyTab($yearCopy ? ['trim:rows', 'trim:edit'] : ['trim:rows']);
        if ($yearCopy && (count(is_array($input['rows'] ?? null) ? $input['rows'] : []) !== 1 || !empty($input['update']))) {
            $this->json(['success' => false, 'message' => 'A year copy adds one trim.'], 400);
        }

        $record = $this->recordFrom($input);
        $lines = is_array($input['rows'] ?? null) ? $input['rows'] : [];
        $edits = is_array($input['update'] ?? null) ? $input['update'] : [];
        if (count($lines) + count($edits) > 1000) {
            $this->json(['success' => false, 'message' => 'That is more rows than one save should write. Save a few years at a time.'], 400);
        }

        try {
            // blankOk: the user answered Yes to "Do you wish to save?" - a line with
            // no trim and no MSRP, or a saved trim cleared, is saved (user, 2026-11-18).
            $out = $this->trim->saveRecordTrims($this->trim->pdo(), $record, $lines, $edits, !empty($input['blankOk']));
        } catch (TrimRuleError $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Failed to save the trims: ' . $e->getMessage()], 500);
        }

        $label = $record['vfam'] . ' · Ref ' . ($record['vfamref'] !== '' ? $record['vfamref'] : '(blank)');
        $ins = count($out['inserted']);
        $fill = count($out['filled']);
        $upd = count($out['updated']);
        $skip = count($out['skipped']);

        $said = [];
        if ($ins + $fill > 0) {
            $said[] = ($ins + $fill) . ' trim' . ($ins + $fill === 1 ? '' : 's') . ' saved'
                . ($fill ? ' (' . $fill . ' filling ' . ($fill === 1 ? 'an Incomplete year' : 'Incomplete years') . ')' : '');
        }
        if ($upd > 0) {
            $said[] = $upd . ' row' . ($upd === 1 ? '' : 's') . ' updated';
        }
        $message = $said === [] ? 'Nothing new to write for ' . $label : implode(', ', $said) . ' for ' . $label;
        if ($skip > 0) {
            $names = array_map(static fn (array $s): string => '“' . $s['trim'] . '” (' . $s['year'] . ')', array_slice($out['skipped'], 0, 3));
            $message .= '. ' . implode(', ', $names) . ($skip > 3 ? ' and ' . ($skip - 3) . ' more' : '')
                . ($skip === 1 ? ' was' : ' were') . ' already on file and skipped';
        }
        $message .= '.';

        if ($ins + $fill + $upd > 0) {
            ActivityLog::record('trim_add', 'vehicleprices', null, [
                'vfam' => $record['vfam'], 'vfamref' => $record['vfamref'],
                'inserted' => $out['inserted'], 'filled' => $out['filled'], 'updated' => $out['updated'],
                'skipped' => $out['skipped'],
            ]);
            EventBroadcaster::publish(
                'admin_activity',
                'Trims Added',
                (string) ($_SESSION['user']['username'] ?? 'Console User') . ' saved ' . ($ins + $fill + $upd) . ' trim row'
                    . ($ins + $fill + $upd === 1 ? '' : 's') . ' for ' . $label . '.',
                ['action' => 'trim_add', 'table_name' => 'vehicleprices']
            );
        }

        $state = $this->trim->recordState($record['vfam'], $record['vfamref'], $record['genfr'], $record['gento']);
        $flag = [];
        foreach ($out['inserted'] as $id) {
            $flag[$id] = 'new';
        }
        foreach ($out['filled'] as $id) {
            $flag[$id] = 'filled';
        }
        foreach ($out['updated'] as $id) {
            $flag[$id] = 'changed';
        }
        $years = array_flip($out['years']);
        $rows = [];
        foreach ($state['rows'] as $r) {
            if (!isset($years[trim((string) $r['year'])])) {
                continue;
            }
            $r['flag'] = $flag[(int) $r['id']] ?? '';
            $rows[] = $r;
        }

        $this->json([
            'success'     => $ins + $fill + $upd > 0,
            'nothingNew'  => $ins + $fill + $upd === 0,
            'inserted'    => $ins,
            'filled'      => $fill,
            'updated'     => $upd,
            'skipped'     => $out['skipped'],
            'insertedIds' => $out['inserted'],
            'filledIds'   => $out['filled'],
            'updatedIds'  => $out['updated'],
            'ids'         => array_merge($out['inserted'], $out['filled']),
            'years'       => $out['years'],
            'rows'        => $rows,
            'incomplete'  => $state['incomplete'],
            'missing'     => $state['missing'],
            'message'     => $message,
        ]);
    }

    /**
     * How the years of a record's range stand (user, 2026-11-18): the pop-up
     * that follows "The original year range has been changed" lists each year
     * of the record's range on file - with trims, Incomplete, or none - and the
     * years outside it that still hold trims. Read by 3v_supplementary id, so
     * the range is the one now on file.
     */
    public function rangeState(): void
    {
        AppGuard::requireAnySection(['app_section:trim', 'app_section:supplementary']);
        $id = (int) ($_GET['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['success' => false, 'message' => 'Which record? Search a VIN first.'], 400);
        }
        $row = $this->vinDetail->findSupplementaryById($id);
        if ($row === null) {
            $this->json(['success' => false, 'message' => 'That vehicle record is no longer on file. Search again.'], 409);
        }
        $rec = [];
        foreach (['vin', 'vfam', 'make', 'model', 'vfamref', 'genfr', 'gento', 'vinyear'] as $k) {
            $rec[$k] = trim((string) ($row[$k] ?? ''));
        }
        $rec['id'] = $id;
        $lo = (int) $rec['genfr'];
        $hi = (int) $rec['gento'];
        if (!preg_match('/^\d{4}$/', $rec['genfr']) || !preg_match('/^\d{4}$/', $rec['gento']) || $hi < $lo || $hi - $lo > 60) {
            $this->json(['success' => false, 'record' => $rec, 'message' => 'This record has no whole year range (Year From and Year To, four digits each), so it has no years to add trims to.'], 400);
        }
        if ($rec['vfam'] === '') {
            $this->json(['success' => false, 'record' => $rec, 'message' => 'This record has no VFAM, so its trims cannot be found.'], 400);
        }

        $state = $this->trim->recordState($rec['vfam'], $rec['vfamref'], $rec['genfr'], $rec['gento']);
        $per = [];
        foreach ($state['rows'] as $r) {
            $y = trim((string) $r['year']);
            $t = trim((string) $r['trim']);
            $per[$y] = $per[$y] ?? ['trims' => 0, 'names' => [], 'placeholder' => false];
            if (Trim::isPlaceholderTrim($t)) {
                $per[$y]['placeholder'] = true;
                continue;
            }
            $per[$y]['trims']++;
            if ($t !== '' && !in_array($t, $per[$y]['names'], true)) {
                $per[$y]['names'][] = $t;
            }
        }
        $years = [];
        for ($y = $lo; $y <= $hi; $y++) {
            $p = $per[(string) $y] ?? null;
            $years[] = [
                'year'   => (string) $y,
                'status' => $p === null ? 'none' : ($p['trims'] > 0 ? 'trims' : 'incomplete'),
                'trims'  => $p === null ? 0 : $p['trims'],
                'names'  => $p === null ? [] : array_slice($p['names'], 0, 30),
            ];
        }
        $outside = [];
        foreach ($per as $y => $p) {
            if ($p['trims'] > 0 && ((int) $y < $lo || (int) $y > $hi)) {
                $outside[] = (int) $y;
            }
        }
        sort($outside);
        $this->json(['success' => true, 'record' => $rec, 'years' => $years, 'outside' => $outside]);
    }

    /**
     * "Add trims for the new year(s)" (user, 2026-11-18): Trim::addRangeTrims()
     * on the years chosen in the pop-up - the trim names of the year picked
     * (no prices), or, with none picked, the years created as Incomplete. A
     * year that already has trims is never written to.
     */
    public function rangeYears(): void
    {
        AppGuard::requireSection('app_section:trim');
        AppGuard::requireAnyTab(['trim:rows', 'trim:create']);

        $input = $this->readInput();
        if ((int) ($input['id'] ?? 0) <= 0) {
            $this->json(['success' => false, 'message' => 'Which record? Search a VIN first.'], 400);
        }
        $record = $this->recordFrom($input);
        $years = is_array($input['years'] ?? null) ? $input['years'] : [];
        if (count($years) > 61) {
            $this->json(['success' => false, 'message' => 'That is more years than a record’s range holds.'], 400);
        }
        $from = trim((string) ($input['from'] ?? ''));

        try {
            $out = $this->trim->addRangeTrims($this->trim->pdo(), $record, $years, $from);
        } catch (TrimRuleError $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Failed to add the trims: ' . $e->getMessage()], 500);
        }

        $label = $record['vfam'] . ' · Ref ' . ($record['vfamref'] !== '' ? $record['vfamref'] : '(blank)');
        $ints = static fn (array $l): array => array_map('intval', $l);
        $n = count($out['names']);
        $said = [];
        if ($out['named'] !== []) {
            $said[] = self::describeYears($ints($out['named'])) . ' given the ' . ($n === 1 ? 'trim name' : $n . ' trim names') . ' of ' . $from
                . ' (' . implode(', ', array_slice($out['names'], 0, 6)) . ($n > 6 ? ', …' : '') . '), no MSRP yet';
        }
        if ($out['created'] !== []) {
            $said[] = self::describeYears($ints($out['created'])) . ' created as Incomplete';
        }
        $written = count($out['ids']) + count($out['filled']);
        $message = ($said === [] ? 'Nothing new to add for ' . $label : 'Trims added for ' . $label . ': ' . implode('; ', $said));
        if ($out['kept'] !== []) {
            $message .= '. ' . self::describeYears($ints($out['kept'])) . (count($out['kept']) === 1 ? ' already had trims and was' : ' already had trims and were')
                . ' left as ' . (count($out['kept']) === 1 ? 'it is' : 'they are');
        }
        if ($out['waiting'] !== []) {
            $message .= '. ' . self::describeYears($ints($out['waiting'])) . (count($out['waiting']) === 1 ? ' is' : ' are') . ' already Incomplete, waiting for trims';
        }
        $message .= '.';

        if ($written > 0) {
            EventBroadcaster::publish(
                'admin_activity',
                'Trims Added For New Years',
                (string) ($_SESSION['user']['username'] ?? 'Console User') . ' added ' . $written . ' trim row' . ($written === 1 ? '' : 's')
                    . ' for ' . $label . ' after its year range changed.',
                ['action' => 'trim_range_years', 'table_name' => 'vehicleprices']
            );
        }

        $this->json([
            'success'    => $written > 0,
            'nothingNew' => $written === 0,
            'created'    => $out['created'],
            'named'      => $out['named'],
            'kept'       => $out['kept'],
            'waiting'    => $out['waiting'],
            'names'      => $out['names'],
            'rows'       => $written,
            'message'    => $message,
        ]);
    }

    /**
     * Edit Trim and Add Trim (user, 2026-11-25): what a record's rows would
     * take from Supplementary - a VIN, VFAM, VFAM Ref, make, model or range
     * changed there since - and its years not created. Reads only.
     */
    public function suppChanges(): void
    {
        AppGuard::requireSection('app_section:trim');
        AppGuard::requireAnyTab(['trim:rows', 'trim:edit']);
        $vfam = trim((string) ($_GET['vfam'] ?? ''));
        $row = $vfam === '' ? null : $this->trim->suppChange($vfam, (string) ($_GET['vfamref'] ?? ''), (int) ($_GET['id'] ?? 0));
        $this->json(['success' => true, 'row' => $row]);
    }

    /** The ticked values of Supplementary taken by the record's rows (Trim::takeSupplementary()). */
    public function takeSupplementary(): void
    {
        AppGuard::requireSection('app_section:trim');
        AppGuard::requireAnyTab(['trim:rows', 'trim:edit']);
        $input = $this->readInput();
        $fields = array_values(array_filter(is_array($input['fields'] ?? null) ? $input['fields'] : [], 'is_string'));
        try {
            $out = $this->trim->takeSupplementary((string) ($input['vfam'] ?? ''), (string) ($input['vfamref'] ?? ''), (string) ($input['sig'] ?? ''), $fields);
        } catch (TrimRuleError $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Nothing was updated: the rows could not be updated together.'], 500);
        }
        ActivityLog::record('trim_update', 'vehicleprices', null, array_filter([
            'vin' => (string) ($out['now']['vin'] ?? ''), 'vfam' => (string) ($out['now']['vfam'] ?? ''),
            'updated' => $out['ids'], 'synced_from' => 'supplementary #' . $out['supp_id'], 'changes' => $out['changes'],
        ], static fn ($v): bool => $v !== '' && $v !== []));
        EventBroadcaster::publish(
            'admin_activity',
            'Trim Updated',
            (string) ($_SESSION['user']['username'] ?? 'Console User') . ' updated ' . $out['rows'] . ' trim row' . ($out['rows'] === 1 ? '' : 's')
                . ' of ' . ($out['now']['vin'] !== '' ? $out['now']['vin'] : $out['now']['vfam']) . ' with Supplementary\'s values.',
            ['action' => 'trim_update', 'table_name' => 'vehicleprices']
        );
        $this->json(['success' => true, 'taken' => $out]);
    }

    /**
     * A list of years as a person would say it: "2022", "2022 and 2023",
     * "2022–2026" for an unbroken run, and a plain list when it has holes —
     * a save that skipped 2024 because 2024 was already on file should not
     * claim to have touched it.
     *
     * @param array<int, int> $years ascending
     */
    private static function describeYears(array $years): string
    {
        $n = count($years);
        if ($n === 0) {
            return '';
        }
        if ($n === 1) {
            return (string) $years[0];
        }
        if ($n === 2) {
            return $years[0] . ' and ' . $years[1];
        }

        $contiguous = ($years[$n - 1] - $years[0] + 1) === $n;

        return $contiguous
            ? $years[0] . '–' . $years[$n - 1]
            : implode(', ', array_slice($years, 0, $n - 1)) . ' and ' . $years[$n - 1];
    }

    /**
     * What is already on file for this family/year — the form calls this after
     * a VIN match so it can say "12 rows already exist" before, not after.
     */
    public function existing(): void
    {
        $vfam = trim((string) ($_GET['vfam'] ?? ''));
        $year = trim((string) ($_GET['year'] ?? ''));
        // Optional, and blank means the whole family - so every existing
        // caller keeps the answer it used to get.
        $vfamref = trim((string) ($_GET['vfamref'] ?? ''));

        $this->json(['rows' => $this->trim->findByVfamYear($vfam, $year, $vfamref)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function readInput(): array
    {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $_POST;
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
     * The rows Edit trim works on: what is saved against a VIN or family, in
     * year order.
     *
     * `vfamref` narrows the family to one record, `year` narrows that record to
     * one year, and both are optional — blank means the whole of it, so any
     * caller that predates them keeps the answer it used to get.
     *
     * `years` comes back either way and is never narrowed by `year`: it is what
     * the year picker is built from, so filtering it by the current filter
     * would leave no way back out.
     */
    /**
     * What a Trim search needs, in one answer: the records found, whole; the
     * trim rows they and the typed VIN or VFAM hold; and the rows per ref.
     * Edit Trim, Add Trim and Add MSRP used to ask for these one at a time.
     */
    public function lookup(): void
    {
        $vin = trim((string) ($_GET['vin'] ?? ''));
        $vfam = trim((string) ($_GET['vfam'] ?? ''));
        if ($vin === '' && $vfam === '') {
            $this->json(['records' => [], 'rows' => [], 'refs' => []]);
        }

        // A VIN search - one whole VIN, or several, in the VIN box - from any
        // Trim tab: exactly those VINs, never a VIN that only shares their
        // start, never the family's other rows (user, 2026-11-17).
        if ($vin !== '' && VinDetail::vinInput($vin)['exact']) {
            $this->json($this->exactVinAnswer($vin));
        }

        $records = [];
        $terms = [$vin, $vfam];
        foreach ($this->vinDetail->searchSupplementary($vin, $vfam) as $hit) {
            $full = $this->vinDetail->findSupplementaryById((int) $hit['id']);
            $record = $full === null ? $hit : array_merge($hit, $full);
            $records[] = $record;
            $terms[] = trim((string) ($record['vfam'] ?? '')) ?: trim((string) ($record['vin'] ?? ''));
        }

        // Incomplete rows only when asked for (Add Trim): every other reader
        // lists real trims.
        $rows = $this->trim->findByAny($terms, self::withPlaceholders());

        $this->json(['records' => $records, 'rows' => $rows, 'refs' => Trim::refSummary($rows)]);
    }

    /**
     * One whole VIN or several, looked up exactly (user, 2026-11-17). The VIN
     * box is split at commas and spaces; each VIN is trimmed and loses a mark
     * in front (*JTDBR32E942032819 is JTDBR32E942032819), then compared by
     * equality only (VinDetail::vinInput()) - never JTDBR32E730123456, never a
     * VIN that merely starts alike.
     *
     *  - records   the 3v_supplementary records of those VINs, every VFAM Ref;
     *  - rows      the vehicleprices rows of those VINs (match 'exact');
     *  - mapped    for each of their records with no rows of its own, the
     *              rows its VFAM + VFAM Ref - the key trims are kept by -
     *              holds under another VIN (match 'mapped' when no row is theirs);
     *  - vins      the VINs searched; invalid: what was typed that is no whole
     *              VIN; notFound: VINs with no record and no row.
     *
     * @return array<string, mixed>
     */
    private function exactVinAnswer(string $vin): array
    {
        $withPh = self::withPlaceholders();
        $key = static fn (array $r): string => strtoupper(trim((string) ($r['vfam'] ?? ''))) . "\0" . trim((string) ($r['vfamref'] ?? ''));
        $in = VinDetail::vinInput($vin);
        $codes = $in['ids'];
        $codeOf = static fn ($v): string => VinDetail::searchCode(VinDetail::bareVin((string) $v));

        $hits = $this->vinDetail->supplementaryByVins($codes);
        $full = $this->vinDetail->findSupplementaryByIds(array_map(static fn (array $h): int => (int) $h['id'], $hits));
        $records = [];
        foreach ($hits as $hit) {
            $records[] = isset($full[(int) $hit['id']]) ? array_merge($hit, $full[(int) $hit['id']]) : $hit;
        }

        $own = $this->trim->rowsOfVins($codes, $withPh);
        $ownKeys = [];
        foreach ($own as $r) {
            $ownKeys[$key($r)] = true;
        }

        $byKey = [];
        foreach ($this->trim->rowsOfRecords($records, $withPh) as $r) {
            if (!isset($ownKeys[$key($r)])) {
                $byKey[$key($r)][] = $r;
            }
        }
        $mapped = [];
        foreach ($byKey as $rows) {
            $vins = [];
            foreach ($rows as $r) {
                $v = trim((string) ($r['vin'] ?? ''));
                if ($v !== '' && !in_array($v, $vins, true)) {
                    $vins[] = $v;
                }
            }
            $mapped[] = [
                'vfam'    => (string) $rows[0]['vfam'],
                'vfamref' => (string) $rows[0]['vfamref'],
                'vins'    => $vins,
                'count'   => count($rows),
                'refs'    => Trim::refSummary($rows),
                'rows'    => $rows,
            ];
        }

        // Each VIN searched that nothing answered to.
        $seen = [];
        foreach (array_merge($records, $own) as $r) {
            $seen[$codeOf($r['vin'] ?? '')] = true;
        }
        $notFound = array_values(array_filter($codes, static fn (string $c): bool => !isset($seen[$c])));

        return [
            'mode'     => 'vin',
            'vin'      => $vin,
            'vins'     => $codes,
            'invalid'  => $in['others'],
            'notFound' => $notFound,
            'match'    => $own !== [] ? 'exact' : ($mapped !== [] ? 'mapped' : 'none'),
            'records'  => $records,
            'rows'     => $own,
            'refs'     => Trim::refSummary($own),
            'mapped'   => $mapped,
        ];
    }

    public function listRows(): void
    {
        $q = trim((string) ($_GET['q'] ?? $_GET['vin'] ?? ''));
        $vfamref = trim((string) ($_GET['vfamref'] ?? ''));
        $year = trim((string) ($_GET['year'] ?? ''));
        // Optional end of a range starting at `year`; blank keeps one year.
        $yearTo = trim((string) ($_GET['year_to'] ?? ''));

        // Trim's screens work on a searched VIN or VFAM; no search, no rows.
        if ($q === '') {
            $this->json(['rows' => [], 'years' => []]);
        }

        $this->json([
            'rows'  => $this->trim->findByVinOrVfam($q, $vfamref, $year, $yearTo, self::withPlaceholders()),
            'years' => $this->trim->yearsOnFile($q, $vfamref, false, self::withPlaceholders()),
        ]);
    }

    /**
     * Every trim row on file — the "View All" half of Report, mirroring
     * VinLookupController::suppAll() for `3v_supplementary`.
     */
    /**
     * Was Trim Reports' "View All" (every trim row). Reports now only shows
     * what a VIN / VFAM search finds, so this lists nothing — no unfiltered
     * "every row" answer from the server.
     */
    public function all(): void
    {
        $this->json(['rows' => []]);
    }

    /**
     * How many trim rows sit under each record a VIN or family answers to.
     *
     * Asked before the operator is. When a VIN matches two records and only one
     * of them has rows, Edit fills that one in rather than putting up a
     * question whose other answer is an empty grid.
     */
    public function refs(): void
    {
        $q = trim((string) ($_GET['q'] ?? $_GET['vin'] ?? ''));

        $this->json(['refs' => $q === '' ? [] : $this->trim->refsOnFile($q, self::withPlaceholders())]);
    }

    /**
     * Whether a read asked for the Incomplete (placeholder) rows: Create Trim
     * and Add Trim send placeholders=1; every other reader gets real trims only.
     */
    private static function withPlaceholders(): bool
    {
        return ($_GET['placeholders'] ?? '') === '1';
    }

    /**
     * Write back edits from Edit Trim and Add MSRP, and take off rows a bin
     * removed (Add Trim, Edit Trim, Add MSRP) - Trim::changeRows(), one
     * transaction with the records locked.
     *
     * A trim is never renamed 'Incomplete' or (once named) to blank, and a
     * created year never loses its last row: its last real trim, deleted,
     * turns back into the year's Incomplete row (user, 2026-11-16).
     */
    public function updateRows(): void
    {
        AppGuard::requireSection('app_section:trim');
        // Edit Trim and Add MSRP change rows on file; all three take rows off
        // with a row's bin (2026-11-16), each id checked against the record below.
        AppGuard::requireAnyTab(['trim:rows', 'trim:edit', 'trim:msrp']);

        $input = $this->readInput();

        $rows = $input['rows'] ?? [];
        $deletes = $input['delete'] ?? [];

        // Edit's "Edit" lookup: 'trim' writes names only, 'msrp' prices only.
        // Enforced here, not just in the grid, so a save in one mode can never
        // carry a change to the other column. Blank keeps the old behaviour.
        $mode = strtolower(trim((string) ($input['mode'] ?? '')));
        if ($mode !== '' && $mode !== 'trim' && $mode !== 'msrp') {
            $this->json(['success' => false, 'message' => 'Unknown edit mode "' . $mode . '".'], 400);
        }

        if ((!is_array($rows) || $rows === []) && (!is_array($deletes) || $deletes === [])) {
            $this->json(['success' => false, 'message' => 'Nothing to save.'], 400);
        }

        $nameOf = function (array $row, int $i): string {
            $name = trim((string) $row['trim']);
            if ($name !== '' && Trim::isReservedTrim($name)) {
                $this->json(['success' => false, 'message' => Trim::RESERVED_MESSAGE], 400);
            }
            if (mb_strlen($name) > 64) {
                $this->json([
                    'success' => false,
                    'message' => 'Row ' . ($i + 1) . ' has a trim name longer than the 64 characters the column holds.',
                ], 400);
            }
            return $name;
        };

        $clean = [];
        foreach ((is_array($rows) ? $rows : []) as $i => $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }

            if ($mode === 'trim') {
                if (!array_key_exists('trim', $row)) {
                    continue;
                }
                // No msrp key: the price is left alone.
                $clean[] = ['id' => (int) $row['id'], 'trim' => $nameOf($row, (int) $i)];
                continue;
            }

            // Price and name. Anything else the client sends is ignored rather
            // than trusted — which vehicle-year a row is about is not up for
            // negotiation here, only what that row is called and what it costs.
            $msrp = Trim::wholeMsrp((string) ($row['msrp'] ?? ''));
            if ($msrp === null) {
                $this->json(['success' => false, 'message' => 'Row ' . ($i + 1) . ': ' . Trim::MSRP_WHOLE_MESSAGE], 400);
            }
            if (strlen($msrp) > 12) {
                $this->json(['success' => false, 'message' => 'Row ' . ($i + 1) . ': the MSRP is more than the column holds (12 digits).'], 400);
            }

            $entry = ['id' => (int) $row['id'], 'msrp' => $msrp];

            // Present means edited; an untouched name is not sent at all. In
            // 'msrp' mode a name is never written, whatever was sent.
            if ($mode !== 'msrp' && array_key_exists('trim', $row)) {
                $entry['trim'] = $nameOf($row, (int) $i);
            }

            $clean[] = $entry;
        }

        // Every id, edited or deleted, must be one the grid could have shown:
        // the row's VIN or family is q and, when a ref was named, the ref
        // matches - the test findByVinOrVfam(q, vfamref) loaded the grid with.
        $q = trim((string) ($input['q'] ?? ''));
        $ref = trim((string) ($input['vfamref'] ?? ''));
        if ($q === '') {
            $this->json(['success' => false, 'message' => 'Search a record before saving trims.'], 400);
        }

        $deleteIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($deletes) ? $deletes : []),
            static fn (int $v): bool => $v > 0
        )));
        if (count($clean) + count($deleteIds) > 2000) {
            $this->json(['success' => false, 'message' => 'That is more rows than one save will change.'], 400);
        }

        // Case- and padding-insensitive, as MySQL's own `=` is in the query
        // that loaded the grid; VIN / family as code() compares them.
        $same = static fn ($a, string $b): bool => strcasecmp(trim((string) $a), $b) === 0;
        $sameCode = static fn ($a, string $b): bool => Trim::code((string) $a) === Trim::code($b);
        $owns = static fn (array $row): bool => ($sameCode($row['vfam'], $q) || $sameCode($row['vin'], $q))
            && ($ref === '' || $same($row['vfamref'], $ref));

        try {
            // blankOk: a saved trim cleared, saved after "Do you wish to save?" (user, 2026-11-18).
            $res = $this->trim->changeRows($this->trim->pdo(), $clean, $deleteIds, $owns, !empty($input['blankOk']));
        } catch (TrimRuleError $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'Failed to save changes: ' . $e->getMessage()], 500);
        }

        $written = $res['rows'];
        $removed = count($res['deleted']);
        $reverted = count($res['reverted']);

        $parts = [];
        if ($written) {
            // "3 prices updated" would be a lie about a save that renamed a
            // trim, so the word follows what actually went in.
            $parts[] = $mode === 'trim'
                ? $written . ' trim' . ($written === 1 ? '' : 's') . ' renamed'
                : ($res['trims']
                    ? $written . ' row' . ($written === 1 ? '' : 's') . ' updated'
                    : $written . ' price' . ($written === 1 ? '' : 's') . ' updated');
        }
        if ($removed) {
            $parts[] = $removed . ' deleted';
        }
        $message = $parts === [] ? '' : ucfirst(implode(', ', $parts)) . '.';
        if ($reverted) {
            $years = $res['revertedYears'];
            $message = trim($message . ' ' . ($reverted === 1 ? 'The last trim of ' . $years[0] . ' was taken off, so '
                . $years[0] . ' is Incomplete again' : 'The last trims of ' . implode(', ', $years) . ' were taken off, so those years are Incomplete again')
                . ' (the year keeps its row).');
        }
        $gone = $res['removedYears'];
        if ($gone !== []) {
            // An Incomplete row's bin (2026-11-18): its year is taken away.
            $message = trim($message . ' ' . (count($gone) === 1
                ? 'Year ' . $gone[0] . ' was taken off: it is not created any more.'
                : 'Years ' . implode(', ', $gone) . ' were taken off: they are not created any more.'));
        }
        if ($message === '') {
            $message = 'No changes were needed.';
        }

        ActivityLog::record('trim_update', 'vehicleprices', null, array_filter([
            'vin' => $res['vin'] ?? '', 'vfam' => $res['vfam'] ?? '', 'vfamref' => $res['vfamref'] ?? '',
            'updated' => $res['updated'], 'deleted' => $res['deleted'], 'reverted' => $res['reverted'],
            'removedYears' => $gone, 'rows_changed' => $res['changes'] ?? [],
        ], static fn ($v): bool => $v !== '' && $v !== []));
        EventBroadcaster::publish(
            'admin_activity',
            'Trim Updated',
            (string) ($_SESSION['user']['username'] ?? 'Console User') . " updated {$written} trim row" . ($written === 1 ? '' : 's')
                . ($removed ? ", removed {$removed}" : '') . ($reverted ? ", set {$reverted} year" . ($reverted === 1 ? '' : 's') . ' back to Incomplete' : '') . '.',
            ['action' => 'trim_update', 'table_name' => 'vehicleprices']
        );

        $this->json([
            'success'       => true,
            'updated'       => $written,
            'trims'         => $res['trims'],
            'deleted'       => $removed,
            'reverted'      => $reverted,
            'revertedYears' => $res['revertedYears'],
            'removedYears'  => $gone,
            'message'       => $message,
        ]);
    }
}
