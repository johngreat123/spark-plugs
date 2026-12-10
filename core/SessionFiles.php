<?php

declare(strict_types=1);

/**
 * How long a sign-in lasts, and the clean-up of its files (2026-12-10).
 *
 * PHP's own default throws a session away after 24 minutes without a request
 * and ends its cookie with the browser, so users were signed out over a
 * break. A sign-in now stays until Sign out, an admin ends it, or DAYS days.
 */
final class SessionFiles
{
    public const DAYS = 30;
    public const LIFETIME = self::DAYS * 86400;

    /** A visit that never signed in (a bot, an open login page) is kept a day. */
    private const GUEST_LIFETIME = 86400;

    /**
     * Files are kept for DAYS days for signed-in users only: without this every
     * visit that never signs in would leave one behind for as long.
     *
     * @return int files removed
     */
    public static function dropGuests(string $dir): int
    {
        $removed = 0;
        $before = time() - self::GUEST_LIFETIME;
        foreach (glob($dir . '/sess_*') ?: [] as $file) {
            if ((int) @filemtime($file) >= $before) {
                continue;
            }
            // "user" is the key SignIn::complete() sets; PHP writes it as user|a:
            $data = @file_get_contents($file);
            if ($data !== false && preg_match('/(^|[;}])user\|a:/', $data) !== 1 && @unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }
}
