/* Activity Log tab — browse/filter/search the 5_priv_admin_activity_log audit
 * trail, refreshed live via SSE (see access-console.js).
 */
(function () {
  'use strict';

  var containerRef = null;
  var state = { page: 1, pageSize: 50, action: '', search: '', from: '', to: '' };

  // A date as the date box takes it (local time): 2026-11-07.
  function ymd(d) {
    function two(n) { return (n < 10 ? '0' : '') + n; }
    return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate());
  }

  function render(container) {
    containerRef = container;
    state = { page: 1, pageSize: 50, action: '', search: '', from: '', to: '' };
    container.innerHTML =
      '<div class="access-card">' +
        '<div class="access-card-title">Activity Log</div>' +
        '<div class="access-card-sub">Newest first. Filter by text, action or date; Export CSV downloads every entry the filters find.</div>' +
        '<div class="access-toolbar acc-act-tools">' +
          '<input type="text" class="access-input" id="acc-act-search" placeholder="Search username, action, table, record, details…" style="flex:1; min-width:200px;">' +
          '<select class="access-input" id="acc-act-action" style="min-width:200px;"><option value="">All actions</option></select>' +
          '<label class="acc-act-date">From <input type="date" class="access-input" id="acc-act-from"></label>' +
          '<label class="acc-act-date">To <input type="date" class="access-input" id="acc-act-to"></label>' +
          '<button type="button" class="access-btn" data-range="today">Today</button>' +
          '<button type="button" class="access-btn" data-range="7">Last 7 days</button>' +
          '<button type="button" class="access-btn" data-range="clear">Clear</button>' +
          '<button type="button" class="access-btn" id="acc-act-refresh">Refresh</button>' +
          '<button type="button" class="access-btn primary" id="acc-act-export">Export CSV</button>' +
        '</div>' +
        '<div class="access-table-wrap fill" id="acc-act-grid"></div>' +
        '<div class="access-pagination" id="acc-act-pager"></div>' +
      '</div>';

    var searchEl = container.querySelector('#acc-act-search');
    var actionEl = container.querySelector('#acc-act-action');
    var fromEl = container.querySelector('#acc-act-from');
    var toEl = container.querySelector('#acc-act-to');

    function apply() {
      state.search = searchEl.value.trim();
      state.action = actionEl.value;
      state.from = fromEl.value;
      state.to = toEl.value;
      // A range given backwards is read the right way round.
      if (state.from && state.to && state.from > state.to) {
        var t = state.from; state.from = state.to; state.to = t;
        fromEl.value = state.from; toEl.value = state.to;
      }
      state.page = 1;
      load();
    }
    var timer = null;
    searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(apply, 300); });
    actionEl.addEventListener('change', apply);
    fromEl.addEventListener('change', apply);
    toEl.addEventListener('change', apply);
    Array.prototype.forEach.call(container.querySelectorAll('[data-range]'), function (btn) {
      btn.addEventListener('click', function () {
        var r = btn.getAttribute('data-range');
        var today = new Date();
        if (r === 'clear') {
          fromEl.value = ''; toEl.value = ''; searchEl.value = ''; actionEl.value = '';
        } else {
          var start = new Date(today);
          if (r === '7') start.setDate(today.getDate() - 6);
          fromEl.value = ymd(start); toEl.value = ymd(today);
        }
        apply();
      });
    });
    container.querySelector('#acc-act-refresh').addEventListener('click', function () { state.page = 1; load(); });
    container.querySelector('#acc-act-export').addEventListener('click', function () {
      var q = ['action', 'search', 'from', 'to'].filter(function (k) { return state[k]; })
        .map(function (k) { return k + '=' + encodeURIComponent(state[k]); }).join('&');
      // Through AccessAPI.download: asks for the password first when needed (step-up).
      window.AccessAPI.download('/api/access/activity/export' + (q ? '?' + q : ''));
    });

    load();
  }

  function load() {
    if (!containerRef) return;
    var gridEl = containerRef.querySelector('#acc-act-grid');
    var pagerEl = containerRef.querySelector('#acc-act-pager');
    if (!gridEl) return;

    gridEl.innerHTML = '<div class="access-empty-state">Loading…</div>';

    window.AccessAPI.get('/api/access/activity/list', {
      page: state.page, pageSize: state.pageSize, action: state.action, search: state.search, from: state.from, to: state.to
    }).then(function (data) {
      if (!data || !data.success) {
        gridEl.innerHTML = '<div class="access-empty-state">Could not load the activity log.</div>';
        return;
      }
      fillActions(data.actions || []);
      renderGrid(data, gridEl, pagerEl);
    }).catch(function () {
      gridEl.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  // The action list: what the log holds, the one chosen kept.
  function fillActions(actions) {
    var el = containerRef && containerRef.querySelector('#acc-act-action');
    if (!el) return;
    var have = Array.prototype.map.call(el.options, function (o) { return o.value; }).slice(1);
    if (have.join('|') === actions.join('|')) return;
    el.innerHTML = '<option value="">All actions</option>' + actions.map(function (a) {
      return '<option value="' + escapeHtml(a) + '"' + (a === state.action ? ' selected' : '') + '>' + escapeHtml(a) + '</option>';
    }).join('');
  }

  function renderGrid(data, gridEl, pagerEl) {
    if (!data.rows || !data.rows.length) {
      var filtered = state.search || state.action || state.from || state.to;
      gridEl.innerHTML = '<div class="access-empty-state">' + (filtered ? 'No entries match these filters.' : 'No activity recorded yet.') + '</div>';
      pagerEl.innerHTML = '';
      return;
    }

    var html = '<table class="access-table"><thead><tr><th>Time</th><th>User</th><th>Role</th><th>Action</th><th>Table</th><th>Record</th><th>IP</th><th>Details</th></tr></thead><tbody>';
    data.rows.forEach(function (r) {
      html += '<tr>' +
        '<td>' + escapeHtml(r.created_at) + '</td>' +
        '<td>' + escapeHtml(r.username || '—') + '</td>' +
        '<td>' + escapeHtml(r.role || '—') + '</td>' +
        '<td>' + escapeHtml(r.action) + '</td>' +
        '<td>' + escapeHtml(r.table_name || '—') + '</td>' +
        '<td>' + escapeHtml(r.record_id || '—') + '</td>' +
        '<td>' + escapeHtml(r.ip_address || '—') + '</td>' +
        '<td' + (r.details ? ' title="' + escapeHtml(JSON.stringify(r.details)) + '"' : '') + '>'
          + escapeHtml(detailsText(r.details) || '—') + '</td>' +
      '</tr>';
    });
    html += '</tbody></table>';
    gridEl.innerHTML = html;

    var totalPages = Math.max(1, Math.ceil(data.total / data.pageSize));
    pagerEl.innerHTML = '';
    var prevBtn = document.createElement('button');
    prevBtn.type = 'button'; prevBtn.className = 'access-btn'; prevBtn.textContent = 'Prev';
    prevBtn.disabled = state.page <= 1;
    prevBtn.addEventListener('click', function () { state.page = Math.max(1, state.page - 1); load(); });

    var nextBtn = document.createElement('button');
    nextBtn.type = 'button'; nextBtn.className = 'access-btn'; nextBtn.textContent = 'Next';
    nextBtn.disabled = state.page >= totalPages;
    nextBtn.addEventListener('click', function () { state.page = Math.min(totalPages, state.page + 1); load(); });

    var info = document.createElement('span');
    info.textContent = 'Page ' + state.page + ' of ' + totalPages + ' (' + data.total + ' entries)';

    pagerEl.appendChild(prevBtn);
    pagerEl.appendChild(info);
    pagerEl.appendChild(nextBtn);
  }

  // The stored details are JSON ({"fields":["heading"]}); the Details column
  // reads them out as a plain sentence instead ("Changed heading"). Keys
  // every action shares get their own wording; any other key falls back to
  // "Label: value", with lists joined by commas, so a new kind of entry
  // still reads as text. The raw JSON stays on the cell's tooltip.
  function detailsText(d) {
    if (d === null || d === undefined || d === '') return '';
    if (typeof d === 'string') {
      try { d = JSON.parse(d); } catch (e) { return d; }
    }
    if (typeof d !== 'object') return String(d);

    var parts = [];
    var used = {};
    function take(key) { used[key] = true; return d[key]; }
    function has(key) { return d[key] !== undefined && d[key] !== null && d[key] !== ''; }

    if (has('attempt')) parts.push('Tried to ' + take('attempt'));
    // A user's permissions saved at once: what was granted, revoked, put back to the role.
    if (Array.isArray(d.changes) && d.changes.length && d.changes[0] && d.changes[0].tab_key !== undefined) {
      var by = { allow: [], deny: [], inherit: [] };
      take('changes').forEach(function (c) { if (by[c.mode]) by[c.mode].push(c.tab_key); });
      if (by.allow.length) parts.push('Granted ' + by.allow.join(', '));
      if (by.deny.length) parts.push('Revoked ' + by.deny.join(', '));
      if (by.inherit.length) parts.push('Back to role: ' + by.inherit.join(', '));
    }
    // Lookup lists (lookup_added / _updated / _removed): the value, and the
    // record whose save it came from.
    if (has('value')) parts.push('“' + take('value') + '”');
    if (has('from_record')) parts.push('from record #' + take('from_record'));
    if (has('fields')) {
      var f = take('fields');
      parts.push(Array.isArray(f) && f.length ? 'Changed ' + f.join(', ') : 'No fields changed');
    }
    if (has('vin')) parts.push('VIN ' + take('vin'));
    if (has('vfam')) parts.push('VFAM ' + take('vfam'));
    if (has('section')) parts.push('section ' + humanize(take('section')));
    if (has('sourceId')) parts.push('copied from record #' + take('sourceId'));
    if (has('year')) parts.push('year ' + take('year'));
    if (has('years')) parts.push('years ' + listText(take('years')));
    if (has('ids')) {
      var ids = take('ids');
      if (Array.isArray(ids)) {
        // A save of 40 trims lists the first few, not all 40.
        var shown = ids.slice(0, 5).map(function (id) { return '#' + id; }).join(', ');
        parts.push(ids.length + ' row' + (ids.length === 1 ? '' : 's')
          + (ids.length ? ' (' + shown + (ids.length > 5 ? ' and ' + (ids.length - 5) + ' more' : '') + ')' : ''));
      } else {
        parts.push('rows ' + ids);
      }
    }
    if (has('vinyear') || has('genfr') || has('gento')) {
      var span = [];
      if (has('vinyear')) span.push('VIN year ' + take('vinyear'));
      if (has('genfr') || has('gento')) span.push('generation ' + (take('genfr') || '?') + '–' + (take('gento') || '?'));
      parts.push(span.join(', '));
    }
    if (has('updated') || has('deleted')) {
      parts.push((take('updated') || 0) + ' updated, ' + (take('deleted') || 0) + ' deleted');
    }
    if (has('from') || has('to')) parts.push('role ' + (take('from') || '—') + ' → ' + (take('to') || '—'));
    if (has('username')) parts.push('user ' + take('username'));
    if (has('user_id')) parts.push('user #' + take('user_id'));
    if (has('role')) parts.push('role ' + take('role'));
    if (has('tab_key')) parts.push('tab ' + take('tab_key'));
    if (d.allowed !== undefined) parts.push(take('allowed') ? 'allowed' : 'not allowed');
    if (has('door')) parts.push(take('door') === 'access' ? 'on the admin console' : 'on the workflow console');
    if (has('ua')) parts.push(deviceSummary(take('ua')));
    if (has('file')) parts.push('file ' + take('file'));
    if (has('method')) parts.push('via ' + take('method'));
    if (has('rows')) parts.push(take('rows') + ' rows');
    if (has('message')) parts.push('message “' + take('message') + '”');
    if (has('ended')) parts.push(take('ended') + ' session' + (Number(d.ended) === 1 ? '' : 's') + ' ended');
    if (has('reason')) parts.push('reason: ' + humanize(take('reason')).toLowerCase());
    if (has('by')) parts.push('by ' + take('by'));

    Object.keys(d).forEach(function (k) {
      if (used[k] || d[k] === null || d[k] === undefined || d[k] === '') return;
      parts.push(humanize(k) + ': ' + valueText(d[k]));
    });
    var text = parts.join(' · ');
    return text.charAt(0).toUpperCase() + text.slice(1);
  }

  function valueText(v) {
    if (Array.isArray(v)) return listText(v);
    if (v && typeof v === 'object') {
      return Object.keys(v).map(function (k) { return humanize(k) + ' ' + valueText(v[k]); }).join(', ');
    }
    if (v === true) return 'yes';
    if (v === false) return 'no';
    return String(v);
  }

  function listText(v) {
    return Array.isArray(v) ? v.map(valueText).join(', ') : String(v);
  }

  // session_id -> "Session id", sourceId -> "Source id".
  function humanize(key) {
    var s = String(key).replace(/([a-z])([A-Z])/g, '$1 $2').replace(/[_-]+/g, ' ').trim().toLowerCase();
    return s.charAt(0).toUpperCase() + s.slice(1);
  }

  // "Chrome on Windows" out of a full user-agent string — enough to tell one
  // device from another without the whole string.
  function deviceSummary(ua) {
    ua = String(ua || '');
    var browser = /Edg\//.test(ua) ? 'Edge'
      : /OPR\/|Opera/.test(ua) ? 'Opera'
      : /Firefox\//.test(ua) ? 'Firefox'
      : /Chrome\//.test(ua) ? 'Chrome'
      : /Safari\//.test(ua) ? 'Safari'
      : 'a browser';
    var os = /Windows/.test(ua) ? 'Windows'
      : /Android/.test(ua) ? 'Android'
      : /iPhone|iPad|iPod/.test(ua) ? 'iOS'
      : /Mac OS X|Macintosh/.test(ua) ? 'macOS'
      : /Linux/.test(ua) ? 'Linux'
      : 'an unknown device';
    return browser + ' on ' + os;
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  window.AccessActivity = { render: render, refresh: load };
})();
