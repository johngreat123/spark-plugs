<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';

/**
 * Model of the /api/vehicles REST resource (2026-12-09): the vehicle
 * records (3v_supplementary), read only, with each vehicle's plugs
 * (3p_plugmaster) and MAYT lines (3v_mayt) found by its VIN, or else
 * by its VFAM and VFAM ref.
 *
 * Creating, changing and deleting vehicles stays with the Supplementary
 * screens (VinLookupController), which keep the related tables in step.
 */
final class Vehicle
{
    public const TABLE = '3v_supplementary';
    private const PLUGS = '3p_plugmaster';
    private const MAYT = '3v_mayt';

    public const MAX_LIMIT = 200;
    public const DEFAULT_LIMIT = 25;

    /** Filters: query name => [column, how it matches]. */
    public const FILTERS = [
        'vin'      => ['vin', 'prefix'],
        'vfam'     => ['vfam', 'prefix'],
        'vfamref'  => ['vfamref', 'exact'],
        'make'     => ['make', 'exact'],
        'model'    => ['model', 'exact'],
        'year'     => ['vinyear', 'exact'],
        'engine'   => ['engine', 'exact'],
        'category' => ['category', 'exact'],
        'module'   => ['module', 'exact'],
        'wmi'      => ['wmi', 'exact'],
    ];

    /** Columns a list may be sorted by. */
    public const SORTS = ['id', 'vin', 'vfam', 'make', 'model', 'vinyear', 'engine', 'category'];

    /** The short form of a vehicle in lists; one vehicle shows every column. */
    private const LIST_COLUMNS = [
        'id', 'vin', 'vfam', 'vfamref', 'make', 'model', 'vinyear', 'engine', 'engdesc',
        'FuelTypePrimary', 'bodytype', 'category', 'module', 'modulesub', 'wmi', 'trim', 'msrp', 'currency',
    ];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection()->pdo;
    }

    /**
     * One page of vehicles.
     *
     * @param array<string, string> $filters FILTERS keys
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function paginate(array $filters, string $q, int $page, int $limit, string $sort, string $order): array
    {
        [$where, $args] = $this->where($filters, $q);
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'id';
        $order = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = (max(1, $page) - 1) * $limit;

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM `' . self::TABLE . '`' . $where);
        $count->execute($args);
        $total = (int) $count->fetchColumn();

        $cols = '`' . implode('`, `', self::LIST_COLUMNS) . '`';
        $stmt = $this->pdo->prepare('SELECT ' . $cols . ' FROM `' . self::TABLE . '`' . $where
            . ' ORDER BY `' . $sort . '` ' . $order . ', `id` ' . $order
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset);
        $stmt->execute($args);

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @return array<string, mixed>|null every column of one vehicle */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * The vehicle's plugs: those saved for its VIN, or else for its VFAM and ref.
     *
     * @param array<string, mixed> $vehicle
     * @return list<array<string, mixed>>
     */
    public function plugs(array $vehicle): array
    {
        return $this->related(self::PLUGS, 'id', $vehicle);
    }

    /**
     * @param array<string, mixed> $vehicle
     * @return list<array<string, mixed>>
     */
    public function mayt(array $vehicle): array
    {
        return $this->related(self::MAYT, 'ID', $vehicle);
    }

    /**
     * @param array<string, mixed> $vehicle
     * @return list<array<string, mixed>>
     */
    private function related(string $table, string $idCol, array $vehicle): array
    {
        $vin = trim((string) ($vehicle['vin'] ?? ''));
        $vfam = trim((string) ($vehicle['vfam'] ?? ''));
        $ref = trim((string) ($vehicle['vfamref'] ?? ''));
        // Values are bound, not joined, so the two tables' different
        // collations never meet in one comparison.
        if ($vin !== '') {
            $stmt = $this->pdo->prepare('SELECT * FROM `' . $table . '` WHERE `vin` = ? ORDER BY `' . $idCol . '` LIMIT 500');
            $stmt->execute([$vin]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                return $rows;
            }
        }
        if ($vfam === '') {
            return [];
        }
        $sql = 'SELECT * FROM `' . $table . '` WHERE `vfam` = ?';
        $args = [$vfam];
        if ($ref !== '') {
            $sql .= ' AND `vfamref` = ?';
            $args[] = $ref;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY `' . $idCol . '` LIMIT 500');
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, string> $filters
     * @return array{0: string, 1: list<string>}
     */
    private function where(array $filters, string $q): array
    {
        $parts = [];
        $args = [];
        foreach (self::FILTERS as $key => [$col, $how]) {
            $v = trim((string) ($filters[$key] ?? ''));
            if ($v === '') {
                continue;
            }
            if ($how === 'prefix') {
                $parts[] = '`' . $col . '` LIKE ?';
                $args[] = self::like($v) . '%';
            } else {
                $parts[] = '`' . $col . '` = ?';
                $args[] = $v;
            }
        }
        $q = trim($q);
        if ($q !== '') {
            // VIN or VFAM starting with it, or make or model containing it.
            $parts[] = '(`vin` LIKE ? OR `vfam` LIKE ? OR `make` LIKE ? OR `model` LIKE ?)';
            $l = self::like($q);
            array_push($args, $l . '%', $l . '%', '%' . $l . '%', '%' . $l . '%');
        }
        return [$parts === [] ? '' : ' WHERE ' . implode(' AND ', $parts), $args];
    }

    private static function like(string $v): string
    {
        return addcslashes($v, '%_\\');
    }
}
