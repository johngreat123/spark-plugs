/* Admin console sign-in page (access/views/login.php). */
(function () {
  var form = document.getElementById('access-login-form');
  var btn = document.getElementById('access-signin-btn');
  if (!form || !btn) return;

  // Hold the real POST behind a brief spin so signing in reads as something
  // happening, then submit for real — form.submit() bypasses the 'submit'
  // event, so this only ever fires once per click. Matches the main
  // workspace's own sign-in button (login.js).
  form.addEventListener('submit', function (e) {
    if (btn.disabled) return;
    e.preventDefault();
    btn.disabled = true;
    btn.classList.add('is-loading');
    // The bot check's boxes (and its proof-of-work when asked), js/env-check.js.
    var checked = window.AtlEnv ? window.AtlEnv.prepare(form) : null;
    var spun = new Promise(function (resolve) { setTimeout(resolve, 3000); });
    Promise.all([spun, checked]).then(function () { form.submit(); });
  });
})();

// Show/hide the typed password — same behaviour as the main workspace's own
// sign-in page (login.js).
(function () {
  var input = document.getElementById('access-password');
  var btn = document.getElementById('access-password-eye-btn');
  if (!input || !btn) return;
  var EYE = btn.innerHTML;
  var EYE_OFF = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M9.9 4.2A10 10 0 0 1 12 4c6.4 0 10 8 10 8a17 17 0 0 1-2.6 3.6M6.6 6.6C3.9 8.3 2 12 2 12s3.6 8 10 8a9.7 9.7 0 0 0 5.4-1.6"/><path d="M14.1 14.1a3 3 0 0 1-4.2-4.2M3 3l18 18"/></svg>';
  btn.addEventListener('click', function () {
    var showing = input.type === 'text';
    input.type = showing ? 'password' : 'text';
    btn.innerHTML = showing ? EYE : EYE_OFF;
    btn.title = showing ? 'Show password' : 'Hide password';
    btn.setAttribute('aria-label', btn.title);
  });
})();
