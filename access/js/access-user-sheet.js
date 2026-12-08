/**
 * Edit all: the existing users as one spreadsheet, on the look of the Upload
 * Users sheet. Nothing reaches an account until Save: rows are only checked as
 * they change, and the server applies the same rules as the single-user actions
 * (UserBulkEdit). The New password column is write-only: it starts empty for
 * everyone, holds what is typed for as long as this window is open, and is
 * hashed on the server. A stored password can never be read here.
 *
 * Add User is the same sheet with new rows: mode 'add' starts from one empty
 * row, grows as it is filled, and sends what it holds to UserBulkAdd.
 */
(function () {
  const ROUTE = '/api/access/permissions/';
  const BATCH = 40;   // UserBulkEdit::MAX_SAVE
  const FIELDS = ['fullname', 'username', 'role', 'status'];
  const STATUSES = ['active', 'blocked'];
  const EDIT_COLS = [
    { key: 'fullname', label: 'Full name' },
    { key: 'username', label: 'Username' },
    { key: 'role', label: 'Role' },
    { key: 'status', label: 'Status' },
    { key: 'pw', label: 'New password' }
  ];
  const ADD_COLS = [
    { key: 'fullname', label: 'Full name' },
    { key: 'username', label: 'Username' },
    { key: 'role', label: 'Role' },
    { key: 'pw', label: 'Password' }
  ];
  const MAX_ROWS = 500;   // UserBulkAdd::MAX_CHECK
  const LOCKED_NOTE = {
    role: 'You cannot change your own role.',
    status: 'You cannot block your own account.',
    pw: 'Change your own password from Account security in the workflow console.'
  };

  const esc = function (s) { return window.AccessModal.esc(s); };
  const api = function () { return window.AccessAPI; };
  const icon = function (name) { return window.AccessUserUpload.icon(name); };
  const plural = function (n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); };
  const wait = function (ms) { return new Promise(function (done) { setTimeout(done, ms); }); };
  const calm = function () { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; };
  const ask = function (o) { return window.AccessModal.confirm(Object.assign({ sticky: true, cls: 'au-glass' }, o)); };

  function openSheet(users, roles, opts) {
    const add = opts.mode === 'add';
    const COLS = add ? ADD_COLS : EDIT_COLS;
    const ENDPOINT = ROUTE + (add ? 'users-add' : 'users-edit');
    const me = window.ACCESS_USER || {};
    const isDev = me.role === 'developer';
    const choices = { status: STATUSES, role: roles.filter(function (r) { return isDev || r !== 'developer'; }) };
    // issued: the users saved with a password typed here, and that password - kept in this
    // window only, for their sign-in PDF (user, 2026-11-20); gone when the sheet closes.
    const sheet = { rows: [], shown: [], filter: 'all', find: opts.find || '', sel: null, showPw: false, busy: false, timer: 0, seq: 0, next: -1, issued: [] };
    sheet.rows = add ? [blankRow()] : users.map(function (u, n) { return toRow(u, n + 1); });
    renumber();

    function toRow(u, line) {
      const base = {};
      FIELDS.forEach(function (f) { base[f] = String(u[f] == null ? '' : u[f]); });
      return Object.assign({ id: Number(u.id), line: line, base: base, pw: '', problem: null, saved: false,
        self: Number(u.id) === Number(me.id) }, base);
    }
    // A new row, numbered downward so it can never be taken for a real user's id.
    function blankRow() {
      const role = choices.role.indexOf('customer') !== -1 ? 'customer' : (choices.role[0] || '');
      const base = { fullname: '', username: '', role: role, status: 'active' };
      return Object.assign({ id: sheet.next--, line: 0, base: base, pw: '', problem: null, saved: false, self: false }, base);
    }
    function renumber() { sheet.rows.forEach(function (r, n) { r.line = n + 1; }); }
    const byId = function (id) { return sheet.rows.find(function (r) { return r.id === id; }); };
    const locked = function (r, key) { return add ? r.saved : r.self && Boolean(LOCKED_NOTE[key]); };
    const lockNote = function (key) { return add ? 'Already added. Use Edit all to change this user.' : LOCKED_NOTE[key]; };
    const changedCell = function (r, key) { return key === 'pw' ? r.pw !== '' : r[key] !== r.base[key]; };
    const changed = function (r) { return COLS.some(function (c) { return changedCell(r, c.key); }); };
    const changedRows = function () { return sheet.rows.filter(changed); };
    const payload = function (r) {
      return { id: r.id, was: r.base, fullname: r.fullname, username: r.username, role: r.role, status: r.status, password: r.pw };
    };
    // There is always an empty row to type into.
    function ensureBlank() {
      if (!sheet.rows.some(function (r) { return !r.saved && !changed(r); })) sheet.rows.push(blankRow());
      renumber();
    }

    const el = document.createElement('div');
    el.className = 'au-modal';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-label', add ? 'Add users' : 'Edit users');
    el.innerHTML = '<div class="au-card">' +
      '<header class="au-head"><span class="au-file-icon">' + icon('users') + '</span>' +
        '<div class="au-file-text"><strong>' + (add ? 'Add users' : 'Edit users') + '</strong><span id="ue-sub"></span></div>' +
        '<div class="au-head-tools"><button type="button" class="au-tool au-close" data-ue="close">' +
          '<span class="au-btn-icon">' + icon('x') + '</span>Close</button></div></header>' +
      '<div class="au-tools">' +
        (add ? '<button type="button" class="au-add" data-ue="add-row"><span class="au-btn-icon">' + icon('plus') + '</span>Add row</button>' : '') +
        '<div class="au-chips" id="ue-chips" role="group" aria-label="Show rows"></div>' +
        '<label class="ue-show"><input type="checkbox" id="ue-show"> Show typed passwords</label>' +
        '<label class="au-find"><span class="au-btn-icon">' + icon('search') + '</span>' +
          '<input type="search" id="ue-find" placeholder="Find a name or username" autocomplete="off" aria-label="Find a name or username"></label>' +
      '</div>' +
      '<div class="au-fbar"><span class="au-box" id="ue-box"></span><span class="au-fx" aria-hidden="true">fx</span><span class="au-fval" id="ue-fval"></span></div>' +
      '<div class="au-wrap" id="ue-wrap"><table class="au-sheet ue-sheet"><thead><tr>' +
        '<th class="au-n" scope="col">Row</th><th class="ue-undo" scope="col"><span class="au-sr">' + (add ? 'Remove' : 'Undo') + '</span></th>' +
        COLS.map(function (c) { return '<th scope="col">' + c.label + '</th>'; }).join('') +
        '<th class="au-st" scope="col">Check</th></tr></thead><tbody id="ue-body"></tbody></table></div>' +
      '<footer class="au-foot"><p class="au-meta" id="ue-meta"></p>' +
        '<button type="button" class="access-btn" data-ue="pdfs" id="ue-pdfs" hidden title="The sign-in details of the users saved here, as PDFs to send">Sign-in PDFs</button>' +
        '<button type="button" class="access-btn" data-ue="discard" id="ue-discard">' + (add ? 'Clear all' : 'Discard changes') + '</button>' +
        '<button type="button" class="access-btn" data-ue="close">Close</button>' +
        '<button type="button" class="access-btn primary" data-ue="save" id="ue-save"></button>' +
      '</footer></div>';
    document.body.appendChild(el);

    const $ = function (s) { return el.querySelector(s); };
    const wrap = $('#ue-wrap');
    const bodyEl = $('#ue-body');
    const card = $('.au-card');
    const cursor = document.createElement('div');
    cursor.className = 'au-cursor';
    cursor.hidden = true;
    wrap.appendChild(cursor);
    $('#ue-find').value = sheet.find;

    function shake() {
      card.classList.remove('is-nudged');
      void card.offsetWidth;      // so a second press shakes it again
      card.classList.add('is-nudged');
    }
    function onKey(e) {
      if (e.key === 'Escape' && !document.querySelector('.access-modal-backdrop')) shake();
    }
    function onUnload(e) {
      if (changedRows().length) { e.preventDefault(); e.returnValue = ''; }
    }
    function placeCursor() {
      const cell = sheet.sel ? td(sheet.sel.id, sheet.sel.key) : null;
      cursor.hidden = !cell;
      if (!cell) return;
      window.AccessUserUpload.placeBox(cursor, cell, wrap);
    }
    function leave() {
      clearTimeout(sheet.timer);
      document.removeEventListener('keydown', onKey);
      window.removeEventListener('beforeunload', onUnload);
      window.removeEventListener('resize', placeCursor);
      const finish = function () {
        el.remove();
        document.body.classList.remove('au-open');
      };
      if (calm() || !card.animate) { finish(); return; }
      card.animate([{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'scale(.97)' }],
        { duration: 180, easing: 'ease-in', fill: 'forwards' }).onfinish = finish;
    }

    // ---- Painting
    function matches(r) {
      if (sheet.filter === 'changed' && !changed(r)) return false;
      if (sheet.filter === 'bad' && !r.problem) return false;
      const q = sheet.find.trim().toLowerCase();
      return !q || r.fullname.toLowerCase().indexOf(q) !== -1 || r.username.toLowerCase().indexOf(q) !== -1
        || r.base.fullname.toLowerCase().indexOf(q) !== -1 || r.base.username.toLowerCase().indexOf(q) !== -1;
    }
    function pwText(r) {
      if (add && r.saved) return '<span class="ue-hashed">Hashed</span>';
      if (r.self) return '<span class="ue-hint">Locked</span>';
      if (!r.pw) return '<span class="ue-hint">' + (add ? 'Type a password' : 'Type to set') + '</span>';
      return sheet.showPw ? esc(r.pw) : '<span class="ue-dots">' + '&#8226;'.repeat(Math.min(r.pw.length, 16)) + '</span>';
    }
    function cellHtml(r, key) {
      if (key === 'pw') return pwText(r);
      if (key === 'status') return '<span class="ue-status is-' + esc(r.status) + '">' + esc(r.status) + '</span>';
      return esc(r[key]);
    }
    function cellClass(r, key) {
      return 'au-c' + (changedCell(r, key) ? ' is-changed' : '') + (locked(r, key) ? ' is-locked' : '');
    }
    function statusHtml(r) {
      if (r.problem) return '<span class="au-bad">' + esc(r.problem) + '</span>';
      if (changed(r)) return '<span class="ue-pending">Not saved yet</span>';
      if (r.saved) return '<span class="au-ok">' + (add ? 'Added. Password hashed.' : 'Saved') + '</span>';
      return '';
    }
    function rowClass(r) {
      return 'au-r ' + (r.problem ? 'is-bad' : changed(r) ? 'is-pending' : 'ue-still');
    }
    function rowTool(r) {
      if (!add) {
        return '<button type="button" class="au-icon" data-ue="undo" title="Undo this row" aria-label="Undo changes to row ' + r.line + '"' +
          (changed(r) ? '' : ' hidden') + '>' + icon('refresh') + '</button>';
      }
      return r.saved ? '' : '<button type="button" class="au-icon au-rm" data-ue="del" title="Remove this row" aria-label="Remove row ' + r.line + '">' + icon('trash') + '</button>';
    }
    function rowHtml(r, n, wave) {
      const delay = wave && n < 18 ? ' style="--au-d:' + (n * 22) + 'ms"' : '';
      return '<tr class="' + rowClass(r) + (wave ? ' au-in' : '') + '" data-id="' + r.id + '"' + delay + '>' +
        '<th class="au-n" scope="row">' + r.line + '</th>' +
        '<td class="ue-undo">' + rowTool(r) + '</td>' +
        COLS.map(function (c) {
          return '<td class="' + cellClass(r, c.key) + '" data-k="' + c.key + '" tabindex="-1"' +
            (locked(r, c.key) ? ' title="' + esc(lockNote(c.key)) + '"' : '') + '>' + cellHtml(r, c.key) + '</td>';
        }).join('') +
        '<td class="au-st">' + statusHtml(r) + '</td></tr>';
    }
    function paintRows(wave) {
      sheet.shown = sheet.rows.filter(matches);
      bodyEl.innerHTML = sheet.shown.length ? sheet.shown.map(function (r, n) { return rowHtml(r, n, wave); }).join('')
        : '<tr><td colspan="' + (COLS.length + 3) + '" class="au-none">No users match.</td></tr>';
      markSel();
      paintBar();
    }
    function tr(id) { return bodyEl.querySelector('tr[data-id="' + id + '"]'); }
    function td(id, key) {
      const row = tr(id);
      return row ? row.querySelector('td[data-k="' + key + '"]') : null;
    }
    function paintRow(r) {
      const row = tr(r.id);
      if (row) {
        row.className = rowClass(r) + (row.classList.contains('is-picked') ? ' is-picked' : '');
        row.querySelector('.au-st').innerHTML = statusHtml(r);
        const undo = row.querySelector('[data-ue="undo"]');
        if (undo) undo.hidden = !changed(r);
        COLS.forEach(function (c) {
          const cell = row.querySelector('td[data-k="' + c.key + '"]');
          if (cell.querySelector('.au-cell-input')) return;
          cell.className = cellClass(r, c.key) + (cell.classList.contains('is-sel') ? ' is-sel' : '');
          cell.innerHTML = cellHtml(r, c.key);
        });
      }
    }
    function paintSummary() {
      const bad = sheet.rows.filter(function (r) { return r.problem; }).length;
      const count = changedRows().length;
      const ready = changedRows().filter(function (r) { return !r.problem; }).length;
      const chip = function (key, label, n, cls) {
        return '<button type="button" class="au-chip ' + cls + (sheet.filter === key ? ' is-on' : '') + '" data-ue="filter" data-filter="' + key +
          '" aria-pressed="' + (sheet.filter === key) + '"><b>' + n + '</b>' + label + '</button>';
      };
      $('#ue-chips').innerHTML = chip('all', 'All', sheet.rows.length, '') + chip('changed', add ? 'To add' : 'Changed', count, 'is-ready') + chip('bad', 'Problem', bad, 'is-bad');
      $('#ue-sub').textContent = add ? 'Nobody is added until you press Save' : plural(sheet.rows.length, 'user') + ' · nothing changes until you press Save';
      const pwCount = changedRows().filter(function (r) { return r.pw; }).length;
      if (add) {
        $('#ue-meta').innerHTML = count ? '<b>' + plural(count, 'user') + '</b> to add. Passwords are hashed before they are stored.'
          : 'Type in a cell, then Tab or Enter. A new row appears as you go.';
      } else {
        $('#ue-meta').innerHTML = count
          ? '<b>' + plural(count, 'user') + '</b> changed' + (pwCount ? ', <b>' + plural(pwCount, 'new password') + '</b>' : '') + '.'
          : 'Double-click a cell or start typing. Stored passwords are never shown.';
      }
      const save = $('#ue-save');
      save.textContent = ready ? 'Save ' + plural(ready, 'user') : 'Save';
      save.disabled = sheet.busy || !ready;
      $('#ue-discard').disabled = sheet.busy || !count;
    }
    function markSel() {
      Array.prototype.forEach.call(bodyEl.querySelectorAll('.is-sel'), function (c) { c.classList.remove('is-sel'); });
      Array.prototype.forEach.call(bodyEl.querySelectorAll('.is-picked'), function (c) { c.classList.remove('is-picked'); });
      placeCursor();
      if (!sheet.sel) return;
      const cell = td(sheet.sel.id, sheet.sel.key);
      if (cell) { cell.classList.add('is-sel'); cell.parentNode.classList.add('is-picked'); }
    }
    function paintBar() {
      const r = sheet.sel && byId(sheet.sel.id);
      const c = r && COLS.find(function (x) { return x.key === sheet.sel.key; });
      $('#ue-box').textContent = r ? (r.username || 'Row ' + r.line) + ' · ' + c.label : '';
      const fval = $('#ue-fval');
      if (!r) { fval.textContent = ''; return; }
      if (sheet.sel.key === 'pw') {
        fval.textContent = locked(r, 'pw') ? lockNote('pw') : (r.pw ? (sheet.showPw ? r.pw : '•'.repeat(Math.min(r.pw.length, 16))) : window.ACCESS_PASSWORD_HINT || '');
      } else {
        fval.textContent = r[sheet.sel.key];
      }
    }
    function select(id, key, quiet) {
      sheet.sel = { id: id, key: key };
      markSel();
      paintBar();
      const cell = td(id, key);
      if (cell && !quiet) {
        cell.focus({ preventScroll: true });
        cell.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      }
    }
    // `grow`: Tab or Enter, which in the add sheet run on to the next row,
    // making it when the last one has something in it.
    function move(dx, dy, grow) {
      if (!sheet.sel) return;
      let x = COLS.findIndex(function (c) { return c.key === sheet.sel.key; }) + dx;
      let at = sheet.shown.findIndex(function (r) { return r.id === sheet.sel.id; }) + dy;
      if (add && grow) {
        if (x >= COLS.length || (dy > 0 && x === COLS.length - 1)) { x = 0; at = Math.max(at, sheet.shown.findIndex(function (r) { return r.id === sheet.sel.id; }) + 1); }
        const last = sheet.shown[sheet.shown.length - 1];
        if (at >= sheet.shown.length && last && changed(last) && sheet.filter === 'all' && !sheet.find.trim()) {
          sheet.rows.push(blankRow());
          renumber();
          paintRows();
          paintSummary();
        }
      }
      const key = COLS[Math.min(COLS.length - 1, Math.max(0, x))].key;
      const row = sheet.shown[Math.min(sheet.shown.length - 1, Math.max(0, at))];
      if (row) select(row.id, key);
    }

    // ---- Changing a cell: a password stays exactly as typed, the rest are tidied.
    function setCell(r, key, value) {
      if (locked(r, key)) return false;
      let v = key === 'pw' ? value : value.trim();
      if (add && key === 'role') v = v.toLowerCase();
      if (r[key] === v) return false;
      r[key] = v;
      r.saved = false;
      return true;
    }
    function touched(r) {
      sheet.seq++;   // a check still on its way knows less than this
      if (!changed(r)) r.problem = null;
      paintRow(r);
      paintSummary();
      paintBar();
      clearTimeout(sheet.timer);
      sheet.timer = setTimeout(checkRows, 350);
    }
    // Rows that fail are marked here, so Save can say what it will do.
    // `strict` is Save. Until then, the add sheet's row in hand is not told what
    // it has not reached yet.
    function applyProblems(results, strict) {
      results.forEach(function (res) {
        const r = byId(Number(res.id));
        if (!r) return;
        const typing = add && !strict && sheet.sel && sheet.sel.id === r.id && /is missing\.$/.test(res.problem || '');
        r.problem = typing ? null : res.problem || null;
        paintRow(r);
      });
      paintSummary();
    }
    function checkRows(strict) {
      clearTimeout(sheet.timer);
      const rows = changedRows();
      const seq = ++sheet.seq;
      if (!rows.length) return Promise.resolve(true);
      return api().post(ENDPOINT, { dry: true, rows: rows.map(payload) }).then(function (res) {
        if (!res || !res.success) {
          window.AccessToast.error('Not Checked', (res && res.message) || 'These rows could not be checked.');
          return false;
        }
        if (seq === sheet.seq) applyProblems(res.results, strict === true);
        return true;
      }).catch(function () {
        window.AccessToast.error('Not Checked', 'Could not reach the server.');
        return false;
      });
    }

    // ---- Typing in a cell: a role and a status are picked, the rest are typed.
    function commitEdit(move2) {
      const box = bodyEl.querySelector('.au-cell-input');
      if (!box) return;
      const cell = box.parentNode;
      const r = byId(Number(cell.parentNode.getAttribute('data-id')));
      const key = cell.getAttribute('data-k');
      const value = box.value;
      box.dataset.done = '1';   // its blur, fired as it goes, must not commit again
      box.remove();
      cell.classList.remove('is-editing');
      const did = setCell(r, key, value);
      cell.innerHTML = cellHtml(r, key);
      if (did) touched(r); else paintRow(r);
      if (move2) move(move2[0], move2[1], true);
      else if (document.activeElement === document.body || !document.activeElement) cell.focus({ preventScroll: true });
    }
    function cancelEdit() {
      const box = bodyEl.querySelector('.au-cell-input');
      if (!box) return;
      const cell = box.parentNode;
      const r = byId(Number(cell.parentNode.getAttribute('data-id')));
      box.dataset.done = '1';   // its blur, fired as it goes, must not commit again
      box.remove();
      cell.classList.remove('is-editing');
      cell.innerHTML = cellHtml(r, cell.getAttribute('data-k'));
      paintBar();
      cell.focus({ preventScroll: true });
    }
    function startEdit(cell, typed) {
      if (!cell || cell.querySelector('.au-cell-input')) return;
      const r = byId(Number(cell.parentNode.getAttribute('data-id')));
      const key = cell.getAttribute('data-k');
      if (locked(r, key)) { window.AccessToast.warning('Locked', lockNote(key)); return; }
      const label = COLS.find(function (c) { return c.key === key; }).label + ', ' + (r.username || 'row ' + r.line);
      cell.classList.add('is-editing');
      cell.textContent = '';
      let box;
      if (choices[key]) {
        box = document.createElement('select');
        const list = choices[key].indexOf(r[key]) === -1 ? [r[key]].concat(choices[key]) : choices[key];
        box.innerHTML = list.map(function (x) { return '<option value="' + esc(x) + '"' + (x === r[key] ? ' selected' : '') + '>' + esc(x) + '</option>'; }).join('');
        box.addEventListener('change', function () { commitEdit(); });
      } else {
        box = document.createElement('input');
        if (key === 'pw') {
          box.type = sheet.showPw ? 'text' : 'password';
          box.autocomplete = 'new-password';
          box.spellcheck = false;
        } else {
          box.type = 'text';
          box.autocomplete = 'off';
        }
        box.value = typed !== undefined ? typed : r[key];
        box.addEventListener('input', function () {
          $('#ue-fval').textContent = key === 'pw' && !sheet.showPw ? '•'.repeat(Math.min(box.value.length, 16)) : box.value;
        });
      }
      box.className = 'au-cell-input';
      box.setAttribute('aria-label', label);
      box.addEventListener('blur', function () { if (!box.dataset.done) commitEdit(); });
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

    function addRow() {
      commitEdit();
      if (sheet.rows.length >= MAX_ROWS) {
        window.AccessToast.warning('Sheet Full', 'The most at once is ' + MAX_ROWS + ' users.');
        return;
      }
      sheet.filter = 'all';
      sheet.find = '';
      $('#ue-find').value = '';
      let row = sheet.rows.find(function (r) { return !r.saved && !changed(r); });
      if (!row) {
        row = blankRow();
        sheet.rows.push(row);
        renumber();
      }
      paintRows();
      paintSummary();
      select(row.id, 'fullname');
      startEdit(td(row.id, 'fullname'));
    }
    function removeRow(r) {
      const row = tr(r.id);
      const gone = function () {
        sheet.rows.splice(sheet.rows.indexOf(r), 1);
        if (sheet.sel && sheet.sel.id === r.id) sheet.sel = null;
        ensureBlank();
        sheet.seq++;
        paintRows();
        paintSummary();
        clearTimeout(sheet.timer);
        sheet.timer = setTimeout(checkRows, 350);
      };
      if (row && !calm()) { row.classList.add('au-out'); wait(220).then(gone); }
      else gone();
    }
    function undoRow(r) {
      FIELDS.forEach(function (f) { r[f] = r.base[f]; });
      r.pw = '';
      r.problem = null;
      paintRow(r);
      paintSummary();
      paintBar();
      clearTimeout(sheet.timer);
      sheet.timer = setTimeout(checkRows, 350);
    }
    // Rows copied from Excel come as tab-separated lines; they fill from the
    // selected cell, over the rows shown. There are no new rows here.
    function paste(text) {
      if (!sheet.sel) return;
      const lines = text.replace(/\r/g, '').replace(/\n$/, '').split('\n').map(function (l) { return l.split('\t'); });
      const left = COLS.findIndex(function (c) { return c.key === sheet.sel.key; });
      let at = sheet.shown.findIndex(function (r) { return r.id === sheet.sel.id; });
      const hit = [];
      let grew = false;
      lines.forEach(function (cells) {
        if (add && at >= sheet.shown.length && sheet.rows.length < MAX_ROWS) {
          const fresh = blankRow();
          sheet.rows.push(fresh);
          sheet.shown.push(fresh);
          grew = true;
        }
        const r = sheet.shown[at++];
        if (!r) return;
        cells.forEach(function (v, x) {
          const c = COLS[left + x];
          if (c && setCell(r, c.key, v) && hit.indexOf(r) === -1) hit.push(r);
        });
      });
      if (grew) { renumber(); paintRows(); }
      hit.forEach(touched);
      if (grew) ensureBlank();
      if (grew) { paintRows(); paintSummary(); }
      if (!add && lines.length > sheet.shown.length) window.AccessToast.warning('Some Rows Left Out', 'Only the rows on show were filled.');
    }

    // ---- Saving
    function progress(done, total) {
      const fill = $('#ue-bar-fill');
      if (fill) fill.style.width = Math.max(4, Math.round(done / total * 100)) + '%';
      const label = $('#ue-count');
      if (label) label.textContent = 'Saving… ' + done + ' of ' + total;
    }
    function confirmAddText(good) {
      const left = sheet.rows.filter(function (r) { return r.problem; }).length;
      return (good.length === 1 ? 'The password is' : 'Each password is') + ' hashed before it is stored, and the server proves the stored hash matches before it keeps the account. ' +
        (good.length === 1 ? 'They must choose their own at first sign-in.' : 'They must each choose their own at first sign-in.') +
        (left ? ' ' + plural(left, 'row') + ' with a problem ' + (left === 1 ? 'stays' : 'stay') + ' here to fix.' : '');
    }
    function confirmText(good) {
      const pw = good.filter(function (r) { return r.pw; }).length;
      const blocked = good.filter(function (r) { return r.status === 'blocked' && r.base.status !== 'blocked'; }).length;
      const left = sheet.rows.filter(function (r) { return r.problem; }).length;
      const parts = [];
      if (pw) parts.push(pw === 1 ? 'The user with a new password is signed out and must choose their own at next sign-in.'
        : 'The ' + pw + ' users with a new password are signed out and must choose their own at next sign-in.');
      if (blocked) parts.push(plural(blocked, 'user') + ' will be blocked and signed out.');
      if (left) parts.push(plural(left, 'row') + ' with a problem ' + (left === 1 ? 'stays' : 'stay') + ' here to fix.');
      return parts.join(' ') || 'The changes in the sheet are applied to these accounts.';
    }
    function saveAll() {
      commitEdit();
      checkRows(true).then(function (ok) {
        if (!ok) return;
        const good = changedRows().filter(function (r) { return !r.problem; });
        if (!good.length) {
          sheet.filter = 'bad';
          paintRows();
          paintSummary();
          window.AccessToast.warning('Nothing To Save', 'Fix the rows marked in red first.');
          return;
        }
        ask({
          title: (add ? 'Add ' : 'Save ') + plural(good.length, 'user') + '?', confirmLabel: add ? 'Yes, add' : 'Yes, save', cancelLabel: 'No',
          message: esc(add ? confirmAddText(good) : confirmText(good))
        }).then(function (yes) { if (yes) runSave(good); });
      });
    }
    function runSave(good) {
      sheet.busy = true;
      paintSummary();
      const over = document.createElement('div');
      over.className = 'au-over';
      over.setAttribute('role', 'status');
      over.innerHTML = '<div class="au-over-card"><span class="au-ring" aria-hidden="true"></span>' +
        '<strong id="ue-count">Saving…</strong><div class="au-bar"><span id="ue-bar-fill"></span></div><span id="ue-note">Keep this window open.</span></div>';
      card.appendChild(over);
      const total = good.length;
      let saved = 0;
      let refused = 0;
      let hashed = 0;
      const issuedNow = [];
      // Their sign-in details, as PDFs to send (access-pdf.js).
      const offerPdfs = function () {
        if (issuedNow.length && window.AccessCredentials) window.AccessCredentials.show(issuedNow, { kind: add ? 'new' : 'changed' });
      };
      const finish = function (error) {
        sheet.busy = false;
        if (saved) opts.onChanged();
        if (add) ensureBlank();
        paintRows();
        paintSummary();
        const pdfs = $('#ue-pdfs');
        pdfs.hidden = !sheet.issued.length || !window.AccessCredentials;
        pdfs.textContent = 'Sign-in PDFs (' + sheet.issued.length + ')';
        if (add && saved && !error) {
          // A moment on the proof, then on to the next row - and the sign-in PDFs.
          over.classList.add('is-done');
          $('.au-ring').innerHTML = icon('check');
          $('#ue-count').textContent = plural(saved, 'user') + ' added';
          $('#ue-note').textContent = plural(hashed, 'password') + ' hashed and checked. None stored as typed.';
          wait(calm() ? 700 : 1500).then(function () {
            over.remove();
            const blank = sheet.rows.find(function (r) { return !r.saved && !changed(r); });
            if (blank && !refused) { select(blank.id, 'fullname'); }
            offerPdfs();
          });
        } else {
          over.remove();
          offerPdfs();
        }
        if (error) window.AccessToast.error('Save Stopped', error + (saved ? ' ' + plural(saved, 'user') + ' saved first.' : ''));
        else if (refused) window.AccessToast.warning('Some Rows Not Saved', plural(saved, 'user') + ' saved, ' + refused + ' refused. See the Check column.');
        else window.AccessToast.success(add ? 'Users Added' : 'Users Saved', plural(saved, 'user') + (add ? ' added.' : ' saved.'));
      };
      const next = function (from) {
        const part = good.slice(from, from + BATCH);
        if (!part.length) { finish(); return; }
        api().post(ENDPOINT, { rows: part.map(payload) }).then(function (res) {
          if (!res || !res.success) { finish((res && res.message) || 'The server refused this batch.'); return; }
          res.results.forEach(function (back) {
            const r = byId(Number(back.id));
            if (!r) return;
            if (back.saved) {
              saved++;
              if (back.hashed) hashed++;
              FIELDS.forEach(function (f) { r.base[f] = String(back.user[f]); r[f] = r.base[f]; });
              if (r.pw) {
                const who = { fullname: r.fullname, username: r.username, role: r.role, password: r.pw };
                issuedNow.push(who);
                sheet.issued.push(who);
              }
              r.pw = '';
              r.problem = null;
              r.saved = true;
            } else {
              refused++;
              r.problem = back.problem;
            }
          });
          progress(saved + refused, total);
          next(from + BATCH);
        }).catch(function () { finish('Could not reach the server.'); });
      };
      next(0);
    }
    function closeSheet() {
      commitEdit();
      const count = changedRows().length;
      if (!count) { leave(); return; }
      ask({
        title: 'Close without saving?', danger: true, confirmLabel: 'Close and lose them', cancelLabel: 'Keep editing',
        message: (add ? plural(count, 'user') + ' not added yet' : 'Changes to ' + plural(count, 'user') + ' are not saved') + ', and any password typed here is forgotten.'
      }).then(function (yes) { if (yes) leave(); });
    }

    el.addEventListener('click', function (e) {
      if (e.target === el) { shake(); return; }
      const btn = e.target.closest ? e.target.closest('[data-ue]') : null;
      if (!btn || sheet.busy) return;
      const act = btn.getAttribute('data-ue');
      if (act === 'close') closeSheet();
      else if (act === 'save') saveAll();
      else if (act === 'pdfs') window.AccessCredentials.show(sheet.issued.slice(), { kind: add ? 'new' : 'changed' });
      else if (act === 'undo') undoRow(byId(Number(btn.closest('tr').getAttribute('data-id'))));
      else if (act === 'add-row') addRow();
      else if (act === 'del') removeRow(byId(Number(btn.closest('tr').getAttribute('data-id'))));
      else if (act === 'filter') {
        sheet.filter = btn.getAttribute('data-filter');
        paintRows(true);
        paintSummary();
      } else if (act === 'discard') {
        commitEdit();
        ask({
          title: add ? 'Clear every row?' : 'Discard every change?', danger: true, confirmLabel: add ? 'Clear' : 'Discard', cancelLabel: 'Keep them',
          message: (add ? 'Rows not added yet are taken away.' : 'The sheet goes back to the users as they are saved.') + ' Any password typed here is forgotten.'
        }).then(function (yes) {
          if (!yes) return;
          if (add) {
            sheet.rows = sheet.rows.filter(function (r) { return r.saved; });
            sheet.sel = null;
            ensureBlank();
          } else {
            sheet.rows.forEach(function (r) {
              FIELDS.forEach(function (f) { r[f] = r.base[f]; });
              r.pw = '';
              r.problem = null;
              r.saved = false;
            });
          }
          sheet.seq++;
          clearTimeout(sheet.timer);
          paintRows();
          paintSummary();
        });
      }
    });
    bodyEl.addEventListener('click', function (e) {
      const cell = e.target.closest ? e.target.closest('td[data-k]') : null;
      if (cell && !cell.querySelector('.au-cell-input')) select(Number(cell.parentNode.getAttribute('data-id')), cell.getAttribute('data-k'));
    });
    bodyEl.addEventListener('dblclick', function (e) {
      const cell = e.target.closest ? e.target.closest('td[data-k]') : null;
      if (cell) startEdit(cell);
    });
    wrap.addEventListener('keydown', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      const cell = td(sheet.sel.id, sheet.sel.key);
      const moves = { ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };
      if (moves[e.key]) { e.preventDefault(); move(moves[e.key][0], moves[e.key][1]); }
      else if (e.key === 'Tab') { e.preventDefault(); move(e.shiftKey ? -1 : 1, 0, true); }
      else if (e.key === 'Enter' || e.key === 'F2') { e.preventDefault(); startEdit(cell); }
      else if (e.key === 'Delete' || e.key === 'Backspace') {
        e.preventDefault();
        const r = byId(sheet.sel.id);
        if (!choices[sheet.sel.key] && setCell(r, sheet.sel.key, '')) touched(r);
      } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault();
        startEdit(cell, e.key);
      }
    });
    wrap.addEventListener('copy', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      // A typed password does not go to the clipboard.
      e.clipboardData.setData('text/plain', sheet.sel.key === 'pw' ? '' : byId(sheet.sel.id)[sheet.sel.key]);
      e.preventDefault();
    });
    wrap.addEventListener('paste', function (e) {
      if (!sheet.sel || bodyEl.querySelector('.au-cell-input')) return;
      e.preventDefault();
      paste(e.clipboardData.getData('text/plain'));
    });
    $('#ue-find').addEventListener('input', function (e) { sheet.find = e.target.value; paintRows(); });
    $('#ue-show').addEventListener('change', function (e) {
      sheet.showPw = e.target.checked;
      sheet.rows.forEach(paintRow);
      paintBar();
    });

    document.addEventListener('keydown', onKey);
    window.addEventListener('beforeunload', onUnload);
    window.addEventListener('resize', placeCursor);
    document.body.classList.add('au-open');
    if (!calm() && card.animate) {
      card.animate([{ opacity: 0, transform: 'translateY(14px) scale(.985)' }, { opacity: 1, transform: 'none' }],
        { duration: 260, easing: 'cubic-bezier(.22,.9,.3,1)' });
    }
    paintRows(true);
    paintSummary();
    if (add) {
      select(sheet.rows[0].id, 'fullname');
      startEdit(td(sheet.rows[0].id, 'fullname'));
    } else {
      $('#ue-find').focus();
    }
  }

  function start(mode, opts) {
    return api().get(ROUTE + 'users').then(function (res) {
      if (!res || !res.success) throw new Error((res && res.message) || 'The users could not be loaded.');
      openSheet(res.users || [], res.roles || [], Object.assign({ mode: mode }, opts));
    }).catch(function (e) {
      window.AccessToast.error('Not Opened', e.message || 'Could not reach the server.');
    });
  }

  window.AccessUserSheet = {
    /** @param {{find?: string, onChanged: function}} opts */
    open: function (opts) { return start('edit', opts); },
    /** @param {{onChanged: function}} opts */
    add: function (opts) { return start('add', opts); }
  };

})();
