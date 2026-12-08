<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/medoo/Medoo.php';
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/TablePdo.php';

use Medoo\Medoo;

// Outside the web root where the server has it there (Env::path(), 2026-12-07).
Env::load(Env::path());

/**
 * Medoo connection factory (singleton).
 *
 * Connection details now come entirely from config/.env — nothing here is
 * hardcoded. Change DB_NAME / DB_USER / DB_PASS / DB_HOST in .env and every
 * part of the app (existing controllers AND the new admin console) picks it
 * up automatically, since they all go through Database::connection().
 */
final class Database
{
    private static ?Medoo $instance = null;

    public static function connection(): Medoo
    {
        if (self::$instance === null) {
            // Our own PDO rather than Medoo's, so every query — Medoo's and
            // the raw ->pdo ones alike — uses each table's name exactly as
            // this database spells it (see core/TablePdo.php).
            // On Windows "localhost" is looked up by name on every connect,
            // trying IPv6 (::1) first, which now and then costs 40-150 ms per
            // request. The address itself connects at once. Elsewhere
            // localhost means the Unix socket, which is the fast path there,
            // so it is left alone.
            $host = (string) Env::get('DB_HOST', '127.0.0.1');
            if (PHP_OS_FAMILY === 'Windows' && strcasecmp($host, 'localhost') === 0) {
                $host = '127.0.0.1';
            }
            $pdo = new TablePdo(
                'mysql:host=' . $host
                    . ';port=' . (int) Env::get('DB_PORT', '3306')
                    . ';dbname=' . Env::require('DB_NAME')
                    . ';charset=utf8mb4',
                Env::get('DB_USER', 'root'),
                Env::get('DB_PASS', '')
            );
            // Same behaviour as before: fail fast with a clear message
            // rather than a silent half-connected state.
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            self::$instance = new Medoo([
                'type' => 'mysql',
                'pdo'  => $pdo,
            ]);
        }

        return self::$instance;
    }

    /**
     * For tooling that needs raw values without a live connection —
     * e.g. the Backup button shelling out to mysqldump.
     */
    public static function credentials(): array
    {
        return [
            'host'     => Env::get('DB_HOST', '127.0.0.1'),
            'port'     => Env::get('DB_PORT', '3306'),
            'database' => Env::require('DB_NAME'),
            'username' => Env::get('DB_USER', 'root'),
            'password' => Env::get('DB_PASS', ''),
        ];
    }
}