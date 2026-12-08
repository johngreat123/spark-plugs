<?php

declare(strict_types=1);

/**
 * Reads/writes the exact same `$_SESSION['csrf_token']` AuthController
 * already uses — one CSRF mechanism shared by both login doors and every
 * state-changing admin console endpoint, not a second one invented here.
 */
final class AccessCsrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    public static function verify(string $token): bool
    {
        return $token !== '' && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Pulls the token out of a JSON body or POST array, whichever the caller
     * used, and verifies it. True/false — callers turn a false into a 403.
     *
     * @param array<string, mixed> $input
     */
    public static function verifyInput(array $input): bool
    {
        $token = (string) ($input['csrf_token'] ?? '');
        return self::verify($token);
    }
}
