/* Backup tab.
 *
 *   Back up now      SQL (every table, to restore from), Excel (every table on
 *                    its own sheet) or both. Runs in steps (BackupJob), each a
 *                    request of about a second, so the bar shows real progress:
 *                    the table in hand, rows done, time taken and left.
 *   Scheduled        every 30 minutes / day / week / month / 3 or 6 months,
 *                    run by the server's cron (access/cron/backup-runner.php),
 *                    keeping the last N. Says whether that cron is running.
 *   History          every backup file, SQL or Excel, by whom or which schedule.
 *   Password         every backup is a ZIP locked (AES-256) with the password
 *                    typed for it, or the schedule's (kept encrypted on the
 *                    server). Without it the ZIP cannot be opened.
 */
(function () {
  'use strict';

  var backupRef = null;    // Backup Manager
  var schedRef = null;     // Scheduler Manager
  var monRef = null;       // Monitoring
  var job = null;          // { id, cancelled } while a backup runs
  var historyType = '';    // '' | 'sql' | 'xlsx'
  var schedData = null;
  var nowPass = null;     // reads the Back up now password boxes

  var FORMATS = [
    { key: 'sql', title: 'Database (.sql)', icon: '&#128451;', text: 'Every table, structure and rows. The copy to restore the system from.' },
    { key: 'xlsx', title: 'Excel (.xlsx)', icon: '&#128202;', text: 'Every table on its own sheet, with a summary, to read or share. Passwords and sign-in secrets are left out.' },
    { key: 'both', title: 'Both', icon: '&#128230;', text: 'The .sql and the Excel file, from one pass over the data.' }
  ];

  /**
   * One of the Interface Manager's sub-tabs (2026-12-09):
   *   backup     Backup Manager: back up now, and the backup ZIPs;
   *   scheduler  Scheduler Manager: the schedules, the cron and the queue;
   *   monitor    Monitoring: last / next backup, storage, failures, restore.
   */
  function render(container, section) {
    section = section || 'backup';
    if (section === 'scheduler') { renderScheduler(container); return; }
    if (section === 'monitor') { renderMonitor(container); return; }
    backupRef = container;
    container.innerHTML =
      '<div class="access-card bk-now">' +
        '<div class="access-card-title">Back up now</div>' +
        '<div class="access-card-sub">Every table in the database is backed up into one ZIP, locked with the password you give it. Choose the kind of file, set the password, then start.</div>' +
        '<div class="bk-formats" role="radiogroup" aria-label="What to back up">' +
          FORMATS.map(function (f, i) {
            return '<label class="bk-format' + (i === 0 ? ' is-on' : '') + '">' +
              '<input type="radio" name="bk-format" value="' + f.key + '"' + (i === 0 ? ' checked' : '') + '>' +
              '<span class="bk-format-icon" aria-hidden="true">' + f.icon + '</span>' +
              '<span class="bk-format-title">' + f.title + '</span>' +
              '<span class="bk-format-text">' + f.text + '</span>' +
            '</label>';
          }).join('') +
        '</div>' +
        '<div class="bk-pass">' + passwordHtml('bk-now', false) + '</div>' +
        '<p class="im-err" id="bk-now-err" role="alert" hidden></p>' +
        '<div class="bk-actions"><button type="button" class="access-btn primary bk-start" id="bk-start">Start backup</button></div>' +
        '<div class="bk-progress" id="bk-progress" hidden></div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div class="access-card-title">Backup history</div>' +
          '<div class="bk-chips" id="bk-chips">' +
            '<button type="button" class="bk-chip is-on" data-type="">All</button>' +
            '<button type="button" class="bk-chip" data-type="sql">SQL</button>' +
            '<button type="button" class="bk-chip" data-type="xlsx">Excel</button>' +
            '<button type="button" class="bk-chip" data-type="both">SQL + Excel</button>' +
          '</div>' +
        '</div>' +
        '<div class="access-table-wrap fill" id="acc-backup-list"></div>' +
      '</div>';

    Array.prototype.forEach.call(container.querySelectorAll('input[name="bk-format"]'), function (r) {
      r.addEventListener('change', function () {
        Array.prototype.forEach.call(container.querySelectorAll('.bk-format'), function (l) {
          l.classList.toggle('is-on', l.querySelector('input').checked);
        });
      });
    });
    nowPass = wireMeter(container, 'bk-now');
    container.querySelector('#bk-start').addEventListener('click', startBackup);
    Array.prototype.forEach.call(container.querySelectorAll('.bk-chip'), function (c) {
      c.addEventListener('click', function () {
        historyType = c.getAttribute('data-type');
        Array.prototype.forEach.call(container.querySelectorAll('.bk-chip'), function (x) { x.classList.toggle('is-on', x === c); });
        loadList();
      });
    });
    if (!schedData) loadSchedules();   // the schedule names in the history
    loadList();
  }

  function renderScheduler(container) {
    schedRef = container;
    container.innerHTML =
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div><div class="access-card-title">Scheduled backups</div>' +
          '<div class="access-card-sub" style="margin-bottom:0;">Backups that run by themselves in the background, keeping only the newest ones. They are carried on after users save their work and by the server’s cron; users never see them.</div></div>' +
          '<button type="button" class="access-btn primary" id="bk-sched-add">&#65291; Add schedule</button>' +
        '</div>' +
        '<div id="bk-sched-health"></div>' +
        '<div class="access-table-wrap" id="bk-sched-list">' + window.AccessUI.loader('Loading schedules…') + '</div>' +
      '</div>';
    container.querySelector('#bk-sched-add').addEventListener('click', function () { openSchedule(null); });
    loadSchedules();
  }

  // ---- Back up now ------------------------------------------------------

  function chosenFormat() {
    var r = backupRef.querySelector('input[name="bk-format"]:checked');
    return r ? r.value : 'sql';
  }

  function setRunning(on) {
    var btn = backupRef.querySelector('#bk-start');
    btn.disabled = on;
    btn.textContent = on ? 'Backing up…' : 'Start backup';
    Array.prototype.forEach.call(backupRef.querySelectorAll('input[name="bk-format"], .bk-pass input'), function (r) { r.disabled = on; });
  }

  function warnLeave(e) { e.preventDefault(); e.returnValue = ''; }

  function startBackup() {
    if (job) return;
    var format = chosenFormat();
    var errEl = backupRef.querySelector('#bk-now-err');
    var pw = nowPass();
    errEl.textContent = pw.problem; errEl.hidden = !pw.problem;
    if (pw.problem) { backupRef.querySelector('#bk-now-pw').focus(); return; }
    setRunning(true);
    paintProgress({ percent: 0, phase: 'start', tableCount: 0 }, format);
    window.addEventListener('beforeunload', warnLeave);
    window.AccessAPI.post('/api/access/backup/start', { format: format, password: pw.pw, password_confirm: pw.pw2 }).then(function (res) {
      if (!res || !res.success) { fail((res && res.message) || 'The backup could not start.'); return; }
      clearPass(backupRef, 'bk-now');
      job = { id: res.progress.id, format: format, cancelled: false, startedAt: Date.now() };
      paintProgress(res.progress, format);
      next();
    }).catch(function () { fail('Could not reach the server.'); });
  }

  function next() {
    if (!job || job.cancelled) return;
    window.AccessAPI.post('/api/access/backup/step', { job: job.id }).then(function (res) {
      if (!job || job.cancelled) return;
      if (!res || !res.success) { fail((res && res.message) || 'The backup stopped.'); return; }
      paintProgress(res.progress, job.format);
      if (res.progress.done) { finished(res.progress); return; }
      next();
    }).catch(function () { fail('Lost contact with the server — the backup stopped.'); });
  }

  function cancelBackup() {
    if (!job) return;
    var id = job.id;
    job.cancelled = true;
    window.AccessAPI.post('/api/access/backup/cancel', { job: id });
    end();
    var box = backupRef.querySelector('#bk-progress');
    box.innerHTML = '<div class="bk-result is-cancelled">Backup cancelled — nothing was saved.</div>';
  }

  function end() {
    job = null;
    window.removeEventListener('beforeunload', warnLeave);
    if (backupRef) setRunning(false);
  }

  function fail(message) {
    end();
    var box = backupRef.querySelector('#bk-progress');
    box.hidden = false;
    box.innerHTML = '<div class="bk-result is-failed"><strong>Backup failed.</strong> ' + escapeHtml(message) + '</div>';
    window.AccessToast.error('Backup Failed', escapeHtml(message));
  }

  function finished(p) {
    end();
    var box = backupRef.querySelector('#bk-progress');
    box.innerHTML = '<div class="bk-bar"><div class="bk-bar-fill is-done" style="width:100%"></div></div>' +
      '<div class="bk-result is-done"><strong>Backup complete</strong> — ' + fmtNum(p.rowsTotal) + ' rows from ' + p.tableCount + ' tables in ' + fmtTime(p.elapsed) + '. ' +
      '&#128274; The ZIP is locked with your password: keep it safe, it is not stored anywhere.' +
      '<div class="bk-files">' + (p.files || []).map(function (f) {
        return '<button type="button" class="access-btn bk-dl" data-file="' + escapeHtml(f) + '">&#11015; ' + escapeHtml(f) + '</button>';
      }).join('') + '</div></div>';
    wireDownloads(box);
    window.AccessToast.success('Backup Complete', (p.files || []).map(escapeHtml).join(', '));
    loadList();
  }

  function paintProgress(p, format) {
    var box = backupRef.querySelector('#bk-progress');
    box.hidden = false;
    var pct = Math.max(0, Math.min(100, p.percent || 0));
    var line;
    if (p.phase === 'start') line = 'Counting the tables…';
    else if (p.phase === 'finish' || (pct >= 99 && !p.done)) line = format === 'sql' ? 'Writing the file…' : 'Building the Excel file…';
    else if (p.table) line = 'Table ' + p.tableIndex + ' of ' + p.tableCount + ': <strong>' + escapeHtml(p.table) + '</strong> — ' + fmtNum(p.tableDone) + ' of ' + fmtNum(p.tableRows) + ' rows';
    else line = 'Finishing…';
    var left = '';
    if (pct > 3 && pct < 100 && p.elapsed) {
      left = ' · about ' + fmtTime(p.elapsed * (100 - pct) / pct) + ' left';
    }
    box.innerHTML =
      '<div class="bk-progress-head"><span class="bk-pct">' + pct + '%</span>' +
        '<span class="bk-progress-title">' + (pct >= 100 ? 'Done' : 'Backing up ' + (format === 'both' ? 'SQL + Excel' : format === 'xlsx' ? 'to Excel' : 'the database')) + '</span>' +
        (pct < 100 ? '<button type="button" class="access-btn bk-cancel">Cancel</button>' : '') + '</div>' +
      '<div class="bk-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '"><div class="bk-bar-fill" style="width:' + pct + '%"></div></div>' +
      '<div class="bk-progress-line">' + line + '</div>' +
      '<div class="bk-progress-meta">' + (p.rowsTotal ? fmtNum(p.rowsDone) + ' of ' + fmtNum(p.rowsTotal) + ' rows · ' : '') +
        (p.elapsed != null ? fmtTime(p.elapsed) + ' so far' : '') + left + '</div>';
    var c = box.querySelector('.bk-cancel');
    if (c) c.addEventListener('click', cancelBackup);
  }

  // ---- Scheduled backups ----------------------------------------------

  function loadSchedules() {
    window.AccessAPI.get('/api/access/backup/schedules').then(function (d) {
      if (!d || !d.success) {
        if (schedRef) schedRef.querySelector('#bk-sched-list').innerHTML = '<div class="access-empty-state">Could not load the schedules.</div>';
        return;
      }
      schedData = d;
      if (schedRef) { paintHealth(d); paintSchedules(d); }
    }).catch(function () {
      if (schedRef) schedRef.querySelector('#bk-sched-list').innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  function paintHealth(d) {
    var el = schedRef.querySelector('#bk-sched-health');
    var hb = d.heartbeat;
    var nowTs = Date.parse(String(d.now).replace(' ', 'T'));
    var ago = hb ? Math.max(0, Math.round((nowTs - Date.parse(String(hb.at).replace(' ', 'T'))) / 60000)) : null;
    var ok = ago !== null && ago <= 15;
    var cls = ago === null ? 'is-bad' : (ok ? 'is-ok' : 'is-warn');
    var text = ago === null
      ? '<strong>The scheduler has never run on this server.</strong> Schedules will not run until the cron job below is added (cPanel → Cron Jobs, every 5 minutes).'
      : ok ? 'Scheduler running — last checked ' + (ago < 1 ? 'just now' : ago + ' min ago') + '.'
        : '<strong>The scheduler last checked ' + fmtAgo(ago) + '.</strong> Is the cron job below still there?';
    el.innerHTML = '<div class="bk-health ' + cls + '"><span class="bk-dot" aria-hidden="true"></span><div>' + text +
      (ok ? '' : '<div class="bk-cron"><code id="bk-cron-line">' + escapeHtml(d.cron) + '</code>' +
        '<button type="button" class="access-btn" id="bk-cron-copy">Copy</button></div>') +
      '<div class="bk-tz">Times are the server’s (' + escapeHtml(d.timezone) + ').</div></div></div>';
    var copy = el.querySelector('#bk-cron-copy');
    if (copy) copy.addEventListener('click', function () {
      var t = d.cron;
      (navigator.clipboard && window.isSecureContext ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () {
        window.AccessToast.success('Copied', 'The cron line is on the clipboard.');
      }).catch(function () {
        var r = document.createRange(); r.selectNodeContents(el.querySelector('#bk-cron-line'));
        var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
        window.AccessToast.info('Selected', 'Press Ctrl+C / ⌘C to copy.');
      });
    });
  }

  function formatLabel(f) { return f === 'both' ? 'SQL + Excel' : f === 'xlsx' ? 'Excel' : 'SQL'; }

  function paintSchedules(d) {
    var el = schedRef.querySelector('#bk-sched-list');
    if (!d.schedules.length) {
      el.innerHTML = '<div class="access-empty-state">No schedules yet. Add one to back up every 30 minutes, day, week, month, 3 or 6 months.</div>';
      return;
    }
    el.innerHTML = '<table class="access-table"><thead><tr><th>On</th><th>Name</th><th>How often</th><th>Backs up</th><th>Keeps</th><th>Next run</th><th>Last run</th><th></th></tr></thead><tbody>' +
      d.schedules.map(function (s) {
        var last = s.last_run_at
          ? '<span class="bk-status ' + (s.last_status === 'ok' ? 'is-ok' : 'is-bad') + '" title="' + escapeHtml(s.last_message || '') + '">' +
            (s.last_status === 'ok' ? '&#10003;' : '&#10005;') + ' ' + escapeHtml(s.last_run_at) + '</span>'
          : (s.running_since ? '<span class="bk-status is-run">Running…</span>' : '<span class="access-card-sub" style="margin:0;">Not yet</span>');
        return '<tr' + (s.enabled ? '' : ' class="bk-off"') + '>' +
          '<td><label class="bk-switch"><input type="checkbox" class="bk-toggle" data-id="' + s.id + '"' + (s.enabled ? ' checked' : '') + '><span></span></label></td>' +
          '<td><strong>' + escapeHtml(s.name) + '</strong>' + (s.has_password ? ' <span title="Its backups are locked with a password">&#128274;</span>' : ' <span class="bk-status is-bad" title="Edit it and set a password, or it will not run">needs a password</span>') + '</td>' +
          '<td>' + escapeHtml(s.interval_label) + '</td>' +
          '<td>' + formatLabel(s.format) + '</td>' +
          '<td>' + (s.keep_last ? 'last ' + s.keep_last : 'all') + '</td>' +
          '<td>' + (s.enabled ? escapeHtml(String(s.next_run_at).slice(0, 16)) : '<span class="access-card-sub" style="margin:0;">paused</span>') + '</td>' +
          '<td>' + last + '</td>' +
          '<td><div class="access-row-actions">' +
            '<button type="button" class="access-icon-btn bk-edit" data-id="' + s.id + '" title="Edit">&#9998;</button>' +
            '<button type="button" class="access-icon-btn danger bk-del" data-id="' + s.id + '" title="Delete schedule">&#128465;</button>' +
          '</div></td></tr>';
      }).join('') + '</tbody></table>';

    Array.prototype.forEach.call(el.querySelectorAll('.bk-toggle'), function (cb) {
      cb.addEventListener('change', function () {
        window.AccessAPI.post('/api/access/backup/schedule-save', { id: cb.dataset.id, toggle: cb.checked ? 1 : 0 }).then(function (res) {
          if (res && res.success) { window.AccessToast.success(cb.checked ? 'Schedule On' : 'Schedule Paused', ''); loadSchedules(); }
          else { cb.checked = !cb.checked; window.AccessToast.error('Not Changed', escapeHtml((res && res.message) || '')); }
        });
      });
    });
    Array.prototype.forEach.call(el.querySelectorAll('.bk-edit'), function (b) {
      b.addEventListener('click', function () {
        openSchedule(d.schedules.find(function (s) { return String(s.id) === b.dataset.id; }));
      });
    });
    Array.prototype.forEach.call(el.querySelectorAll('.bk-del'), function (b) {
      b.addEventListener('click', function () {
        var s = d.schedules.find(function (x) { return String(x.id) === b.dataset.id; });
        window.AccessModal.confirm({
          title: 'Delete this schedule?',
          message: '<b>' + escapeHtml(s.name) + '</b> stops running. The backups it already made stay in the history.',
          confirmLabel: 'Delete', danger: true
        }).then(function (yes) {
          if (!yes) return;
          window.AccessAPI.post('/api/access/backup/schedule-delete', { id: s.id }).then(function (res) {
            if (res && res.success) { window.AccessToast.success('Schedule Deleted', ''); loadSchedules(); }
            else window.AccessToast.error('Not Deleted', escapeHtml((res && res.message) || ''));
          });
        });
      });
    });
  }

  function two(n) { return (n < 10 ? '0' : '') + n; }
  function localInput(d) { return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + 'T' + two(d.getHours()) + ':' + two(d.getMinutes()); }

  function openSchedule(s) {
    var intervals = (schedData && schedData.intervals) || [];
    var start;
    if (s) start = String(s.anchor_at).replace(' ', 'T').slice(0, 16);
    else { var t = new Date(); t.setDate(t.getDate() + 1); t.setHours(2, 0, 0, 0); start = localInput(t); }
    var modal = window.AccessModal.open({
      title: s ? 'Edit schedule' : 'Add schedule',
      sub: 'Every table is backed up each time. The times are the server’s (' + escapeHtml((schedData && schedData.timezone) || '') + ').',
      sticky: true,
      bodyHtml:
        '<div class="access-modal-field"><label>How often</label><select id="bk-f-interval">' +
          intervals.map(function (i) { return '<option value="' + i.key + '"' + (s && s.interval_key === i.key ? ' selected' : (!s && i.key === '1day' ? ' selected' : '')) + '>' + escapeHtml(i.label) + '</option>'; }).join('') +
        '</select></div>' +
        '<div class="bk-help">Every 5 minutes makes about 288 backups a day: keep the newest few (e.g. 12).</div>' +
        '<div class="access-modal-field"><label>Back up as</label><select id="bk-f-format">' +
          FORMATS.map(function (f) { return '<option value="' + f.key + '"' + (s && s.format === f.key ? ' selected' : '') + '>' + f.title + '</option>'; }).join('') +
        '</select></div>' +
        '<div class="access-modal-field"><label>First backup</label><input type="datetime-local" id="bk-f-start" value="' + escapeHtml(start) + '">' +
          '<div class="bk-help">Each backup after it comes at the same time of day (and day of the month).</div></div>' +
        '<div class="access-modal-field"><label>Keep the newest</label><input type="number" id="bk-f-keep" min="0" max="1000" value="' + (s ? s.keep_last : 10) + '">' +
          '<div class="bk-help">Older backups of this schedule are deleted. 0 keeps them all.</div></div>' +
        '<div class="access-modal-field"><label>Name (optional)</label><input type="text" id="bk-f-name" maxlength="80" value="' + escapeHtml(s ? s.name : '') + '" placeholder="e.g. Nightly SQL"></div>' +
        '<div class="access-modal-field"><label>ZIP password</label>' +
          (s && s.has_password ? '<div class="bk-help">This schedule has a password. Leave these blank to keep it, or type a new one for its next backups.</div>' : '') +
          passwordHtml('bk-f', true) + '</div>' +
        '<label class="bk-check"><input type="checkbox" id="bk-f-on"' + (!s || s.enabled ? ' checked' : '') + '> Switched on</label>' +
        '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="save">Save</button>'
    });
    var el = modal.el;
    var readPass = wireMeter(el, 'bk-f');
    el.querySelector('[data-act="cancel"]').addEventListener('click', modal.close);
    el.querySelector('[data-act="save"]').addEventListener('click', function () {
      var btn = this;
      var pw = readPass();
      var keep = s && s.has_password && !pw.pw && !pw.pw2;
      var errEl = el.querySelector('.im-err');
      var problem = keep ? '' : pw.problem;
      errEl.textContent = problem; errEl.hidden = !problem;
      if (problem) return;
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessAPI.post('/api/access/backup/schedule-save', {
        id: s ? s.id : 0,
        interval_key: el.querySelector('#bk-f-interval').value,
        format: el.querySelector('#bk-f-format').value,
        start_at: el.querySelector('#bk-f-start').value,
        keep_last: el.querySelector('#bk-f-keep').value,
        name: el.querySelector('#bk-f-name').value,
        enabled: el.querySelector('#bk-f-on').checked ? 1 : 0,
        password: keep ? '' : pw.pw,
        password_confirm: keep ? '' : pw.pw2
      }).then(function (res) {
        window.AccessUI.setBtnLoading(btn, false);
        if (res && res.success) {
          window.AccessToast.success('Schedule Saved', '');
          modal.close();
          loadSchedules();
        } else {
          window.AccessToast.error('Not Saved', escapeHtml((res && res.message) || 'The server refused it.'));
        }
      }).catch(function () {
        window.AccessUI.setBtnLoading(btn, false);
        window.AccessToast.error('Not Saved', 'Could not reach the server.');
      });
    });
  }

  // ---- History ---------------------------------------------------------

  function loadList() {
    if (!backupRef) return;
    var listEl = backupRef.querySelector('#acc-backup-list');
    listEl.innerHTML = window.AccessUI.loader('Loading…');

    window.AccessAPI.get('/api/access/backup/list').then(function (data) {
      var all = (data && data.success && data.backups) || [];
      var rows = all.filter(function (b) { return !historyType || b.type === historyType; });
      if (!rows.length) {
        listEl.innerHTML = '<div class="access-empty-state">' + (all.length ? 'No ' + formatLabel(historyType) + ' backups.' : 'No backups yet.') + '</div>';
        return;
      }
      var names = {};
      ((schedData && schedData.schedules) || []).forEach(function (s) { names[s.id] = s.name; });
      var html = '<table class="access-table"><thead><tr><th>File</th><th>Type</th><th>Size</th><th>Made</th><th>By</th><th></th></tr></thead><tbody>';
      rows.forEach(function (b) {
        var by = b.schedule_id ? 'Schedule: ' + (names[b.schedule_id] || '#' + b.schedule_id) : (b.triggered_by || '—');
        html += '<tr><td>' + (b.locked ? '<span title="A ZIP locked with its backup password">&#128274;</span> ' : '<span title="An older backup, not password protected">&#128275;</span> ') + escapeHtml(b.file) + '</td>' +
          '<td><span class="bk-type is-' + b.type + '">' + formatLabel(b.type) + '</span></td>' +
          '<td>' + escapeHtml(b.size_fmt) + '</td><td>' + escapeHtml(b.created_at) + '</td><td>' + escapeHtml(by) + '</td>' +
          '<td><div class="access-row-actions">' +
          '<button type="button" class="access-btn bk-dl" data-file="' + escapeHtml(b.file) + '">Download</button>' +
          '<button type="button" class="access-icon-btn danger acc-bk-del" data-file="' + escapeHtml(b.file) + '" title="Delete backup">&#128465;</button>' +
          '</div></td></tr>';
      });
      html += '</tbody></table>';
      listEl.innerHTML = html;
      wireDownloads(listEl);

      Array.prototype.forEach.call(listEl.querySelectorAll('.acc-bk-del'), function (btn) {
        btn.addEventListener('click', function () {
          var file = btn.dataset.file;
          window.AccessModal.confirm({
            title: 'Delete backup?',
            message: 'This permanently deletes <b>' + escapeHtml(file) + '</b> from disk. This cannot be undone.',
            confirmLabel: 'Delete',
            danger: true
          }).then(function (ok) {
            if (!ok) return;
            window.AccessAPI.post('/api/access/backup/delete', { file: file }).then(function (res) {
              if (res && res.success) {
                window.AccessToast.success('Backup Deleted', res.message || 'Deleted.');
                loadList();
              } else {
                window.AccessToast.error('Delete Failed', (res && res.message) || 'Could not delete backup.');
              }
            }).catch(function () {
              window.AccessToast.error('Delete Failed', 'Could not reach the server.');
            });
          });
        });
      });
    }).catch(function () {
      listEl.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  function wireDownloads(root) {
    Array.prototype.forEach.call(root.querySelectorAll('.bk-dl'), function (btn) {
      btn.addEventListener('click', function () {
        window.AccessAPI.download('/api/access/backup/download', { file: btn.dataset.file });
      });
    });
  }

  // ---- Monitoring (2026-12-09) -------------------------------------------

  function renderMonitor(container) {
    monRef = container;
    container.innerHTML =
      '<div class="bk-mon-grid" id="bk-mon-tiles">' + window.AccessUI.loader('Loading…') + '</div>' +
      '<div class="access-card"><div class="access-card-title">Background backups</div><div id="bk-mon-run"></div></div>' +
      '<div class="access-card"><div class="access-card-title">Backup failures</div><div class="access-table-wrap" id="bk-mon-fail"></div></div>' +
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div><div class="access-card-title">Restore</div>' +
          '<div class="access-card-sub" style="margin-bottom:0;">Put tables back from a backup ZIP. The tables replaced are set aside first, so a restore can be undone.</div></div>' +
          '<button type="button" class="access-btn" id="bk-mon-upload">&#11014; Upload a backup ZIP</button>' +
        '</div>' +
        '<div class="access-table-wrap" id="bk-mon-files"></div>' +
        '<div class="access-card-title" style="margin-top:14px;">Restores done</div>' +
        '<div class="access-table-wrap" id="bk-mon-restores"></div>' +
      '</div>';
    container.querySelector('#bk-mon-upload').addEventListener('click', openUpload);
    loadMonitor();
  }

  function fmtBytes(n) {
    if (n == null) return '—';
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  }

  function tile(label, value, sub, cls) {
    return '<div class="access-card bk-tile' + (cls ? ' ' + cls : '') + '"><div class="bk-tile-label">' + label + '</div>' +
      '<div class="bk-tile-value">' + value + '</div>' + (sub ? '<div class="bk-tile-sub">' + sub + '</div>' : '') + '</div>';
  }

  function loadMonitor() {
    if (!monRef) return;
    Promise.all([window.AccessAPI.get('/api/access/backup/monitor'), window.AccessAPI.get('/api/access/backup/list')]).then(function (r) {
      var m = r[0], l = r[1];
      if (!m || !m.success) { monRef.querySelector('#bk-mon-tiles').innerHTML = '<div class="access-empty-state">Could not load.</div>'; return; }
      var free = m.storage.free;
      monRef.querySelector('#bk-mon-tiles').innerHTML =
        tile('Last backup', m.last ? escapeHtml(m.last.created_at) : 'None yet', m.last ? escapeHtml(m.last.file) : '') +
        tile('Next backup due', m.next ? escapeHtml(String(m.next.at).slice(0, 16)) : 'No schedule on', m.next ? escapeHtml(m.next.name) + (m.next.has_password ? '' : ' — <b>needs a password</b>') : '', m.next && !m.next.has_password ? 'is-bad' : '') +
        tile('Storage used', fmtBytes(m.storage.used), m.storage.count + ' backup file' + (m.storage.count === 1 ? '' : 's') + ' · ' + fmtBytes(free) + ' free on the disk', free != null && free < 1073741824 ? 'is-bad' : '') +
        tile('Failures', String(m.failures.length), m.failures.length ? 'Last: ' + escapeHtml(m.failures[0].at) : 'None recorded', m.failures.length ? 'is-warn' : '');

      var t = m.trigger || {}, hb = m.heartbeat;
      var modeText = t.mode === 'none'
        ? '<span class="bk-status is-bad">This server cannot work after answering a request</span> — backups run from the cron only.'
        : '<span class="bk-status is-ok">On</span> — a due backup is carried on for a few seconds after a user’s save (' + escapeHtml(t.mode) + ').';
      monRef.querySelector('#bk-mon-run').innerHTML =
        '<div class="bk-mon-line"><b>After saves:</b> ' + modeText + (t.last ? ' Last check ' + escapeHtml(t.last.at) + ' (' + escapeHtml(t.last.result) + ').' : '') + '</div>' +
        '<div class="bk-mon-line"><b>Cron:</b> ' + (hb ? 'last ran ' + escapeHtml(hb.at) + '.' : '<span class="bk-status is-bad">never ran on this server</span> (see Scheduler Manager).') + '</div>' +
        '<div class="bk-mon-line"><b>Now:</b> ' + (m.queue ? 'backing up for <b>' + escapeHtml(m.queue.schedule) + '</b>' + (m.queue.percent != null ? ' — ' + m.queue.percent + '%' : '') + (m.queue.table ? ' (' + escapeHtml(m.queue.table) + ')' : '') + ', started ' + escapeHtml(m.queue.started_at) + '.' : 'nothing running.') + '</div>' +
        (m.zip_aes ? '' : '<div class="bk-mon-line"><span class="bk-status is-bad">This server’s PHP cannot make AES ZIP files: backups will fail.</span></div>');

      monRef.querySelector('#bk-mon-fail').innerHTML = m.failures.length
        ? '<table class="access-table"><thead><tr><th>When</th><th>Schedule</th><th>What went wrong</th></tr></thead><tbody>' +
          m.failures.map(function (f) { return '<tr><td>' + escapeHtml(f.at) + '</td><td>' + escapeHtml(f.schedule || '—') + '</td><td>' + escapeHtml(f.message) + '</td></tr>'; }).join('') + '</tbody></table>'
        : '<div class="access-empty-state">No backup has failed.</div>';

      var files = ((l && l.backups) || []).filter(function (b) { return b.locked && b.type !== 'xlsx'; });
      var fEl = monRef.querySelector('#bk-mon-files');
      fEl.innerHTML = files.length
        ? '<table class="access-table"><thead><tr><th>Backup ZIP</th><th>Size</th><th>Made</th><th></th></tr></thead><tbody>' +
          files.map(function (b) {
            return '<tr><td>&#128274; ' + escapeHtml(b.file) + '</td><td>' + escapeHtml(b.size_fmt) + '</td><td>' + escapeHtml(b.created_at) + '</td>' +
              '<td><button type="button" class="access-btn sm bk-rs" data-file="' + escapeHtml(b.file) + '">Restore…</button></td></tr>';
          }).join('') + '</tbody></table>'
        : '<div class="access-empty-state">No password ZIP backup with an .sql file yet.</div>';
      Array.prototype.forEach.call(fEl.querySelectorAll('.bk-rs'), function (b) { b.addEventListener('click', function () { openRestore(b.dataset.file, null); }); });

      var rEl = monRef.querySelector('#bk-mon-restores');
      rEl.innerHTML = m.restores.length
        ? '<table class="access-table"><thead><tr><th>When</th><th>From</th><th>Tables</th><th>By</th><th>State</th><th></th></tr></thead><tbody>' +
          m.restores.map(function (r) {
            var st = r.status === 'restored' ? 'Can be undone until ' + escapeHtml(String(r.purge_after).slice(0, 16)) : r.status === 'undone' ? 'Undone' : 'Kept';
            return '<tr><td>' + escapeHtml(r.at) + '</td><td>' + escapeHtml(r.file) + '</td><td>' + escapeHtml(r.pairs.map(function (p) { return p.table; }).join(', ')) + '</td>' +
              '<td>' + escapeHtml(r.by) + '</td><td>' + st + '</td><td>' + (r.status === 'restored'
                ? '<div class="access-row-actions"><button type="button" class="access-btn sm bk-undo" data-stamp="' + r.stamp + '">Undo</button>' +
                  '<button type="button" class="access-btn sm danger bk-keep" data-stamp="' + r.stamp + '">Delete old copies</button></div>' : '') + '</td></tr>';
          }).join('') + '</tbody></table>'
        : '<div class="access-empty-state">No restore yet.</div>';
      Array.prototype.forEach.call(rEl.querySelectorAll('.bk-undo'), function (b) { b.addEventListener('click', function () { restoreStep('restore-undo', b.dataset.stamp, 'RESTORE', 'Undo this restore?', 'The tables it replaced are put back, and the restored ones are deleted.'); }); });
      Array.prototype.forEach.call(rEl.querySelectorAll('.bk-keep'), function (b) { b.addEventListener('click', function () { restoreStep('restore-purge', b.dataset.stamp, 'DELETE', 'Delete the old copies?', 'The tables this restore set aside are deleted for good. It can then no longer be undone.'); }); });
    }).catch(function () {
      monRef.querySelector('#bk-mon-tiles').innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  function restoreStep(action, stamp, word, title, text) {
    var modal = window.AccessModal.open({
      title: title, sticky: true,
      bodyHtml: '<p>' + text + '</p><label class="access-field-label">Type ' + word + ' to confirm<input type="text" class="access-input" id="bk-rs-word" autocomplete="off"></label><p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary danger" data-act="go">' + (word === 'DELETE' ? 'Delete' : 'Undo') + '</button>'
    });
    var el = modal.el;
    el.querySelector('[data-act="cancel"]').addEventListener('click', modal.close);
    el.querySelector('[data-act="go"]').addEventListener('click', function () {
      var btn = this;
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessAPI.post('/api/access/backup/' + action, { stamp: stamp, confirm_text: el.querySelector('#bk-rs-word').value }).then(function (res) {
        window.AccessUI.setBtnLoading(btn, false);
        if (res && res.success) { modal.close(); window.AccessToast.success('Done', ''); loadMonitor(); }
        else showModalErr(el, (res && res.message) || 'The server refused it.');
      }).catch(function () { window.AccessUI.setBtnLoading(btn, false); showModalErr(el, 'Could not reach the server.'); });
    });
  }

  function showModalErr(el, msg) { var e = el.querySelector('.im-err'); e.textContent = msg || ''; e.hidden = !msg; }

  function postForm(form) {
    var send = function () {
      return fetch(window.AccessAPI.getBaseUrl() + '/api/access/backup/restore-upload', { method: 'POST', credentials: 'same-origin', body: form })
        .then(function (r) { return r.json(); });
    };
    return send().then(function (d) {
      if (!d || !d.stepup_required) return d;
      return window.AccessAPI.confirmIdentity(d).then(function (ok) { return ok ? send() : { success: false, cancelled: true }; });
    });
  }

  function openUpload() {
    var modal = window.AccessModal.open({
      title: 'Upload a backup ZIP', sticky: true,
      sub: 'A password ZIP this app made (Backup Manager or a schedule). It is opened with its password and checked; nothing changes yet.',
      bodyHtml: '<label class="access-field-label">Backup ZIP<input type="file" class="access-input" id="bk-up-file" accept=".zip"></label>' +
        '<label class="access-field-label">Its password' + window.AccessKit.pwInput('bk-up-pw') + '</label><p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="go">Upload and check</button>'
    });
    var el = modal.el;
    el.querySelector('[data-act="cancel"]').addEventListener('click', modal.close);
    el.querySelector('[data-act="go"]').addEventListener('click', function () {
      var btn = this, f = el.querySelector('#bk-up-file').files[0], pw = el.querySelector('#bk-up-pw').value;
      if (!f) { showModalErr(el, 'Choose the backup ZIP.'); return; }
      if (!pw) { showModalErr(el, 'Enter its password.'); return; }
      var form = new FormData();
      form.append('backup', f);
      form.append('password', pw);
      form.append('csrf_token', window.ACCESS_CSRF_TOKEN || '');
      window.AccessUI.setBtnLoading(btn, true);
      postForm(form).then(function (res) {
        window.AccessUI.setBtnLoading(btn, false);
        if (!res || !res.success) { if (!(res && res.cancelled)) showModalErr(el, (res && res.message) || 'The backup could not be checked.'); return; }
        modal.close();
        loadMonitor();
        openRestore(res.file, { password: pw, tables: res.tables });
      }).catch(function () { window.AccessUI.setBtnLoading(btn, false); showModalErr(el, 'Could not reach the server.'); });
    });
  }

  /** Restore: password, then the tables (ATL's ticked), then RESTORE. */
  function openRestore(file, checked) {
    var modal = window.AccessModal.open({
      title: 'Restore from ' + file, wide: true, sticky: true,
      sub: 'The database is shared with the main site: only ATL’s own tables are ticked. The tables replaced are set aside, so this can be undone.',
      bodyHtml: '<div id="bk-rs-step1"' + (checked ? ' hidden' : '') + '><label class="access-field-label">The backup’s password' + window.AccessKit.pwInput('bk-rs-pw') + '</label></div>' +
        '<div id="bk-rs-step2"></div><p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="go">' + (checked ? 'Restore' : 'Open the backup') + '</button>'
    });
    var el = modal.el, password = checked ? checked.password : '', tables = checked ? checked.tables : null;
    el.querySelector('[data-act="cancel"]').addEventListener('click', modal.close);
    function paintTables() {
      el.querySelector('#bk-rs-step1').hidden = true;
      el.querySelector('[data-act="go"]').textContent = 'Restore';
      el.querySelector('#bk-rs-step2').innerHTML =
        '<div class="bk-rs-tools"><button type="button" class="access-btn sm" data-pick="atl">ATL tables</button><button type="button" class="access-btn sm" data-pick="none">None</button></div>' +
        '<div class="bk-rs-list">' + tables.map(function (t) {
          return '<label class="bk-check' + (t.blocked ? ' is-off' : '') + '"><input type="checkbox" class="bk-rs-t" value="' + escapeHtml(t.name) + '"' +
            (t.atl ? ' checked' : '') + (t.blocked ? ' disabled' : '') + ' data-atl="' + (t.atl ? 1 : 0) + '"> ' + escapeHtml(t.name) +
            ' <span class="access-card-sub" style="margin:0;">' + fmtNum(t.rows) + ' rows' + (t.exists ? '' : ', not in the database now') + (t.blocked ? ', never restored' : (t.atl ? '' : ', not ATL’s')) + '</span></label>';
        }).join('') + '</div>' +
        '<label class="access-field-label" style="margin-top:10px;">Type RESTORE to confirm<input type="text" class="access-input" id="bk-rs-word" autocomplete="off"></label>';
      Array.prototype.forEach.call(el.querySelectorAll('[data-pick]'), function (b) {
        b.addEventListener('click', function () {
          Array.prototype.forEach.call(el.querySelectorAll('.bk-rs-t:not([disabled])'), function (c) { c.checked = b.dataset.pick === 'atl' && c.dataset.atl === '1'; });
        });
      });
    }
    if (tables) paintTables();
    el.querySelector('[data-act="go"]').addEventListener('click', function () {
      var btn = this;
      showModalErr(el, '');
      if (!tables) {
        password = el.querySelector('#bk-rs-pw').value;
        if (!password) { showModalErr(el, 'Enter the backup’s password.'); return; }
        window.AccessUI.setBtnLoading(btn, true);
        window.AccessAPI.post('/api/access/backup/restore-inspect', { file: file, password: password }).then(function (res) {
          window.AccessUI.setBtnLoading(btn, false);
          if (!res || !res.success) { showModalErr(el, (res && res.message) || 'The backup could not be opened.'); return; }
          tables = res.tables;
          paintTables();
        }).catch(function () { window.AccessUI.setBtnLoading(btn, false); showModalErr(el, 'Could not reach the server.'); });
        return;
      }
      var picked = Array.prototype.map.call(el.querySelectorAll('.bk-rs-t:checked'), function (c) { return c.value; });
      if (!picked.length) { showModalErr(el, 'Tick at least one table.'); return; }
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessAPI.post('/api/access/backup/restore', { file: file, password: password, tables: picked, confirm_text: el.querySelector('#bk-rs-word').value }).then(function (res) {
        window.AccessUI.setBtnLoading(btn, false);
        if (!res || !res.success) { showModalErr(el, (res && res.message) || 'The restore failed; nothing was changed.'); return; }
        modal.close();
        window.AccessToast.success('Restored', escapeHtml(picked.length + ' table' + (picked.length === 1 ? '' : 's') + ' restored. It can be undone from Monitoring.'));
        loadMonitor();
      }).catch(function () { window.AccessUI.setBtnLoading(btn, false); showModalErr(el, 'Could not reach the server.'); });
    });
  }

  // ---- helpers ---------------------------------------------------------

  /** Password + confirmation with a strength line (the server's rules: InterfaceBackup::passwordProblem). */
  function passwordHtml(prefix, inModal) {
    return '<div class="im-grid2">' +
      '<label class="access-field-label" for="' + prefix + '-pw">' + (inModal ? 'Password' : 'Backup password') +
        window.AccessKit.pwInput(prefix + '-pw', 'new-password') + '</label>' +
      '<label class="access-field-label" for="' + prefix + '-pw2">Type it again' +
        window.AccessKit.pwInput(prefix + '-pw2', 'new-password') + '</label>' +
      '</div><div class="im-strength" id="' + prefix + '-meter" aria-live="polite"></div>' +
      '<div class="im-muted">At least 12 characters, with a capital, a small letter, a digit and a symbol. Open the ZIP with it in 7-Zip or WinRAR' +
      (inModal ? '. It is kept encrypted on the server for this schedule only.' : '. It is not stored: without it the backup cannot be opened.') + '</div>';
  }
  function passwordProblem(pw, pw2) {
    if (pw.length < 12) return 'The password needs at least 12 characters.';
    if (!/[A-Z]/.test(pw) || !/[a-z]/.test(pw) || !/\d/.test(pw) || !/[^A-Za-z0-9]/.test(pw)) return 'The password needs a capital, a small letter, a digit and a symbol.';
    if (pw !== pw2) return 'The two passwords are not the same.';
    return '';
  }
  function wireMeter(el, prefix) {
    var a = el.querySelector('#' + prefix + '-pw'), b = el.querySelector('#' + prefix + '-pw2'), m = el.querySelector('#' + prefix + '-meter');
    function paint() {
      var pw = a.value, score = 0;
      if (pw.length >= 12) score++;
      if (pw.length >= 16) score++;
      if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
      if (/\d/.test(pw)) score++;
      if (/[^A-Za-z0-9]/.test(pw)) score++;
      var p = pw ? passwordProblem(pw, b.value) : '';
      m.className = 'im-strength s' + score;
      m.innerHTML = pw ? '<span class="im-bar"><i style="width:' + (score * 20) + '%"></i></span>' + escapeHtml(p || (score >= 5 ? 'Strong' : 'Good')) : '';
    }
    a.addEventListener('input', paint);
    b.addEventListener('input', paint);
    return function () { return { pw: a.value, pw2: b.value, problem: passwordProblem(a.value, b.value) }; };
  }
  function clearPass(el, prefix) {
    ['-pw', '-pw2'].forEach(function (k) { var i = el.querySelector('#' + prefix + k); if (i) i.value = ''; });
    var m = el.querySelector('#' + prefix + '-meter'); if (m) m.innerHTML = '';
  }

  function fmtNum(n) { return Number(n || 0).toLocaleString(); }
  function fmtTime(sec) {
    sec = Math.max(0, Math.round(sec || 0));
    var m = Math.floor(sec / 60), s = sec % 60;
    return m ? m + ' min ' + (s < 10 ? '0' : '') + s + ' s' : s + ' s';
  }
  function fmtAgo(min) {
    if (min < 120) return min + ' min ago';
    if (min < 48 * 60) return Math.round(min / 60) + ' hours ago';
    return Math.round(min / 1440) + ' days ago';
  }
  function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  window.AccessBackup = { render: render, refresh: function () { if (backupRef) loadList(); loadSchedules(); if (monRef) loadMonitor(); } };
})();
