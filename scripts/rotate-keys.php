<?php

declare(strict_types=1);

/**
 * Key rotation (2026-12-07). Command line only. Run it after a key may have
 * leaked (a copy of .env seen by someone, an old deploy zip with the file in
 * it, a staff member with server access leaving), or once a year.
 *
 *   php scripts/rotate-keys.php                 what would change (nothing is written)
 *   php scripts/rotate-keys.php --apply         rotate APP_ENC_KEY (and BACKUP_ENC_KEY when set)
 *   php scripts/rotate-keys.php --apply --app-only
 *   php scripts/rotate-keys.php --apply --backup-only
 *
 * APP_ENC_KEY encrypts every 2FA secret (5_priv_users.totp_secret, "v1:"
 * AES-256-GCM). Each is decrypted with the old key and encrypted with the new
 * one in ONE transaction: if any of them cannot be read with the old key the
 * script stops and changes nothing. The sign-in form tokens are signed with
 * a key derived from it too; forms open at that moment just need a reload.
 *
 * BACKUP_ENC_KEY seals the backups (*.enc in BACKUP_DIR or storage/backups).
 * Each is opened with the old key and sealed again with the new one.
 *
 * Order, so a failure never leaves secrets the .env cannot open:
 *   1. every secret decrypted with the old key (stops on the first that fails);
 *   2. the new .env written beside the old one (.env.new) and read back;
 *   3. the database updated in one transaction and committed;
 *   4. .env.new renamed over .env; the old one kept as .env.bak-<time>
 *      (delete it once the site works: it holds the old keys);
 *   5. every session signed out (everyone signs in again);
 *   6. backups resealed.
 * If step 4 fails, the new keys are printed so they can be pasted by hand.
 *
 * The database password is not changed here (the host owns it): see the
 * last lines this prints.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/Env.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../access/models/BackupCrypt.php';

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$doApp = !in_array('--backup-only', $args, true);
$doBackup = !in_array('--app-only', $args, true);

$envPath = Env::path();
Env::load($envPath);
$say = static function (string $s): void { fwrite(STDOUT, $s . "\n"); };
$die = static function (string $s): never { fwrite(STDERR, "STOPPED: {$s}\nNothing was changed.\n"); exit(1); };

$say('.env: ' . $envPath . (Env::insideApp() ? '  (inside the site folder: move it, see DOCUMENTATION.md > Security)' : ''));
$say($apply ? 'Mode: APPLY' : 'Mode: dry run (add --apply to rotate)');
$say('');

$key32 = static function (string $name): ?string {
    $raw = trim((string) Env::get($name, ''));
    if ($raw === '') {
        return null;
    }
    $k = base64_decode($raw, true);
    return $k !== false && strlen($k) === 32 ? $k : null;
};
$enc = static function (string $plain, string $key): string {
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) {
        throw new RuntimeException('encrypt failed');
    }
    return 'v1:' . base64_encode($iv . $tag . $ct);
};
$dec = static function (string $stored, string $key): ?string {
    if (!str_starts_with($stored, 'v1:')) {
        return null;
    }
    $bin = base64_decode(substr($stored, 3), true);
    if ($bin === false || strlen($bin) < 29) {
        return null;
    }
    $p = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return $p === false ? null : $p;
};

// ---- 1. what there is, read with the old keys ----------------------------
$oldApp = $key32('APP_ENC_KEY');
$oldBackup = $key32('BACKUP_ENC_KEY');
if ($doApp && $oldApp === null) {
    $die('APP_ENC_KEY is missing or not 32 bytes of base64.');
}
$pdo = Database::connection()->pdo;
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$secrets = [];
if ($doApp) {
    $rows = $pdo->query("SELECT `id`, `username`, `totp_secret` FROM `5_priv_users` WHERE `totp_secret` IS NOT NULL AND `totp_secret` <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $plain = $dec((string) $r['totp_secret'], $oldApp);
        if ($plain === null) {
            $die("the 2FA secret of user #{$r['id']} ({$r['username']}) cannot be read with the current APP_ENC_KEY. "
                . 'Switch that user\'s 2FA off in Permissions & Roles first, or find the key it was made with.');
        }
        $secrets[(int) $r['id']] = $plain;
    }
    $say('APP_ENC_KEY: ' . count($secrets) . ' 2FA secret(s) read with the current key; all will be re-encrypted.');
}

$backups = [];
if ($doBackup) {
    $files = glob(rtrim(BackupCrypt::dir(), '/\\') . '/*.enc') ?: [];
    if ($oldBackup === null) {
        $say('BACKUP_ENC_KEY: not set' . ($files ? ' but ' . count($files) . ' sealed backup(s) exist: they need the key they were sealed with.' : '; backups are plain. Nothing to rotate (set one: DOCUMENTATION.md > Security).'));
        $doBackup = false;
    } else {
        foreach ($files as $f) {
            try {
                $sink = fopen('php://temp', 'w+b');
                BackupCrypt::open($f, $sink);
                fclose($sink);
                $backups[] = $f;
            } catch (Throwable $e) {
                $die('the backup ' . basename($f) . ' cannot be opened with the current BACKUP_ENC_KEY (' . $e->getMessage() . '). Move it aside first.');
            }
        }
        $say('BACKUP_ENC_KEY: ' . count($backups) . ' sealed backup(s) checked; all will be resealed.');
    }
}

if (!$apply) {
    $say('');
    $say('Dry run: nothing was written. Run again with --apply.');
    exit(0);
}
if (!$doApp && !$doBackup) {
    $die('nothing to rotate.');
}

// ---- 2. the new .env, beside the old --------------------------------------
$newApp = $doApp ? random_bytes(32) : null;
$newBackup = $doBackup ? random_bytes(32) : null;
$text = (string) file_get_contents($envPath);
$setKey = static function (string $text, string $name, string $value): string {
    $line = $name . '=' . $value;
    $re = '/^[ \t]*' . preg_quote($name, '/') . '[ \t]*=.*$/m';
    return preg_match($re, $text) ? (string) preg_replace($re, $line, $text, 1) : rtrim($text, "\r\n") . "\n" . $line . "\n";
};
if ($newApp !== null) {
    $text = $setKey($text, 'APP_ENC_KEY', base64_encode($newApp));
}
if ($newBackup !== null) {
    $text = $setKey($text, 'BACKUP_ENC_KEY', base64_encode($newBackup));
}
$newPath = $envPath . '.new';
if (@file_put_contents($newPath, $text, LOCK_EX) === false || (string) file_get_contents($newPath) !== $text) {
    @unlink($newPath);
    $die("{$newPath} could not be written next to the .env.");
}
@chmod($newPath, 0600);

// ---- 3. the database, one transaction --------------------------------------
if ($newApp !== null && $secrets !== []) {
    try {
        $pdo->beginTransaction();
        $up = $pdo->prepare('UPDATE `5_priv_users` SET `totp_secret` = :s WHERE `id` = :id');
        foreach ($secrets as $id => $plain) {
            $up->execute(['s' => $enc($plain, $newApp), 'id' => $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        @unlink($newPath);
        $die('the database update failed (' . $e->getMessage() . ') and was rolled back.');
    }
    $say('2FA secrets re-encrypted: ' . count($secrets) . '.');
}

// ---- 4. the .env swapped ---------------------------------------------------
$bak = $envPath . '.bak-' . date('Ymd-His');
$swapped = @copy($envPath, $bak) && @rename($newPath, $envPath);
@chmod($bak, 0600);
if (!$swapped) {
    $say('');
    $say('!!! The database now uses the NEW key but .env could not be replaced.');
    $say('!!! Put these lines in ' . $envPath . ' at once (they are also in ' . $newPath . '):');
    if ($newApp !== null) {
        $say('APP_ENC_KEY=' . base64_encode($newApp));
    }
    if ($newBackup !== null) {
        $say('BACKUP_ENC_KEY=' . base64_encode($newBackup));
    }
    exit(2);
}
$say('.env updated; the old one is ' . $bak . ' - delete it once the site works.');

// ---- 5. everyone signs in again --------------------------------------------
try {
    $n = $pdo->exec("UPDATE `5_priv_user_sessions` SET `revoked_at` = NOW(), `revoked_reason` = 'key_rotation' WHERE `revoked_at` IS NULL");
    $say('Sessions signed out: ' . (int) $n . '.');
} catch (Throwable $e) {
    $say('Sessions: could not be signed out (' . $e->getMessage() . ').');
}

// ---- 6. backups resealed ---------------------------------------------------
if ($newBackup !== null) {
    $done = 0;
    foreach ($backups as $f) {
        $plain = substr($f, 0, -4);
        $_ENV['BACKUP_ENC_KEY'] = base64_encode($oldBackup);
        $out = fopen($plain, 'wb');
        BackupCrypt::open($f, $out);
        fclose($out);
        $_ENV['BACKUP_ENC_KEY'] = base64_encode($newBackup);
        $tmp = BackupCrypt::seal($plain);   // writes <name>.enc again, removes the plain file
        if ($tmp === $f) {
            $done++;
        }
    }
    $say('Backups resealed: ' . $done . ' of ' . count($backups) . '.');
}

try {
    $pdo->prepare('INSERT INTO `5_priv_admin_activity_log` (`user_id`, `username`, `action`, `table_name`, `record_id`, `details`) VALUES (NULL, :u, :a, NULL, NULL, :d)')
        ->execute(['u' => 'cli', 'a' => 'keys_rotated', 'd' => json_encode(['app' => $newApp !== null, 'backup' => $newBackup !== null, 'totp' => count($secrets), 'backups' => count($backups)])]);
} catch (Throwable $e) {
    // The log is a courtesy here.
}

$say('');
$say('Done. Still to do by hand:');
$say('  * The database password: cPanel > MySQL Databases > Current Users > Change Password,');
$say('    then DB_PASS=<new> in ' . $envPath . ' straight away (the site is down until both match).');
$say('  * Delete ' . $bak . ' once the site works.');
