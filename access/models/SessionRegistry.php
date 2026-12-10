<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';

/**
 * One row in `5_priv_user_sessions` per signed-in browser — what lets a user
 * or an admin see where an account is signed in, and end one session or all
 * of them from somewhere else.
 *
 * A session is identified by a random token kept in that PHP session
 * (`sid_token`) and stored here only as its SHA-256. Not the PHP session id:
 * that rotates on every session_regenerate_id(), and a leaked row of this
 * table must not be usable to hijack anything.
 *
 * Every read here fails open, like AccountSecurity: if this table cannot be
 * reached, the account checks around it (blocked status, permissions) still
 * run, and locking every user out over a missing table would be an outage
 * rather than a control.
 */
final class SessionRegistry
{
    /** last_seen_at is written at most this often per session. */
    private const TOUCH_INTERVAL = 60;

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /** Called once a login is complete (both doors, with or without 2FA). */
    public static function register(int $userId, string $door): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['sid_token'] = $token;
        $_SESSION['sid_door'] = $door;
        $_SESSION['sid_seen'] = time();
        self::insert($userId, $token, $door);
        self::prune($userId);
    }

    /**
     * True when this session has been ended from somewhere else — a remote
     * sign-out, a password change or reset, a block. Also keeps last_seen_at
     * current, so the device list can say how recently each one was used.
     */
    public static function isRevoked(int $userId): bool
    {
        $token = (string) ($_SESSION['sid_token'] ?? '');

        // Signed in before this table existed (or registration failed at
        // login): adopted now rather than thrown out.
        if ($token === '') {
            self::register($userId, (string) ($_SESSION['sid_door'] ?? 'main'));
            return false;
        }

        try {
            $stmt = self::pdo()->prepare(
                'SELECT `id`, `user_id`, `revoked_at` FROM `5_priv_user_sessions` WHERE `token_hash` = :h'
            );
            $stmt->execute(['h' => hash('sha256', $token)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('SessionRegistry::isRevoked — ' . $e->getMessage());
            return false;
        }

        if ($row === false) {
            // Only reachable if the insert at login failed: rows are never
            // deleted while live (prune() takes revoked or long-idle ones).
            self::insert($userId, $token, (string) ($_SESSION['sid_door'] ?? 'main'));
            return false;
        }

        if ((int) $row['user_id'] !== $userId || $row['revoked_at'] !== null) {
            return true;
        }

        if (time() - (int) ($_SESSION['sid_seen'] ?? 0) >= self::TOUCH_INTERVAL) {
            $_SESSION['sid_seen'] = time();
            try {
                self::pdo()->prepare(
                    'UPDATE `5_priv_user_sessions` SET `last_seen_at` = CURRENT_TIMESTAMP, `ip_address` = :ip WHERE `id` = :id'
                )->execute(['ip' => $_SERVER['REMOTE_ADDR'] ?? null, 'id' => (int) $row['id']]);
            } catch (\Throwable $e) {
                // Freshness only; nothing depends on it.
            }
        }

        return false;
    }

    /** The row id of the calling session, or null. */
    public static function currentId(): ?int
    {
        $token = (string) ($_SESSION['sid_token'] ?? '');
        if ($token === '') {
            return null;
        }
        try {
            $stmt = self::pdo()->prepare('SELECT `id` FROM `5_priv_user_sessions` WHERE `token_hash` = :h');
            $stmt->execute(['h' => hash('sha256', $token)]);
            $id = $stmt->fetchColumn();
            return $id === false ? null : (int) $id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Ends every live session on an account. With $keepCurrent, the calling
     * session survives (a password change, "sign out my other devices").
     *
     * @return int how many sessions were ended
     */
    public static function revokeAll(int $userId, string $reason, bool $keepCurrent): int
    {
        $sql = 'UPDATE `5_priv_user_sessions` SET `revoked_at` = NOW(), `revoked_reason` = :reason
                WHERE `user_id` = :uid AND `revoked_at` IS NULL';
        $params = ['reason' => $reason, 'uid' => $userId];

        $current = $keepCurrent ? self::currentId() : null;
        if ($current !== null) {
            $sql .= ' AND `id` <> :keep';
            $params['keep'] = $current;
        }

        try {
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (\Throwable $e) {
            error_log('SessionRegistry::revokeAll — ' . $e->getMessage());
            return 0;
        }
    }

    /** Ends one session, only if it belongs to $userId. */
    public static function revokeOne(int $userId, int $sessionId, string $reason): bool
    {
        try {
            $stmt = self::pdo()->prepare(
                'UPDATE `5_priv_user_sessions` SET `revoked_at` = NOW(), `revoked_reason` = :reason
                 WHERE `id` = :id AND `user_id` = :uid AND `revoked_at` IS NULL'
            );
            $stmt->execute(['reason' => $reason, 'id' => $sessionId, 'uid' => $userId]);
            return $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Sign-out: the calling session's own row is closed, not left "active". */
    public static function endCurrent(string $reason): void
    {
        $token = (string) ($_SESSION['sid_token'] ?? '');
        if ($token === '') {
            return;
        }
        try {
            self::pdo()->prepare(
                'UPDATE `5_priv_user_sessions` SET `revoked_at` = NOW(), `revoked_reason` = :reason
                 WHERE `token_hash` = :h AND `revoked_at` IS NULL'
            )->execute(['reason' => $reason, 'h' => hash('sha256', $token)]);
        } catch (\Throwable $e) {
            // Nothing to do — the PHP session is destroyed regardless.
        }
    }

    /**
     * Sessions still live: not ended, and used within PHP's own session
     * lifetime (past that, PHP has discarded the session data and the row
     * describes nothing). Newest activity first; `current` marks the caller.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listActive(int $userId): array
    {
        $lifetime = max(60, (int) ini_get('session.gc_maxlifetime'));
        $current = self::currentId();

        try {
            $stmt = self::pdo()->prepare(
                'SELECT `id`, `door`, `ip_address`, `user_agent`, `created_at`, `last_seen_at`
                 FROM `5_priv_user_sessions`
                 WHERE `user_id` = :uid AND `revoked_at` IS NULL
                   AND `last_seen_at` >= DATE_SUB(NOW(), INTERVAL ' . $lifetime . ' SECOND)
                 ORDER BY `last_seen_at` DESC LIMIT 50'
            );
            $stmt->execute(['uid' => $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }

        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['current'] = $current !== null && $r['id'] === $current;
        }
        unset($r);

        return $rows;
    }

    private static function insert(int $userId, string $token, string $door): void
    {
        try {
            self::pdo()->prepare(
                'INSERT INTO `5_priv_user_sessions` (`user_id`, `token_hash`, `door`, `ip_address`, `user_agent`)
                 VALUES (:uid, :h, :door, :ip, :ua)'
            )->execute([
                'uid'  => $userId,
                'h'    => hash('sha256', $token),
                'door' => $door,
                'ip'   => $_SERVER['REMOTE_ADDR'] ?? null,
                'ua'   => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
        } catch (\Throwable $e) {
            error_log('SessionRegistry::insert — ' . $e->getMessage());
        }
    }

    /**
     * Ended or long-idle rows, kept 60 days: longer than a session lives
     * (SessionFiles::DAYS), or a session ended from elsewhere would find no
     * row and be taken for a new one by isRevoked().
     */
    private static function prune(int $userId): void
    {
        try {
            self::pdo()->prepare(
                'DELETE FROM `5_priv_user_sessions`
                 WHERE `user_id` = :uid AND `last_seen_at` < DATE_SUB(NOW(), INTERVAL 60 DAY)
                   AND (`revoked_at` IS NULL OR `revoked_at` < DATE_SUB(NOW(), INTERVAL 60 DAY))'
            )->execute(['uid' => $userId]);
        } catch (\Throwable $e) {
            // Housekeeping only.
        }
    }
}
