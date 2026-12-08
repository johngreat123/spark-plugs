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
 */
(function () {
  'use strict';

  var containerRef = null;
  var job = null;          // { id, cancelled } while a backup runs
  var historyType = '';    // '' | 'sql' | 'xlsx'
  var schedData = null;

  var FORMATS = [
    { key: 'sql', title: 'Database (.sql)', icon: '&#128451;', text: 'Every table, structure and rows. The copy to restore the system from.' },
    { key: 'xlsx', title: 'Excel (.xlsx)', icon: '&#128202;', text: 'Every table on its own sheet, with a summary, to read or share. Passwords and sign-in secrets are left out.' },
    { key: 'both', title: 'Both', icon: '&#128230;', text: 'The .sql and the Excel file, from one pass over the data.' }
  ];

  function render(container) {
    containerRef = container;
    container.innerHTML =
      '<div class="access-card bk-now">' +
        '<div class="access-card-title">Back up now</div>' +
        '<div class="access-card-sub">Every table in the database is backed up into one file. Choose the kind of file, then start.</div>' +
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
        '<div class="bk-actions"><button type="button" class="access-btn primary bk-start" id="bk-start">Start backup</button></div>' +
        '<div class="bk-progress" id="bk-progress" hidden></div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div><div class="access-card-title">Scheduled backups</div>' +
          '<div class="access-card-sub" style="margin-bottom:0;">Backups that run by themselves, keeping only the newest ones.</div></div>' +
          '<button type="button" class="access-btn primary" id="bk-sched-add">&#65291; Add schedule</button>' +
        '</div>' +
        '<div id="bk-sched-health"></div>' +
        '<div class="access-table-wrap" id="bk-sched-list">' + window.AccessUI.loader('Loading schedules…') + '</div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div class="access-card-title">Backup history</div>' +
          '<div class="bk-chips" id="bk-chips">' +
            '<button type="button" class="bk-chip is-on" data-type="">All</button>' +
            '<button type="button" class="bk-chip" data-type="sql">SQL</button>' +
            '<button type="button" class="bk-chip" data-type="xlsx">Excel</button>' +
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
    container.querySelector('#bk-start').addEventListener('click', startBackup);
    container.querySelector('#bk-sched-add').addEventListener('click', function () { openSchedule(null); });
    Array.prototype.forEach.call(container.querySelectorAll('.bk-chip'), function (c) {
      c.addEventListener('click', function () {
        historyType = c.getAttribute('data-type');
        Array.prototype.forEach.call(container.querySelectorAll('.bk-chip'), function (x) { x.classList.toggle('is-on', x === c); });
        loadList();
      });
    });

    loadSchedules();
    loadList();
  }

  // ---- Back up now ------------------------------------------------------

  function chosenFormat() {
    var r = containerRef.querySelector('input[name="bk-format"]:checked');
    return r ? r.value : 'sql';
  }

  function setRunning(on) {
    var btn = containerRef.querySelector('#bk-start');
    btn.disabled = on;
    btn.textContent = on ? 'Backing up…' : 'Start backup';
    Array.prototype.forEach.call(containerRef.querySelectorAll('input[name="bk-format"]'), function (r) { r.disabled = on; });
  }

  function warnLeave(e) { e.preventDefault(); e.returnValue = ''; }

  function startBackup() {
    if (job) return;
    var format = chosenFormat();
    setRunning(true);
    paintProgress({ percent: 0, phase: 'start', tableCount: 0 }, format);
    window.addEventListener('beforeunload', warnLeave);
    window.AccessAPI.post('/api/access/backup/start', { format: format }).then(function (res) {
      if (!res || !res.success) { fail((res && res.message) || 'The backup could not start.'); return; }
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
    var box = containerRef.querySelector('#bk-progress');
    box.innerHTML = '<div class="bk-result is-cancelled">Backup cancelled — nothing was saved.</div>';
  }

  function end() {
    job = null;
    window.removeEventListener('beforeunload', warnLeave);
    if (containerRef) setRunning(false);
  }

  function fail(message) {
    end();
    var box = containerRef.querySelector('#bk-progress');
    box.hidden = false;
    box.innerHTML = '<div class="bk-result is-failed"><strong>Backup failed.</strong> ' + escapeHtml(message) + '</div>';
    window.AccessToast.error('Backup Failed', escapeHtml(message));
  }

  function finished(p) {
    end();
    var box = containerRef.querySelector('#bk-progress');
    box.innerHTML = '<div class="bk-bar"><div class="bk-bar-fill is-done" style="width:100%"></div></div>' +
      '<div class="bk-result is-done"><strong>Backup complete</strong> — ' + fmtNum(p.rowsTotal) + ' rows from ' + p.tableCount + ' tables in ' + fmtTime(p.elapsed) + '.' +
      '<div class="bk-files">' + (p.files || []).map(function (f) {
        return '<button type="button" class="access-btn bk-dl" data-file="' + escapeHtml(f) + '">&#11015; ' + escapeHtml(f) + '</button>';
      }).join('') + '</div></div>';
    wireDownloads(box);
    window.AccessToast.success('Backup Complete', (p.files || []).map(escapeHtml).join(', '));
    loadList();
  }

  function paintProgress(p, format) {
    var box = containerRef.querySelector('#bk-progress');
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
        containerRef.querySelector('#bk-sched-list').innerHTML = '<div class="access-empty-state">Could not load the schedules.</div>';
        return;
      }
      schedData = d;
      paintHealth(d);
      paintSchedules(d);
    }).catch(function () {
      containerRef.querySelector('#bk-sched-list').innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  function paintHealth(d) {
    var el = containerRef.querySelector('#bk-sched-health');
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
    var el = containerRef.querySelector('#bk-sched-list');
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
          '<td><strong>' + escapeHtml(s.name) + '</strong></td>' +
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
        '<div class="access-modal-field"><label>Back up as</label><select id="bk-f-format">' +
          FORMATS.map(function (f) { return '<option value="' + f.key + '"' + (s && s.format === f.key ? ' selected' : '') + '>' + f.title + '</option>'; }).join('') +
        '</select></div>' +
        '<div class="access-modal-field"><label>First backup</label><input type="datetime-local" id="bk-f-start" value="' + escapeHtml(start) + '">' +
          '<div class="bk-help">Each backup after it comes at the same time of day (and day of the month).</div></div>' +
        '<div class="access-modal-field"><label>Keep the newest</label><input type="number" id="bk-f-keep" min="0" max="1000" value="' + (s ? s.keep_last : 10) + '">' +
          '<div class="bk-help">Older backups of this schedule are deleted. 0 keeps them all.</div></div>' +
        '<div class="access-modal-field"><label>Name (optional)</label><input type="text" id="bk-f-name" maxlength="80" value="' + escapeHtml(s ? s.name : '') + '" placeholder="e.g. Nightly SQL"></div>' +
        '<label class="bk-check"><input type="checkbox" id="bk-f-on"' + (!s || s.enabled ? ' checked' : '') + '> Switched on</label>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="save">Save</button>'
    });
    var el = modal.el;
    el.querySelector('[data-act="cancel"]').addEventListener('click', modal.close);
    el.querySelector('[data-act="save"]').addEventListener('click', function () {
      var btn = this;
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessAPI.post('/api/access/backup/schedule-save', {
        id: s ? s.id : 0,
        interval_key: el.querySelector('#bk-f-interval').value,
        format: el.querySelector('#bk-f-format').value,
        start_at: el.querySelector('#bk-f-start').value,
        keep_last: el.querySelector('#bk-f-keep').value,
        name: el.querySelector('#bk-f-name').value,
        enabled: el.querySelector('#bk-f-on').checked ? 1 : 0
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
    if (!containerRef) return;
    var listEl = containerRef.querySelector('#acc-backup-list');
    listEl.innerHTML = window.AccessUI.loader('Loading…');

    window.AccessAPI.get('/api/access/backup/list').then(function (data) {
      var all = (data && data.success && data.backups) || [];
      var rows = all.filter(function (b) { return !historyType || b.type === historyType; });
      if (!rows.length) {
        listEl.innerHTML = '<div class="access-empty-state">' + (all.length ? 'No ' + (historyType === 'xlsx' ? 'Excel' : 'SQL') + ' backups.' : 'No backups yet.') + '</div>';
        return;
      }
      var names = {};
      ((schedData && schedData.schedules) || []).forEach(function (s) { names[s.id] = s.name; });
      var html = '<table class="access-table"><thead><tr><th>File</th><th>Type</th><th>Size</th><th>Made</th><th>By</th><th></th></tr></thead><tbody>';
      rows.forEach(function (b) {
        var by = b.schedule_id ? 'Schedule: ' + (names[b.schedule_id] || '#' + b.schedule_id) : (b.triggered_by || '—');
        html += '<tr><td>' + escapeHtml(b.file) + '</td>' +
          '<td><span class="bk-type is-' + b.type + '">' + (b.type === 'xlsx' ? 'Excel' : 'SQL') + '</span></td>' +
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

  // ---- helpers ---------------------------------------------------------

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

  window.AccessBackup = { render: render, refresh: function () { loadList(); loadSchedules(); } };
})();
