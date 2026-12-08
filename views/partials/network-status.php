<?php
/* The online / offline banner (css/network-status.css, js/network-status.js),
 * included in the <head> of every page — the console, both sign-in pages,
 * the second-factor page and the admin console. */
$netBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$netRoot = dirname(__DIR__, 2);
$netCssVer = @filemtime($netRoot . '/css/network-status.css') ?: time();
$netJsVer = @filemtime($netRoot . '/js/network-status.js') ?: time();
?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($netBase . '/css/network-status.css?v=' . $netCssVer, ENT_QUOTES, 'UTF-8'); ?>">
<script src="<?php echo htmlspecialchars($netBase . '/js/network-status.js?v=' . $netJsVer, ENT_QUOTES, 'UTF-8'); ?>" defer></script>
