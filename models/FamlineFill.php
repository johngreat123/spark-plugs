<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/VinDetail.php';
require_once __DIR__ . '/PlugDetailsTable.php';
require_once __DIR__ . '/SuppLink.php';

/**
 * plugdetails Create's vehicle details, filled in from what is on file (user,
 * 2026-11-23: "if the user enters a VIN ... VIN, VFAM, Module, Make, Model,
 * VIN Year, Capacity should, when VIN or VFAM is entered, automatically
 * autofill, but if not existing the user can type to fill"). Reads only.
 *
 * A VIN (of any length: JT123456789 is one, user, 2026-11-25): plugdetails rows of this VIN, else
 * 3V_supplementary records of this VIN - this exact VIN only. One on file in
 * neither fills nothing in (user, 2026-11-23: "this VIN not existing: no data
 * must be filled, but the user can type in it"), not even from its VFAM.
 * A VFAM: plugdetails rows of it, else 3V_supplementary records of it (no year:
 * one VFAM covers several).
 *
 * Each different set of details is one candidate, the commonest first; the
 * screen fills one in by itself, and asks which when there are several.
 * 3V_supplementary's details as plugdetails keeps them: module is its module sub
 * (mo8, ma8 ...), capacity its DisplacementCC.
 *
 * Edit (user, 2026-11-25: "if the VIN entered or saved in plugdetails exists in
 * Supplementary ... the specified selected, update the changes"): in what rows
 * differ from their VIN's Supplementary record - suppEdits().
 */
final class FamlineFill
{
    /** What is filled in, as plugdetails names it. */
    public const FIELDS = ['vfam', 'module', 'make', 'model', 'vinyear', 'capacity'];

    private const MAX_CANDIDATES = 12;

    /** The fewest characters a VIN is looked up with, and the most one pop-up lists. */
    private const MIN_VIN = 4;
    private const MAX_CARDS = 50;
    private const MAX_ROWS = 500;

    private \PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection()->pdo;
        PlugDetailsTable::ensure($this->pdo);
    }

    /**
     * @return array{match: string, source: string, vfam: string, candidates: list<array<string, string|int>>}
     *   match: vin (the VIN is on file), vfam, or '' (nothing on file)
     */
    public function find(string $vin, string $vfam): array
    {
        $none = ['match' => '', 'source' => '', 'vfam' => '', 'candidates' => []];
        try {
            $bare = VinDetail::bareVin($vin);
            $code = VinDetail::searchCode($bare);
            if (mb_strlen($code) >= self::MIN_VIN) {
                [$sql, $p] = VinDetail::codeMatch('vin', $code);
                $rows = $this->rows('plugdetails', $sql, $p, 50);
                if ($rows !== []) {
                    return $this->answer('vin', 'plugdetails', '', $this->fromFamline($rows, true));
                }
                [$sql, $p] = VinDetail::exactVinsSql('vin', [$code]);
                $rows = $this->rows('3V_supplementary', $sql, $p, 50);
                if ($rows !== []) {
                    return $this->answer('vin', 'Supplementary', '', $this->fromSupplementary($rows, true));
                }
                return $none;
            }
            $code = VinDetail::searchCode($vfam);
            if (mb_strlen($code) >= 3) {
                [$sql, $p] = $this->vfamSql($code);
                $rows = $this->rows('plugdetails', $sql, $p, 300);
                if ($rows !== []) {
                    return $this->answer('vfam', 'plugdetails', (string) $rows[0]['vfam'], $this->fromFamline($rows, false));
                }
                $rows = $this->rows('3V_supplementary', $sql, $p, 300);
                if ($rows !== []) {
                    return $this->answer('vfam', 'Supplementary', (string) $rows[0]['vfam'], $this->fromSupplementary($rows, false));
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        return $none;
    }

    /** @param list<array<string, string|int>> $list */
    private function answer(string $match, string $source, string $vfam, array $list): array
    {
        return ['match' => $list === [] ? '' : $match, 'source' => $source, 'vfam' => $vfam, 'candidates' => $list];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table, string $where, array $params, int $limit): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE {$where} ORDER BY `id` DESC LIMIT {$limit}");
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * A VFAM equal to $code, capitals aside, its 9th character (the check
     * digit) matching a mask (`*` / `#`) on either side - through the index.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function vfamSql(string $code): array
    {
        $forms = [$code];
        if (mb_strlen($code) >= 9) {
            // Typed as a mask, any character there; typed as a character, it or a stored mask.
            $ninth = mb_substr($code, 8, 1);
            foreach ($ninth === '*' || $ninth === '#' ? ['_'] : ['*', '#'] as $mask) {
                $forms[] = mb_substr($code, 0, 8) . $mask . mb_substr($code, 9);
            }
        }
        $parts = [];
        $params = [];
        foreach (array_unique($forms) as $f) {
            if (str_contains($f, '_')) {
                $parts[] = '`vfam` LIKE ?';
                $params[] = str_replace(['\\', '%'], ['\\\\', '\\%'], $f);
            } else {
                $parts[] = '`vfam` = ?';
                $params[] = $f;
            }
        }
        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string|int>>
     */
    private function fromFamline(array $rows, bool $ownVin): array
    {
        return $this->distinct(array_map(function (array $r) use ($ownVin): array {
            return [
                'vfam' => (string) $r['vfam'], 'module' => (string) $r['module'], 'make' => (string) $r['make'], 'model' => (string) $r['model'],
                'vinyear' => $ownVin ? (string) $r['vinyear'] : '',
                'capacity' => (string) $r['capacity'],
            ];
        }, $rows), 'plugdetails');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string|int>>
     */
    private function fromSupplementary(array $rows, bool $ownVin): array
    {
        return $this->distinct(array_map(static fn (array $r): array => self::suppSet($r, $ownVin), $rows), 'Supplementary');
    }

    /**
     * A 3V_supplementary record's details as plugdetails keeps them.
     *
     * @param array<string, mixed> $r
     * @return array<string, string>
     */
    private static function suppSet(array $r, bool $ownVin): array
    {
        $cc = trim((string) ($r['DisplacementCC'] ?? ''));
        return [
            'vfam' => (string) $r['vfam'], 'module' => (string) ($r['modulesub'] ?? ''), 'make' => (string) $r['make'], 'model' => (string) $r['model'],
            'vinyear' => $ownVin ? (string) $r['vinyear'] : '',
            'capacity' => preg_match('/^\d+(\.0+)?$/', $cc) ? (string) (int) $cc : $cc,
        ];
    }

    /** A plugdetails row's VIN as it is compared; '' when too short to look up. */
    private static function vinCode(string $vin): string
    {
        $code = VinDetail::searchCode(VinDetail::bareVin($vin));
        return mb_strlen($code) >= self::MIN_VIN ? $code : '';
    }

    /** Every plugdetails row of this row's VIN, the newest first. @return list<array<string, mixed>> */
    public function sameVin(string $vin): array
    {
        $code = self::vinCode($vin);
        if ($code === '') {
            return [];
        }
        [$sql, $p] = VinDetail::codeMatch('vin', $code);
        return $this->rows('plugdetails', $sql, $p, 200);
    }

    /**
     * What rows would take of their VIN's Supplementary record: VFAM, module,
     * make, model, VIN year and capacity. Rows with the same differences are
     * one card, $own's on its own and first. `found`: how many rows have their
     * VIN in Supplementary. Never an empty value, n/a or 0; other capitals, a
     * masked 9th character of a VFAM and "2000cc" for 2000 are no difference.
     * A VIN with several records (VFAM Refs): the one at the row's VFAM, else
     * the one it differs least from. Reads only.
     *
     * @param list<array<string, mixed>> $rows plugdetails rows (or one typed)
     * @return array{found: int, edits: list<array<string, mixed>>, more: bool}
     */
    public function suppEdits(array $rows, int $own = 0): array
    {
        $recs = $this->suppByVin(array_map(static fn (array $r): string => self::vinCode((string) ($r['vin'] ?? '')), $rows));
        $cards = [];
        $found = 0;
        $listed = 0;
        $more = false;
        foreach ($rows as $row) {
            $mine = $recs[self::vinCode((string) ($row['vin'] ?? ''))] ?? [];
            if ($mine === []) {
                continue;
            }
            $found++;
            $near = array_values(array_filter($mine, static fn (array $r): bool => self::sameVfam((string) $row['vfam'], (string) $r['vfam'])));
            $best = null;
            foreach ($near !== [] ? $near : $mine as $r) {
                $set = self::suppDiff($row, $r);
                if ($best === null || count($set) < count($best[1])) {
                    $best = [$r, $set];
                }
            }
            [$rec, $set] = $best;
            if ($set === []) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $isOwn = $own > 0 && $id === $own;
            $key = ($isOwn ? 'own|' : '') . $rec['id'] . '|' . json_encode($set);
            if (!isset($cards[$key]) && count($cards) >= self::MAX_CARDS || $listed >= self::MAX_ROWS) {
                $more = true;
                continue;
            }
            $cards[$key] ??= ['id' => count($cards), 'own' => $isOwn, 'vin' => (string) $row['vin'], 'vfamref' => count($mine) > 1 ? trim((string) $rec['vfamref']) : '',
                'supp_id' => (int) $rec['id'], 'sig' => '', 'set' => $set, 'rows' => []];
            $cards[$key]['rows'][] = $id;
            $listed++;
        }
        $cards = array_values($cards);
        usort($cards, static fn (array $a, array $b): int => ($b['own'] <=> $a['own']) ?: ($a['id'] <=> $b['id']));
        foreach ($cards as $i => $_) {
            $cards[$i]['id'] = $i;
        }
        return ['found' => $found, 'edits' => $cards, 'more' => $more];
    }

    /**
     * The 3V_supplementary records of these VINs, by the VIN as it is compared.
     *
     * @param list<string> $codes
     * @return array<string, list<array<string, mixed>>>
     */
    private function suppByVin(array $codes): array
    {
        $out = [];
        $codes = array_values(array_unique(array_filter($codes, static fn (string $c): bool => $c !== '')));
        foreach (array_chunk($codes, 100) as $chunk) {
            [$sql, $p] = VinDetail::exactVinsSql('vin', array_map('strval', $chunk));
            $stmt = $this->pdo->prepare("SELECT `id`, `vin`, `vfam`, `vfamref`, `modulesub`, `make`, `model`, `vinyear`, `DisplacementCC` FROM `3V_supplementary` WHERE {$sql} ORDER BY `id`");
            $stmt->execute($p);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[self::vinCode((string) $r['vin'])][] = $r;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $rec
     * @return array<string, array{from: string, to: string}>
     */
    private static function suppDiff(array $row, array $rec): array
    {
        $to = array_map(static fn (string $v): string => in_array(trim($v), ['-', '.'], true) ? '' : mb_substr(trim($v), 0, 100), self::suppSet($rec, true));
        $set = SuppLink::diff([$row], $to, self::FIELDS, ['vinyear', 'capacity']);
        if (isset($set['vfam']) && self::sameVfam($set['vfam']['from'], $set['vfam']['to'])) {
            unset($set['vfam']);
        }
        if (isset($set['capacity'])) {
            $cc = static fn (string $v): string => (string) preg_replace('/^(\d+)(?:\.0+)?\s*(?:cc)?$/i', '$1', trim($v));
            if ($cc($set['capacity']['from']) === $cc($set['capacity']['to'])) {
                unset($set['capacity']);
            }
        }
        return $set;
    }

    /** Two VFAMs, the check digit (the 9th character) matching a mask on either side. */
    private static function sameVfam(string $a, string $b): bool
    {
        $a = SuppLink::code($a);
        $b = SuppLink::code($b);
        if ($a !== '' && mb_strlen($a) === mb_strlen($b) && mb_strlen($a) >= 9 && (in_array($a[8], ['*', '#'], true) || in_array($b[8], ['*', '#'], true))) {
            $a = substr_replace($a, '*', 8, 1);
            $b = substr_replace($b, '*', 8, 1);
        }
        return $a !== '' && $a === $b;
    }

    /**
     * Each different set of details once, the commonest first, with how many
     * rows hold it. Values are trimmed; "n/a" is nothing.
     *
     * @param list<array<string, string>> $sets
     * @return list<array<string, string|int>>
     */
    private function distinct(array $sets, string $source): array
    {
        $by = [];
        foreach ($sets as $set) {
            $clean = [];
            foreach (self::FIELDS as $f) {
                $v = trim((string) ($set[$f] ?? ''));
                $clean[$f] = in_array(strtolower($v), ['n/a', 'na', '-', '.'], true) ? '' : $v;
            }
            if (implode('', $clean) === '') {
                continue;
            }
            $key = strtolower(implode("\0", $clean));
            $by[$key] ??= $clean + ['count' => 0, 'source' => $source];
            $by[$key]['count']++;
        }
        $list = array_values($by);
        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        return array_slice($list, 0, self::MAX_CANDIDATES);
    }
}
