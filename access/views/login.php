<?php
/**
 * @var string|null $error
 * @var string $csrfToken
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$cssVer = @filemtime(__DIR__ . '/../css/access.css') ?: time();
$glassVer = @filemtime(__DIR__ . '/../css/glass.css') ?: time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ATL Admin Console — Staff Sign In</title>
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
<body class="access-login-body">
  <div class="acc-mesh" aria-hidden="true"><i></i><i></i><i></i></div>

  <div class="access-login-shell">
    <div class="access-glass-card">
      <div class="access-brand-mark" aria-hidden="true">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4.5 6v6c0 4.4 3.2 8.2 7.5 9 4.3-.8 7.5-4.6 7.5-9V6Z"/><path d="m9 12 2 2 4-4"/></svg>
      </div>

      <div class="access-kicker">Staff access only</div>
      <h1 class="access-login-title">ATL Admin Console</h1>
      <p class="access-login-sub">Sign in with your staff account to monitor activity, manage permissions and run backups.</p>

      <?php if ($error !== null): ?>
        <div class="access-login-alert" role="alert">
          <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
      <?php endif; ?>

      <form id="access-login-form" action="<?php echo htmlspecialchars($base . '/access/login', ENT_QUOTES, 'UTF-8'); ?>" method="post" autocomplete="off" class="access-login-form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <?php require_once __DIR__ . '/../../core/ThreatGuard.php'; echo ThreatGuard::formFields('access'); ?>

        <div>
          <label for="access-username" class="access-field-label">Username</label>
          <input type="text" id="access-username" name="username" required autofocus
                 class="access-field-input" placeholder="Staff username" autocomplete="username">
        </div>

        <div>
          <label for="access-password" class="access-field-label">Password</label>
          <div class="access-field-input-wrap">
            <input type="password" id="access-password" name="password" required
                   class="access-field-input" placeholder="Password" autocomplete="current-password">
            <button type="button" class="access-eye-btn" id="access-password-eye-btn" title="Show password" aria-label="Show password">
              <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
        </div>

        <button type="submit" id="access-signin-btn" class="access-btn-signin">Enter console</button>
      </form>

      <p class="access-login-foot">Separate, permission-gated console. All sign-in attempts are recorded.</p>
    </div>
  </div>

<?php $envJsVer = @filemtime(__DIR__ . '/../../js/env-check.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/env-check.js?v=' . $envJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $loginJsVer = @filemtime(__DIR__ . '/../js/access-login.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/access/js/access-login.js?v=' . $loginJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>

</body>
</html>
