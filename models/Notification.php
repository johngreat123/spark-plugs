<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';

/**
 * Notifications (user, 2026-12-03: "add a notification icon; information can
 * be sent to a specified user or to all"). A message is to one user
 * (recipient_id) or to everyone (recipient_id NULL); who has read what is
 * kept per user, so one message to everyone is one row, read separately by
 * each.
 *
 * The tables make themselves on first use, as `5_priv_system_events` does;
 * database/atl_live_update_20261203.sql creates the same on the live server.
 */
final class Notification
{
    private const TABLE = '5_priv_notifications';
    private const READS = '5_priv_notification_reads';

    /** How far back a user's list goes. */
    private const KEEP_DAYS = 60;

    public const TITLE_MAX = 120;
    public const BODY_MAX = 1000;

    private static bool $ready = false;

    private static function pdo(): \PDO
    {
        $pdo = Database::connection()->pdo;
        if (!self::$ready) {
            self::$ready = true;
            $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `sender_id` INT NULL,
                `sender_name` VARCHAR(100) NOT NULL DEFAULT \'\',
                `recipient_id` INT NULL COMMENT \'NULL = everyone\',
                `kind` VARCHAR(20) NOT NULL DEFAULT \'message\' COMMENT \'message | system\',
                `title` VARCHAR(120) NOT NULL,
                `body` TEXT NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `recipient_created` (`recipient_id`, `created_at`),
                KEY `sender_created` (`sender_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::READS . '` (
                `notification_id` INT UNSIGNED NOT NULL,
                `user_id` INT NOT NULL,
                `read_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`notification_id`, `user_id`),
                KEY `user_read` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        return $pdo;
    }

    /**
     * Saves one message; returns its id. $recipientId null: to everyone. The
     * sender has read their own message to everyone.
     */
    public static function send(?int $senderId, string $senderName, ?int $recipientId, string $title, string $body, string $kind = 'message'): int
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare('INSERT INTO `' . self::TABLE . '` (`sender_id`, `sender_name`, `recipient_id`, `kind`, `title`, `body`) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$senderId, mb_substr($senderName, 0, 100), $recipientId, $kind, mb_substr($title, 0, self::TITLE_MAX), mb_substr($body, 0, self::BODY_MAX)]);
        $id = (int) $pdo->lastInsertId();
        if ($senderId !== null && $recipientId === null) {
            self::markRead($senderId, [$id]);
        }
        return $id;
    }

    /**
     * A user's own list, newest first, with whether each is read, and how
     * many are unread.
     *
     * @return array{items: list<array<string, mixed>>, unread: int}
     */
    public static function forUser(int $userId, int $limit = 50): array
    {
        $pdo = self::pdo();
        $limit = max(1, min(100, $limit));
        $stmt = $pdo->prepare(
            'SELECT n.`id`, n.`sender_name`, n.`recipient_id`, n.`kind`, n.`title`, n.`body`, n.`created_at`,
                    (r.`user_id` IS NOT NULL) AS `is_read`
             FROM `' . self::TABLE . '` n
             LEFT JOIN `' . self::READS . '` r ON r.`notification_id` = n.`id` AND r.`user_id` = :me
             WHERE (n.`recipient_id` IS NULL OR n.`recipient_id` = :me2)
               AND n.`created_at` >= DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)
             ORDER BY n.`id` DESC LIMIT ' . $limit
        );
        $stmt->execute(['me' => $userId, 'me2' => $userId]);
        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'from' => (string) $r['sender_name'],
            'to' => $r['recipient_id'] === null ? 'all' : 'you',
            'kind' => (string) $r['kind'],
            'title' => (string) $r['title'],
            'body' => (string) $r['body'],
            'created_at' => (string) $r['created_at'],
            'read' => (bool) $r['is_read'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM `' . self::TABLE . '` n
             LEFT JOIN `' . self::READS . '` r ON r.`notification_id` = n.`id` AND r.`user_id` = :me
             WHERE (n.`recipient_id` IS NULL OR n.`recipient_id` = :me2) AND r.`user_id` IS NULL
               AND n.`created_at` >= DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)'
        );
        $count->execute(['me' => $userId, 'me2' => $userId]);

        return ['items' => $items, 'unread' => (int) $count->fetchColumn()];
    }

    /**
     * Marks messages read for this user - only ones they can see. Empty
     * $ids: every one of theirs.
     *
     * @param list<int> $ids
     */
    public static function markRead(int $userId, array $ids): int
    {
        $pdo = self::pdo();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        $where = '(n.`recipient_id` IS NULL OR n.`recipient_id` = ?)';
        $params = [$userId, $userId];
        if ($ids !== []) {
            $where .= ' AND n.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO `' . self::READS . '` (`notification_id`, `user_id`)
             SELECT n.`id`, ? FROM `' . self::TABLE . '` n WHERE ' . $where
        );
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * What this user sent lately, with how many of its readers have read it.
     *
     * @return list<array<string, mixed>>
     */
    public static function sentBy(int $senderId, int $limit = 30, string $audience = ''): array
    {
        return self::sent($senderId, $audience, $limit);
    }

    /**
     * Messages sent (not system notices), newest first. $senderId null: by
     * anyone (the admin console's Notifications page). $audience 'all': only
     * those to everyone; 'user': only those to one user; '': both.
     *
     * Each says who it went to ('Everyone' or the username), how many could
     * read it (every active account but the sender, or 1) and how many have.
     *
     * @return list<array<string, mixed>>
     */
    public static function sent(?int $senderId, string $audience = '', int $limit = 30): array
    {
        $pdo = self::pdo();
        $where = ['n.`kind` = \'message\''];
        $params = [];
        if ($senderId !== null) {
            $where[] = 'n.`sender_id` = ?';
            $params[] = $senderId;
        }
        if ($audience === 'all') {
            $where[] = 'n.`recipient_id` IS NULL';
        } elseif ($audience === 'user') {
            $where[] = 'n.`recipient_id` IS NOT NULL';
        }
        $stmt = $pdo->prepare(
            'SELECT n.`id`, n.`sender_name`, n.`recipient_id`, n.`title`, n.`body`, n.`created_at`, u.`username` AS `recipient`,
                    (SELECT COUNT(*) FROM `' . self::READS . '` r WHERE r.`notification_id` = n.`id` AND (n.`sender_id` IS NULL OR r.`user_id` <> n.`sender_id`)) AS `reads`,
                    (SELECT COUNT(*) FROM `5_priv_users` x WHERE COALESCE(x.`status`, \'active\') <> \'blocked\' AND (n.`sender_id` IS NULL OR x.`id` <> n.`sender_id`)) AS `everyone`
             FROM `' . self::TABLE . '` n
             LEFT JOIN `5_priv_users` u ON u.`id` = n.`recipient_id`
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY n.`id` DESC LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute($params);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'from' => (string) $r['sender_name'],
            'audience' => $r['recipient_id'] === null ? 'all' : 'user',
            'to' => $r['recipient_id'] === null ? 'Everyone' : (string) ($r['recipient'] ?? ('user #' . $r['recipient_id'])),
            'title' => (string) $r['title'],
            'body' => (string) $r['body'],
            'created_at' => (string) $r['created_at'],
            'reads' => (int) $r['reads'],
            'of' => $r['recipient_id'] === null ? (int) $r['everyone'] : 1,
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
