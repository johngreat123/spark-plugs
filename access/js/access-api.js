/* Thin fetch wrapper for the admin console. Reads window.APP_BASE_PATH the
 * same way workflow-console.js's getBaseUrl() does — never guessed from the
 * URL — and auto-attaches the CSRF token from window.ACCESS_CSRF_TOKEN to
 * every POST, matching the app's existing CSRF-on-state-changing-requests
 * convention.
 */
(function () {
  'use strict';

  function getBaseUrl() {
    return typeof window.APP_BASE_PATH === 'string' ? window.APP_BASE_PATH : '';
  }

  // Input validation before sending (core/InputPolicy.php, js/input-policy.js):
  // a value its field does not allow is answered here as the server would
  // answer it ({ success: false, message }), shown, and logged on the server.
  function refused(url, body) {
    if (!window.InputPolicy) return null;
    var bad = window.InputPolicy.checkRequest(url, body);
    if (!bad) return null;
    window.InputPolicy.mark(bad.field, bad.reason);
    window.InputPolicy.report(bad);
    var label = window.InputPolicy.labelOf(bad.field);
    if (window.AccessToast) {
      window.AccessToast.error('Invalid input', window.InputPolicy.message + (label ? ' Field: ' + label + ' — ' + bad.reason + '.' : ''));
    }
    return Promise.resolve({ success: false, message: window.InputPolicy.message, invalid: { field: bad.field, reason: bad.reason } });
  }

  function withQuery(path, params) {
    var url = getBaseUrl() + path;
    if (params) {
      var q = new URLSearchParams(params).toString();
      if (q) url += (url.indexOf('?') === -1 ? '?' : '&') + q;
    }
    return url;
  }

  function get(path, params) {
    var url = withQuery(path, params);
    var no = refused(url, null);
    if (no) return no;
    var send = function () { return fetch(url, { credentials: 'same-origin' }).then(handle); };
    return send().then(function (data) { return stepUpThen(data, send); });
  }

  function post(path, body) {
    var payload = Object.assign({}, body || {}, { csrf_token: window.ACCESS_CSRF_TOKEN || '' });
    var no = refused(getBaseUrl() + path, JSON.stringify(payload));
    if (no) return no;
    var send = function () {
      return fetch(getBaseUrl() + path, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      }).then(handle);
    };
    return send().then(function (data) { return stepUpThen(data, send); });
  }

  function handle(res) {
    return res.json().then(function (data) {
      if (!res.ok && !data) {
        throw new Error('Request failed (' + res.status + ')');
      }
      return data;
    });
  }

  // ── Step-up (2026-12-07) ────────────────────────────────────────────────
  // A sensitive action (backups, exports, users, permissions, settings, the
  // Security page) answers 401 { stepup_required } when the password has not
  // been confirmed in the last 5 minutes (access/models/StepUp.php). The
  // password, or a 2FA code, is asked for here and the request sent again.
  var pending = null;

  function stepUpThen(data, again) {
    if (!data || !data.stepup_required) return data;
    return confirmIdentity(data).then(function (ok) {
      return ok ? again() : { success: false, cancelled: true, message: 'Not confirmed: nothing was changed.' };
    });
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /** Resolves true once confirmed, false if closed. One prompt at a time. */
  function confirmIdentity(info) {
    if (pending) return pending;
    info = info || {};
    pending = new Promise(function (resolve) {
      if (!window.AccessModal) { resolve(false); return; }
      var settled = false;
      function settle(v) { if (!settled) { settled = true; pending = null; resolve(v); } }
      var useCode = false;
      window.AccessModal.open({
        title: 'Confirm it is you',
        sub: 'This action needs your password again. It is remembered for 5 minutes.',
        sticky: true,
        bodyHtml:
          '<form class="acc-stepup" autocomplete="off" novalidate>' +
            '<label class="acc-nt-label" for="acc-su-pass" id="acc-su-label">Password</label>' +
            '<input type="password" class="access-input" id="acc-su-pass" autocomplete="current-password">' +
            (info.totp ? '<button type="button" class="access-btn ghost acc-su-switch" id="acc-su-switch">Use a 2FA code instead</button>' : '') +
            '<p class="acc-nt-err" id="acc-su-err" role="alert" hidden></p>' +
          '</form>',
        actionsHtml:
          '<button type="button" class="access-btn" data-act="cancel">Cancel</button>' +
          '<button type="button" class="access-btn primary" data-act="ok">Confirm</button>',
        onClose: function () { settle(false); },
        onMount: function (el, close) {
          var input = el.querySelector('#acc-su-pass'), err = el.querySelector('#acc-su-err');
          var okBtn = el.querySelector('[data-act="ok"]'), sw = el.querySelector('#acc-su-switch');
          if (sw) sw.addEventListener('click', function () {
            useCode = !useCode;
            input.value = '';
            input.type = useCode ? 'text' : 'password';
            input.inputMode = useCode ? 'numeric' : 'text';
            input.autocomplete = useCode ? 'one-time-code' : 'current-password';
            el.querySelector('#acc-su-label').textContent = useCode ? '2FA code' : 'Password';
            sw.textContent = useCode ? 'Use my password instead' : 'Use a 2FA code instead';
            input.focus();
          });
          function go() {
            var v = input.value;
            if (!v) { err.textContent = useCode ? 'Enter the code.' : 'Enter your password.'; err.hidden = false; return; }
            okBtn.disabled = true; okBtn.classList.add('is-loading'); err.hidden = true;
            var body = { csrf_token: window.ACCESS_CSRF_TOKEN || '' };
            if (useCode) body.code = v.replace(/\s+/g, ''); else body.password = v;
            fetch(getBaseUrl() + '/api/access/security/stepup', {
              method: 'POST', credentials: 'same-origin',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify(body)
            }).then(handle).then(function (d) {
              if (d && d.success) { settle(true); close(); return; }
              err.textContent = (d && d.message) || 'Not accepted.'; err.hidden = false;
              input.select();
            }).catch(function () {
              err.textContent = 'Could not reach the server.'; err.hidden = false;
            }).then(function () { okBtn.disabled = false; okBtn.classList.remove('is-loading'); });
          }
          okBtn.addEventListener('click', go);
          el.querySelector('form').addEventListener('submit', function (e) { e.preventDefault(); go(); });
          input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go(); } });
          el.querySelector('[data-act="cancel"]').addEventListener('click', function () { settle(false); close(); });
        }
      });
    });
    return pending;
  }

  /**
   * A file download in a new tab (exports, backups). The step-up state is
   * asked first, since a 401 in a new tab could not show the prompt.
   */
  function download(path, params) {
    var url = withQuery(path, params);
    // Opened now, inside the click, so the popup blocker allows it.
    var win = window.open('about:blank', '_blank');
    return fetch(getBaseUrl() + '/api/access/security/stepup-status', { credentials: 'same-origin' })
      .then(handle)
      .then(function (s) {
        if (!s || s.mode !== 'enforce' || s.fresh) return true;
        return confirmIdentity({ totp: !!s.totp });
      })
      .catch(function () { return true; })
      .then(function (ok) {
        if (!ok) { if (win) win.close(); return false; }
        if (win && !win.closed) win.location.href = url; else window.open(url, '_blank');
        return true;
      });
  }

  window.AccessAPI = { get: get, post: post, getBaseUrl: getBaseUrl, download: download, confirmIdentity: confirmIdentity, esc: esc };

  // Each box checked as soon as it is left (js/input-policy.js).
  if (window.InputPolicy) {
    window.InputPolicy.watchFields(function (label, reason) {
      if (window.AccessToast) window.AccessToast.error('Invalid input', window.InputPolicy.message + ' Field: ' + label + ' — ' + reason + '.');
    });
  }
})();
