<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/SchemaCache.php';

/**
 * The indexes on the VIN and VFAM columns, and what a search reads from them.
 * database/atl_indexes_only_20261104.sql adds any that are missing; it adds no
 * column. Everything works without them, only slower.
 */
final class SearchIndex
{
    /** The most VFAMs a family search lists (VinDetail::familySql()). */
    public const MAX_FAMILIES = 500;

    /** @return array<string, array<string, bool>> table (lower case) => its columns that lead an index */
    private static function built(): array
    {
        return SchemaCache::remember('search-indexes', static function (): array {
            $out = [];
            try {
                $rows = Database::connection()->pdo->query(
                    "SELECT `TABLE_NAME`, `COLUMN_NAME` FROM information_schema.STATISTICS
                     WHERE `TABLE_SCHEMA` = DATABASE() AND `SEQ_IN_INDEX` = 1
                     AND `COLUMN_NAME` IN ('vin', 'vfam', 'uservin', 'uservin2', 'vinprefix')"
                )->fetchAll(\PDO::FETCH_NUM);
                foreach ($rows as [$table, $col]) {
                    $out[strtolower((string) $table)][(string) $col] = true;
                }
            } catch (\Throwable $e) {
                Debug::record(__METHOD__, $e);
            }
            return $out;
        });
    }

    /** Whether an index on $table starts with $col. */
    public static function has(string $table, string $col): bool
    {
        return isset(self::built()[strtolower($table)][$col]);
    }
}
