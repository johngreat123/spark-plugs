<?php

declare(strict_types=1);

require_once __DIR__ . '/AppState.php';

/**
 * Which version of the console's own files the server is holding right now.
 *
 * A browser keeps running the workflow-console.js / index1.css it loaded at
 * sign-in until the page is reloaded, so files uploaded to the live server
 * reach nobody who already has the console open. The page is given this id
 * when it loads (/app-config.js), the event stream sends the current one
 * (EventStreamController), and when the two differ the console offers to
 * update with the current files.
 *
 * The id is taken from the files' contents, not their dates. The site goes
 * up as one zip extracted in cPanel, which can keep the dates the files had
 * on the PC or stamp every file with the time of extraction. Either way,
 * only a real change to one of these files gives a new id.
 */
final class AppBuild
{
    /**
     * The files a loaded console page is built from, relative to the web
     * root. PHP is left out: a new controller or model takes effect on the
     * next request without anyone reloading.
     */
    private const FILES = [
        'js/workflow-console.js',
        'css/index1.css',
        'js/ui-scale.js',
        'js/network-status.js',
        'css/network-status.css',
        'lib/qrcode.js',
        'views/dashboard.php',
        'views/app-config.js.php',
    ];

    /**
     * How long, in seconds, a new id must hold before it counts as finished.
     * Extracting the zip takes a moment, and a console reloaded in the middle
     * would mix old files with new. The clock is the server's own — when it
     * first saw this id — since the files' dates can't be trusted for it.
     */
    private const SETTLE_SECONDS = 15;

    /**
     * @return array{id:string, settled:bool}
     */
    public static function current(): array
    {
        clearstatcache();
        $root = dirname(__DIR__);

        // Dates and sizes are cheap to read; the contents are hashed only
        // when one of them has moved since the last look.
        $sig = [];
        foreach (self::FILES as $file) {
            $path = $root . '/' . $file;
            $sig[] = $file . ':' . (int) @filemtime($path) . ':' . (int) @filesize($path);
        }
        $sig = md5(implode('|', $sig));

        $state = json_decode((string) AppState::get(self::stateKey()), true);
        if (!is_array($state)) {
            $state = [];
        }

        if (($state['sig'] ?? '') === $sig && isset($state['id'], $state['since'])) {
            $id = (string) $state['id'];
            $since = (int) $state['since'];
        } else {
            $hashes = [];
            foreach (self::FILES as $file) {
                $hashes[] = $file . ':' . (string) @md5_file($root . '/' . $file);
            }
            $id = substr(md5(implode('|', $hashes)), 0, 12);
            // Re-extracted but nothing in it changed: still the same build,
            // already settled.
            $since = ($state['id'] ?? '') === $id ? (int) ($state['since'] ?? 0) : time();
            AppState::put(self::stateKey(), (string) json_encode(['sig' => $sig, 'id' => $id, 'since' => $since]));
        }

        return [
            'id'      => $id,
            'settled' => time() - $since >= self::SETTLE_SECONDS,
        ];
    }

    /**
     * Kept in the database (AppState) since 2026-12-07 - before, a file in
     * the server's temp folder, which every site on the host shares. Named
     * after the folder so two copies on one database never share it. Losing
     * it costs nothing but SETTLE_SECONDS of waiting.
     */
    private static function stateKey(): string
    {
        return 'app_build_' . substr(md5(dirname(__DIR__)), 0, 8);
    }
}
