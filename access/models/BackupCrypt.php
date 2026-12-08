<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Env.php';

/**
 * Backups at rest (2026-12-07).
 *
 * Where: BACKUP_DIR in .env (an absolute path, best outside the web root,
 * e.g. /home/<account>/atl_private/backups); else storage/backups, which
 * Apache refuses (storage/.htaccess, and the rewrite rule in the root
 * .htaccess) and where PHP never runs.
 *
 * Encrypted: with BACKUP_ENC_KEY in .env (32 random bytes, base64; kept apart
 * from APP_ENC_KEY, so one leaked key does not open both), every finished
 * backup is sealed to <name>.sql.enc / <name>.xlsx.enc and the plain file
 * removed. A download is decrypted as it is sent, so what the admin gets is
 * the usual .sql or .xlsx. Without the key, backups stay plain (as before)
 * and the Security page says so.
 *
 * Format: "ATLBK1\n", then 1 MiB pieces, each [4-byte length][12-byte IV]
 * [16-byte tag][AES-256-GCM ciphertext], the piece's number and a last-piece
 * flag bound in as associated data, so pieces cannot be reordered, dropped
 * or cut off unnoticed.
 */
final class BackupCrypt
{
    private const MAGIC = "ATLBK1\n";
    private const CHUNK = 1048576;

    public static function dir(): string
    {
        $set = trim((string) Env::get('BACKUP_DIR', ''));
        $dir = $set !== '' ? rtrim($set, '/\\') : __DIR__ . '/../../storage/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function enabled(): bool
    {
        return self::key() !== null;
    }

    private static function key(): ?string
    {
        $raw = trim((string) Env::get('BACKUP_ENC_KEY', ''));
        if ($raw === '') {
            return null;
        }
        $k = base64_decode($raw, true);
        return $k !== false && strlen($k) === 32 ? $k : null;
    }

    /** Seals $path to $path.enc and removes the plain file. Returns the file now on disk. */
    public static function seal(string $path): string
    {
        $key = self::key();
        if ($key === null || !is_file($path)) {
            return $path;
        }
        $out = $path . '.enc';
        $in = fopen($path, 'rb');
        $fh = fopen($out . '.part', 'wb');
        if ($in === false || $fh === false) {
            throw new RuntimeException('The backup could not be encrypted (file not writable).');
        }
        fwrite($fh, self::MAGIC);
        $i = 0;
        $piece = fread($in, self::CHUNK);
        do {
            $next = feof($in) ? '' : fread($in, self::CHUNK);
            $last = ($next === '' || $next === false);
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt((string) $piece, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::aad($i, $last));
            if ($ct === false) {
                fclose($in);
                fclose($fh);
                @unlink($out . '.part');
                throw new RuntimeException('The backup could not be encrypted.');
            }
            fwrite($fh, pack('N', strlen($ct)) . $iv . $tag . $ct);
            $piece = $next;
            $i++;
        } while (!$last);
        fclose($in);
        fclose($fh);
        if (!@rename($out . '.part', $out)) {
            @unlink($out . '.part');
            throw new RuntimeException('The encrypted backup could not be saved.');
        }
        @unlink($path);
        return $out;
    }

    /**
     * Writes the decrypted backup to $sink (php://output for a download).
     * Throws when the key is missing or the file was altered.
     *
     * @param resource $sink
     */
    public static function open(string $encPath, $sink): void
    {
        $key = self::key();
        if ($key === null) {
            throw new RuntimeException('This backup is encrypted and BACKUP_ENC_KEY is not set in .env.');
        }
        $in = fopen($encPath, 'rb');
        if ($in === false || fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('Not an encrypted ATL backup.');
        }
        $i = 0;
        $sawLast = false;
        while (!feof($in)) {
            $len = fread($in, 4);
            if ($len === '' || $len === false) {
                break;
            }
            if ($sawLast || strlen($len) !== 4) {
                throw new RuntimeException('The encrypted backup is damaged.');
            }
            $n = unpack('N', $len)[1];
            $iv = fread($in, 12);
            $tag = fread($in, 16);
            $ct = $n > 0 ? fread($in, $n) : '';
            $last = false;
            $plain = openssl_decrypt((string) $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string) $iv, (string) $tag, self::aad($i, false));
            if ($plain === false) {
                $plain = openssl_decrypt((string) $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string) $iv, (string) $tag, self::aad($i, true));
                $last = true;
            }
            if ($plain === false) {
                throw new RuntimeException('The encrypted backup is damaged, or was sealed with another key.');
            }
            fwrite($sink, $plain);
            $sawLast = $last;
            $i++;
        }
        fclose($in);
        if (!$sawLast) {
            throw new RuntimeException('The encrypted backup is cut short.');
        }
    }

    private static function aad(int $i, bool $last): string
    {
        return 'atl-backup-v1|' . $i . '|' . ($last ? '1' : '0');
    }
}
