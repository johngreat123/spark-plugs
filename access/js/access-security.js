/* Security page of the admin console (2026-12-07). Shown to whoever has
 * "Security page" in Permissions & Roles (app_feature:security_monitor); the
 * server checks the same (access/controllers/AccessSecurityController.php).
 *
 * Layout (redesigned 2026-12-07, user: "its not nice at all"):
 *  - a health band: a score from the server checks, and today's counters;
 *  - five tabs instead of one long page:
 *      Overview        the server checks grouped (fix now / worth checking /
 *                      in place), each with a button to where it is fixed,
 *                      and the latest events;
 *      Activity log    the security log, live over the console's event
 *                      stream, with filters, CSV export and Print / PDF;
 *      Guards          the guards and their modes (off / monitor / enforce),
 *                      staff 2FA, the limits, one save bar;
 *      Addresses       the addresses seen most, the usernames tried most,
 *                      IP bans and trusted addresses;
 *      File check      the file check (deploy-manifest.json), the schema
 *                      check, the suggested password rules for staff.
 *
 * Every change asks for the password again when step-up is enforcing
 * (AccessAPI handles the prompt).
 */
(function () {
  'use strict';

  var root = null;
  var data = null;               // last overview
  var events = [];               // what the log shows
  var filters = { type: '', severity: '', outcome: '', ip: '', user: '', from: '', to: '' };
  var topSpan = '24h';
  var liveTimer = null;
  var pendingSettings = {};      // guard / setting changes not saved yet
  var TAB_KEY = 'acc-sec-tab';
  var TABS = [
    ['overview', 'Overview', 'dashboard'],
    ['log', 'Activity log', 'activity'],
    ['guards', 'Guards', 'shield'],
    ['addresses', 'Addresses', 'globe'],
    ['files', 'File check & tools', 'server']
  ];

  var SEV = { low: 'is-info', medium: 'is-warning', high: 'is-danger', critical: 'is-danger' };
  var OUT = { logged: ['Logged', ''], would_block: ['Would block', 'is-warning'], blocked: ['Blocked', 'is-danger'], challenged: ['Challenged', 'is-info'] };
  var POSTURE = { ok: ['OK', 'is-success', 'check-circle'], warn: ['Check', 'is-warning', 'alert'], bad: ['Fix', 'is-danger', 'x-circle'] };
  var MODE = { off: ['Off', 'is-danger'], monitor: ['Monitoring', 'is-warning'], enforce: ['Enforcing', 'is-success'] };
  var GUARD_ICON = { login_throttle: 'lock', session_guard: 'clock', step_up: 'key', threat_guard: 'shield-alert', csp: 'globe', temp_password: 'badge' };
  // Where a server check is changed: a tab on this page.
  var POSTURE_GO = { staff_2fa: 'guards', guards: 'guards', integrity: 'files' };
  var SETTING_LABELS = {
    idle_minutes: ['Idle timeout (staff)', 'minutes without activity before an admin or developer session ends', 'min'],
    absolute_hours: ['Session length', 'hours after sign-in when every session ends', 'h'],
    bind_user_agent: ['Bind to browser', '1 = a session used from another browser is ended', '0/1'],
    bind_ip_prefix: ['Bind to network', '1 = a session used from another network (/24) is ended', '0/1'],
    ban_hours: ['Ban length', 'hours for a first automatic ban (doubles for repeat offenders)', 'h'],
    rate_per_minute: ['Requests per minute', 'per address, every page and API call', '/min'],
    login_per_minute: ['Sign-in posts per minute', 'per address, both sign-in doors', '/min'],
    notfound_per_5min: ['Not-found pages per 5 min', 'per address, before it counts as a scan', '/5 min'],
    rejected_per_10min: ['Rejected inputs per 10 min', 'per address, before it counts as probing', '/10 min'],
    event_retention_days: ['Keep the security log', 'days (bans and file-check rows are kept)', 'days'],
    temp_password_hours: ['Temporary password life', 'hours a new or reset password works before a reset is needed', 'h']
  };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function I(n, s) { return window.AccessIcons ? window.AccessIcons.svg(n, s || 18) : ''; }
  function toast(kind, title, msg) { if (window.AccessToast && window.AccessToast[kind]) window.AccessToast[kind](title, msg || ''); }
  function when(s) {
    var d = new Date(String(s || '').replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(s || '');
    return d.toLocaleString(undefined, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }
  function ago(s) {
    var d = new Date(String(s || '').replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    var sec = Math.max(0, Math.round((Date.now() - d.getTime()) / 1000));
    if (sec < 60) return 'just now';
    if (sec < 3600) return Math.floor(sec / 60) + ' min ago';
    if (sec < 86400) return Math.floor(sec / 3600) + ' h ago';
    return Math.floor(sec / 86400) + ' d ago';
  }
  function num(n) { return Number(n || 0).toLocaleString(); }
  function q(s) { return root ? root.querySelector(s) : null; }
  function busy(btn, on) { if (window.AccessUI) window.AccessUI.setBtnLoading(btn, on); else if (btn) btn.disabled = on; }
  function said(d, okTitle) {
    if (d && d.cancelled) return false;
    if (d && d.success) { toast('success', okTitle, d.message || ''); return true; }
    toast('error', 'Not done', (d && d.message) || 'The server refused it.');
    return false;
  }
  function card(title, sub, body, extra) {
    return '<section class="access-card acc-sec-card' + (extra ? ' ' + extra : '') + '">' +
      '<header class="acc-sec-card-head"><div><h2 class="access-card-title">' + title + '</h2>' +
      (sub ? '<p class="access-card-sub">' + sub + '</p>' : '') + '</div></header>' + body + '</section>';
  }

  // ── Layout ─────────────────────────────────────────────────────────────
  function render(container) {
    root = container;
    pendingSettings = {};
    var tab = 'overview';
    try { tab = sessionStorage.getItem(TAB_KEY) || 'overview'; } catch (e) { /* private mode */ }
    if (!TABS.some(function (t) { return t[0] === tab; })) tab = 'overview';

    container.innerHTML =
      '<div class="acc-sec">' +
        '<div class="acc-page-head acc-sec-head">' +
          '<div class="acc-page-title"><div class="acc-page-icon">' + I('shield-alert', 22) + '</div>' +
            '<div><h1>Security <span class="acc-sec-live" id="acc-sec-live" title="New events appear here as they happen"><span class="acc-sec-dot"></span>Live</span></h1>' +
            '<p>Attacks and blocked requests as they happen, the guards, bans and the file check.</p></div></div>' +
          '<div class="acc-sec-actions">' +
            '<button type="button" class="access-btn" id="acc-sec-refresh">' + I('refresh', 16) + ' Refresh</button>' +
            '<button type="button" class="access-btn" id="acc-sec-print">' + I('file-sheet', 16) + ' Print / PDF</button>' +
          '</div>' +
        '</div>' +

        // Health band: score + counters.
        '<div class="acc-sec-hero">' +
          '<div class="acc-sec-health" id="acc-sec-health"><div class="acc-sec-ring"><div class="acc-sec-ring-in"><b>…</b></div></div>' +
            '<div class="acc-sec-health-text"><span class="acc-sec-eyebrow">Security health</span><b>Loading…</b></div></div>' +
          '<div class="acc-sec-kpis" id="acc-sec-stats"></div>' +
        '</div>' +

        // Tabs.
        '<div class="acc-sec-tabs" role="tablist" aria-label="Security sections">' +
          TABS.map(function (t) {
            return '<button type="button" role="tab" id="acc-sec-tab-' + t[0] + '" data-tab="' + t[0] + '" aria-controls="acc-sec-panel-' + t[0] + '" aria-selected="' + (t[0] === tab) + '" tabindex="' + (t[0] === tab ? '0' : '-1') + '">' +
              I(t[2], 16) + '<span>' + esc(t[1]) + '</span><em class="acc-sec-badge" id="acc-sec-badge-' + t[0] + '" hidden></em></button>';
          }).join('') +
        '</div>' +

        // ---- Overview
        panel('overview', tab,
          '<div class="acc-sec-cols">' +
            card('Server checks', 'How this server is set up. Nothing here shows a secret.', '<div id="acc-sec-posture"></div>') +
            card('Latest events', 'The newest entries of the security log.',
              '<ul class="acc-sec-feed" id="acc-sec-feed"><li class="acc-sec-empty">Loading…</li></ul>' +
              '<button type="button" class="access-btn acc-sec-more-btn" data-go="log">' + I('activity', 16) + ' Open the full log</button>') +
          '</div>') +

        // ---- Activity log
        panel('log', tab,
          card('Security log', 'Newest first. Repeats from the same address within a minute are counted on one row (Hits).',
            '<div class="acc-sec-filters">' +
              '<label class="acc-sec-f"><span>Event</span><select class="access-input" id="acc-sec-f-type" name="type"><option value="">Every event</option></select></label>' +
              '<label class="acc-sec-f"><span>Severity</span><select class="access-input" id="acc-sec-f-sev" name="severity"><option value="">Any</option><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="critical">Critical</option></select></label>' +
              '<label class="acc-sec-f"><span>Outcome</span><select class="access-input" id="acc-sec-f-out" name="outcome"><option value="">Any</option><option value="blocked">Blocked</option><option value="would_block">Would block</option><option value="challenged">Challenged</option><option value="logged">Logged</option></select></label>' +
              '<label class="acc-sec-f"><span>Address</span><input type="text" class="access-input" id="acc-sec-f-ip" name="ip" placeholder="IP starts with" autocomplete="off" maxlength="45"></label>' +
              '<label class="acc-sec-f"><span>Username</span><input type="text" class="access-input" id="acc-sec-f-user" name="user" placeholder="Any" autocomplete="off" maxlength="60"></label>' +
              '<label class="acc-sec-f"><span>From</span><input type="date" class="access-input" id="acc-sec-f-from" name="from"></label>' +
              '<label class="acc-sec-f"><span>To</span><input type="date" class="access-input" id="acc-sec-f-to" name="to"></label>' +
              '<div class="acc-sec-f acc-sec-f-btns">' +
                '<button type="button" class="access-btn" id="acc-sec-f-clear">' + I('x', 16) + ' Clear</button>' +
                '<button type="button" class="access-btn" id="acc-sec-export">' + I('download', 16) + ' CSV</button>' +
              '</div>' +
            '</div>' +
            '<div class="access-table-wrap acc-sec-log" id="acc-sec-log"><div class="acc-sec-empty">Loading…</div></div>', 'acc-sec-flush')) +

        // ---- Guards
        panel('guards', tab,
          '<div class="acc-sec-intro">' + I('info', 18) + '<p><b>Monitor</b> only logs what would have been stopped; <b>Enforce</b> stops it. ' +
            'Start a guard in monitor, watch the log for a week, then enforce.</p></div>' +
          '<div id="acc-sec-guards"></div>') +

        // ---- Addresses
        panel('addresses', tab,
          '<div class="acc-sec-cols">' +
            card('Addresses seen most', 'Click an address to see its events in the log.',
              '<div class="acc-seg acc-sec-span" id="acc-sec-span" role="group" aria-label="Period">' +
                '<button type="button" data-v="24h" aria-pressed="true">24 hours</button><button type="button" data-v="7d" aria-pressed="false">7 days</button></div>' +
              '<div class="access-table-wrap" id="acc-sec-topip"></div>') +
            card('Usernames tried most', 'Failed sign-ins per username, from any address.', '<div class="access-table-wrap" id="acc-sec-topuser"></div>') +
          '</div>' +
          '<div class="acc-sec-cols">' +
            card('Banned addresses', 'A banned address gets 403 on every page while bot and scanner blocking enforces. ' +
              'Your address: <code class="acc-sec-myip" id="acc-sec-myip">…</code>',
              '<form class="acc-sec-inline" id="acc-sec-ban-form" autocomplete="off">' +
                '<label class="acc-sec-f acc-sec-grow"><span>IP address</span><input type="text" class="access-input" name="ip" placeholder="203.0.113.7" maxlength="45" required></label>' +
                '<label class="acc-sec-f acc-sec-hours"><span>Hours</span><input type="number" class="access-input" name="hours" value="24" min="0" max="8760" title="0 = until lifted"></label>' +
                '<label class="acc-sec-f acc-sec-grow"><span>Reason</span><input type="text" class="access-input" name="reason" placeholder="Optional" maxlength="200"></label>' +
                '<button type="submit" class="access-btn danger">' + I('ban', 16) + ' Ban</button>' +
              '</form>' +
              '<div class="access-table-wrap" id="acc-sec-bans"></div>' +
              '<details class="acc-sec-past"><summary>' + I('chevron-right', 14) + ' Lifted and expired bans</summary><div class="access-table-wrap" id="acc-sec-pastbans"></div></details>') +
            card('Trusted addresses', 'Never scored, rate-limited or banned: the office, the server itself, a monitoring service. An address or a CIDR range.',
              '<form class="acc-sec-inline" id="acc-sec-trust-form" autocomplete="off">' +
                '<label class="acc-sec-f acc-sec-grow"><span>Address or range</span><input type="text" class="access-input" name="ip" placeholder="203.0.113.0/24" maxlength="50" required></label>' +
                '<label class="acc-sec-f acc-sec-grow"><span>Note</span><input type="text" class="access-input" name="note" placeholder="Office, uptime check…" maxlength="120"></label>' +
                '<button type="submit" class="access-btn">' + I('plus', 16) + ' Trust</button>' +
              '</form>' +
              '<div class="access-table-wrap" id="acc-sec-trusted"></div>') +
          '</div>') +

        // ---- File check & tools
        panel('files', tab,
          '<div class="acc-sec-cols">' +
            card('File check', 'Every .php, .js and .htaccess file compared with deploy-manifest.json, and any PHP file where none belongs (uploads, storage, assets).',
              '<div id="acc-sec-integrity"></div>' +
              '<div class="acc-sec-btnrow">' +
                '<button type="button" class="access-btn primary" id="acc-sec-int-run">' + I('search', 16) + ' Check now</button>' +
                '<button type="button" class="access-btn" id="acc-sec-int-base">' + I('check', 16) + ' Accept current files</button>' +
              '</div>') +
            card('Tools', '',
              '<div class="acc-sec-tool"><span class="acc-sec-tool-ic">' + I('database', 20) + '</span><div><b>Schema check</b><p>Columns the code expects but the database lacks, and other drift. Also runs hourly.</p></div>' +
                '<button type="button" class="access-btn" id="acc-sec-schema">' + I('play', 16) + ' Run</button></div>' +
              '<div id="acc-sec-schema-out"></div>' +
              '<div class="acc-sec-tool"><span class="acc-sec-tool-ic">' + I('key', 20) + '</span><div><b>Password rules for staff</b><p>Admin and developer accounts: 12 characters at least, not a common password, not the username. Each meets them at their next password change.</p></div>' +
                '<button type="button" class="access-btn" id="acc-sec-policy">' + I('check', 16) + ' Apply</button></div>') +
          '</div>') +
      '</div>';

    wire();
    loadOverview();
    loadEvents();
    loadBans();
  }

  function panel(key, active, body) {
    return '<div class="acc-sec-panel" role="tabpanel" id="acc-sec-panel-' + key + '" aria-labelledby="acc-sec-tab-' + key + '"' + (key === active ? '' : ' hidden') + '>' + body + '</div>';
  }

  function showTab(key, focus) {
    if (!root) return;
    Array.prototype.forEach.call(root.querySelectorAll('.acc-sec-tabs [role="tab"]'), function (b) {
      var on = b.getAttribute('data-tab') === key;
      b.setAttribute('aria-selected', String(on));
      b.tabIndex = on ? 0 : -1;
      if (on && focus) b.focus();
    });
    Array.prototype.forEach.call(root.querySelectorAll('.acc-sec-panel'), function (p) {
      p.hidden = p.id !== 'acc-sec-panel-' + key;
    });
    try { sessionStorage.setItem(TAB_KEY, key); } catch (e) { /* private mode */ }
  }

  function badge(key, text, tone) {
    var b = q('#acc-sec-badge-' + key); if (!b) return;
    b.hidden = text === '' || text == null;
    b.textContent = text == null ? '' : String(text);
    b.className = 'acc-sec-badge' + (tone ? ' ' + tone : '');
  }

  function wire() {
    q('#acc-sec-refresh').addEventListener('click', function () { loadOverview(); loadEvents(); loadBans(); });
    q('#acc-sec-print').addEventListener('click', printReport);
    q('#acc-sec-export').addEventListener('click', function () {
      window.AccessAPI.download('/api/access/security/events-export', activeFilters());
    });

    // Tabs: click, and the arrow keys between them.
    var tablist = q('.acc-sec-tabs');
    tablist.addEventListener('click', function (e) {
      var b = e.target.closest('[role="tab"]'); if (b) showTab(b.getAttribute('data-tab'));
    });
    tablist.addEventListener('keydown', function (e) {
      if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) === -1) return;
      var keys = TABS.map(function (t) { return t[0]; });
      var cur = keys.indexOf((tablist.querySelector('[aria-selected="true"]') || {}).getAttribute ? tablist.querySelector('[aria-selected="true"]').getAttribute('data-tab') : 'overview');
      var next = e.key === 'Home' ? 0 : e.key === 'End' ? keys.length - 1 : (cur + (e.key === 'ArrowRight' ? 1 : -1) + keys.length) % keys.length;
      e.preventDefault();
      showTab(keys[next], true);
    });

    var map = { type: '#acc-sec-f-type', severity: '#acc-sec-f-sev', outcome: '#acc-sec-f-out', ip: '#acc-sec-f-ip', user: '#acc-sec-f-user', from: '#acc-sec-f-from', to: '#acc-sec-f-to' };
    var t = null;
    Object.keys(map).forEach(function (k) {
      var el = q(map[k]);
      el.addEventListener(el.tagName === 'INPUT' && el.type === 'text' ? 'input' : 'change', function () {
        filters[k] = el.value.trim();
        clearTimeout(t); t = setTimeout(loadEvents, 250);
      });
    });
    q('#acc-sec-f-clear').addEventListener('click', function () {
      Object.keys(map).forEach(function (k) { filters[k] = ''; q(map[k]).value = ''; });
      loadEvents();
    });

    q('#acc-sec-span').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      topSpan = b.getAttribute('data-v');
      Array.prototype.forEach.call(q('#acc-sec-span').querySelectorAll('button'), function (x) { x.setAttribute('aria-pressed', String(x === b)); });
      drawTop();
    });

    q('#acc-sec-ban-form').addEventListener('submit', function (e) {
      e.preventDefault();
      var f = e.target, btn = f.querySelector('button');
      var ip = f.ip.value.trim();
      if (!ip) return;
      window.AccessModal.confirm({ title: 'Ban ' + esc(ip) + '?', message: 'Every request from this address gets 403 while bot and scanner blocking enforces' + (Number(f.hours.value) ? ', for ' + Number(f.hours.value) + ' hours.' : ', until lifted.'), confirmLabel: 'Ban', danger: true }).then(function (ok) {
        if (!ok) return;
        busy(btn, true);
        window.AccessAPI.post('/api/access/security/ban', { ip: ip, hours: Number(f.hours.value || 0), reason: f.reason.value.trim() }).then(function (d) {
          if (said(d, 'Banned')) { f.ip.value = ''; f.reason.value = ''; loadBans(); loadOverview(); }
        }).catch(function () { toast('error', 'Not done', 'Could not reach the server.'); }).then(function () { busy(btn, false); });
      });
    });
    q('#acc-sec-trust-form').addEventListener('submit', function (e) {
      e.preventDefault();
      var f = e.target, btn = f.querySelector('button');
      var ip = f.ip.value.trim();
      if (!ip) return;
      busy(btn, true);
      window.AccessAPI.post('/api/access/security/trust', { ip: ip, note: f.note.value.trim() }).then(function (d) {
        if (said(d, 'Trusted')) { f.ip.value = ''; f.note.value = ''; loadBans(); }
      }).catch(function () { toast('error', 'Not done', 'Could not reach the server.'); }).then(function () { busy(btn, false); });
    });

    // Buttons anywhere on the page: tab jumps, table actions, row details.
    root.addEventListener('click', function (e) {
      var go = e.target.closest('[data-go]');
      if (go && root.contains(go)) { showTab(go.getAttribute('data-go')); window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
      var b = e.target.closest('[data-sec-act]'); if (!b || !root.contains(b)) return;
      var act = b.getAttribute('data-sec-act'), ip = b.getAttribute('data-ip') || '';
      if (act === 'unban') {
        busy(b, true);
        window.AccessAPI.post('/api/access/security/unban', { ip: ip }).then(function (d) { if (said(d, 'Unbanned')) { loadBans(); loadOverview(); } })
          .catch(function () {}).then(function () { busy(b, false); });
      } else if (act === 'untrust') {
        window.AccessModal.confirm({ title: 'Stop trusting ' + esc(ip) + '?', message: 'It is scored, limited and can be banned like any other address again.', confirmLabel: 'Remove' }).then(function (ok) {
          if (!ok) return;
          window.AccessAPI.post('/api/access/security/untrust', { ip: ip }).then(function (d) { if (said(d, 'Removed')) loadBans(); });
        });
      } else if (act === 'ban-from') {
        showTab('addresses');
        var f = q('#acc-sec-ban-form');
        f.ip.value = ip; f.reason.value = 'From the security log';
        f.scrollIntoView({ behavior: 'smooth', block: 'center' });
        f.reason.focus();
      } else if (act === 'filter-ip') {
        filters.ip = ip; q('#acc-sec-f-ip').value = ip; loadEvents();
        showTab('log');
        q('#acc-sec-log').scrollIntoView({ behavior: 'smooth', block: 'start' });
      } else if (act === 'filter-user') {
        var u = b.getAttribute('data-user') || '';
        filters.user = u; q('#acc-sec-f-user').value = u; loadEvents();
        showTab('log');
        q('#acc-sec-log').scrollIntoView({ behavior: 'smooth', block: 'start' });
      } else if (act === 'details') {
        openEvent(b.getAttribute('data-id'));
      }
    });
    // A log row or a feed item opens its event (buttons and links in it keep their own job).
    root.addEventListener('click', function (e) {
      if (e.target.closest('button, a, input, select')) return;
      var r = e.target.closest('[data-ev]');
      if (r && root.contains(r)) openEvent(r.getAttribute('data-ev'));
    });
    root.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      var r = e.target.closest && e.target.closest('[data-ev]');
      if (r && r === e.target) { e.preventDefault(); openEvent(r.getAttribute('data-ev')); }
    });

    q('#acc-sec-int-run').addEventListener('click', function () {
      var btn = this; busy(btn, true);
      window.AccessAPI.post('/api/access/security/integrity-run', {}).then(function (d) {
        if (d && d.success) { drawIntegrity(d.integrity); toast(d.integrity.ok ? 'success' : 'error', d.integrity.ok ? 'No changes' : 'Findings', d.integrity.ok ? 'Every file matches the manifest.' : 'See the file check.'); loadOverview(); }
        else said(d, '');
      }).catch(function () { toast('error', 'Not done', 'Could not reach the server.'); }).then(function () { busy(btn, false); });
    });
    q('#acc-sec-int-base').addEventListener('click', function () {
      var btn = this;
      window.AccessModal.confirm({
        title: 'Accept the files on the server as they are now?',
        message: 'deploy-manifest.json is rewritten from the files on disk. Do it only right after an upload you made yourself: a file changed by an attacker would be accepted too.',
        confirmLabel: 'Accept current files', danger: true
      }).then(function (ok) {
        if (!ok) return;
        busy(btn, true);
        window.AccessAPI.post('/api/access/security/integrity-baseline', {}).then(function (d) {
          if (said(d, 'Baseline saved')) { drawIntegrity(d.integrity); loadOverview(); }
        }).catch(function () {}).then(function () { busy(btn, false); });
      });
    });
    q('#acc-sec-schema').addEventListener('click', function () {
      var btn = this, out = q('#acc-sec-schema-out'); busy(btn, true);
      window.AccessAPI.post('/api/access/schema-health/run', {}).then(function (d) {
        if (!d || !d.success) { out.innerHTML = '<p class="acc-sec-note is-bad">' + I('x-circle', 16) + ' ' + esc((d && d.message) || 'Not allowed (needs the Backup page).') + '</p>'; return; }
        var issues = d.issues || [];
        out.innerHTML = !issues.length ? '<p class="acc-sec-note is-ok">' + I('check-circle', 16) + ' No issues.</p>' :
          '<table class="access-table acc-sec-mini"><thead><tr><th>Severity</th><th>Where</th><th>Issue</th></tr></thead><tbody>' + issues.map(function (i) {
            return '<tr><td><span class="acc-pill ' + (i.severity === 'error' ? 'is-danger' : 'is-warning') + '">' + esc(i.severity) + '</span></td><td><code>' + esc(i.table + (i.column ? '.' + i.column : '')) + '</code></td><td>' + esc(i.issue) + '</td></tr>';
          }).join('') + '</tbody></table>';
      }).catch(function () { out.innerHTML = '<p class="acc-sec-note is-bad">Could not reach the server.</p>'; }).then(function () { busy(btn, false); });
    });
    q('#acc-sec-policy').addEventListener('click', function () {
      var btn = this; busy(btn, true);
      window.AccessAPI.post('/api/access/security/recommend-policy', {}).then(function (d) { said(d, 'Password rules'); })
        .catch(function () {}).then(function () { busy(btn, false); });
    });
  }

  function activeFilters() {
    var p = {};
    Object.keys(filters).forEach(function (k) { if (filters[k]) p[k] = filters[k]; });
    return p;
  }

  // ── Overview ───────────────────────────────────────────────────────────
  function loadOverview() {
    window.AccessAPI.get('/api/access/security/overview').then(function (d) {
      if (!root || !d) return;
      if (!d.success) { q('#acc-sec-stats').innerHTML = '<div class="acc-sec-empty">' + esc(d.message || 'Could not load.') + '</div>'; return; }
      data = d;
      // Unsaved switches stay as the user left them while live events reload the rest.
      drawStats(); drawHealth(); if (!Object.keys(pendingSettings).length) drawGuards(); drawPosture(); drawTop(); drawIntegrity(d.integrity);
      fillTypes();
      var my = q('#acc-sec-myip'); if (my) my.textContent = d.my_ip || '?';
    }).catch(function () { if (root) q('#acc-sec-stats').innerHTML = '<div class="acc-sec-empty">Could not reach the server.</div>'; });
  }

  function kpi(icon, tone, label, value, sub) {
    return '<div class="acc-sec-kpi' + (tone ? ' tone-' + tone : '') + '"><span class="acc-sec-kpi-ic">' + I(icon, 18) + '</span>' +
      '<span class="acc-sec-kpi-label">' + esc(label) + '</span><b class="acc-sec-kpi-value">' + esc(value) + '</b>' +
      (sub ? '<span class="acc-sec-kpi-sub">' + esc(sub) + '</span>' : '') + '</div>';
  }

  function drawStats() {
    var c = data.counters || {};
    q('#acc-sec-stats').innerHTML =
      kpi('ban', c.blocked_today ? 'danger' : 'success', 'Blocked today', num(c.blocked_today), num(c.would_block_today) + ' would have been (monitor)') +
      kpi('lock', c.failed_logins_today ? 'warning' : 'success', 'Failed sign-ins today', num(c.failed_logins_today), 'both sign-in pages') +
      kpi('search', c.scanners_today ? 'warning' : 'success', 'Scanning addresses', num(c.scanners_today), 'honeypots, scanners, 404 bursts') +
      kpi('shield', c.active_bans ? 'info' : '', 'Active bans', num(c.active_bans), c.active_bans ? 'see Addresses' : 'no address banned') +
      kpi('alert', c.high_24h ? 'danger' : 'success', 'High / critical (24 h)', num(c.high_24h), num(c.events_24h) + ' events in all');
    badge('log', c.events_24h ? num(c.events_24h) : '', c.high_24h ? 'is-danger' : '');
    badge('addresses', c.active_bans ? num(c.active_bans) : '', 'is-info');
  }

  /** The score: each server check counts 1 when OK, half when "check", 0 when "fix". */
  function drawHealth() {
    var p = data.posture || [], n = p.length || 1;
    var ok = 0, warn = 0, bad = 0;
    p.forEach(function (x) { if (x.state === 'ok') ok++; else if (x.state === 'bad') bad++; else warn++; });
    var score = Math.round(((ok + warn * 0.5) / n) * 100);
    var tone = bad ? 'danger' : (score >= 80 ? 'success' : 'warning');
    var verdict = bad ? 'Needs attention' : (warn ? 'Good, with things to check' : 'All checks pass');
    var guards = data.guards || [], enforcing = guards.filter(function (g) { return g.mode === 'enforce'; }).length;
    q('#acc-sec-health').innerHTML =
      '<div class="acc-sec-ring tone-' + tone + '" style="--p:' + score + '" role="img" aria-label="Security health ' + score + ' out of 100">' +
        '<div class="acc-sec-ring-in"><b>' + score + '</b><small>/ 100</small></div></div>' +
      '<div class="acc-sec-health-text"><span class="acc-sec-eyebrow">Security health</span>' +
        '<b class="tone-' + tone + '">' + esc(verdict) + '</b>' +
        '<ul class="acc-sec-tally">' +
          '<li class="is-bad">' + I('x-circle', 14) + ' ' + bad + ' to fix</li>' +
          '<li class="is-warn">' + I('alert', 14) + ' ' + warn + ' to check</li>' +
          '<li class="is-ok">' + I('check-circle', 14) + ' ' + ok + ' in place</li>' +
        '</ul>' +
        '<button type="button" class="acc-sec-guardline" data-go="guards">' + I('shield', 14) + ' ' + enforcing + ' of ' + guards.length + ' guards enforcing</button>' +
      '</div>';
    badge('overview', bad ? bad : (warn ? warn : ''), bad ? 'is-danger' : 'is-warning');
    badge('guards', enforcing + '/' + guards.length, enforcing === guards.length ? 'is-success' : 'is-warning');
  }

  function drawPosture() {
    var p = data.posture || [];
    var group = function (state, title, open) {
      var items = p.filter(function (x) { return (x.state === state) || (state === 'warn' && x.state !== 'ok' && x.state !== 'bad'); });
      if (!items.length) return '';
      var st = POSTURE[state];
      var list = '<ul class="acc-sec-checks">' + items.map(function (x) {
        var go = POSTURE_GO[x.key];
        return '<li class="acc-sec-check is-' + state + '"><span class="acc-sec-check-ic">' + I(st[2], 18) + '</span>' +
          '<span class="acc-sec-check-text"><b>' + esc(x.label) + '</b><span>' + esc(x.detail) + '</span></span>' +
          (go ? '<button type="button" class="access-btn sm" data-go="' + go + '">Open ' + I('arrow-right', 14) + '</button>' : '') + '</li>';
      }).join('') + '</ul>';
      return '<details class="acc-sec-group is-' + state + '"' + (open ? ' open' : '') + '><summary>' +
        I('chevron-right', 14) + '<span>' + esc(title) + '</span><em>' + items.length + '</em></summary>' + list + '</details>';
    };
    q('#acc-sec-posture').innerHTML = !p.length ? '<div class="acc-sec-empty">No checks.</div>' :
      group('bad', 'Fix now', true) + group('warn', 'Worth checking', true) + group('ok', 'In place', false);
  }

  function drawGuards() {
    var box = q('#acc-sec-guards'), s = data.settings || {}, ranges = data.ranges || {};
    var guards = data.guards || [];
    var html = '<div class="acc-sec-guard-grid">' + guards.map(function (g) {
      var m = MODE[g.mode] || MODE.monitor;
      return '<article class="acc-sec-guard mode-' + esc(g.mode) + '" data-card="' + esc(g.key) + '">' +
        '<div class="acc-sec-guard-top"><span class="acc-sec-guard-ic">' + I(GUARD_ICON[g.key] || 'shield', 20) + '</span>' +
          '<b>' + esc(g.label) + '</b><span class="acc-pill ' + m[1] + ' acc-sec-guard-state">' + m[0] + '</span></div>' +
        '<p>' + esc(g.desc) + '</p>' +
        '<div class="acc-seg acc-sec-mode" role="group" aria-label="' + esc(g.label) + '" data-guard="' + esc(g.key) + '">' +
        ['off', 'monitor', 'enforce'].map(function (mm) {
          return '<button type="button" data-v="' + mm + '" aria-pressed="' + (g.mode === mm) + '" class="m-' + mm + '">' + mm.charAt(0).toUpperCase() + mm.slice(1) + '</button>';
        }).join('') + '</div></article>';
    }).join('') + '</div>';

    html += '<section class="access-card acc-sec-card"><label class="acc-sec-2fa">' +
        '<span class="acc-sec-guard-ic">' + I('user', 20) + '</span>' +
        '<span class="acc-sec-2fa-text"><b>Require 2FA for admin and developer accounts</b><small>Each sets it up at their next sign-in, before anything else opens.</small></span>' +
        '<span class="acc-switch"><input type="checkbox" id="acc-sec-2fa"' + (s.require_2fa_staff === '1' ? ' checked' : '') + '><span class="track"></span><span class="thumb"></span></span>' +
      '</label></section>';

    html += card('Limits and timeouts', 'Numbers the guards work with. The defaults suit most sites.',
      '<div class="acc-sec-settings">' +
      Object.keys(SETTING_LABELS).map(function (k) {
        var r = ranges[k] || [0, 99999], l = SETTING_LABELS[k];
        return '<label class="acc-sec-setting"><span class="acc-sec-setting-text"><b>' + esc(l[0]) + '</b><small>' + esc(l[1]) + '</small></span>' +
          '<span class="acc-sec-unit"><input type="number" class="access-input" name="' + esc(k) + '" value="' + esc(s[k]) + '" min="' + Number(r[0]) + '" max="' + Number(r[1]) + '"><em>' + esc(l[2]) + '</em></span></label>';
      }).join('') + '</div>');

    html += '<div class="acc-sec-savebar" id="acc-sec-savebar"><span class="acc-sec-savebar-text" id="acc-sec-dirty">No unsaved changes.</span>' +
      '<button type="button" class="access-btn primary" id="acc-sec-save" disabled>' + I('check', 16) + ' Save changes</button></div>';
    box.innerHTML = html;

    var pending = pendingSettings = {};
    var saveBtn = q('#acc-sec-save'), dirty = q('#acc-sec-dirty'), bar = q('#acc-sec-savebar');
    function mark(k, v) {
      var cur = String((data.settings || {})[k]);
      if (String(v) === cur) delete pending[k]; else pending[k] = String(v);
      var n = Object.keys(pending).length;
      saveBtn.disabled = n === 0;
      bar.classList.toggle('is-dirty', n > 0);
      dirty.textContent = n ? n + ' unsaved change' + (n === 1 ? '' : 's') + '.' : 'No unsaved changes.';
    }
    Array.prototype.forEach.call(box.querySelectorAll('.acc-sec-mode'), function (segEl) {
      segEl.addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) return;
        var v = b.getAttribute('data-v');
        Array.prototype.forEach.call(segEl.querySelectorAll('button'), function (x) { x.setAttribute('aria-pressed', String(x === b)); });
        // The card shows the mode chosen, before it is saved.
        var cardEl = segEl.closest('.acc-sec-guard'), m = MODE[v];
        cardEl.className = 'acc-sec-guard mode-' + v;
        var pill = cardEl.querySelector('.acc-sec-guard-state');
        pill.className = 'acc-pill ' + m[1] + ' acc-sec-guard-state'; pill.textContent = m[0];
        mark(segEl.getAttribute('data-guard'), v);
      });
    });
    q('#acc-sec-2fa').addEventListener('change', function (e) { mark('require_2fa_staff', e.target.checked ? '1' : '0'); });
    Array.prototype.forEach.call(box.querySelectorAll('.acc-sec-settings input'), function (inp) {
      inp.addEventListener('input', function () { mark(inp.name, inp.value.trim()); });
    });
    saveBtn.addEventListener('click', function () {
      var keys = Object.keys(pending); if (!keys.length) return;
      var order = ['off', 'monitor', 'enforce'];
      var loosen = keys.some(function (k) { return order.indexOf(pending[k]) !== -1 && order.indexOf(pending[k]) < order.indexOf(String(data.settings[k])); });
      var go = function () {
        busy(saveBtn, true);
        window.AccessAPI.post('/api/access/security/settings', { values: pending }).then(function (d) {
          if (d && d.success) {
            toast('success', 'Saved', (d.changed || []).length + ' setting(s) changed.');
            pendingSettings = {};
            loadOverview();
          } else said(d, '');
        }).catch(function () { toast('error', 'Not done', 'Could not reach the server.'); }).then(function () { busy(saveBtn, false); });
      };
      if (loosen) {
        window.AccessModal.confirm({ title: 'Loosen a guard?', message: 'Switching a guard down to monitor or off is logged as a high-severity event and shown to every security viewer.', confirmLabel: 'Save' }).then(function (ok) { if (ok) go(); });
      } else go();
    });
  }

  function drawTop() {
    if (!data) return;
    var ips = (data.top_ips || {})[topSpan] || [], users = (data.top_users || {})[topSpan] || [];
    q('#acc-sec-topip').innerHTML = !ips.length ? '<div class="acc-sec-empty">' + I('check-circle', 18) + ' Nothing in this period.</div>' :
      '<table class="access-table acc-sec-mini"><thead><tr><th>Address</th><th class="num">Events</th><th class="num">Max score</th><th>Last</th><th></th></tr></thead><tbody>' +
      ips.map(function (r) {
        return '<tr><td><button type="button" class="acc-sec-link" data-sec-act="filter-ip" data-ip="' + esc(r.v) + '"><code>' + esc(r.v) + '</code></button>' +
          (Number(r.blocked) ? ' <span class="acc-pill is-danger">' + num(r.blocked) + ' blocked</span>' : '') + '</td>' +
          '<td class="num">' + num(r.n) + '</td>' +
          '<td class="num">' + scoreChip(r.score) + '</td><td class="acc-sec-when" title="' + esc(when(r.last)) + '">' + esc(ago(r.last)) + '</td>' +
          '<td class="acc-sec-act"><button type="button" class="access-btn sm danger" data-sec-act="ban-from" data-ip="' + esc(r.v) + '">' + I('ban', 14) + ' Ban</button></td></tr>';
      }).join('') + '</tbody></table>';
    // The usernames are always the failed sign-ins of the period chosen.
    q('#acc-sec-topuser').innerHTML = !users.length ? '<div class="acc-sec-empty">' + I('check-circle', 18) + ' No failed sign-ins in this period.</div>' :
      '<table class="access-table acc-sec-mini"><thead><tr><th>Username</th><th class="num">Failures</th><th class="num">Addresses</th><th>Last</th></tr></thead><tbody>' +
      users.map(function (r) {
        return '<tr><td><button type="button" class="acc-sec-link" data-sec-act="filter-user" data-user="' + esc(r.v) + '">' + esc(r.v) + '</button></td>' +
          '<td class="num">' + num(r.n) + '</td><td class="num">' + num(r.ips) + '</td><td class="acc-sec-when" title="' + esc(when(r.last)) + '">' + esc(ago(r.last)) + '</td></tr>';
      }).join('') + '</tbody></table>';
  }

  function scoreChip(s) {
    var n = Number(s || 0);
    return '<span class="acc-sec-score ' + (n >= 60 ? 'is-danger' : n >= 25 ? 'is-warning' : '') + '">' + num(n) + '</span>';
  }

  function drawIntegrity(s) {
    var box = q('#acc-sec-integrity'); if (!box) return;
    s = s || {};
    if (!s.checked_at) {
      box.innerHTML = '<div class="acc-sec-state is-warn">' + I('clock', 22) + '<div><b>Not checked yet</b><span>' +
        (s.manifest_present ? 'Press “Check now” to compare the files on this server with the manifest.' : 'No deploy-manifest.json on this server: upload the one made by scripts/build-deploy.php, or press “Accept current files”.') +
        '</span></div></div>';
      badge('files', '', '');
      return;
    }
    var list = function (label, arr) {
      if (!arr || !arr.length) return '';
      return '<div class="acc-sec-int-list"><b>' + esc(label) + ' (' + arr.length + ')</b><ul>' + arr.slice(0, 40).map(function (f) { return '<li><code>' + esc(f) + '</code></li>'; }).join('') +
        (arr.length > 40 ? '<li>… and ' + (arr.length - 40) + ' more</li>' : '') + '</ul></div>';
    };
    box.innerHTML =
      '<div class="acc-sec-state ' + (s.ok ? 'is-ok' : 'is-bad') + '">' + I(s.ok ? 'check-circle' : 'alert', 22) + '<div><b>' +
        (s.ok ? 'No changes' : (s.manifest ? 'Findings' : 'No manifest to compare with')) + '</b><span>' +
        esc(num(s.files) + ' files, checked ' + when(s.checked_at) + (s.via === 'cron' ? ' by the cron' : ' by hand') + (s.manifest_at ? '; manifest of ' + s.manifest_at : '') + '.') + '</span></div></div>' +
      list('PHP where none belongs', s.stray_php) + list('Changed', s.changed) + list('Added', s.added) + list('Missing', s.missing) +
      foreignNote(s.foreign);
    badge('files', s.ok ? '' : '!', 'is-danger');
  }

  /** Folders of something else sharing the site folder: noted, not a finding. */
  function foreignNote(f) {
    var keys = f && typeof f === 'object' ? Object.keys(f) : [];
    if (!keys.length) return '';
    return '<div class="acc-sec-state is-warn acc-sec-foreign">' + I('folder', 22) + '<div><b>Not part of ATL</b><span>' +
      keys.map(function (k) { return '<code>' + esc(k) + '/</code> (' + num(f[k]) + ' files)'; }).join(', ') +
      '. Another site’s code in this folder: every request into it is refused, so it is not checked. Delete it if nothing needs it.</span></div></div>';
  }

  function fillTypes() {
    var sel = q('#acc-sec-f-type'); if (!sel || sel.options.length > 1) return;
    var types = data.types || {};
    Object.keys(types).sort(function (a, b) { return String(types[a]).localeCompare(String(types[b])); }).forEach(function (k) {
      var o = document.createElement('option'); o.value = k; o.textContent = types[k]; sel.appendChild(o);
    });
    if (filters.type) sel.value = filters.type;
  }

  // ── The log ────────────────────────────────────────────────────────────
  function loadEvents() {
    var box = q('#acc-sec-log'); if (!box) return;
    window.AccessAPI.get('/api/access/security/events', Object.assign({ limit: 300 }, activeFilters())).then(function (d) {
      if (!root) return;
      if (!d || !d.success) { box.innerHTML = '<div class="acc-sec-empty">' + esc((d && d.message) || 'Could not load the log.') + '</div>'; return; }
      events = d.events || [];
      drawEvents();
    }).catch(function () { box.innerHTML = '<div class="acc-sec-empty">Could not reach the server.</div>'; });
  }

  // ── One event, in a window ─────────────────────────────────────────────
  var DETAIL_LABELS = {
    path: 'Path', reasons: 'Why', method: 'Method', status: 'Status', door: 'Sign-in page', kind: 'Kind',
    count: 'Count', window: 'Window', mode: 'Mode', ua: 'User-Agent', via: 'Run by', referer: 'Referrer'
  };
  function prettyKey(k) {
    return DETAIL_LABELS[k] || String(k).replace(/_/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); });
  }
  function prettyVal(v) {
    if (Array.isArray(v)) {
      return v.length ? v.map(function (x) { return '<span class="acc-sec-chip">' + esc(typeof x === 'object' ? JSON.stringify(x) : String(x).replace(/_/g, ' ')) + '</span>'; }).join('') : '<span class="acc-sec-dim">none</span>';
    }
    if (v && typeof v === 'object') return '<code>' + esc(JSON.stringify(v, null, 2)) + '</code>';
    if (v === '' || v == null) return '<span class="acc-sec-dim">—</span>';
    return '<code>' + esc(v) + '</code>';
  }

  function openEvent(id) {
    var e = events.find(function (x) { return String(x.id) === String(id); });
    if (!e || !window.AccessModal) return;
    var out = OUT[e.outcome] || [e.outcome, ''];
    var first = e.created_at, last = e.last_at || e.created_at;
    var det = e.details && typeof e.details === 'object' ? e.details : {};
    // "path" repeats the Path tile above (without the site's folder): shown once.
    var keys = Object.keys(det).filter(function (k) { return !(k === 'path' && e.route); });
    var fact = function (icon, label, value) {
      return '<div class="acc-sec-fact"><span class="acc-sec-fact-ic">' + I(icon, 16) + '</span><div><small>' + esc(label) + '</small><b>' + value + '</b></div></div>';
    };
    var sevIcon = { low: 'info', medium: 'alert', high: 'shield-alert', critical: 'shield-alert' }[e.severity] || 'info';
    var body =
      '<div class="acc-sec-ev-head sev-' + esc(e.severity) + '">' +
        '<span class="acc-sec-ev-ic">' + I(sevIcon, 22) + '</span>' +
        '<div class="acc-sec-ev-title"><b>' + esc(e.label || e.type) + '</b>' +
          '<span>' + esc(ago(last)) + ' · ' + esc(when(last)) + '</span></div>' +
        '<div class="acc-sec-ev-pills"><span class="acc-pill ' + (SEV[e.severity] || '') + '">' + esc(e.severity) + '</span>' +
          '<span class="acc-pill plain ' + out[1] + '">' + esc(out[0]) + '</span></div>' +
      '</div>' +
      '<div class="acc-sec-facts">' +
        fact('globe', 'Address', e.ip ? '<code>' + esc(e.ip) + '</code>' : '—') +
        fact('user', 'Username', e.username ? esc(e.username) : '—') +
        fact('clock', Number(e.hits) > 1 ? 'Last seen' : 'When', esc(when(last)) + '<em>' + esc(ago(last)) + '</em>') +
        fact('gauge', 'Score', scoreChip(e.score)) +
        fact('hash', 'Hits', num(e.hits) + (Number(e.hits) > 1 && first !== last ? '<em>first ' + esc(when(first)) + '</em>' : '')) +
        fact('link', 'Path', e.route ? '<code>' + esc(e.route) + '</code>' : '—') +
      '</div>' +
      (keys.length ? '<h3 class="acc-sec-ev-h">What was seen</h3><dl class="acc-sec-dl">' + keys.map(function (k) {
        return '<dt>' + esc(prettyKey(k)) + '</dt><dd>' + prettyVal(det[k]) + '</dd>';
      }).join('') + '</dl>' : '') +
      (e.user_agent ? '<h3 class="acc-sec-ev-h">User-Agent</h3><pre class="acc-sec-ua">' + esc(e.user_agent) + '</pre>' : '');

    window.AccessModal.open({
      title: 'Security event',
      sub: '#' + esc(e.id) + ' · <code>' + esc(e.type || '') + '</code>',
      cls: 'acc-sec-ev-modal',
      bodyHtml: body,
      actionsHtml:
        (e.ip ? '<button type="button" class="access-btn" data-m="filter">' + I('filter', 16) + ' Only this address</button>' +
                '<button type="button" class="access-btn danger" data-m="ban">' + I('ban', 16) + ' Ban…</button>' : '') +
        '<button type="button" class="access-btn" data-m="copy">' + I('copy', 16) + ' Copy</button>' +
        '<button type="button" class="access-btn primary" data-m="close">Close</button>',
      onMount: function (el, close) {
        el.querySelector('.access-modal-actions').addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-m]'); if (!b) return;
          var m = b.getAttribute('data-m');
          if (m === 'close') { close(); return; }
          if (m === 'copy') {
            var text = JSON.stringify(e, null, 2);
            (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function () { toast('success', 'Copied', 'The event is on the clipboard.'); })
              .catch(function () { toast('error', 'Not copied', 'The browser refused the clipboard.'); });
            return;
          }
          close();
          if (m === 'filter') {
            filters.ip = e.ip; q('#acc-sec-f-ip').value = e.ip; loadEvents(); showTab('log');
          } else if (m === 'ban') {
            showTab('addresses');
            var f = q('#acc-sec-ban-form');
            f.ip.value = e.ip; f.reason.value = (e.label || e.type) + ' (event #' + e.id + ')';
            setTimeout(function () { f.scrollIntoView({ behavior: 'smooth', block: 'center' }); f.hours.focus(); }, 220);
          }
        });
      }
    });
  }

  function row(e, fresh) {
    var out = OUT[e.outcome] || [e.outcome, ''];
    return '<tr class="acc-sec-row' + (fresh ? ' is-new' : '') + ' sev-' + esc(e.severity) + '" data-ev="' + esc(e.id) + '" tabindex="0">' +
      '<td class="acc-sec-when" title="' + esc(when(e.last_at || e.created_at)) + '">' + esc(when(e.last_at || e.created_at)) + '</td>' +
      '<td><span class="acc-pill ' + (SEV[e.severity] || '') + '">' + esc(e.severity) + '</span></td>' +
      '<td class="acc-sec-ev"><b>' + esc(e.label || e.type) + '</b>' + (e.route ? '<code>' + esc(e.route) + '</code>' : '') + '</td>' +
      '<td><span class="acc-pill plain ' + out[1] + '">' + esc(out[0]) + '</span></td>' +
      '<td>' + (e.ip ? '<button type="button" class="acc-sec-link" data-sec-act="filter-ip" data-ip="' + esc(e.ip) + '"><code>' + esc(e.ip) + '</code></button>' : '<span class="acc-sec-dim">—</span>') + '</td>' +
      '<td>' + (e.username ? '<button type="button" class="acc-sec-link" data-sec-act="filter-user" data-user="' + esc(e.username) + '">' + esc(e.username) + '</button>' : '<span class="acc-sec-dim">—</span>') + '</td>' +
      '<td class="num">' + scoreChip(e.score) + '</td>' +
      '<td class="num">' + num(e.hits) + '</td>' +
      '<td class="acc-sec-act"><button type="button" class="access-btn sm" data-sec-act="details" data-id="' + esc(e.id) + '">' + I('eye', 14) + ' Details</button></td>' +
    '</tr>';
  }

  function drawEvents(freshId) {
    drawFeed(freshId);
    var box = q('#acc-sec-log'); if (!box) return;
    if (!events.length) {
      box.innerHTML = '<div class="acc-sec-empty">' + I('check-circle', 18) + ' ' + (Object.keys(activeFilters()).length ? 'Nothing matches these filters.' : 'Nothing logged yet. Events appear here as they happen.') + '</div>';
      return;
    }
    box.innerHTML = '<table class="access-table acc-sec-table"><thead><tr><th>When</th><th>Severity</th><th>Event</th><th>Outcome</th><th>Address</th><th>User</th><th class="num">Score</th><th class="num">Hits</th><th></th></tr></thead><tbody>' +
      events.map(function (e) { return row(e, freshId && String(e.id) === String(freshId)); }).join('') + '</tbody></table>';
  }

  /** Overview's "Latest events": the first rows of the log, as a timeline. */
  function drawFeed(freshId) {
    var ul = q('#acc-sec-feed'); if (!ul) return;
    var list = events.slice(0, 7);
    if (!list.length) { ul.innerHTML = '<li class="acc-sec-empty">' + I('check-circle', 18) + ' Nothing logged yet.</li>'; return; }
    ul.innerHTML = list.map(function (e) {
      var out = OUT[e.outcome] || [e.outcome, ''];
      return '<li class="acc-sec-feed-item sev-' + esc(e.severity) + (freshId && String(e.id) === String(freshId) ? ' is-new' : '') + '" data-ev="' + esc(e.id) + '" tabindex="0" title="Show this event">' +
        '<span class="acc-sec-feed-dot"></span>' +
        '<div class="acc-sec-feed-body"><div class="acc-sec-feed-top"><b>' + esc(e.label || e.type) + '</b>' +
          '<span class="acc-sec-feed-time" title="' + esc(when(e.last_at || e.created_at)) + '">' + esc(ago(e.last_at || e.created_at)) + '</span></div>' +
          '<div class="acc-sec-feed-meta">' +
            (e.ip ? '<button type="button" class="acc-sec-link" data-sec-act="filter-ip" data-ip="' + esc(e.ip) + '"><code>' + esc(e.ip) + '</code></button>' : '') +
            (e.username ? '<span>' + I('user', 12) + ' ' + esc(e.username) + '</span>' : '') +
            '<span class="acc-pill plain ' + out[1] + '">' + esc(out[0]) + '</span>' +
            (Number(e.hits) > 1 ? '<span>×' + num(e.hits) + '</span>' : '') +
          '</div></div></li>';
    }).join('');
  }

  function matches(e) {
    if (filters.type && e.type !== filters.type) return false;
    if (filters.severity && e.severity !== filters.severity) return false;
    if (filters.outcome && e.outcome !== filters.outcome) return false;
    if (filters.ip && String(e.ip || '').indexOf(filters.ip) !== 0) return false;
    if (filters.user && String(e.username || '').toLowerCase().indexOf(filters.user.toLowerCase()) === -1) return false;
    if (filters.to) return false;   // a closed date range never grows
    return true;
  }

  /**
   * From the console's event stream: `security_event` carries the new row in
   * its payload; a null (from `security_alert`) only reloads the counters.
   */
  function live(msg) {
    if (!root || !document.body.contains(root)) return;
    var dot = q('#acc-sec-live'); if (dot) { dot.classList.remove('is-pulse'); void dot.offsetWidth; dot.classList.add('is-pulse'); }
    clearTimeout(liveTimer);
    liveTimer = setTimeout(loadOverview, 1500);   // a burst reloads the counters once
    var e = msg && msg.payload && msg.payload.event;
    if (!e) return;
    e.label = e.label || msg.title || e.type;
    if (!matches(e)) return;
    var i = events.findIndex(function (x) { return String(x.id) === String(e.id); });
    if (i !== -1) events.splice(i, 1);
    events.unshift(e);
    if (events.length > 300) events.length = 300;
    drawEvents(e.id);
  }

  // ── Bans ───────────────────────────────────────────────────────────────
  function loadBans() {
    window.AccessAPI.get('/api/access/security/bans').then(function (d) {
      if (!root || !d || !d.success) return;
      var my = q('#acc-sec-myip'); if (my) my.textContent = d.my_ip || '?';
      var active = d.active || [];
      q('#acc-sec-bans').innerHTML = !active.length ? '<div class="acc-sec-empty">' + I('check-circle', 18) + ' No address is banned.</div>' :
        '<table class="access-table acc-sec-mini"><thead><tr><th>Address</th><th>Reason</th><th>Until</th><th class="num">Refused</th><th></th></tr></thead><tbody>' +
        active.map(function (b) {
          return '<tr><td><code>' + esc(b.ip) + '</code><div class="acc-sec-by">since ' + esc(when(b.created_at)) + '</div></td>' +
            '<td>' + esc(b.reason) + (b.created_by ? '<div class="acc-sec-by">by ' + esc(b.created_by) + '</div>' : '') + '</td>' +
            '<td>' + esc(b.expires_at ? when(b.expires_at) : 'Until lifted') + '</td><td class="num">' + num(b.hits) + '</td>' +
            '<td class="acc-sec-act"><button type="button" class="access-btn sm" data-sec-act="unban" data-ip="' + esc(b.ip) + '">' + I('unlock', 14) + ' Unban</button></td></tr>';
        }).join('') + '</tbody></table>';
      var past = d.past || [];
      q('#acc-sec-pastbans').innerHTML = !past.length ? '<div class="acc-sec-empty">None.</div>' :
        '<table class="access-table acc-sec-mini"><thead><tr><th>Address</th><th>Reason</th><th>Banned</th><th>Ended</th></tr></thead><tbody>' +
        past.map(function (b) {
          return '<tr><td><code>' + esc(b.ip) + '</code></td><td>' + esc(b.reason) + '</td><td>' + esc(when(b.created_at)) + '</td>' +
            '<td>' + esc(b.lifted_at ? 'Lifted ' + when(b.lifted_at) + (b.lifted_by ? ' by ' + b.lifted_by : '') : 'Expired ' + when(b.expires_at)) + '</td></tr>';
        }).join('') + '</tbody></table>';
      var trusted = d.trusted || [], env = d.trusted_env || [];
      q('#acc-sec-trusted').innerHTML = (!trusted.length && !env.length) ? '<div class="acc-sec-empty">No trusted address yet.</div>' :
        '<table class="access-table acc-sec-mini"><thead><tr><th>Address</th><th>Note</th><th>Added</th><th></th></tr></thead><tbody>' +
        trusted.map(function (t) {
          return '<tr><td><code>' + esc(t.ip) + '</code></td><td>' + esc(t.note || '') + '</td><td>' + esc(when(t.created_at)) + (t.created_by ? '<div class="acc-sec-by">by ' + esc(t.created_by) + '</div>' : '') + '</td>' +
            '<td class="acc-sec-act"><button type="button" class="access-btn sm" data-sec-act="untrust" data-ip="' + esc(t.ip) + '">' + I('trash', 14) + ' Remove</button></td></tr>';
        }).join('') +
        env.map(function (ip) { return '<tr><td><code>' + esc(ip) + '</code></td><td>SECURITY_TRUSTED_IPS in .env</td><td>—</td><td></td></tr>'; }).join('') +
        '</tbody></table>';
    }).catch(function () {});
  }

  // ── Print / PDF ────────────────────────────────────────────────────────
  // A plain report in a new window, printed by the browser (Save as PDF).
  function printReport() {
    var w = window.open('', '_blank');
    if (!w) { toast('error', 'Pop-up blocked', 'Allow pop-ups for this site to print.'); return; }
    var c = (data && data.counters) || {};
    var u = window.ACCESS_USER || {};
    var f = activeFilters();
    var fText = Object.keys(f).length ? Object.keys(f).map(function (k) { return k + ': ' + f[k]; }).join(', ') : 'none';
    var tbl = function (head, rows) {
      return '<table><thead><tr>' + head.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>' +
        (rows.length ? rows.map(function (r) { return '<tr>' + r.map(function (v) { return '<td>' + esc(v) + '</td>'; }).join('') + '</tr>'; }).join('') : '<tr><td colspan="' + head.length + '">None.</td></tr>') +
        '</tbody></table>';
    };
    var html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Security report ' + esc(new Date().toISOString().slice(0, 10)) + '</title><style>' +
      'body{font:12px/1.45 -apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#111;margin:24px}h1{font-size:20px;margin:0 0 4px}h2{font-size:14px;margin:22px 0 6px;border-bottom:1px solid #ccc;padding-bottom:3px}' +
      '.meta{color:#555;margin-bottom:12px}.kpis{display:flex;flex-wrap:wrap;gap:8px}.kpi{border:1px solid #ccc;border-radius:6px;padding:6px 10px;min-width:120px}.kpi b{display:block;font-size:16px}' +
      'table{width:100%;border-collapse:collapse;font-size:11px}th,td{border:1px solid #ddd;padding:3px 5px;text-align:left;vertical-align:top;word-break:break-word}th{background:#f2f2f2}' +
      '.ok{color:#1b7a3d}.warn{color:#9a6a00}.bad{color:#b3261e}@media print{body{margin:0}h2{break-after:avoid}tr{break-inside:avoid}}' +
      '</style></head><body>' +
      '<h1>Security report</h1><div class="meta">Printed ' + esc(new Date().toLocaleString()) + ' by ' + esc(u.username || '') + ' · log filters: ' + esc(fText) + '</div>' +
      '<div class="kpis">' + [['Blocked today', c.blocked_today], ['Would block today', c.would_block_today], ['Failed sign-ins today', c.failed_logins_today],
        ['Scanning addresses today', c.scanners_today], ['Active bans', c.active_bans], ['High / critical 24 h', c.high_24h]].map(function (k) {
        return '<div class="kpi">' + esc(k[0]) + '<b>' + esc(num(k[1])) + '</b></div>'; }).join('') + '</div>' +
      '<h2>Server checks</h2>' + tbl(['Check', 'State', 'Detail'], ((data && data.posture) || []).map(function (p) { return [p.label, p.state.toUpperCase(), p.detail]; })) +
      '<h2>Guards</h2>' + tbl(['Guard', 'Mode'], ((data && data.guards) || []).map(function (g) { return [g.label, g.mode]; })) +
      '<h2>Addresses seen most (' + esc(topSpan) + ')</h2>' + tbl(['Address', 'Events', 'Blocked', 'Max score', 'Last'], (((data && data.top_ips) || {})[topSpan] || []).map(function (r) { return [r.v, r.n, r.blocked, r.score, r.last]; })) +
      '<h2>Usernames tried most (' + esc(topSpan) + ')</h2>' + tbl(['Username', 'Failures', 'Addresses', 'Last'], (((data && data.top_users) || {})[topSpan] || []).map(function (r) { return [r.v, r.n, r.ips, r.last]; })) +
      '<h2>Security log (' + events.length + ' rows shown)</h2>' + tbl(['When', 'Severity', 'Event', 'Outcome', 'Address', 'User', 'Path', 'Score', 'Hits'],
        events.map(function (e) { return [e.last_at || e.created_at, e.severity, e.label || e.type, (OUT[e.outcome] || [e.outcome])[0], e.ip || '', e.username || '', e.route || '', e.score, e.hits]; })) +
      '</body></html>';
    w.document.open(); w.document.write(html); w.document.close();
    setTimeout(function () { try { w.focus(); w.print(); } catch (e) { /* closed */ } }, 300);
  }

  window.AccessSecurity = { render: render, refresh: function () { loadOverview(); loadEvents(); loadBans(); }, live: live };
})();
