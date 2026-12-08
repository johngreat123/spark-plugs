/**
 * Upload Users, on the Permissions tab, built as the workflow console's Upload
 * Data tab: a card with the steps, the template, the files still waiting and
 * the drop box, then a full window with a sheet of the file's rows. A file stays
 * on the server until its users are added or it is cleared, every change in the
 * sheet is saved as it is made, and only Close closes either window.
 * The rules are the server's: access/models/UserUpload.php.
 */
(function () {
  'use strict';

  const MAX_BYTES = 2097152;
  const MAX_ROWS = 500;
  const DOWNLOAD_MS = 1500;
  const ROUTE = '/api/access/permissions/users-';
  const ROLES = ['admin', 'customer'];
  const COLS = [
    { key: 'fullname', label: 'Full name' },
    { key: 'username', label: 'Username' },
    { key: 'role', label: 'Role' }
  ];
  const ICONS = {
    sheet: '<path d="M4 3h16v18H4z"/><path d="M4 9h16M4 15h16M10 3v18"/>',
    cloud: '<path d="M7 18a5 5 0 1 1 1-9.9A6 6 0 0 1 19 10a4 4 0 0 1-1 8"/><path d="M12 12v8M9 15l3-3 3 3"/>',
    down: '<path d="M12 3v12M7 11l5 5 5-5M4 20h16"/>',
    refresh: '<path d="M20 11a8 8 0 0 0-14-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14 4l2-2M20 20v-5h-5"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
    x: '<path d="M6 6l12 12M18 6L6 18"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="M16 16l5 5"/>',
    copy: '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/>',
    check: '<path d="M5 12l5 5 9-10"/>',
    users: '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M16 4a4 4 0 0 1 0 8M18 15a6 6 0 0 1 4 6"/>'
  };

  const esc = function (s) { return window.AccessModal.esc(s); };
  const api = function () { return window.AccessAPI; };
  const num = function (n) { return Number(n).toLocaleString('en-US'); };
  const plural = function (n, word) { return num(n) + ' ' + word + (n === 1 ? '' : 's'); };
  const icon = function (name) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[name] + '</svg>';
  };
  const when = function (s) {
    const d = new Date(String(s).replace(' ', 'T'));
    return isNaN(d) ? String(s) : d.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  };
  const wait = function (ms) { return new Promise(function (done) { setTimeout(done, ms); }); };
  const calm = function () { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; };
  const ask = function (o) { return window.AccessModal.confirm(Object.assign({ sticky: true, cls: 'au-glass' }, o)); };

  let onChanged = function () {};

  // The selection box over a cell. Offsets are summed up to the scrolling area
  // because a cell's offset parent is the table or the row, depending on the
  // moment; a row's own animation must not move the box.
  function placeBox(box, cell, area) {
    let x = 0, y = 0;
    for (let n = cell; n && n !== area; n = n.offsetParent) { x += n.offsetLeft; y += n.offsetTop; }
    box.style.width = cell.offsetWidth + 'px';
    box.style.height = cell.offsetHeight + 'px';
    box.style.transform = 'translate(' + x + 'px,' + y + 'px)';
  }

  // The template, after DOWNLOAD_MS of loader. The session is checked first,
  // so an expired one says so instead of saving an error as the file, and the
  // browser does the download itself: it copes with a weak connection or little
  // memory better than a copy held in the page.
  function downloadTemplate(btn) {
    if (btn.classList.contains('is-busy')) return;
    const label = btn.querySelector('.au-dl-label');
    const rest = label.textContent;
    btn.classList.add('is-busy');
    btn.setAttribute('aria-busy', 'true');
    label.textContent = 'Preparing…';
    Promise.all([api().get(ROUTE + 'drafts'), wait(DOWNLOAD_MS)]).then(function (done) {
      if (!done[0] || !done[0].success) throw new Error('refused');
      const a = document.createElement('a');
      a.href = api().getBaseUrl() + ROUTE + 'template';
      a.download = 'users_template.xlsx';
      document.body.appendChild(a);
      a.click();
      a.remove();
      btn.classList.remove('is-busy');
      btn.classList.add('is-done');
      label.textContent = 'Downloaded';
      return wait(1800);
    }).catch(function () {
      btn.classList.remove('is-busy');
      window.AccessToast.error('Not Downloaded', 'The template could not be fetched. Sign in again if your session ended, then try again.');
    }).then(function () {
      btn.classList.remove('is-done');
      btn.removeAttribute('aria-busy');
      label.textContent = rest;
    });
  }

  // Base64 of a chosen file, then the server's draft of it.
  function sendFile(file, replaceId) {
    return new Promise(function (resolve, reject) {
      if (!/\.(xlsx|csv)$/i.test(file.name)) { reject(new Error('Only .xlsx and .csv files can be uploaded.')); return; }
      if (file.size > MAX_BYTES) { reject(new Error('This file is larger than 2 MB.')); return; }
      const reader = new FileReader();
      reader.onerror = function () { reject(new Error('This file could not be read.')); };
      reader.onload = function () {
        api().post(ROUTE + 'upload', {
          name: file.name,
          replace: replaceId || '',
          data: String(reader.result).split(',')[1] || ''
        }).then(function (res) {
          if (res && res.success) resolve(res.draft);
          else reject(new Error((res && res.message) || 'This file could not be read.'));
        }).catch(function () { reject(new Error('Could not reach the server.')); });
      };
      reader.readAsDataURL(file);
    });
  }

  // ------------------------------------------------------------- The card

  function openCard() {
    let body, modal;
    let entered = false;

    function stepsHtml(hasDrafts) {
      const current = hasDrafts ? 3 : 1;
      return '<ol class="au-steps" aria-label="Steps">' + ['Download template', 'Fill it in', 'Upload &amp; check'].map(function (name, i) {
        const n = i + 1;
        const cls = n < current ? ' is-done' : n === current ? ' is-current' : '';
        return '<li class="au-step' + cls + '"' + (n === current ? ' aria-current="step"' : '') + '>' +
          '<span class="au-step-dot">' + (n < current ? icon('check') : n) + '</span><span>' + name + '</span></li>';
      }).join('') + '</ol>';
    }

    function waitingHtml(drafts) {
      if (!drafts.length) return '';
      return '<div class="au-waiting"><h4>Waiting to be added</h4><ul>' + drafts.map(function (d) {
        return '<li><span class="au-file-icon">' + icon('sheet') + '</span>' +
          '<div class="au-file-text"><strong>' + esc(d.name) + '</strong>' +
          '<span>Uploaded ' + esc(when(d.uploadedAt)) + ' &middot; ' + plural(d.rows, 'row') + ' &middot; ' + num(d.ready) + ' ready</span></div>' +
          '<div class="au-waiting-actions">' +
            '<button type="button" class="access-btn primary" data-au="continue" data-id="' + esc(d.id) + '">Continue</button>' +
            '<button type="button" class="access-btn" data-au="clear-draft" data-id="' + esc(d.id) + '" data-name="' + esc(d.name) + '">Clear</button>' +
          '</div></li>';
      }).join('') + '</ul></div>';
    }

    function paint(drafts, error) {
      body.innerHTML = stepsHtml(drafts.length > 0) + waitingHtml(drafts) +
        '<div class="au-template">' +
          '<span class="au-file-icon">' + icon('sheet') + '</span>' +
          '<div class="au-file-text"><strong>Users template</strong><span>Full name, Username and Role (admin or customer) &middot; .xlsx</span></div>' +
          '<button type="button" class="access-btn primary au-dl" data-au="template">' +
            '<span class="au-btn-icon au-dl-icon">' + icon('down') + '</span><span class="au-dl-spin" aria-hidden="true"></span>' +
            '<span class="au-btn-icon au-dl-tick">' + icon('check') + '</span><span class="au-dl-label">Download Excel</span>' +
          '</button>' +
        '</div>' +
        '<div class="au-drop" id="au-drop" role="button" tabindex="0" aria-label="Upload a file: drag and drop it here, or press Enter to browse">' +
          '<span class="au-drop-icon">' + icon('cloud') + '</span>' +
          '<strong id="au-drop-title">Drag and drop your file here</strong>' +
          '<span class="au-drop-or">or</span>' +
          '<span class="access-btn au-drop-browse">Browse files</span>' +
          '<span class="au-drop-hint" id="au-drop-hint">.xlsx or .csv &middot; up to ' + MAX_ROWS + ' users</span>' +
        '</div>' +
        '<input type="file" id="au-file" accept=".xlsx,.csv" hidden>' +
        (error ? '<div class="au-error" role="alert">' + esc(error) + '</div>' : '') +
        '<p class="au-note">Each new user gets their own temporary password, shown once with the sign-in PDF to send. They choose their own at first sign-in.</p>';

      if (!entered) {
        entered = true;
        body.classList.add('au-enter');
        setTimeout(function () { body.classList.remove('au-enter'); }, 900);
      }

      const drop = body.querySelector('#au-drop');
      const input = body.querySelector('#au-file');
      drop.addEventListener('click', function () { input.click(); });
      drop.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); }
      });
      ['dragenter', 'dragover'].forEach(function (t) {
        drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
      });
      drop.addEventListener('dragleave', function () { drop.classList.remove('is-over'); });
      drop.addEventListener('drop', function (e) {
        e.preventDefault();
        drop.classList.remove('is-over');
        if (e.dataTransfer.files[0]) take(e.dataTransfer.files[0]);
      });
      input.addEventListener('change', function () {
        if (input.files[0]) take(input.files[0]);
      });
    }

    function refresh(error) {
      return api().get(ROUTE + 'drafts').then(function (res) {
        paint((res && res.drafts) || [], error);
      }).catch(function () { paint([], error || 'Could not reach the server.'); });
    }

    function take(file) {
      const drop = body.querySelector('#au-drop');
      drop.classList.add('is-busy');
      body.querySelector('#au-drop-title').textContent = 'Checking ' + file.name + '…';
      body.querySelector('#au-drop-hint').textContent = 'Reading every row';
      sendFile(file, '').then(function (draft) {
        toSheet(draft);
      }).catch(function (e) { refresh(e.message); });
    }

    // The sheet grows out of this window, from where it stands.
    function toSheet(draft) {
      const from = modal.el.getBoundingClientRect();
      modal.close();
      openSheet(draft, from);
    }

    modal = window.AccessModal.open({
      title: 'Upload Users',
      sub: 'Add many users at once from Excel. Nothing is added until you say so.',
      wide: true,
      sticky: true,
      cls: 'au-glass',
      bodyHtml: window.AccessUI.loader('Loading…'),
      actionsHtml: '<button type="button" class="access-btn" data-au="close">Close</button>',
      onMount: function (el, close) {
        body = el.querySelector('.access-modal-body');
        el.querySelector('[data-au="close"]').addEventListener('click', close);
        body.addEventListener('click', function (e) {
          const btn = e.target.closest ? e.target.closest('[data-au]') : null;
          if (!btn) return;
          const id = btn.getAttribute('data-id');
          if (btn.getAttribute('data-au') === 'template') {
            downloadTemplate(btn);
          } else if (btn.getAttribute('data-au') === 'continue') {
            window.AccessUI.setBtnLoading(btn, true);
            api().get(ROUTE + 'open', { id: id }).then(function (res) {
              if (res && res.success) toSheet(res.draft);
              else refresh((res && res.message) || 'That file could not be opened.');
            }).catch(function () { refresh('Could not reach the server.'); });
          } else if (btn.getAttribute('data-au') === 'clear-draft') {
            ask({
              title: 'Clear this file?', danger: true, confirmLabel: 'Clear',
              message: esc(btn.getAttribute('data-name')) + ' and any changes to it are taken away. No user has been added from what is left in it.'
            }).then(function (yes) {
              if (!yes) return;
              api().post(ROUTE + 'clear', { id: id }).then(function () { refresh(); });
            });
          }
        });
        refresh();
      }
    });
    // A file dropped beside the box must not open in the browser.
    ['dragover', 'drop'].forEach(function (t) {
      modal.backdrop.addEventListener(t, function (e) { e.preventDefault(); });
    });
  }

  // ------------------------------------------------------------ The sheet

  function openSheet(draft, from) {
    const sheet = {
      id: draft.id, name: draft.name, uploadedAt: draft.uploadedAt,
      rows: [], shown: [], nextI: 1, filter: 'all', find: '', sel: null,
      timer: 0, saving: null, dirty: false, busy: false, seen: null
    };
    load(draft.rows);

    function load(rows) {
      sheet.rows = rows.map(function (r) {
        return { i: sheet.nextI++, line: r.line, fullname: r.fullname, username: r.username, role: r.role, problem: r.problem };
      });
    }
    const byI = function (i) { return sheet.rows.find(function (r) { return r.i === i; }); };
    const counts = function () {
      const bad = sheet.rows.filter(function (r) { return r.problem; }).length;
      return { all: sheet.rows.length, ready: sheet.rows.length - bad, bad: bad };
    };

    const el = document.createElement('div');
    el.className = 'au-modal';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-label', 'Users in ' + draft.name);
    const tool = function (act, ic, label, cls) {
      return '<button type="button" class="au-tool' + (cls || '') + '" data-au="' + act + '" title="' + label + '" aria-label="' + label + '">' +
        '<span class="au-btn-icon">' + icon(ic) + '</span><span class="au-tool-label">' + label + '</span></button>';
    };
    el.innerHTML = '<div class="au-card">' +
      '<header class="au-head"><span class="au-file-icon">' + icon('sheet') + '</span>' +
        '<div class="au-file-text"><strong id="au-name"></strong><span id="au-sub"></span></div>' +
        '<div class="au-head-tools">' +
          tool('new', 'cloud', 'Upload New File') + tool('replace', 'refresh', 'Replace File') + tool('clear', 'trash', 'Clear File', ' is-danger') +
          '<button type="button" class="au-tool au-close" data-au="close"><span class="au-btn-icon">' + icon('x') + '</span>Close</button>' +
        '</div></header>' +
      '<div class="au-tools">' +
        '<button type="button" class="au-add" data-au="add-row"><span class="au-btn-icon">' + icon('plus') + '</span>Add row</button>' +
        '<div class="au-chips" id="au-chips" role="group" aria-label="Show rows"></div>' +
        '<label class="au-find"><span class="au-btn-icon">' + icon('search') + '</span>' +
          '<input type="search" id="au-find" placeholder="Find a name or username" autocomplete="off" aria-label="Find a name or username"></label>' +
      '</div>' +
      '<div class="au-fbar"><span class="au-box" id="au-box"></span><span class="au-fx" aria-hidden="true">fx</span><span class="au-fval" id="au-fval"></span></div>' +
      '<div class="au-wrap" id="au-wrap"><table class="au-sheet"><thead><tr>' +
        '<th class="au-n" scope="col">Row</th><th class="au-act" scope="col"><span class="au-sr">Row actions</span></th>' +
        COLS.map(function (c) { return '<th scope="col">' + c.label + '</th>'; }).join('') +
        '<th class="au-st" scope="col">Check</th></tr></thead><tbody id="au-body"></tbody></table></div>' +
      '<footer class="au-foot"><p class="au-meta" id="au-meta"></p>' +
        '<button type="button" class="access-btn" data-au="close">Close</button>' +
        '<button type="button" class="access-btn primary" id="au-import" data-au="import"></button>' +
      '</footer>' +
      '<input type="file" id="au-file-m" accept=".xlsx,.csv" hidden>' +
    '</div>';
    document.body.appendChild(el);

    const $ = function (s) { return el.querySelector(s); };
    const wrap = $('#au-wrap');
    const bodyEl = $('#au-body');
    const fileIn = $('#au-file-m');
    const card = $('.au-card');
    const cursor = document.createElement('div');
    cursor.className = 'au-cursor';
    cursor.hidden = true;
    wrap.appendChild(cursor);
    let fileAction = '';

    // The selection is one box gliding from cell to cell.
    function placeCursor() {
      const cell = sheet.sel ? td(sheet.sel.i, sheet.sel.key) : null;
      cursor.hidden = !cell;
      if (!cell) return;
      placeBox(cursor, cell, wrap);
    }
    function shake() {
      card.classList.remove('is-nudged');
      void card.offsetWidth;      // so a second press shakes it again
      card.classList.add('is-nudged');
    }
    // inset(...) for the part of the card a rectangle on screen covers.
    function clipFor(rect) {
      const c = card.getBoundingClientRect();
      const k = card.offsetWidth / c.width || 1;
      const top = Math.max(0, (rect.top - c.top) * k);
      const left = Math.max(0, (rect.left - c.left) * k);
      const bottom = Math.max(0, (c.bottom - rect.bottom) * k);
      const right = Math.max(0, (c.right - rect.right) * k);
      return 'inset(' + top + 'px ' + right + 'px ' + bottom + 'px ' + left + 'px round 18px)';
    }
    function morphIn() {
      if (!from || calm() || !card.animate) return;
      card.animate([{ clipPath: clipFor(from) }, { clipPath: 'inset(0 0 0 0 round 14px)' }],
        { duration: 460, easing: 'cubic-bezier(.22,.9,.3,1)' });
      el.animate([{ backgroundColor: 'rgba(20,22,26,0)' }, { backgroundColor: 'rgba(20,22,26,0.5)' }], { duration: 460 });
    }
    // Back into the size of the card it came from, then the card takes over.
    function leave() {
      document.removeEventListener('keydown', onKey);
      const finish = function () {
        el.remove();
        document.body.classList.remove('au-open');
        openCard();
      };
      if (calm() || !card.animate) { finish(); return; }
      const c = card.getBoundingClientRect();
      const w = Math.min(780, c.width - 24);
      const h = Math.min(560, c.height - 24);
      const left = c.left + (c.width - w) / 2;
      const top = c.top + (c.height - h) / 2;
      const to = clipFor({ top: top, left: left, bottom: top + h, right: left + w });
      const out = card.animate([{ clipPath: 'inset(0 0 0 0 round 14px)', opacity: 1 }, { clipPath: to, opacity: 0.2 }],
        { duration: 300, easing: 'cubic-bezier(.5,0,.2,1)', fill: 'forwards' });
      out.onfinish = finish;
    }
    function onKey(e) {
      if (e.key === 'Escape' && !document.querySelector('.access-modal-backdrop')) shake();
    }
    document.addEventListener('keydown', onKey);

    function refilter() {
      const q = sheet.find.trim().toLowerCase();
      sheet.shown = sheet.rows.filter(function (r) {
        if (sheet.filter === 'ready' && r.problem) return false;
        if (sheet.filter === 'bad' && !r.problem) return false;
        return !q || r.fullname.toLowerCase().indexOf(q) !== -1 || r.username.toLowerCase().indexOf(q) !== -1;
      });
    }
    function statusHtml(r) {
      return r.problem ? '<span class="au-bad">' + esc(r.problem) + '</span>' : '<span class="au-ok">Ready</span>';
    }
    function rowHtml(r, n, wave) {
      const delay = wave && n < 18 ? ' style="--au-d:' + (n * 22) + 'ms"' : '';
      return '<tr class="au-r ' + (r.problem ? 'is-bad' : 'is-ready') + (wave ? ' au-in' : '') + '" data-i="' + r.i + '"' + delay + '>' +
        '<th class="au-n" scope="row">' + r.line + '</th>' +
        '<td class="au-act">' +
          '<button type="button" class="au-icon" data-au="dup" title="Duplicate this row" aria-label="Duplicate row ' + r.line + '">' + icon('copy') + '</button>' +
          '<button type="button" class="au-icon au-rm" data-au="del" title="Delete this row" aria-label="Delete row ' + r.line + '">' + icon('trash') + '</button>' +
        '</td>' +
        COLS.map(function (c) { return '<td class="au-c" data-k="' + c.key + '" tabindex="-1">' + esc(r[c.key]) + '</td>'; }).join('') +
        '<td class="au-st">' + statusHtml(r) + '</td></tr>';
    }
    function paintRows(wave) {
      refilter();
      bodyEl.innerHTML = sheet.shown.length ? sheet.shown.map(function (r, n) { return rowHtml(r, n, wave); }).join('')
        : '<tr><td colspan="6" class="au-none">' + (sheet.rows.length ? 'No rows match.' : 'No rows yet. Press Add row to start.') + '</td></tr>';
      markSel();
    }
    function paintSummary() {
      const n = counts();
      const was = sheet.seen;
      sheet.seen = n;
      const chip = function (key, label, count) {
        if (key !== 'all' && !count) return '';
        const on = sheet.filter === key;
        const pop = was && was[key] !== count ? ' is-pop' : '';
        return '<button type="button" class="au-chip is-' + key + (on ? ' is-on' : '') + pop + '" data-au="filter" data-filter="' + key + '" aria-pressed="' + on + '"><b>' + num(count) + '</b> ' + label + '</button>';
      };
      $('#au-chips').innerHTML = chip('all', 'All', n.all) + chip('ready', 'Ready', n.ready) + chip('bad', 'Problem', n.bad);
      $('#au-name').textContent = sheet.name;
      $('#au-sub').textContent = 'Uploaded ' + when(sheet.uploadedAt) + ' · ' + plural(n.all, 'row') + ' · saved as you go';
      $('#au-meta').innerHTML = (n.ready ? '<b>' + plural(n.ready, 'user') + '</b> ready to add' : '<b>Nobody</b> ready to add') +
        (n.bad ? ' &middot; ' + plural(n.bad, 'row') + ' to fix' : '') + ' &middot; a temporary password each';
      const btn = $('#au-import');
      btn.textContent = n.ready ? 'Add ' + plural(n.ready, 'user') : 'Nothing to add';
      btn.disabled = !n.ready || sheet.busy;
    }
    // After a check: the marks change, the rows and whatever is being typed stay.
    function paintStatus() {
      Array.prototype.forEach.call(bodyEl.querySelectorAll('tr.au-r'), function (tr) {
        const r = byI(Number(tr.getAttribute('data-i')));
        if (!r) return;
        const flipped = tr.classList.contains('is-bad') !== !!r.problem;
        tr.classList.toggle('is-bad', !!r.problem);
        tr.classList.toggle('is-ready', !r.problem);
        tr.querySelector('th.au-n').textContent = r.line;
        const status = tr.querySelector('td.au-st');
        status.innerHTML = statusHtml(r);
        if (flipped) status.firstChild.classList.add('is-flip');
      });
      paintSummary();
      paintBar();
    }
    function td(i, key) {
      const tr = bodyEl.querySelector('tr[data-i="' + i + '"]');
      return tr ? tr.querySelector('td[data-k="' + key + '"]') : null;
    }
    function markSel() {
      Array.prototype.forEach.call(bodyEl.querySelectorAll('.is-sel'), function (c) { c.classList.remove('is-sel'); });
      Array.prototype.forEach.call(bodyEl.querySelectorAll('.is-picked'), function (c) { c.classList.remove('is-picked'); });
      placeCursor();
      if (!sheet.sel) return;
      const cell = td(sheet.sel.i, sheet.sel.key);
      if (cell) { cell.classList.add('is-sel'); cell.parentNode.classList.add('is-picked'); }
    }
    function paintBar() {
      const r = sheet.sel && byI(sheet.sel.i);
      const c = r && COLS.find(function (x) { return x.key === sheet.sel.key; });
      $('#au-box').textContent = r ? 'Row ' + r.line + ' · ' + c.label : '';
      $('#au-fval').textContent = r ? r[sheet.sel.key] : '';
    }
    function select(i, key, quiet) {
      sheet.sel = { i: i, key: key };
      markSel();
      paintBar();
      const cell = td(i, key);
      if (cell && !quiet) {
        cell.focus({ preventScroll: true });
        cell.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      }
    }
    function move(dx, dy) {
      if (!sheet.sel) return;
      const x = COLS.findIndex(function (c) { return c.key === sheet.sel.key; }) + dx;
      const at = sheet.shown.findIndex(function (r) { return r.i === sheet.sel.i; }) + dy;
      const key = COLS[Math.min(COLS.length - 1, Math.max(0, x))].key;
      const row = sheet.shown[Math.min(sheet.shown.length - 1, Math.max(0, at))];
      if (row) select(row.i, key);
    }

    function renumber() { sheet.rows.forEach(function (r, n) { r.line = n + 1; }); }
    function setCell(r, key, value) {
      const v = key === 'role' ? value.trim().toLowerCase() : value.trim();
      if (r[key] === v) return false;
      r[key] = v;
      return true;
    }

    // ---- Saving: everything goes up, checked, a moment after the last change.
    function schedule() {
      sheet.dirty = true;
      clearTimeout(sheet.timer);
      sheet.timer = setTimeout(saveNow, 300);
    }
    function saveNow() {
      clearTimeout(sheet.timer);
      if (sheet.saving) return sheet.saving;
      if (!sheet.dirty) return Promise.resolve();
      sheet.dirty = false;
      const sent = sheet.rows.slice();
      sheet.saving = api().post(ROUTE + 'save', {
        id: sheet.id,
        rows: sent.map(function (r) { return { fullname: r.fullname, username: r.username, role: r.role }; })
      }).then(function (res) {
        sheet.saving = null;
        if (res && res.success) {
          if (!sheet.dirty) {
            res.draft.rows.forEach(function (back, n) {
              if (sent[n]) { sent[n].problem = back.problem; sent[n].line = back.line; }
            });
            paintStatus();
          }
        } else {
          window.AccessToast.error('Not Saved', (res && res.message) || 'Your change could not be saved.');
        }
        return sheet.dirty ? saveNow() : undefined;
      }).catch(function () {
        sheet.saving = null;
        sheet.dirty = true;
        window.AccessToast.error('Not Saved', 'Could not reach the server. Your change is kept here and tried again with the next one.');
      });
      return sheet.saving;
    }

    // ---- Typing in a cell: a role is picked, the rest are typed.
    function commitEdit(move2) {
      const box = bodyEl.querySelector('.au-cell-input');
      if (!box) return;
      const cell = box.parentNode;
      const r = byI(Number(cell.parentNode.getAttribute('data-i')));
      const key = cell.getAttribute('data-k');
      if (setCell(r, key, box.value)) { schedule(); }
      cell.classList.remove('is-editing');
      cell.textContent = r[key];
      paintBar();
      if (move2) move(move2[0], move2[1]);
      else if (document.activeElement === document.body || !document.activeElement) cell.focus({ preventScroll: true });
    }
    function cancelEdit() {
      const box = bodyEl.querySelector('.au-cell-input');
      if (!box) return;
      const cell = box.parentNode;
      const r = byI(Number(cell.parentNode.getAttribute('data-i')));
      cell.classList.remove('is-editing');
      cell.textContent = r[cell.getAttribute('data-k')];
      cell.focus({ preventScroll: true });
    }
    function startEdit(cell, typed) {
      if (!cell || cell.querySelector('.au-cell-input')) return;
      const r = byI(Number(cell.parentNode.getAttribute('data-i')));
      const key = cell.getAttribute('data-k');
      const label = COLS.find(function (c) { return c.key === key; }).label + ', row ' + r.line;
      cell.classList.add('is-editing');
      cell.textContent = '';
      let box;
      if (key === 'role') {
        box = document.createElement('select');
        const known = ROLES.indexOf(r.role) !== -1;
        box.innerHTML = (known ? '' : '<option value="' + esc(r.role) + '">' + esc(r.role || 'Choose…') + '</option>') +
          ROLES.map(function (x) { return '<option value="' + x + '"' + (x === r.role ? ' selected' : '') + '>' + x + '</option>'; }).join('');
        box.addEventListener('change', function () { commitEdit(); });
      } else {
        box = document.createElement('input');
        box.type = 'text';
        box.autocomplete = 'off';
        box.value = typed !== undefined ? typed : r[key];
        box.addEventListener('input', function () { $('#au-fval').textContent = box.value; });
      }
      box.className = 'au-cell-input';
      box.setAttribute('aria-label', label);
      box.addEventListener('blur', function () { commitEdit(); });
      box.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); commitEdit([0, 1]); }
        else if (e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); commitEdit([e.shiftKey ? -1 : 1, 0]); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cancelEdit(); }
        else e.stopPropagation();
      });
      cell.appendChild(box);
      box.focus();
      if (typed === undefined && box.select) box.select();
    }

    // ---- Rows
    function addRow(after) {
      if (sheet.rows.length >= MAX_ROWS) {
        window.AccessToast.warning('Sheet Full', 'The most at once is ' + MAX_ROWS + ' users.');
        return null;
      }
      const row = { i: sheet.nextI++, line: 0, fullname: '', username: '', role: '', problem: 'Full name is missing.' };
      if (after) Object.assign(row, { fullname: after.fullname, username: after.username, role: after.role, problem: 'Same username as row ' + after.line + '.' });
      sheet.rows.splice(after ? sheet.rows.indexOf(after) + 1 : sheet.rows.length, 0, row);
      renumber();
      return row;
    }
    function showRow(row, key) {
      sheet.filter = 'all';
      sheet.find = '';
      $('#au-find').value = '';
      schedule();
      paintRows();
      paintSummary();
      select(row.i, key);
      const tr = bodyEl.querySelector('tr[data-i="' + row.i + '"]');
      if (tr) tr.classList.add('au-new');
    }
    function removeRow(r) {
      const tr = bodyEl.querySelector('tr[data-i="' + r.i + '"]');
      const gone = function () {
        const n = sheet.rows.indexOf(r);
        if (n === -1) return;
        sheet.rows.splice(n, 1);
        renumber();
        if (sheet.sel && sheet.sel.i === r.i) sheet.sel = null;
        schedule();
        paintRows();
        paintSummary();
        paintBar();
      };
      if (tr && !calm()) { tr.classList.add('au-out'); wait(220).then(gone); }
      else gone();
    }
    // Rows copied from Excel come as tab-separated lines; they fill from the
    // selected cell, adding rows as they run past the end.
    function paste(text) {
      const lines = text.replace(/\r/g, '').replace(/\n$/, '').split('\n').map(function (l) { return l.split('\t'); });
      if (!sheet.sel) return;
      let row = byI(sheet.sel.i);
      const left = COLS.findIndex(function (c) { return c.key === sheet.sel.key; });
      let at = sheet.rows.indexOf(row);
      lines.forEach(function (cells) {
        const r = sheet.rows[at] || addRow();
        if (!r) return;
        cells.forEach(function (v, x) {
          const c = COLS[left + x];
          if (c) setCell(r, c.key, v);
        });
        at++;
      });
      schedule();
      paintRows();
      paintSummary();
      select(sheet.sel.i, sheet.sel.key);
    }

    // ---- Leaving, replacing, adding
    function closeSheet() {
      commitEdit();
      return saveNow().then(leave);
    }
    function replaceWith(draftNow) {
      sheet.id = draftNow.id;
      sheet.name = draftNow.name;
      sheet.uploadedAt = draftNow.uploadedAt;
      el.setAttribute('aria-label', 'Users in ' + draftNow.name);
      load(draftNow.rows);
      sheet.sel = null;
      sheet.filter = 'all';
      sheet.find = '';
      $('#au-find').value = '';
      paintRows(true);
      paintSummary();
      paintBar();
      if (sheet.rows.length) select(sheet.rows[0].i, 'fullname');
    }
    function progress(done, total) {
      const fill = $('#au-bar-fill');
      if (fill) fill.style.width = Math.max(4, Math.round(done / total * 100)) + '%';
      const label = $('#au-count');
      if (label) label.textContent = 'Adding users… ' + num(done) + ' of ' + num(total);
    }
    function addUsers() {
      const total = counts().ready;
      commitEdit();
      saveNow().then(function () {
        return ask({
          title: 'Add ' + plural(total, 'user') + '?', confirmLabel: 'Yes, add them', cancelLabel: 'No',
          message: 'Each gets a random temporary password, shown once afterwards with the sign-in PDFs to send. They must choose their own at first sign-in.' +
            (counts().bad ? ' ' + plural(counts().bad, 'row') + ' with a problem ' + (counts().bad === 1 ? 'stays' : 'stay') + ' here to fix.' : '')
        });
      }).then(function (yes) {
        if (!yes) return;
        sheet.busy = true;
        paintSummary();
        const over = document.createElement('div');
        over.className = 'au-over';
        over.setAttribute('role', 'status');
        over.innerHTML = '<div class="au-over-card"><span class="au-ring" aria-hidden="true"></span>' +
          '<strong id="au-count">Adding users…</strong>' +
          '<div class="au-bar"><span id="au-bar-fill"></span></div><span id="au-over-note">Keep this window open.</span></div>';
        card.appendChild(over);
        let added = 0;
        const issued = [];     // each new account's temporary password, from the server once
        // Shown once: the server keeps only the hashes.
        const offer = function () {
          if (!issued.length) return;
          if (window.AccessCredentials) window.AccessCredentials.show(issued.slice(), { kind: 'new' });
          else window.AccessToast.error('Passwords not shown', 'access-pdf.js is missing: reset these users’ passwords to give them one.');
        };
        const finish = function (error, rows) {
          sheet.busy = false;
          if (added) onChanged();
          if (rows === undefined || rows.length) offer();
          if (error) window.AccessToast.error('Upload Stopped', error + (added ? ' ' + plural(added, 'user') + ' added first.' : ''));
          if (rows === undefined) { over.remove(); paintSummary(); return; }
          if (!rows.length) {
            // A moment on the tick, then back to the card.
            over.classList.add('is-done');
            $('.au-ring').innerHTML = icon('check');
            $('#au-count').textContent = plural(added, 'user') + ' added';
            $('#au-over-note').textContent = 'Their temporary passwords come next: save or send them now.';
            wait(calm() ? 300 : 1100).then(function () {
              window.AccessToast.success('Users Added', plural(added, 'user') + ' added.');
              over.remove();
              leave();
              offer();
            });
            return;
          }
          over.remove();
          load(rows);
          sheet.sel = null;
          paintRows(true);
          paintSummary();
          paintBar();
          window.AccessToast.success('Users Added', plural(added, 'user') + ' added. ' + plural(rows.length, 'row') + ' still here to fix.');
        };
        const next = function () {
          api().post(ROUTE + 'import', { id: sheet.id }).then(function (res) {
            if (!res || !res.success) { finish((res && res.message) || 'The server refused this batch.'); return; }
            added += res.added;
            (res.credentials || []).forEach(function (c) { issued.push(c); });
            progress(added, total);
            const left = res.rows.filter(function (r) { return !r.problem; }).length;
            if (left) next(); else finish(null, res.rows);
          }).catch(function () { finish('Could not reach the server.'); });
        };
        next();
      });
    }

    fileIn.addEventListener('change', function () {
      const file = fileIn.files[0];
      fileIn.value = '';
      if (!file) return;
      sendFile(file, fileAction === 'replace' ? sheet.id : '').then(replaceWith).catch(function (e) {
        window.AccessToast.error('File Not Read', e.message);
      });
    });

    el.addEventListener('click', function (e) {
      if (e.target === el) { shake(); return; }
      const btn = e.target.closest ? e.target.closest('[data-au]') : null;
      if (!btn || sheet.busy) return;
      const act = btn.getAttribute('data-au');
      const tr = btn.closest('tr');
      const r = tr ? byI(Number(tr.getAttribute('data-i'))) : null;
      if (act === 'close') closeSheet();
      else if (act === 'import') addUsers();
      else if (act === 'add-row') { commitEdit(); const row = addRow(); if (row) { showRow(row, 'fullname'); startEdit(td(row.i, 'fullname')); } }
      else if (act === 'dup') { const row = addRow(r); if (row) showRow(row, 'username'); }
      else if (act === 'del') {
        if (!r.fullname && !r.username && !r.role) { removeRow(r); return; }
        ask({
          title: 'Delete row ' + r.line + '?', danger: true, confirmLabel: 'Delete',
          message: esc(r.fullname || r.username) + ' is taken out of this file.'
        }).then(function (yes) { if (yes) removeRow(r); });
      } else if (act === 'filter') {
        sheet.filter = btn.getAttribute('data-filter');
        paintRows(true);
        paintSummary();
      } else if (act === 'new' || act === 'replace') {
        commitEdit();
        saveNow().then(function () {
          if (act === 'new') { fileAction = 'new'; fileIn.click(); return; }
          ask({
            title: 'Replace this file?', confirmLabel: 'Choose a file',
            message: 'Every row here, and any change you made, gives way to the new file.'
          }).then(function (yes) { if (yes) { fileAction = 'replace'; fileIn.click(); } });
        });
      } else if (act === 'clear') {
        ask({
          title: 'Clear this file?', danger: true, confirmLabel: 'Clear',
          message: 'Every row here is taken away. No user has been added from them.'
        }).then(function (yes) {
          if (!yes) return;
          clearTimeout(sheet.timer);
          sheet.dirty = false;
          api().post(ROUTE + 'clear', { id: sheet.id }).then(leave);
        });
      }
    });
    bodyEl.addEventListener('click', function (e) {
      const cell = e.target.closest ? e.target.closest('td[data-k]') : null;
      if (cell && !cell.querySelector('.au-cell-input')) select(Number(cell.parentNode.getAttribute('data-i')), cell.getAttribute('data-k'));
    });
    bodyEl.addEventListener('dblclick', function (e) {
      const cell = e.target.closest ? e.target.closest('td[data-k]') : null;
      if (cell) startEdit(cell);
    });
    wrap.addEventListener('keydown', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      const cell = td(sheet.sel.i, sheet.sel.key);
      const moves = { ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };
      if (moves[e.key]) { e.preventDefault(); move(moves[e.key][0], moves[e.key][1]); }
      else if (e.key === 'Tab') { e.preventDefault(); move(e.shiftKey ? -1 : 1, 0); }
      else if (e.key === 'Enter' || e.key === 'F2') { e.preventDefault(); startEdit(cell); }
      else if (e.key === 'Delete' || e.key === 'Backspace') {
        e.preventDefault();
        if (setCell(byI(sheet.sel.i), sheet.sel.key, '')) { cell.textContent = ''; paintBar(); schedule(); }
      } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault();
        startEdit(cell, e.key);
      }
    });
    wrap.addEventListener('copy', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      e.clipboardData.setData('text/plain', byI(sheet.sel.i)[sheet.sel.key]);
      e.preventDefault();
    });
    wrap.addEventListener('paste', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      e.preventDefault();
      paste(e.clipboardData.getData('text/plain'));
    });
    $('#au-find').addEventListener('input', function (e) { sheet.find = e.target.value; paintRows(); });
    ['dragover', 'drop'].forEach(function (t) {
      el.addEventListener(t, function (e) { e.preventDefault(); });
    });

    window.addEventListener('resize', placeCursor);

    document.body.classList.add('au-open');
    morphIn();
    paintRows(true);
    paintSummary();
    paintBar();
    if (sheet.rows.length) select(sheet.rows[0].i, 'fullname');
  }

  window.AccessUserUpload = {
    icon: icon,
    placeBox: placeBox,
    open: function (changed) {
      onChanged = changed || onChanged;
      openCard();
    }
  };
})();
