/* Interface Manager tab (2026-12-09).
 *
 *   Interfaces      every interface with the tables, files and folders it
 *                   maps, its last backup, schedule, last cleanup and status.
 *                   Tick several to back them up or delete from them together.
 *   Delete          tick the tables (files, folders) to delete: the request
 *                   is saved as Pending and nothing is deleted until Process
 *                   (user, 2026-12-09) - or it is scheduled to run by itself.
 *                   Only the admin tables can be ticked: the tables the
 *                   workflow tabs read are locked (InterfaceRegistry::tableLock).
 *   Process         shows what will be removed, asks the backup password
 *                   (twice) and DELETE typed; the server backs up to an
 *                   encrypted ZIP first and deletes nothing if that fails.
 *   History         each cleanup: Undo (puts it back) until it is purged.
 *   Backups         download (the ZIP stays encrypted), Restore from a ZIP.
 *   Audit Log       the Interface Manager's entries in the activity log.
 */
(function () {
  'use strict';

  var root = null;
  var data = null;
  var picked = {};          // interface id => true (the ticks in the table)

  function esc(s) { return window.AccessModal.esc(s); }
  function api() { return window.AccessAPI; }
  function toastOk(t, m) { window.AccessToast.success(t, esc(m || '')); }
  function toastErr(t, m) { window.AccessToast.error(t, esc(m || '')); }
  function fmtSize(n) { n = Number(n || 0); return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : n > 1024 ? Math.round(n / 1024) + ' KB' : n + ' B'; }
  function when(s) { return s ? esc(String(s).slice(0, 16)) : '<span class="im-muted">Never</span>'; }
  function byId(id) { return (data.interfaces || []).find(function (i) { return i.id === id; }); }
  function tableInfo(name) { return (data.tables || []).find(function (t) { return t.name === String(name).toLowerCase(); }); }

  var STATUS = {
    ok: ['is-ok', 'Mapped'], partial: ['is-warn', 'Some missing'], removed: ['is-bad', 'Removed'], unmapped: ['is-off', 'Unmapped'],
    pending: ['is-warn', 'Pending'], scheduled: ['is-run', 'Scheduled'], processing: ['is-run', 'Processing…'], done: ['is-ok', 'Done'],
    failed: ['is-bad', 'Failed'], cancelled: ['is-off', 'Cancelled'], undone: ['is-off', 'Undone'], purged: ['is-off', 'Purged'], running: ['is-run', 'Running']
  };
  function pill(key, title) {
    var s = STATUS[key] || ['is-off', key];
    return '<span class="im-pill ' + s[0] + '"' + (title ? ' title="' + esc(title) + '"' : '') + '>' + esc(s[1]) + '</span>';
  }

  // ---- page ---------------------------------------------------------------

  function render(container) {
    root = container;
    root.innerHTML =
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between;">' +
          '<div><div class="access-card-title">Interface Manager</div>' +
          '<div class="access-card-sub" style="margin-bottom:0;">Each interface and the tables, files and folders it uses. Back them up to a password-protected ZIP, delete what is no longer needed, and restore from a backup.</div></div>' +
          '<div class="im-actions">' +
            '<button type="button" class="access-btn" id="im-audit">Audit Log</button>' +
            '<button type="button" class="access-btn" id="im-restore">Restore</button>' +
          '</div>' +
        '</div>' +
        '<div id="im-health" class="im-health"></div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
          '<div class="access-card-title">Interfaces</div>' +
          '<div class="im-actions">' +
            '<span class="im-muted" id="im-picked-n"></span>' +
            '<button type="button" class="access-btn" id="im-bulk-backup" disabled>Back up selected</button>' +
            '<button type="button" class="access-btn danger" id="im-bulk-delete" disabled>Delete from selected</button>' +
          '</div>' +
        '</div>' +
        '<div class="access-table-wrap" id="im-list">' + window.AccessUI.loader('Loading interfaces…') + '</div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-card-title">Cleanup requests</div>' +
        '<div class="access-card-sub">Ticked and submitted, nothing is deleted until you click Process (or a schedule runs it).</div>' +
        '<div class="access-table-wrap" id="im-requests"></div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-card-title">Cleanup history</div>' +
        '<div class="access-card-sub" id="im-runs-sub"></div>' +
        '<div class="access-table-wrap" id="im-runs"></div>' +
      '</div>' +
      '<div class="access-card">' +
        '<div class="access-card-title">Backups</div>' +
        '<div class="access-card-sub">Every backup is a ZIP encrypted with AES-256: its password is needed to open it, here or in 7-Zip / WinRAR. The password is not kept.</div>' +
        '<div class="access-table-wrap" id="im-backups"></div>' +
      '</div>';
    root.querySelector('#im-audit').addEventListener('click', openAudit);
    root.querySelector('#im-restore').addEventListener('click', openRestore);
    root.querySelector('#im-bulk-backup').addEventListener('click', function () { openBackup(pickedIds()); });
    root.querySelector('#im-bulk-delete').addEventListener('click', function () { openDelete(pickedIds()); });
    load();
  }

  function load() {
    return api().get('/api/access/interfaces/list').then(function (d) {
      if (!d || !d.success) {
        root.querySelector('#im-list').innerHTML = '<div class="access-empty-state">' + esc((d && d.message) || 'The Interface Manager could not be loaded.') + '</div>';
        return;
      }
      data = d;
      Object.keys(picked).forEach(function (k) { if (!byId(Number(k))) delete picked[k]; });
      paintHealth();
      paintInterfaces();
      paintRequests();
      paintRuns();
      paintBackups();
    });
  }

  function paintHealth() {
    var s = data.settings;
    var chip = function (ok, yes, no) { return '<span class="im-pill ' + (ok ? 'is-ok' : 'is-bad') + '">' + esc(ok ? yes : no) + '</span>'; };
    root.querySelector('#im-health').innerHTML =
      chip(s.encryption, 'Mappings encrypted', 'No encryption key: set APP_ENC_KEY in core/.env') +
      chip(s.zip_aes, 'AES-256 ZIP available', 'This PHP cannot make encrypted ZIPs') +
      '<span class="im-pill is-off">Undo possible for ' + s.grace_days + ' day' + (s.grace_days === 1 ? '' : 's') + ' after a cleanup</span>' +
      '<span class="im-pill is-off">Largest upload: ' + esc(s.upload_max) + '</span>';
  }

  function list(items, max) {
    if (!items || !items.length) return '<span class="im-muted">None</span>';
    max = max || 3;
    var shown = items.slice(0, max).map(function (t) { return '<code>' + esc(t) + '</code>'; }).join(' ');
    return shown + (items.length > max ? ' <span class="im-muted">+' + (items.length - max) + ' more</span>' : '');
  }

  function paintInterfaces() {
    var el = root.querySelector('#im-list');
    var rows = data.interfaces || [];
    if (!rows.length) { el.innerHTML = '<div class="access-empty-state">No interfaces.</div>'; return; }
    el.innerHTML = '<table class="access-table im-table"><thead><tr>' +
      '<th><input type="checkbox" id="im-all" aria-label="Select every interface"></th><th>Interface</th><th>Linked tables</th><th>Linked files and folders</th>' +
      '<th>Last backup</th><th>Schedule</th><th>Last cleanup</th><th>Status</th><th></th></tr></thead><tbody>' +
      rows.map(function (i) {
        var paths = (i.files || []).concat((i.folders || []).map(function (f) { return f + '/'; }));
        return '<tr>' +
          '<td><input type="checkbox" class="im-pick" data-id="' + i.id + '"' + (picked[i.id] ? ' checked' : '') + ' aria-label="Select ' + esc(i.name) + '"></td>' +
          '<td class="im-wrap"><strong>' + esc(i.name) + '</strong>' + (i.builtin ? '' : ' <span class="im-pill is-off">found</span>') +
            '<div class="im-muted">' + esc(i.description) + '</div></td>' +
          '<td class="im-wrap">' + list(i.tables) + '</td>' +
          '<td class="im-wrap">' + list(paths, 2) + '</td>' +
          '<td>' + when(i.last_backup_at) + '</td>' +
          '<td>' + (i.schedule ? esc(i.schedule.repeat) + '<div class="im-muted">next ' + when(i.schedule.run_at) + '</div>' : (i.pending ? pill('pending', i.pending + ' waiting for Process') : '<span class="im-muted">None</span>')) + '</td>' +
          '<td>' + when(i.last_cleanup_at) + '</td>' +
          '<td>' + pill(i.status, i.missing ? i.missing + ' mapped item(s) no longer exist' : '') + '</td>' +
          '<td><div class="access-row-actions im-row-actions">' +
            '<button type="button" class="access-btn sm" data-act="view" data-id="' + i.id + '">View</button>' +
            '<button type="button" class="access-btn sm" data-act="map" data-id="' + i.id + '">Edit Mapping</button>' +
            '<button type="button" class="access-btn sm" data-act="backup" data-id="' + i.id + '">Backup</button>' +
            '<button type="button" class="access-btn sm" data-act="schedule" data-id="' + i.id + '">Schedule Cleanup</button>' +
            '<button type="button" class="access-btn sm danger" data-act="delete" data-id="' + i.id + '">Delete</button>' +
          '</div></td></tr>';
      }).join('') + '</tbody></table>';

    var all = el.querySelector('#im-all');
    all.checked = rows.length > 0 && rows.every(function (i) { return picked[i.id]; });
    all.addEventListener('change', function () {
      rows.forEach(function (i) { if (all.checked) picked[i.id] = true; else delete picked[i.id]; });
      paintInterfaces();
    });
    Array.prototype.forEach.call(el.querySelectorAll('.im-pick'), function (cb) {
      cb.addEventListener('change', function () {
        if (cb.checked) picked[cb.dataset.id] = true; else delete picked[cb.dataset.id];
        paintPicked();
      });
    });
    Array.prototype.forEach.call(el.querySelectorAll('[data-act]'), function (b) {
      b.addEventListener('click', function () {
        var id = Number(b.dataset.id);
        if (b.dataset.act === 'view') openView(id);
        else if (b.dataset.act === 'map') openMapping(id);
        else if (b.dataset.act === 'backup') openBackup([id]);
        else if (b.dataset.act === 'schedule') openDelete([id], true);
        else openDelete([id]);
      });
    });
    paintPicked();
  }

  function pickedIds() { return Object.keys(picked).map(Number); }
  function paintPicked() {
    var n = pickedIds().length;
    root.querySelector('#im-picked-n').textContent = n ? n + ' selected' : '';
    root.querySelector('#im-bulk-backup').disabled = !n;
    root.querySelector('#im-bulk-delete').disabled = !n;
  }

  function paintRequests() {
    var el = root.querySelector('#im-requests');
    var rows = data.requests || [];
    if (!rows.length) { el.innerHTML = '<div class="access-empty-state">No cleanup requests yet. Click Delete on an interface and tick what to remove.</div>'; return; }
    el.innerHTML = '<table class="access-table"><thead><tr><th>#</th><th>Status</th><th>Interfaces</th><th>To delete</th><th>Runs</th><th>Requested</th><th>Result</th><th></th></tr></thead><tbody>' +
      rows.map(function (r) {
        var waiting = r.status === 'pending' || r.status === 'scheduled' || r.status === 'failed';
        return '<tr><td>' + r.id + '</td><td>' + pill(r.status) + '</td><td class="im-wrap">' + esc(r.interfaces) + '</td>' +
          '<td class="im-wrap">' + list((r.items.tables || []).concat(r.items.files || [], r.items.folders || []), 4) + '</td>' +
          '<td>' + (r.repeat ? esc(r.repeat_label) + '<div class="im-muted">' + (r.status === 'scheduled' ? 'next ' + when(r.run_at) : '') + '</div>' : '<span class="im-muted">When processed</span>') + '</td>' +
          '<td>' + esc(r.requested_by) + '<div class="im-muted">' + when(r.requested_at) + '</div></td>' +
          '<td class="im-wrap im-msg">' + esc(r.message || '') + '</td>' +
          '<td><div class="access-row-actions im-row-actions">' +
            (waiting ? '<button type="button" class="access-btn sm primary" data-req="process" data-id="' + r.id + '">Process</button>' : '') +
            (r.status === 'pending' || r.status === 'scheduled' ? '<button type="button" class="access-btn sm" data-req="cancel" data-id="' + r.id + '">Cancel</button>' : '') +
          '</div></td></tr>';
      }).join('') + '</tbody></table>';
    Array.prototype.forEach.call(el.querySelectorAll('[data-req]'), function (b) {
      b.addEventListener('click', function () {
        var id = Number(b.dataset.id);
        if (b.dataset.req === 'process') openProcess(id);
        else window.AccessModal.confirm({ title: 'Cancel request #' + id + '?', message: 'Nothing is deleted. A scheduled one will not run.', confirmLabel: 'Cancel request', cancelLabel: 'Keep it' })
          .then(function (yes) {
            if (!yes) return;
            api().post('/api/access/interfaces/cancel', { id: id }).then(function (res) {
              if (res && res.success) { toastOk('Request Cancelled', ''); load(); } else if (!(res && res.cancelled)) toastErr('Not Cancelled', res && res.message);
            });
          });
      });
    });
  }

  function paintRuns() {
    var el = root.querySelector('#im-runs');
    root.querySelector('#im-runs-sub').textContent = 'What each cleanup or restore set aside. Undo puts a cleanup back; after ' + data.settings.grace_days + ' days it is deleted for good (purged).';
    var rows = data.runs || [];
    if (!rows.length) { el.innerHTML = '<div class="access-empty-state">Nothing deleted yet.</div>'; return; }
    el.innerHTML = '<table class="access-table"><thead><tr><th>#</th><th>Kind</th><th>Status</th><th>Interfaces</th><th>What</th><th>By</th><th>When</th><th>Deleted for good</th><th></th></tr></thead><tbody>' +
      rows.map(function (r) {
        var live = r.status === 'done';
        return '<tr><td>' + r.id + '</td><td>' + (r.kind === 'restore' ? 'Restore (replaced)' : 'Cleanup') + '</td><td>' + pill(r.status, r.message || '') + '</td>' +
          '<td class="im-wrap">' + esc(r.interfaces) + '</td><td class="im-wrap">' + list((r.tables || []).concat(r.paths || []), 4) + '</td>' +
          '<td>' + esc(r.by_user) + '</td><td>' + when(r.finished_at || r.started_at) + '</td>' +
          '<td>' + (live ? when(r.purge_after) : '<span class="im-muted">-</span>') + '</td>' +
          '<td><div class="access-row-actions im-row-actions">' +
            (live && r.kind === 'cleanup' ? '<button type="button" class="access-btn sm" data-run="undo" data-id="' + r.id + '">Undo</button>' : '') +
            (live ? '<button type="button" class="access-btn sm danger" data-run="purge" data-id="' + r.id + '">Delete for good</button>' : '') +
          '</div></td></tr>';
      }).join('') + '</tbody></table>';
    Array.prototype.forEach.call(el.querySelectorAll('[data-run]'), function (b) {
      b.addEventListener('click', function () {
        var run = rows.find(function (r) { return String(r.id) === b.dataset.id; });
        var undo = b.dataset.run === 'undo';
        typedConfirm({
          title: undo ? 'Undo cleanup #' + run.id + '?' : 'Delete for good?',
          message: undo
            ? 'Puts back <b>' + esc(run.summary) + '</b> where they were. A table or file made again since, with the same name, is left as it is.'
            : '<b>' + esc(run.summary) + '</b> set aside by #' + run.id + ' is deleted for good. Only its backup ZIP can bring it back.',
          word: undo ? 'RESTORE' : 'DELETE', label: undo ? 'Undo' : 'Delete for good', danger: !undo,
          url: '/api/access/interfaces/' + b.dataset.run, body: { id: run.id }, okTitle: undo ? 'Cleanup Undone' : 'Deleted for Good'
        });
      });
    });
  }

  function paintBackups() {
    var el = root.querySelector('#im-backups');
    var rows = data.backups || [];
    if (!rows.length) { el.innerHTML = '<div class="access-empty-state">No backups yet.</div>'; return; }
    el.innerHTML = '<table class="access-table"><thead><tr><th>File</th><th>Interfaces</th><th>Holds</th><th>Size</th><th>By</th><th>When</th><th></th></tr></thead><tbody>' +
      rows.map(function (b) {
        return '<tr><td><code>' + esc(b.file) + '</code></td><td class="im-wrap">' + esc(b.interfaces) + '</td><td>' + esc(b.summary) + '</td>' +
          '<td>' + fmtSize(b.size) + '</td><td>' + esc(b.created_by) + '</td><td>' + when(b.created_at) + '</td>' +
          '<td>' + (b.exists ? '<button type="button" class="access-btn sm" data-dl="' + b.id + '">Download</button>' : '<span class="im-muted">File gone</span>') + '</td></tr>';
      }).join('') + '</tbody></table>';
    Array.prototype.forEach.call(el.querySelectorAll('[data-dl]'), function (b) {
      b.addEventListener('click', function () {
        api().download('/api/access/interfaces/download', { id: b.dataset.dl }).then(function () { setTimeout(load, 1500); });
      });
    });
  }

  // ---- shared pieces ------------------------------------------------------

  /** Password + confirmation with a strength line (the server's rules). */
  function passwordHtml(prefix) {
    return '<div class="im-grid2">' +
      '<label class="access-field-label" for="' + prefix + '-pw">Backup password' +
        window.AccessKit.pwInput(prefix + '-pw', 'new-password') + '</label>' +
      '<label class="access-field-label" for="' + prefix + '-pw2">Type it again' +
        window.AccessKit.pwInput(prefix + '-pw2', 'new-password') + '</label>' +
      '</div><div class="im-strength" id="' + prefix + '-meter" aria-live="polite"></div>' +
      '<div class="im-muted">At least 12 characters, with a capital, a small letter, a digit and a symbol. It is not kept: without it the backup cannot be opened.</div>';
  }
  function passwordProblem(pw, pw2) {
    if (pw.length < 12) return 'At least 12 characters.';
    if (!/[A-Z]/.test(pw) || !/[a-z]/.test(pw) || !/\d/.test(pw) || !/[^A-Za-z0-9]/.test(pw)) return 'Needs a capital, a small letter, a digit and a symbol.';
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
      m.innerHTML = pw ? '<span class="im-bar"><i style="width:' + (score * 20) + '%"></i></span>' + esc(p || (score >= 5 ? 'Strong' : 'Good')) : '';
    }
    a.addEventListener('input', paint);
    b.addEventListener('input', paint);
    return function () { return { pw: a.value, pw2: b.value, problem: passwordProblem(a.value, b.value) }; };
  }
  function busy(btn, on) { btn.disabled = on; btn.classList.toggle('is-loading', on); }
  function showErr(el, msg) { var e = el.querySelector('.im-err'); e.textContent = msg || ''; e.hidden = !msg; }

  /** A confirm that needs a word typed, then posts. */
  function typedConfirm(o) {
    window.AccessModal.open({
      title: o.title, sticky: true,
      bodyHtml: '<div class="access-modal-danger-text">' + o.message + '</div>' +
        '<label class="access-field-label" for="im-word">Type <b>' + o.word + '</b> to confirm<input class="access-input" id="im-word" autocomplete="off"></label>' +
        '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button>' +
        '<button type="button" class="access-btn ' + (o.danger ? 'danger' : 'primary') + '" data-act="ok">' + esc(o.label) + '</button>',
      onMount: function (el, close) {
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        var ok = el.querySelector('[data-act="ok"]');
        ok.addEventListener('click', function () {
          var word = el.querySelector('#im-word').value.trim().toUpperCase();
          if (word !== o.word) { showErr(el, 'Type ' + o.word + ' to confirm.'); return; }
          busy(ok, true);
          api().post(o.url, Object.assign({ confirm_text: word }, o.body)).then(function (res) {
            busy(ok, false);
            if (res && res.success) { close(); toastOk(o.okTitle, res.message); load(); }
            else if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'Not done.');
          });
        });
      }
    });
  }

  // ---- View ---------------------------------------------------------------

  function openView(id) {
    var i = byId(id);
    var block = function (title, items, kind) {
      return '<div class="im-block"><div class="im-block-title">' + title + ' (' + items.length + ')</div>' +
        (items.length ? '<ul class="im-ul">' + items.map(function (t) {
          var info = kind === 'table' ? tableInfo(t) : null;
          return '<li><code>' + esc(t) + '</code>' + (info ? ' <span class="im-muted">' + Number(info.rows).toLocaleString() + ' rows' + (info.deletable ? '' : ' · locked') + '</span>' : (kind === 'table' ? ' <span class="im-muted">not in the database</span>' : '')) + '</li>';
        }).join('') + '</ul>' : '<div class="im-muted">None</div>') + '</div>';
    };
    window.AccessModal.open({
      title: esc(i.name), sub: esc(i.description), wide: true,
      bodyHtml: block('Tables', i.tables, 'table') + block('Files', i.files) + block('Folders', i.folders) +
        '<div class="im-block"><div class="im-block-title">Backups go to</div>' + (i.backup_dir ? '<code>' + esc(i.backup_dir) + '</code>' : '<span class="im-muted">The server’s backup folder (BACKUP_DIR)</span>') + '</div>' +
        '<div class="im-grid2"><div>Last backup: ' + when(i.last_backup_at) + '</div><div>Last cleanup: ' + when(i.last_cleanup_at) + '</div></div>',
      actionsHtml: '<button type="button" class="access-btn" data-act="close">Close</button>',
      onMount: function (el, close) { el.querySelector('[data-act="close"]').addEventListener('click', close); }
    });
  }

  // ---- Edit Mapping ---------------------------------------------------------

  function openMapping(id) {
    var i = byId(id);
    var mine = {};
    i.tables.forEach(function (t) { mine[t] = true; });
    window.AccessModal.open({
      title: 'Edit mapping — ' + esc(i.name), wide: true, sticky: true,
      sub: 'What this interface uses. Locked tables can be mapped and backed up, but never deleted.',
      bodyHtml:
        '<div class="im-block-title">Tables</div>' +
        '<input class="access-input" id="im-map-q" placeholder="Filter tables" autocomplete="off">' +
        '<div class="im-checklist" id="im-map-tables">' + (data.tables || []).map(function (t) {
          return '<label class="im-check" data-name="' + esc(t.name) + '"><input type="checkbox" value="' + esc(t.name) + '"' + (mine[t.name] ? ' checked' : '') + '>' +
            '<code>' + esc(t.name) + '</code><span class="im-muted">' + Number(t.rows).toLocaleString() + ' rows</span>' +
            (t.deletable ? '' : '<span class="im-lock" title="' + esc(t.reason) + '">locked</span>') + '</label>';
        }).join('') + '</div>' +
        '<div class="im-grid2">' +
          '<label class="access-field-label" for="im-map-files">Files (one per line, from the project folder)<textarea class="access-input im-ta" id="im-map-files" spellcheck="false">' + esc(i.files.join('\n')) + '</textarea></label>' +
          '<label class="access-field-label" for="im-map-folders">Folders (one per line)<textarea class="access-input im-ta" id="im-map-folders" spellcheck="false">' + esc(i.folders.join('\n')) + '</textarea></label>' +
        '</div>' +
        '<label class="access-field-label" for="im-map-dir">Backup location (a folder on the server; empty: the usual backup folder)<input class="access-input" id="im-map-dir" value="' + esc(i.backup_dir) + '" autocomplete="off" spellcheck="false"></label>' +
        '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="save">Save mapping</button>',
      onMount: function (el, close) {
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        el.querySelector('#im-map-q').addEventListener('input', function (e) {
          var q = e.target.value.trim().toLowerCase();
          Array.prototype.forEach.call(el.querySelectorAll('#im-map-tables .im-check'), function (l) { l.hidden = q !== '' && l.dataset.name.indexOf(q) === -1; });
        });
        var save = el.querySelector('[data-act="save"]');
        save.addEventListener('click', function () {
          var lines = function (s) { return s.split(/\r?\n/).map(function (x) { return x.trim(); }).filter(Boolean); };
          busy(save, true);
          api().post('/api/access/interfaces/save-mapping', {
            id: id,
            tables: Array.prototype.map.call(el.querySelectorAll('#im-map-tables input:checked'), function (c) { return c.value; }),
            files: lines(el.querySelector('#im-map-files').value),
            folders: lines(el.querySelector('#im-map-folders').value),
            backup_dir: el.querySelector('#im-map-dir').value.trim()
          }).then(function (res) {
            busy(save, false);
            if (res && res.success) { close(); toastOk('Mapping Saved', i.name); load(); }
            else if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'Not saved.');
          });
        });
      }
    });
  }

  // ---- Backup -------------------------------------------------------------

  function openBackup(ids) {
    var names = ids.map(function (id) { return byId(id).name; });
    window.AccessModal.open({
      title: 'Back up ' + (ids.length === 1 ? esc(names[0]) : ids.length + ' interfaces'), sticky: true,
      sub: 'Every table, file and folder they map, in one ZIP encrypted with AES-256.',
      bodyHtml: (ids.length > 1 ? '<div class="im-muted">' + esc(names.join(', ')) + '</div>' : '') + passwordHtml('im-bk') + '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="go">Create backup</button>',
      onMount: function (el, close) {
        var pw = wireMeter(el, 'im-bk');
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        var go = el.querySelector('[data-act="go"]');
        go.addEventListener('click', function () {
          var p = pw();
          if (p.problem) { showErr(el, p.problem); return; }
          busy(go, true);
          showErr(el, '');
          api().post('/api/access/interfaces/backup', { interface_ids: ids, password: p.pw, password_confirm: p.pw2 }).then(function (res) {
            busy(go, false);
            if (res && res.success) { close(); toastOk('Backup Created', res.file + ' (' + fmtSize(res.size) + ')'); load(); }
            else if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'The backup was not made.');
          });
        });
      }
    });
  }

  // ---- Delete / Schedule Cleanup: tick, then submit (pending) ----------------

  function openDelete(ids, schedule) {
    var groups = ids.map(function (id) { return byId(id); });
    var seen = {};
    var rows = [];
    groups.forEach(function (i) {
      i.tables.forEach(function (t) {
        if (seen['t' + t]) return; seen['t' + t] = 1;
        var info = tableInfo(t);
        rows.push({ kind: 'tables', name: t, label: t, extra: info ? Number(info.rows).toLocaleString() + ' rows' : 'not in the database', ok: !!(info && info.deletable), why: info ? info.reason : 'Not in the database.' });
      });
      i.files.forEach(function (f) { if (seen['f' + f]) return; seen['f' + f] = 1; rows.push({ kind: 'files', name: f, label: f, extra: 'file', ok: true }); });
      i.folders.forEach(function (f) { if (seen['d' + f]) return; seen['d' + f] = 1; rows.push({ kind: 'folders', name: f, label: f + '/', extra: 'folder', ok: true }); });
    });
    var title = (schedule ? 'Schedule cleanup — ' : 'Delete from ') + (groups.length === 1 ? esc(groups[0].name) : groups.length + ' interfaces');
    window.AccessModal.open({
      title: title, wide: true, sticky: true,
      sub: 'Tick what to delete. Submitting deletes nothing: the request waits under Cleanup requests until you click Process' + (schedule ? ', or runs by itself at the time chosen.' : '.'),
      bodyHtml:
        '<div class="im-checklist im-tall" id="im-del-list">' + (rows.length ? rows.map(function (r, n) {
          return '<label class="im-check' + (r.ok ? '' : ' is-locked') + '"' + (r.ok ? '' : ' title="' + esc(r.why) + '"') + '>' +
            '<input type="checkbox" data-n="' + n + '"' + (r.ok ? '' : ' disabled') + '><code>' + esc(r.label) + '</code><span class="im-muted">' + esc(r.extra) + '</span>' +
            (r.ok ? '' : '<span class="im-lock">locked</span>') + '</label>';
        }).join('') : '<div class="im-muted">This interface maps nothing yet. Use Edit Mapping first.</div>') + '</div>' +
        '<div class="im-muted">Locked: tables the workflow tabs read (Supplementary, Plug Master, apref, plugdetails…), the main site’s, and those needed to sign in, the audit log and this manager’s own. Only the admin tables can be deleted. Files of signing in, security, backup and restore are locked too.</div>' +
        '<div class="im-block">' +
          '<label class="im-check"><input type="checkbox" id="im-del-sched"' + (schedule ? ' checked' : '') + '> Run it by itself on a schedule (instead of waiting for Process)</label>' +
          '<div id="im-del-when"' + (schedule ? '' : ' hidden') + '>' +
            '<div class="im-grid2">' +
              '<label class="access-field-label" for="im-del-repeat">How often<select class="access-input" id="im-del-repeat">' +
                Object.keys(data.repeats).map(function (k) { return '<option value="' + k + '">' + esc(data.repeats[k]) + '</option>'; }).join('') + '</select></label>' +
              '<label class="access-field-label" for="im-del-at">First run (custom date and time)<input type="datetime-local" class="access-input" id="im-del-at"></label>' +
            '</div>' +
            '<div class="im-muted">A scheduled cleanup needs the backup password now: it is kept encrypted until the cleanup runs, then wiped (a repeating one keeps it while it repeats).</div>' +
            passwordHtml('im-del') +
          '</div>' +
        '</div>' +
        '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn danger" data-act="go">Submit request</button>',
      onMount: function (el, close) {
        var pw = wireMeter(el, 'im-del');
        var sched = el.querySelector('#im-del-sched');
        var at = el.querySelector('#im-del-at');
        var d = new Date(Date.now() + 3600000);
        var two = function (n) { return (n < 10 ? '0' : '') + n; };
        at.value = d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + 'T' + two(d.getHours()) + ':00';
        sched.addEventListener('change', function () { el.querySelector('#im-del-when').hidden = !sched.checked; });
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        var go = el.querySelector('[data-act="go"]');
        go.addEventListener('click', function () {
          var body = { interface_ids: ids, tables: [], files: [], folders: [] };
          Array.prototype.forEach.call(el.querySelectorAll('#im-del-list input:checked'), function (c) {
            var r = rows[Number(c.dataset.n)];
            body[r.kind].push(r.name);
          });
          if (!body.tables.length && !body.files.length && !body.folders.length) { showErr(el, 'Tick at least one table, file or folder.'); return; }
          if (sched.checked) {
            var p = pw();
            if (p.problem) { showErr(el, p.problem); return; }
            body.repeat = el.querySelector('#im-del-repeat').value;
            body.run_at = at.value;
            body.password = p.pw;
            body.password_confirm = p.pw2;
          }
          busy(go, true);
          api().post('/api/access/interfaces/submit', body).then(function (res) {
            busy(go, false);
            if (res && res.success) {
              close();
              toastOk(res.status === 'scheduled' ? 'Cleanup Scheduled' : 'Request Pending', res.status === 'scheduled' ? 'It runs at the time chosen.' : 'Nothing is deleted until you click Process.');
              load();
            } else if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'Not submitted.');
          });
        });
      }
    });
  }

  // ---- Process: preview, password, DELETE ---------------------------------------

  function openProcess(id) {
    api().get('/api/access/interfaces/preview', { id: id }).then(function (p) {
      if (!p || !p.success) { toastErr('Cannot Process', p && p.message); return; }
      var none = !p.tables.length && !p.files.length && !p.folders.length;
      var section = function (title, items) {
        return '<div class="im-block"><div class="im-block-title">' + title + ' (' + items.length + ')</div>' +
          (items.length ? '<ul class="im-ul">' + items.join('') + '</ul>' : '<div class="im-muted">None</div>') + '</div>';
      };
      window.AccessModal.open({
        title: 'Process cleanup #' + id, wide: true, sticky: true,
        sub: 'First a backup of all of it to an encrypted ZIP; only when that succeeds is anything deleted. Undo is possible for ' + data.settings.grace_days + ' days.',
        bodyHtml:
          section('Tables that will be removed', p.tables.map(function (t) { return '<li><code>' + esc(t.name) + '</code> <span class="im-muted">' + Number(t.rows).toLocaleString() + ' rows</span></li>'; })) +
          section('Files that will be removed', p.files.map(function (f) { return '<li><code>' + esc(f) + '</code></li>'; })) +
          section('Folders that will be removed', p.folders.map(function (f) { return '<li><code>' + esc(f) + '/</code></li>'; })) +
          (p.missing.length ? '<div class="im-muted">Already gone: ' + esc(p.missing.join(', ')) + '</div>' : '') +
          (none ? '' : passwordHtml('im-pr') +
            '<label class="access-field-label" for="im-pr-word">Type <b>DELETE</b> to confirm<input class="access-input" id="im-pr-word" autocomplete="off"></label>') +
          '<p class="im-err" role="alert" hidden></p>',
        actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button>' +
          (none ? '' : '<button type="button" class="access-btn danger" data-act="go">Back up and delete</button>'),
        onMount: function (el, close) {
          el.querySelector('[data-act="cancel"]').addEventListener('click', close);
          if (none) return;
          var pw = wireMeter(el, 'im-pr');
          var go = el.querySelector('[data-act="go"]');
          go.addEventListener('click', function () {
            var x = pw();
            if (x.problem) { showErr(el, x.problem); return; }
            var word = el.querySelector('#im-pr-word').value.trim().toUpperCase();
            if (word !== 'DELETE') { showErr(el, 'Type DELETE to confirm.'); return; }
            busy(go, true);
            showErr(el, '');
            api().post('/api/access/interfaces/process', { id: id, password: x.pw, password_confirm: x.pw2, confirm_text: word }).then(function (res) {
              busy(go, false);
              if (res && res.success) { close(); toastOk('Cleanup Done', res.message); load(); }
              else if (!(res && res.cancelled)) { showErr(el, (res && res.message) || 'Not processed.'); load(); }
            });
          });
        }
      });
    });
  }

  // ---- Restore -------------------------------------------------------------

  function upload(form) {
    var send = function () {
      return fetch(api().getBaseUrl() + '/api/access/interfaces/restore-upload', { method: 'POST', credentials: 'same-origin', body: form })
        .then(function (r) { return r.json(); });
    };
    return send().then(function (d) {
      if (!d || !d.stepup_required) return d;
      return api().confirmIdentity(d).then(function (ok) { return ok ? send() : { success: false, cancelled: true }; });
    });
  }

  function openRestore() {
    var token = '';
    window.AccessModal.open({
      title: 'Restore from a backup', wide: true, sticky: true,
      sub: 'Upload a ZIP the Interface Manager made and give its password. It is checked first (password, AES-256, every file’s checksum); nothing changes until you confirm.',
      bodyHtml:
        '<div id="im-rs-step1">' +
          '<label class="access-field-label" for="im-rs-file">Backup ZIP (at most ' + esc(data.settings.upload_max) + ')<input type="file" class="access-input" id="im-rs-file" accept=".zip,application/zip"></label>' +
          '<label class="access-field-label" for="im-rs-pw">Backup password' + window.AccessKit.pwInput('im-rs-pw') + '</label>' +
        '</div>' +
        '<div id="im-rs-step2" hidden></div>' +
        '<p class="im-err" role="alert" hidden></p>',
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="go">Check backup</button>',
      onMount: function (el, close) {
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        var go = el.querySelector('[data-act="go"]');
        go.addEventListener('click', function () {
          var pwv = el.querySelector('#im-rs-pw').value;
          if (!token) {
            var f = el.querySelector('#im-rs-file').files[0];
            if (!f) { showErr(el, 'Choose the backup ZIP.'); return; }
            if (!pwv) { showErr(el, 'Enter the backup password.'); return; }
            var form = new FormData();
            form.append('backup', f);
            form.append('password', pwv);
            form.append('csrf_token', window.ACCESS_CSRF_TOKEN || '');
            busy(go, true);
            showErr(el, '');
            upload(form).then(function (res) {
              busy(go, false);
              if (!res || !res.success) { if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'The backup could not be checked.'); return; }
              token = res.token;
              var m = res.manifest;
              el.querySelector('#im-rs-step1').hidden = true;
              var s2 = el.querySelector('#im-rs-step2');
              s2.hidden = false;
              s2.innerHTML = '<div class="im-pill is-ok">Backup checked: password right, every file intact</div>' +
                '<div class="im-muted">Made ' + esc(String(m.created_at).slice(0, 16).replace('T', ' ')) + ' by ' + esc(m.created_by) + ' — ' + esc((m.interfaces || []).join(', ')) + '</div>' +
                '<div class="im-block"><div class="im-block-title">Tables (' + m.tables.length + ')</div><ul class="im-ul">' + m.tables.map(function (t) {
                  return '<li><code>' + esc(t.name) + '</code> <span class="im-muted">' + Number(t.rows).toLocaleString() + ' rows — ' + (t.exists ? 'replaces the table there now (kept aside)' : 'made again') + '</span></li>';
                }).join('') + '</ul></div>' +
                '<div class="im-block"><div class="im-block-title">Files (' + m.files.length + ')</div><ul class="im-ul">' + m.files.map(function (f) {
                  return '<li><code>' + esc(f.path) + '</code> <span class="im-muted">' + (f.locked ? 'protected: the restore will refuse it' : f.exists ? 'replaces the file there now (kept aside)' : 'made again') + '</span></li>';
                }).join('') + '</ul></div>' +
                '<label class="access-field-label" for="im-rs-word">Type <b>RESTORE</b> to confirm<input class="access-input" id="im-rs-word" autocomplete="off"></label>';
              go.textContent = 'Restore';
            });
            return;
          }
          var word = el.querySelector('#im-rs-word').value.trim().toUpperCase();
          if (word !== 'RESTORE') { showErr(el, 'Type RESTORE to confirm.'); return; }
          busy(go, true);
          showErr(el, '');
          api().post('/api/access/interfaces/restore', { token: token, password: pwv, confirm_text: word }).then(function (res) {
            busy(go, false);
            if (res && res.success) { close(); toastOk('Backup Restored', res.message); load(); }
            else if (!(res && res.cancelled)) showErr(el, (res && res.message) || 'Not restored.');
          });
        });
      }
    });
  }

  // ---- Audit Log -----------------------------------------------------------

  var ACTIONS = {
    iface_backup_created: 'Backup created', iface_backup_downloaded: 'Backup downloaded', iface_cleanup_requested: 'Cleanup requested (pending)',
    iface_cleanup_scheduled: 'Cleanup scheduled', iface_cleanup_cancelled: 'Cleanup cancelled', iface_cleanup_executed: 'Cleanup executed',
    iface_tables_deleted: 'Tables deleted', iface_files_deleted: 'Files deleted', iface_folders_deleted: 'Folders deleted',
    iface_purged: 'Deleted for good', iface_restore: 'Restore', iface_mapping_saved: 'Mapping saved', iface_failed: 'Failed operation'
  };
  function openAudit() {
    var m = window.AccessModal.open({ title: 'Interface Manager — Audit Log', wide: true, bodyHtml: window.AccessUI.loader('Loading…'),
      actionsHtml: '<button type="button" class="access-btn" data-act="close">Close</button>',
      onMount: function (el, close) { el.querySelector('[data-act="close"]').addEventListener('click', close); } });
    api().get('/api/access/interfaces/audit').then(function (d) {
      var body = m.el.querySelector('.access-modal-body');
      if (!d || !d.success) { body.innerHTML = '<div class="access-empty-state">' + esc((d && d.message) || 'Could not be loaded.') + '</div>'; return; }
      if (!d.entries.length) { body.innerHTML = '<div class="access-empty-state">Nothing logged yet.</div>'; return; }
      body.innerHTML = '<div class="access-table-wrap fill"><table class="access-table"><thead><tr><th>When</th><th>User ID</th><th>Username</th><th>Interface</th><th>Action</th><th>IP address</th><th>Status</th></tr></thead><tbody>' +
        d.entries.map(function (e) {
          return '<tr><td>' + when(e.at) + '</td><td>' + (e.user_id == null ? '-' : e.user_id) + '</td><td>' + esc(e.username || '-') + '</td>' +
            '<td class="im-wrap">' + esc(e.interfaces || '-') + '</td><td>' + esc(ACTIONS[e.action] || e.action) + (e.record ? ' <span class="im-muted">#' + esc(e.record) + '</span>' : '') + '</td>' +
            '<td>' + esc(e.ip || '-') + '</td><td>' + (e.status === 'failure' ? '<span class="im-pill is-bad" title="' + esc(e.error) + '">Failure</span>' : '<span class="im-pill is-ok">Success</span>') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    });
  }

  window.AccessInterfaces = { render: render, refresh: function () { if (root) load(); } };
})();
