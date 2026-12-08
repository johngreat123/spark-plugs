<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * Publishes the events the consoles show live (a record saved, a backup
 * finished, a security alert) and hands them to EventStreamController. The
 * events are rows in the database, read back by id; nothing is kept in a
 * file or cache (2026-12-07).
 */
final class EventBroadcaster
{
    /**
     * Publish an event to the real-time SSE stream.
     *
     * @param string $type Event type, e.g. 'record_saved', 'record_updated', 'info'
     * @param string $title Short title for the toast
     * @param string $message Detailed message for the toast
     * @param array<string, mixed> $payload Extra metadata
     * @return array<string, mixed> The published event object
     */
    public static function publish(string $type, string $title, string $message, array $payload = []): array
    {
        $eventId = (int) (microtime(true) * 1000) . '_' . random_int(100, 999);
        $event = [
            'id'        => $eventId,
            'type'      => $type,
            'title'     => $title,
            'message'   => $message,
            'payload'   => $payload,
            'timestamp' => time(),
            'time_fmt'  => date('H:i:s'),
        ];

        // 1. Save to database if available
        try {
            $db = Database::connection();
            $db->pdo->exec("CREATE TABLE IF NOT EXISTS `5_priv_system_events` (
                `id` VARCHAR(64) PRIMARY KEY,
                `type` VARCHAR(64) NOT NULL,
                `title` VARCHAR(255) NOT NULL,
                `message` TEXT NOT NULL,
                `payload` TEXT NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $stmt = $db->pdo->prepare("INSERT INTO `5_priv_system_events` (`id`, `type`, `title`, `message`, `payload`) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                $eventId,
                $type,
                $title,
                $message,
                json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);

            // Keep only latest 100 events to prevent table growth
            $db->pdo->exec("DELETE FROM `5_priv_system_events` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 2 HOUR)");
        } catch (\Throwable $e) {
            // Not delivered live. The JSON file copy (storage/events.json, or
            // the server's shared temp folder) was removed 2026-12-07.
            error_log('EventBroadcaster::publish - ' . $e->getMessage());
        }

        return $event;
    }

    /**
     * Get events that occurred after the given event ID or timestamp.
     *
     * @param string|null $lastEventId
     * @return array<int, array<string, mixed>>
     */
    public static function getEventsSince(?string $lastEventId = null): array
    {
        // 1. Try fetching from database first
        try {
            $db = Database::connection();
            if ($lastEventId) {
                $stmt = $db->pdo->prepare("SELECT `id`, `type`, `title`, `message`, `payload`, UNIX_TIMESTAMP(`created_at`) as `timestamp`, TIME(`created_at`) as `time_fmt` FROM `5_priv_system_events` WHERE `id` > ? ORDER BY `id` ASC LIMIT 25");
                $stmt->execute([$lastEventId]);
            } else {
                // Fetch events in the last 15 seconds
                $stmt = $db->pdo->prepare("SELECT `id`, `type`, `title`, `message`, `payload`, UNIX_TIMESTAMP(`created_at`) as `timestamp`, TIME(`created_at`) as `time_fmt` FROM `5_priv_system_events` WHERE `created_at` >= DATE_SUB(NOW(), INTERVAL 15 SECOND) ORDER BY `id` ASC LIMIT 25");
                $stmt->execute();
            }

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return array_map(static function (array $r): array {
                $payload = json_decode((string) ($r['payload'] ?? '{}'), true);
                $r['payload'] = is_array($payload) ? $payload : [];
                return $r;
            }, $rows);
        } catch (\Throwable $e) {
            // The database alone holds events (no file copy since 2026-12-07).
            return [];
        }
    }
}
