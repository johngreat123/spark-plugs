<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';

use Medoo\Medoo;

/**
 * Data access for the `5_priv_users` table (renamed from `priv_users`).
 * Leading-digit-named, so Medoo's own query builder can't address it (it
 * errors with "Incorrect table name"); this goes through raw PDO instead.
 */
final class User
{
    private Medoo $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    /**
     * Find a single user by username, or null if none exists.
     *
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT `id`, `fullname`, `username`, `password`, `role`, `status` FROM `5_priv_users` WHERE `username` = :username'
        );
        $stmt->execute(['username' => $username]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $user ?: null;
    }

    /**
     * The one credential check every login door (regular and admin console)
     * goes through. Every failure path returns the same generic message so a
     * response can never fingerprint "wrong password" vs "orphaned role".
     *
     * @return array{user: array<string, mixed>|null, error: string|null}
     */
    public function verifyCredentials(string $username, string $password): array
    {
        $generic = 'Invalid username or password.';

        if ($username === '' || $password === '') {
            return ['user' => null, 'error' => 'Please enter both username and password.'];
        }

        // Everything from here on queries `5_priv_roles`/`5_priv_app_settings`
        // in addition to `5_priv_users` — tables access/migration.sql adds.
        // On an environment where that migration hasn't run yet (a fresh
        // checkout, an unmigrated staging DB), any of these throws a raw
        // PDOException, which — uncaught — turned a graceful "wrong
        // password" response into a fatal 500 for every user, correct
        // credentials or not, and could leak a stack trace besides. Caught
        // here and logged server-side instead, so a missing migration is a
        // diagnosable message rather than a page that dies mid-request.
        try {
            $user = $this->findByUsername($username);

            if ($user === null) {
                // The same bcrypt work as a real check, so the time taken does
                // not tell whether the username exists (2026-12-07).
                password_verify($password, '$2y$10$3uNhs7vQb9mJr1lH0q8m0eGzK0b6Q8rQe5Z3yXH8x2cE1vA9dJ6uS');
                return ['user' => null, 'error' => $generic];
            }
            if (!password_verify($password, $user['password'])) {
                return ['user' => null, 'error' => $generic];
            }

            require_once __DIR__ . '/../access/models/Role.php';

            if (!Role::exists((string) $user['role'])) {
                return ['user' => null, 'error' => $generic];
            }

            // Checked only after the password is confirmed correct — a wrong
            // password still gets the generic message, so this can't be used to
            // probe whether a given username exists and is blocked.
            if ((string) ($user['status'] ?? 'active') === 'blocked') {
                return ['user' => null, 'error' => 'Your account has been blocked. Contact the administrator.'];
            }

            require_once __DIR__ . '/../access/models/AppSettings.php';

            // developer, not admin — see access/models/Permission.php's own
            // note on this: developer is the code-level bypass role, admin is
            // an ordinary, restrictable one, so maintenance mode must not let
            // admin in either.
            if (AppSettings::isMaintenanceMode() && (string) $user['role'] !== 'developer') {
                return ['user' => null, 'error' => AppSettings::maintenanceMessage()];
            }

            return ['user' => $user, 'error' => null];
        } catch (\Throwable $e) {
            error_log('User::verifyCredentials — ' . $e->getMessage());
            return [
                'user' => null,
                'error' => 'The system is temporarily unavailable. Please try again shortly or contact the administrator.',
            ];
        }
    }
}
