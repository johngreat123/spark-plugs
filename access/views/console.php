<?php
/**
 * @var array{id:int,fullname:string,username:string,role:string} $user
 * @var string $csrfToken
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$cssVer = @filemtime(__DIR__ . '/../css/access.css') ?: time();
$glassVer = @filemtime(__DIR__ . '/../css/glass.css') ?: time();
$fullName = trim((string) ($user['fullname'] ?? $user['username'] ?? ''));
$role = (string) ($user['role'] ?? '');
$initials = '';
foreach (preg_split('/\s+/', $fullName) ?: [] as $part) {
    if ($part !== '' && strlen($initials) < 2) { $initials .= mb_strtoupper(mb_substr($part, 0, 1)); }
}
if ($initials === '') { $initials = 'A'; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ATL Admin Console</title>
<link rel="icon" type="image/webp" sizes="256x256" href="<?php echo htmlspecialchars($base . '/images/fav.webp', ENT_QUOTES, 'UTF-8'); ?>">
<?php $bootVer = @filemtime(__DIR__ . '/../js/access-boot.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/access/js/access-boot.js?v=' . $bootVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $tokVer = @filemtime(__DIR__ . '/../css/tokens.css') ?: time(); ?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/access/css/tokens.css?v=' . $tokVer, ENT_QUOTES, 'UTF-8'); ?>">
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/access/css/access.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8'); ?>">
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/access/css/glass.css?v=' . $glassVer, ENT_QUOTES, 'UTF-8'); ?>">
<?php $scaleVer = @filemtime(__DIR__ . '/../../js/ui-scale.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/ui-scale.js?v=' . $scaleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php require __DIR__ . '/../../views/partials/network-status.php'; ?>
</head>
<body class="access-body">
  <div class="acc-mesh" aria-hidden="true"><i></i><i></i><i></i></div>

  <div id="access-page-loader" class="access-page-loader">
    <div class="access-page-loader-inner">
      <div class="access-loader-spinner"></div>
      <div class="access-page-loader-text">Loading console&hellip;</div>
    </div>
  </div>

  <div id="access-app">
    <header class="access-topbar">
      <div class="acc-top-left">
        <button type="button" class="acc-iconbtn acc-nav-toggle-mobile" id="access-nav-open" data-tip="Open navigation" aria-label="Open navigation" aria-controls="access-tabbar">
          <span class="acc-ic-slot" data-ic="menu"></span>
        </button>
        <div class="acc-brand">
          <div class="acc-brand-mark"><span class="acc-ic-slot" data-ic="shield"></span></div>
          <div class="acc-brand-text">
            <div class="acc-brand-name">ATL Admin Console</div>
            <div class="acc-brand-tag">Monitoring &amp; Controls</div>
          </div>
        </div>
        <nav class="acc-crumb" aria-label="Breadcrumb" id="access-breadcrumb">
          <span>Console</span>
        </nav>
      </div>
      <div class="acc-top-right">
        <button type="button" class="acc-iconbtn acc-search-trigger" id="access-cmdk-btn" data-tip="Search tabs and actions (Ctrl+K)" aria-label="Search tabs and actions">
          <span class="acc-ic-slot" data-ic="search"></span>
          <span class="acc-search-text">Search tabs…</span>
          <span class="acc-kbd">Ctrl K</span>
        </button>
        <button type="button" class="acc-iconbtn" id="access-refresh-btn" data-tip="Refresh console data" aria-label="Refresh console data">
          <span class="acc-ic-slot" data-ic="refresh"></span>
        </button>
        <button type="button" class="acc-iconbtn" id="access-theme-btn" data-tip="Theme" aria-label="Theme" aria-haspopup="menu" aria-expanded="false">
          <span class="acc-ic-slot" data-ic="monitor"></span>
        </button>
        <span class="acc-env <?php echo $role === 'developer' ? 'is-developer' : ($role === 'admin' ? 'is-admin' : 'is-other'); ?>" id="access-role-badge"><?php echo htmlspecialchars($role, ENT_QUOTES, 'UTF-8'); ?></span>
        <button type="button" class="acc-iconbtn acc-userbtn" id="access-user-btn" aria-haspopup="menu" aria-expanded="false" aria-label="Account menu">
          <span class="acc-avatar" aria-hidden="true"><?php echo htmlspecialchars($initials, ENT_QUOTES, 'UTF-8'); ?></span>
          <span class="acc-user-name" id="access-user-display"><?php echo htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8'); ?></span>
          <span class="acc-ic-slot" data-ic="chevron-down"></span>
        </button>
        <form action="<?php echo htmlspecialchars($base . '/access/logout', ENT_QUOTES, 'UTF-8'); ?>" method="post" id="access-logout-form" hidden></form>
      </div>
    </header>

    <div class="access-shell">
      <div class="acc-nav-scrim" id="access-nav-scrim"></div>
      <aside class="access-tabbar" id="access-tabbar" aria-label="Console navigation"></aside>
      <main class="access-content" id="access-content"></main>
    </div>
  </div>

<?php /* This session's settings: access/views/config.js.php, served at
         /access/config.js by AccessController::consoleConfigScript(). */ ?>
<script src="<?php echo htmlspecialchars($base . '/access/config.js', ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php /* The input rules, checked before each request (core/InputPolicy.php). */ $ipVer = @filemtime(__DIR__ . '/../../js/input-policy.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/input-policy.js?v=' . $ipVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $envJsVer = @filemtime(__DIR__ . '/../../js/env-check.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/env-check.js?v=' . $envJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php
  $jsFiles = ['access-icons.js', 'access-nav.js', 'access-ui.js', 'access-toast.js', 'access-modal.js', 'access-api.js', 'access-tables.js', 'access-permissions.js', 'access-user-upload.js', 'access-pdf.js', 'access-user-sheet.js', 'access-backup.js', 'access-activity.js', 'access-notifications.js', 'access-security.js', 'access-interfaces.js', 'access-dashboard.js', 'access-account.js', 'access-console.js'];
  foreach ($jsFiles as $jsFile):
      $ver = @filemtime(__DIR__ . '/../js/' . $jsFile) ?: time();
      if (is_file(__DIR__ . '/../js/' . $jsFile)):
?>
<script src="<?php echo htmlspecialchars($base . '/access/js/' . $jsFile . '?v=' . $ver, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php endif; endforeach; ?>
</body>
</html>
