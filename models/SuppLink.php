<?php

declare(strict_types=1);

require_once __DIR__ . '/VinDetail.php';

/**
 * A VIN's rows in another table (3V_mayt, vehicleprices) and the Supplementary
 * record they belong to: which one it is, and in what they differ from it
 * since they were made (user, 2026-11-25: MAYT and Trim ask which values to
 * take, as Plug Master Edit does). Reads only; Mayt and Trim write.
 */
final class SuppLink
{
    /** A code as it is compared: upper-case, every space taken out. */
    public static function code(string $s): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', $s));
    }

    /** SQL for a column compared the way code() compares. */
    public static function codeSql(string $col): string
    {
        return "REPLACE(REPLACE(UPPER(TRIM(`{$col}`)), ' ', ''), '\t', '')";
    }

    /** A value as two of them are compared: codes as codes, other capitals no difference. */
    private static function norm(string $f, string $v): string
    {
        return match ($f) {
            'vin' => VinDetail::searchCode(VinDetail::bareVin($v)),
            'vfam', 'vfamref' => self::code($v),
            default => mb_strtolower(trim($v)),
        };
    }

    /** "1999–2001, 2005" — the console's trimYearsText(). @param list<int> $years */
    public static function yearsText(array $years): string
    {
        sort($years);
        $parts = [];
        for ($i = 0, $n = count($years); $i < $n; $i = $j + 1) {
            $j = $i;
            while ($j + 1 < $n && $years[$j + 1] === $years[$j] + 1) {
                $j++;
            }
            $parts = $j - $i >= 2 ? [...$parts, $years[$i] . '–' . $years[$j]] : [...$parts, ...array_slice($years, $i, $j - $i + 1)];
        }
        return implode(', ', $parts);
    }

    /** "2031–2040 not in Supplementary: their rows stay as they are." @param list<int> $years */
    public static function outsideNote(array $years, string $noun): string
    {
        $one = count($years) === 1;
        return self::yearsText($years) . ' not in Supplementary: ' . ($one ? "its {$noun} stays as it is." : "their {$noun}s stay as they are.");
    }

    /**
     * What rows would take of $to, field by field: the differing ones' values
     * now and the new one. Never an empty value or n/a, a number never 0.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $to
     * @param list<string> $fields
     * @param list<string> $numbers
     * @return array<string, array{from: string, to: string}>
     */
    public static function diff(array $rows, array $to, array $fields, array $numbers = []): array
    {
        $set = [];
        foreach ($fields as $f) {
            $v = trim((string) ($to[$f] ?? ''));
            if ($v === '' || in_array(strtolower($v), ['n/a', 'n/ap', 'na'], true) || (in_array($f, $numbers, true) && (int) $v <= 0)) {
                continue;
            }
            $was = [];
            foreach ($rows as $r) {
                $old = trim((string) ($r[$f] ?? ''));
                if (self::norm($f, $old) !== self::norm($f, $v)) {
                    $was[$old] = $old;
                }
            }
            if ($was !== []) {
                $set[$f] = ['from' => implode(', ', array_slice($was, 0, 3)), 'to' => $v];
            }
        }
        return $set;
    }

    /**
     * The Supplementary record the rows of a VIN at a VFAM and Ref belong to:
     * the VIN's at that VFAM and Ref; where its VFAM or Ref was changed there
     * since, the one record of the VIN no other rows belong to. A VIN that
     * Supplementary no longer has (it was changed there): the only record at
     * the VFAM and Ref, when its VIN has no rows of its own. Null where it
     * cannot be told.
     *
     * @return array<string, mixed>|null
     */
    public static function owner(\PDO $pdo, string $table, string $vin, string $vfam, string $vfamref): ?array
    {
        $vin = self::code($vin);
        $vfam = self::code($vfam);
        $ref = self::code($vfamref);
        $recs = $vin === '' ? [] : (new VinDetail())->findSupplementaryRowsByVin($vin, 50);
        $at = static fn (array $r): array => [self::code((string) $r['vfam']), self::code((string) $r['vfamref'])];
        foreach ($recs as $r) {
            if ($at($r) === [$vfam, $ref]) {
                return $r;
            }
        }
        if ($recs === []) {
            $stmt = $pdo->prepare('SELECT * FROM `3V_supplementary` WHERE `vfam` = ? LIMIT 50');
            $stmt->execute([$vfam]);
            $found = array_values(array_filter($stmt->fetchAll(\PDO::FETCH_ASSOC), static fn (array $r): bool => $at($r) === [$vfam, $ref]));
            if (count($found) !== 1) {
                return null;
            }
            $stmt = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE " . self::codeSql('vin') . ' = ? LIMIT 1');
            $stmt->execute([self::code((string) $found[0]['vin'])]);
            return $stmt->fetchColumn() === false ? $found[0] : null;
        }
        $stmt = $pdo->prepare('SELECT DISTINCT ' . self::codeSql('vfam') . ' AS `f`, ' . self::codeSql('vfamref') . " AS `r` FROM `{$table}` WHERE " . self::codeSql('vin') . ' = ?');
        $stmt->execute([$vin]);
        $groups = array_map(static fn (array $g): array => [(string) $g['f'], (string) $g['r']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        $freeRecs = array_values(array_filter($recs, static fn (array $r): bool => !in_array($at($r), $groups, true)));
        $taken = array_map($at, $recs);
        $freeGroups = array_values(array_filter($groups, static fn (array $g): bool => !in_array($g, $taken, true)));
        // The same Ref (its VFAM changed), else the same VFAM (its Ref changed), else the only one left.
        foreach ([1 => $ref, 0 => $vfam] as $k => $same) {
            $r = array_values(array_filter($freeRecs, static fn (array $r): bool => $at($r)[$k] === $same));
            $g = array_values(array_filter($freeGroups, static fn (array $g): bool => $g[$k] === $same));
            if (count($r) === 1 && count($g) === 1) {
                return $r[0];
            }
        }
        return count($freeRecs) === 1 && count($freeGroups) === 1 ? $freeRecs[0] : null;
    }
}
