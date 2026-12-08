<?php
/**
 * @var string|null $error
 * @var string $csrfToken
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$cssVer = @filemtime(__DIR__ . '/../css/login.css') ?: time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ATL Console — Sign In</title>
<link rel="icon" type="image/webp" sizes="256x256" href="<?php echo htmlspecialchars($base . '/images/fav.webp', ENT_QUOTES, 'UTF-8'); ?>">
<?php /* Everything this page needs is served from here. It used to pull its
         whole layout from cdn.tailwindcss.com, which meant the page could not
         render at all without a network - see login.css. */ ?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/css/login.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8'); ?>">
<?php $scaleVer = @filemtime(__DIR__ . '/../js/ui-scale.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/ui-scale.js?v=' . $scaleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php require __DIR__ . '/partials/network-status.php'; ?>
</head>
<body>

  <div class="login-shell">
    <div class="glass-card">

      <div class="brand-mark"><span>ATL</span></div>

      <h1 class="login-title">Sign in to ATL Console</h1>
      <p class="login-sub">Enter your credentials to access your workspace.</p>

      <div id="net-banner" class="net-banner" hidden role="status" aria-live="polite">
        <span class="net-dot" aria-hidden="true"></span>
        <span id="net-banner-text"></span>
      </div>

      <?php if ($error !== null): ?>
        <div class="login-alert" role="alert">
          <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
      <?php endif; ?>

      <form id="login-form" action="<?php echo htmlspecialchars($base . '/login', ENT_QUOTES, 'UTF-8'); ?>" method="post" autocomplete="off" class="login-form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <?php require_once __DIR__ . '/../core/ThreatGuard.php'; echo ThreatGuard::formFields('main'); ?>

        <div>
          <label for="username" class="field-label">Username</label>
          <input type="text" id="username" name="username" required autofocus
                 class="field-input" placeholder="e.g. admin">
        </div>

        <div>
          <label for="password" class="field-label">Password</label>
          <div class="field-input-wrap">
            <input type="password" id="password" name="password" required
                   class="field-input" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;">
            <button type="button" class="eye-btn" id="password-eye-btn" title="Show password" aria-label="Show password">
              <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
        </div>

        <button type="submit" id="signin-btn" class="btn-signin">
          <span id="signin-spinner" class="btn-spinner" hidden aria-hidden="true"></span>
          <span id="signin-label">Sign in</span>
        </button>
      </form>

      <p class="login-foot">Protected workspace — authorised users only.</p>
    </div>
  </div>

<?php $envJsVer = @filemtime(__DIR__ . '/../js/env-check.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/env-check.js?v=' . $envJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php $loginJsVer = @filemtime(__DIR__ . '/../js/login.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/login.js?v=' . $loginJsVer, ENT_QUOTES, 'UTF-8'); ?>"></script>

</body>
</html>
