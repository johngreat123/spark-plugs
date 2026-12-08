/* Dashboard (home): glass stat cards, recent activity and backup health,
 * built only from endpoints the console already exposes. A card whose
 * endpoint the signed-in role cannot use shows "Not available" — no number
 * is invented. Nothing here writes data.
 */
(function () {
  'use strict';
  var K = function () { return window.AccessKit || {}; };
  var I = function (n, s) { return window.AccessIcons ? window.AccessIcons.svg(n, s) : ''; };
  function esc(s) { return (K().esc || function (x) { return String(x == null ? '' : x); })(s); }
  var el = null;

  function render(container) {
    el = container;
    container.innerHTML = K().pageHead({ icon: 'dashboard', title: 'Dashboard', desc: 'Users, activity, backups and the database at a glance.' }) +
      '<div id="acc-dash-stats" class="acc-stats">' + K().skeleton(1, 4).replace('acc-skel', 'acc-skel') + '</div>' +
      '<div style="display:grid; grid-template-columns:2fr 1fr; gap:18px; align-items:start;">' +
        '<div class="access-card" id="acc-dash-activity"><div class="access-card-title">Recent activity</div><div class="access-card-sub">Latest recorded actions.</div><div id="acc-dash-act-body">' + K().skeleton(4, 3) + '</div></div>' +
        '<div style="display:flex; flex-direction:column; gap:18px;">' +
          '<div class="access-card" id="acc-dash-backup"><div class="access-card-title">Backup health</div><div class="access-card-sub">Latest backup and schedule status.</div><div id="acc-dash-bk-body">' + K().skeleton(3, 2) + '</div></div>' +
          '<div class="access-card" id="acc-dash-db"><div class="access-card-title">Largest tables</div><div class="access-card-sub">By row count (permitted tables).</div><div id="acc-dash-db-body">' + K().skeleton(4, 2) + '</div></div>' +
        '</div></div>';
    load();
  }

  function na(reason) { return '<span class="acc-empty" data-tip="' + esc(reason || 'Not available for this role') + '">Not available</span>'; }

  function load() {
    if (!el) return;
    // boot data gives the permitted table list with meta; fetch the rest in parallel.
    var boot = window.AccessAPI.get('/api/access/boot');
    var users = window.AccessAPI.get('/api/access/permissions/users');
    var act = window.AccessAPI.get('/api/access/activity/list', { page: 1, pageSize: 50 });
    var bk = window.AccessAPI.get('/api/access/backup/list');
    var sched = window.AccessAPI.get('/api/access/backup/schedules');

    Promise.all([settle(boot), settle(users), settle(act), settle(bk), settle(sched)]).then(function (r) {
      var b = r[0], u = r[1], a = r[2], k = r[3], s = r[4];
      renderStats(b, u, a, k, s);
      renderActivity(a);
      renderBackup(k, s);
      renderDb(b);
      K().countUp && K().countUp(el);
    });
  }
  function settle(p) { return Promise.resolve(p).then(function (v) { return { ok: v && v.success !== false, v: v }; }).catch(function () { return { ok: false, v: null }; }); }

  function renderStats(b, u, a, k) {
    var body = el.querySelector('#acc-dash-stats'); if (!body) return;
    var cards = [];
    // active users
    if (u.ok && u.v && u.v.users) {
      var list = u.v.users;
      var active = list.filter(function (x) { return String(x.status || 'active') !== 'blocked'; }).length;
      cards.push(K().stat({ icon: 'users', label: 'Active users', value: active, sub: list.length + ' total accounts', tone: 'info' }));
    } else {
      cards.push('<div class="acc-stat"><div class="acc-stat-icon">' + I('users', 20) + '</div><div><div class="acc-stat-label">Active users</div><div class="acc-stat-value">' + na('Users list not available') + '</div></div></div>');
    }
    // admin actions today + failed logins 24h (from recent activity; note: page-limited view)
    if (a.ok && a.v && a.v.rows) {
      var rows = a.v.rows;
      var today = new Date(); today.setHours(0,0,0,0);
      var dayAgo = Date.now() - 86400000;
      var todayN = 0, failN = 0;
      rows.forEach(function (r) {
        var t = K().parseDate ? K().parseDate(r.created_at) : null;
        if (t && t.d >= today) todayN++;
        if (/fail/i.test(String(r.action || '')) && t && t.d.getTime() >= dayAgo) failN++;
      });
      cards.push(K().stat({ icon: 'activity', label: 'Actions today', value: todayN, sub: 'From the ' + rows.length + ' most recent entries', tone: 'brand' }));
      cards.push(K().stat({ icon: 'alert', label: 'Failed sign-ins (24 h)', value: failN, sub: 'From recent activity', tone: failN ? 'danger' : 'success' }));
    } else {
      cards.push(K().stat({ icon: 'activity', label: 'Actions today', value: null, emptyTip: 'Activity log not available' }));
      cards.push(K().stat({ icon: 'alert', label: 'Failed sign-ins (24 h)', value: null, emptyTip: 'Activity log not available' }));
    }
    // last backup
    if (k.ok && k.v && k.v.backups && k.v.backups.length) {
      var last = k.v.backups[0];
      var age = K().parseDate && K().parseDate(last.created_at) ? (Date.now() - K().parseDate(last.created_at).d.getTime()) : null;
      var old = age != null && age > 86400000 * 2;
      cards.push(K().stat({ icon: 'archive', label: 'Last backup', value: K().fmtDate ? (K().fmtDate(last.created_at) || last.created_at) : last.created_at, sub: (last.size_fmt || '') + (age != null ? ' · ' + K().relTime(last.created_at) : ''), tone: old ? 'warning' : 'success', tip: last.filename || '' }));
    } else if (k.ok) {
      cards.push(K().stat({ icon: 'archive', label: 'Last backup', value: null, emptyTip: 'No backups recorded', tone: 'warning' }));
    } else {
      cards.push('<div class="acc-stat tone-warning"><div class="acc-stat-icon">' + I('archive', 20) + '</div><div><div class="acc-stat-label">Last backup</div><div class="acc-stat-value">' + na('Backup list not available') + '</div></div></div>');
    }
    // database size / tables from boot
    if (b.ok && b.v && b.v.tabs) {
      var tables = b.v.tabs.filter(function (t) { return t.kind === 'table' && t.meta; });
      var totalBytes = 0, totalRows = 0;
      tables.forEach(function (t) { totalRows += Number(t.meta.row_count || 0); var m = String(t.meta.size_fmt || '').match(/([\d.]+)\s*(B|KB|MB|GB)/i); if (m) { var n = parseFloat(m[1]); var u = m[2].toUpperCase(); totalBytes += n * (u === 'GB' ? 1073741824 : u === 'MB' ? 1048576 : u === 'KB' ? 1024 : 1); } });
      cards.push(K().stat({ icon: 'database', label: 'Database (permitted tables)', value: tables.length + ' tables', sub: K().fmtNum(totalRows) + ' rows' + (totalBytes ? ' · ~' + K().fmtBytes(totalBytes) : ''), tone: 'info' }));
    }
    body.innerHTML = cards.join('');
  }

  function pill(action) {
    var a = String(action || '');
    var cls = /fail|error|denied|block|delete|revoke/i.test(a) ? 'is-danger' : /login|create|add|insert|backup|success/i.test(a) ? 'is-success' : /update|edit|save|grant|change/i.test(a) ? 'is-info' : '';
    return '<span class="acc-pill plain ' + cls + '">' + esc(a || '—') + '</span>';
  }

  function renderActivity(a) {
    var body = el.querySelector('#acc-dash-act-body'); if (!body) return;
    if (!a.ok || !a.v || !a.v.rows) { body.innerHTML = '<div class="acc-emptystate">' + I('activity', 28) + '<div>' + na('Activity log not available') + '</div></div>'; return; }
    var rows = (a.v.rows || []).slice(0, 8);
    if (!rows.length) { body.innerHTML = '<div class="acc-emptystate">' + I('activity', 28) + '<div>No activity recorded yet.</div></div>'; return; }
    body.innerHTML = '<table class="access-table"><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Table</th></tr></thead><tbody>' + rows.map(function (r) {
      var when = K().fmtDate ? K().fmtDate(r.created_at) : (r.created_at || '—');
      return '<tr><td data-tip="' + esc(K().relTime ? K().relTime(r.created_at) : '') + '">' + esc(when || '—') + '</td><td>' + esc(r.username || '—') + '</td><td>' + pill(r.action) + '</td><td class="acc-mono">' + esc(r.table_name || '—') + '</td></tr>';
    }).join('') + '</tbody></table>';
  }

  function renderBackup(k, s) {
    var body = el.querySelector('#acc-dash-bk-body'); if (!body) return;
    var parts = [];
    if (k.ok && k.v && k.v.backups) {
      var list = k.v.backups;
      if (!list.length) parts.push('<div class="acc-pill plain is-warning">No backups recorded</div><div style="margin-top:8px;color:var(--c-text-2);font-size:13px;">Run a backup from the Backup tab.</div>');
      else {
        var last = list[0];
        var age = K().parseDate && K().parseDate(last.created_at) ? (Date.now() - K().parseDate(last.created_at).d.getTime()) : 0;
        var stale = age > 86400000 * 2;
        parts.push('<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">' + (stale ? '<span class="acc-pill plain is-warning">Backup overdue</span>' : '<span class="acc-pill plain is-success">Backup present</span>') + '</div>');
        parts.push('<div style="font-size:13px;color:var(--c-text-2);line-height:1.6;"><div><b style="color:var(--c-text)">Last:</b> ' + esc(K().fmtDate ? K().fmtDate(last.created_at) : last.created_at) + ' <span class="acc-empty" data-tip="Relative time">(' + esc(K().relTime ? K().relTime(last.created_at) : '') + ')</span></div>' +
          '<div><b style="color:var(--c-text)">File:</b> <span class="acc-mono">' + esc(last.filename || '—') + '</span></div>' +
          '<div><b style="color:var(--c-text)">Size:</b> ' + esc(last.size_fmt || '—') + '</div></div>');
      }
    } else {
      parts.push(na('Backup information not available'));
    }
    if (s.ok && s.v && s.v.schedules) {
      var on = s.v.schedules.filter(function (x) { return x.enabled; }).length;
      parts.push('<div style="margin-top:12px;padding-top:12px;border-top:1px solid var(--hairline);font-size:13px;color:var(--c-text-2);"><b style="color:var(--c-text)">Schedules:</b> ' + on + ' enabled of ' + s.v.schedules.length + '</div>');
      if (!s.v.schedules.length) parts.push('<div style="margin-top:6px;"><span class="acc-pill plain is-warning">Scheduler not configured</span></div>');
    }
    body.innerHTML = parts.join('');
  }

  function renderDb(b) {
    var body = el.querySelector('#acc-dash-db-body'); if (!body) return;
    if (!b.ok || !b.v || !b.v.tabs) { body.innerHTML = na('Table list not available'); return; }
    var tables = b.v.tabs.filter(function (t) { return t.kind === 'table' && t.meta; })
      .sort(function (x, y) { return Number(y.meta.row_count || 0) - Number(x.meta.row_count || 0); }).slice(0, 8);
    if (!tables.length) { body.innerHTML = '<div class="acc-emptystate">No table data available.</div>'; return; }
    var Nav = window.AccessNav || { describe: function (t) { return { label: t.label }; } };
    body.innerHTML = '<table class="access-table"><thead><tr><th>Table</th><th class="c-num">Rows</th><th>Size</th></tr></thead><tbody>' + tables.map(function (t) {
      var d = Nav.describe(t);
      return '<tr><td data-tip="' + esc(t.meta.name || d.label) + '">' + esc(d.label) + '</td><td class="c-num">' + esc(K().fmtNum(t.meta.row_count)) + '</td><td>' + esc(t.meta.size_fmt || '—') + '</td></tr>';
    }).join('') + '</tbody></table>';
  }

  window.AccessDashboard = { render: render, refresh: load };
})();
