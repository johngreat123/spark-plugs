<?php

declare(strict_types=1);

/**
 * Facts about the database's layout (its table list, whether a model's
 * tables were already checked), remembered for the current request only.
 *
 * Until 2026-12-07 these were also kept for a few minutes in files under
 * storage/cache. Nothing is saved in a cache any more (user, 2026-12-07:
 * "nothing should save in cache"; ATL shares its host and database with the
 * main site): each request asks the database again, and what it learns is
 * forgotten when the request ends. $ttl is accepted and ignored, so callers
 * need no change.
 */
final class SchemaCache
{
    /** @var array<string, mixed> this request's answers, so a key is read once */
    private static array $memo = [];

    /** The value kept under $key in this request, or $compute()'s answer. */
    public static function remember(string $key, callable $compute, int $ttl = 0): mixed
    {
        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }
        return self::$memo[$key] = $compute();
    }

    /** The value kept under $key in this request, else null. */
    public static function get(string $key, int $ttl = 0): mixed
    {
        return self::$memo[$key] ?? null;
    }

    /** Keep $value under $key for the rest of this request. */
    public static function put(string $key, mixed $value): void
    {
        self::$memo[$key] = $value;
    }

    /** Forget $key - for code that has just changed what it describes. */
    public static function forget(string $key): void
    {
        unset(self::$memo[$key]);
    }
}
