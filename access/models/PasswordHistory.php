<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';

/**
 * Previous password hashes per account (`5_priv_password_history`), so a
 * change cannot cycle straight back to a recent password — the one that was
 * just reset because it leaked, most of all.
 *
 * Holds hashes of passwords the account has *moved away from*. The current
 * one lives on `5_priv_users` as always; AccessUser::updatePassword() copies
 * it here right before overwriting it, so every way a password changes (self
 * service, admin reset) feeds this without each caller remembering to.
 */
final class PasswordHistory
{
    /** How many previous passwords a new one must differ from. */
    public const DEPTH = 5;

    /** Rows kept per account; older ones are pruned. */
    private const KEEP = 10;

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    public static function record(int $userId, string $hash): void
    {
        if ($hash === '') {
            return;
        }
        try {
            $pdo = self::pdo();
            $pdo->prepare('INSERT INTO `5_priv_password_history` (`user_id`, `password_hash`) VALUES (:id, :h)')
                ->execute(['id' => $userId, 'h' => $hash]);

            // MySQL cannot LIMIT a subquery on the table being deleted from,
            // so the cut-off id is read first.
            $stmt = $pdo->prepare(
                'SELECT `id` FROM `5_priv_password_history` WHERE `user_id` = :id ORDER BY `id` DESC LIMIT 1 OFFSET ' . self::KEEP
            );
            $stmt->execute(['id' => $userId]);
            $cutoff = $stmt->fetchColumn();
            if ($cutoff !== false) {
                $pdo->prepare('DELETE FROM `5_priv_password_history` WHERE `user_id` = :id AND `id` <= :cut')
                    ->execute(['id' => $userId, 'cut' => (int) $cutoff]);
            }
        } catch (\Throwable $e) {
            error_log('PasswordHistory::record — ' . $e->getMessage());
        }
    }

    /**
     * True if $plain matches any of the account's last $depth previous
     * passwords (the admin's Password Policy sets it, 0 = none; DEPTH when not
     * given). At most KEEP are kept to compare with.
     */
    public static function usedRecently(int $userId, string $plain, ?int $depth = null): bool
    {
        $depth = max(0, min(self::KEEP, $depth ?? self::DEPTH));
        if ($depth === 0) {
            return false;
        }
        try {
            $stmt = self::pdo()->prepare(
                'SELECT `password_hash` FROM `5_priv_password_history` WHERE `user_id` = :id ORDER BY `id` DESC LIMIT ' . $depth
            );
            $stmt->execute(['id' => $userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $hash) {
                if (password_verify($plain, (string) $hash)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            error_log('PasswordHistory::usedRecently — ' . $e->getMessage());
        }
        return false;
    }
}
