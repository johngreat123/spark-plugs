<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';

use Medoo\Medoo;

/**
 * One-row singleton for global app state, in `5_priv_app_settings` (renamed
 * from `priv_app_settings`). Maintenance mode today; any other global toggle
 * belongs here too, rather than a new table per setting.
 *
 * Leading-digit-named, so Medoo's own query builder can't address it (it
 * errors with "Incorrect table name"); every query here goes through raw
 * PDO instead.
 */
final class AppSettings
{
    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /** @return array<string, mixed> */
    private static function row(): array
    {
        $stmt = self::pdo()->prepare('SELECT `maintenance_mode`, `maintenance_message` FROM `5_priv_app_settings` WHERE `id` = :id');
        $stmt->execute(['id' => 1]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['maintenance_mode' => 0, 'maintenance_message' => ''];
    }

    public static function isMaintenanceMode(): bool
    {
        return (bool) (self::row()['maintenance_mode'] ?? false);
    }

    public static function maintenanceMessage(): string
    {
        $msg = (string) (self::row()['maintenance_message'] ?? '');
        return $msg !== '' ? $msg : 'The system is undergoing maintenance. Please contact an administrator.';
    }

    public static function setMaintenanceMode(bool $enabled, string $message): void
    {
        $stmt = self::pdo()->prepare(
            'UPDATE `5_priv_app_settings` SET `maintenance_mode` = :mode, `maintenance_message` = :message WHERE `id` = :id'
        );
        $stmt->execute([
            'mode'    => $enabled ? 1 : 0,
            'message' => $message !== '' ? $message : self::maintenanceMessage(),
            'id'      => 1,
        ]);
    }
}
