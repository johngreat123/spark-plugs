<?php
/**
 * @var array{id:int,fullname:string,username:string,role:string} $user
 * The session's settings (username, CSRF token, permitted tabs, ...) are not
 * written here: the page loads them from /app-config.js (views/app-config.js.php).
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Quick Fix — Workflow Console</title>
<link rel="icon" type="image/webp" sizes="256x256" href="<?php echo htmlspecialchars($base . '/images/fav.webp', ENT_QUOTES, 'UTF-8'); ?>">
<?php $cssVer = @filemtime(__DIR__ . '/../css/index1.css') ?: time(); ?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/css/index1.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8'); ?>">
<?php $scaleVer = @filemtime(__DIR__ . '/../js/ui-scale.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/ui-scale.js?v=' . $scaleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php require __DIR__ . '/partials/network-status.php'; ?>
</head>
<body>

  <div id="app" class="visible">
    <div class="topbar">
      <div class="brand">
        <div class="mark">QF</div>
        <div>
          <div class="name">Quick Fix</div>
          <div class="tag">Workflow console</div>
        </div>
      </div>
      <div class="user-chip">
        <span class="dot"></span>
        <span id="user-display"><?php echo htmlspecialchars((string) ($user['fullname'] ?? $user['username'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
        <button type="button" class="icon-btn" id="refresh-btn" title="Hard refresh">
          <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <g transform="translate(-1,-1) scale(0.8)">
              <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/>
              <path d="M21 3v5h-5"/>
              <path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/>
              <path d="M8 16H3v5"/>
            </g>
            <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8Z" transform="translate(11,11) scale(0.5)" fill="currentColor" stroke="none"/>
          </svg>
        </button>
        <?php /* Notifications (user, 2026-12-03): the count of unread ones on the bell. */ ?>
        <button type="button" class="icon-btn notify-btn" id="notify-btn" title="Notifications" aria-label="Notifications" hidden>
          <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/>
            <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
          </svg>
          <span class="notify-count" id="notify-count" hidden>0</span>
        </button>
        <button type="button" class="icon-btn" id="history-btn" title="Your activity history">
          <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 12a9 9 0 1 0 3-6.7"/>
            <path d="M3 4v5h5"/>
            <path d="M12 7v5l3.5 2"/>
          </svg>
        </button>
        <?php /* Shown by workflow-console.js when this user has them (Permissions &
                 Roles: app_feature:security / app_feature:password). */ ?>
        <button type="button" class="icon-btn" id="security-btn" title="Account security — two-factor authentication and signed-in devices" hidden>
          <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>
            <path d="m9 12 2 2 4-4"/>
          </svg>
        </button>
        <button type="button" class="icon-btn" id="password-reset-btn" title="Reset your password" hidden>
          <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <rect x="5" y="11" width="14" height="9" rx="2"/>
            <path d="M8 11V8a4 4 0 0 1 8 0v3"/>
            <circle cx="12" cy="15.5" r="1.4" fill="currentColor" stroke="none"/>
          </svg>
        </button>
        <form id="logout-form" action="<?php echo htmlspecialchars($base . '/logout', ENT_QUOTES, 'UTF-8'); ?>" method="post">
          <button type="submit" class="logout" id="logout-btn">
            <span class="btn-spinner-sm" id="logout-spinner" hidden aria-hidden="true"></span>
            <span id="logout-label">Sign out</span>
          </button>
        </form>
      </div>
    </div>

    <main>

      <?php /* One screen at a time: Quick Start card -> section menu (Add /
               Edit / Duplicate / View) -> record-type menu -> the actual
               form. workflow-console.js toggles which of these four is
               visible; index1.css's .screen-pane[hidden] rule is what makes
               that toggle stick over each pane's own display style.

               Signing in lands straight on the record-type menu (Add's own
               Supplementary / Trim rows) rather than the Quick Start card —
               state.screen starts at 'l3' in workflow-console.js, and these
               `hidden` attributes are set to match so there's nothing to
               flip before the first paint. Home and the section picker are
               still one click away via each screen's own Back button. */ ?>
      <div id="home-area" class="screen-pane" hidden></div>

      <div class="tabs2 screen-pane" id="tabs2" hidden></div>

      <div id="node-area" class="screen-pane"></div>

      <div id="panel-area" class="screen-pane" hidden></div>
    </main>
  </div>

  <div class="toast" id="toast"><span class="dot"></span><span id="toast-msg"></span></div>

<?php /* This session's settings (username, base path, permitted tabs, CSRF
         token, ...): views/app-config.js.php, served at /app-config.js by
         AuthController::consoleConfigScript() and never kept by the browser. */ ?>
<script src="<?php echo htmlspecialchars($base . '/app-config.js', ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $envJsVer = @filemtime(__DIR__ . '/../js/env-check.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/env-check.js?v=' . $envJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php /* QR codes for 2FA setup, served from here like everything else the
         console loads — see lib/qrcode.js (MIT, Kazuhiko Arase). */ ?>
<script src="<?php echo htmlspecialchars($base . '/lib/qrcode.js', ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php /* The input rules, checked before each request (core/InputPolicy.php). */ $ipVer = @filemtime(__DIR__ . '/../js/input-policy.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/input-policy.js?v=' . $ipVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $wfConsoleVer = @filemtime(__DIR__ . '/../js/workflow-console.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/workflow-console.js?v=' . $wfConsoleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
</body>
</html>
