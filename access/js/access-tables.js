/* Table monitor tab (redesigned) — friendly headers, type formatting,
 * toolbar (search, export, refresh, density, columns), page-size pagination,
 * skeleton loading, row actions as Edit + ⋯ menu (with labelled items and
 * aria-labels/tooltips), and Add/Edit in a pop-up in the middle of the page. Read-only unless the server
 * says canEdit/canManageUsers (permission rules unchanged). All API endpoints
 * and payloads are unchanged.
 */
(function () {
  'use strict';
  var K = function () { return window.AccessKit || {}; };
  var Nav = window.AccessNav || { columnLabel: function (k) { return k; }, describe: function (t) { return { icon: 'table', label: t.label, raw: '' }; } };
  var I = function (n, s) { return window.AccessIcons ? window.AccessIcons.svg(n, s) : ''; };
  function esc(s) { return (K().esc || window.AccessUI.esc)(s); }
  function empty(t) { return K().empty ? K().empty(t) : '<span class="acc-empty">—</span>'; }

  function render(container, tab) {
    var tableName = tab.key.replace(/^db_table:/, '');
    var d = Nav.describe(tab);
    var displayName = d.label || tab.label || tableName;
    var meta = tab.meta || {};
    var id = safeId(tableName);
    var isUsers = tableName === '5_priv_users';
    var state = { page: 1, pageSize: 25, search: '', canEdit: false, canManageUsers: false, pk: [], columns: [], rows: [], total: 0, hidden: {}, raw: false };

    container.innerHTML =
      K().pageHead({ icon: d.icon, title: displayName, raw: d.raw || tableName, desc: d.desc || 'Read-only preview by default. Edit and delete appear only for roles the server allows.', actions:
        (isUsers ? '<button type="button" class="access-btn primary" id="a-addu-' + id + '" style="display:none;">' + I('user-plus', 16) + ' Add user</button>' :
         '<button type="button" class="access-btn primary" id="a-addr-' + id + '" style="display:none;">' + I('plus', 16) + ' Add row</button>') }) +
      '<div class="acc-stats" id="a-stats-' + id + '">' +
        K().stat({ icon: 'rows', label: 'Rows', value: meta.row_count != null ? Number(meta.row_count) : null, emptyTip: 'Not reported' }) +
        K().stat({ icon: 'hard', label: 'Size', value: meta.size_fmt || null, emptyTip: 'Not reported' }) +
        K().stat({ icon: 'clock', label: 'Last modified', value: meta.last_modified ? (K().fmtDate(meta.last_modified) || meta.last_modified) : null, emptyTip: 'Not recorded', sub: meta.last_modified && K().relTime(meta.last_modified) ? K().relTime(meta.last_modified) : '' }) +
      '</div>' +
      '<div class="access-card"><div class="acc-filterbar">' +
        K().searchBox('a-q-' + id, 'Search all columns…') +
        '<div class="acc-spacer"></div>' +
        '<button type="button" class="acc-btn ghost" id="a-cols-' + id + '" data-tip="Show or hide columns">' + I('columns', 16) + ' Columns</button>' +
        '<button type="button" class="acc-btn ghost" id="a-dens-' + id + '" data-tip="Toggle row density">' + I('rows', 16) + ' Density</button>' +
        '<button type="button" class="acc-btn" id="a-exp-' + id + '" data-tip="Download as CSV">' + I('download', 16) + ' Export CSV</button>' +
        '<button type="button" class="acc-btn" id="a-ref-' + id + '" data-tip="Refresh">' + I('refresh', 16) + ' Refresh</button>' +
      '</div>' +
      '<div class="access-table-wrap" id="a-grid-' + id + '" style="max-height:none;">' + K().skeleton(8, 6) + '</div>' +
      '<div class="acc-pager" id="a-pg-' + id + '"></div></div>';

    var gridEl = container.querySelector('#a-grid-' + id);
    var pagerEl = container.querySelector('#a-pg-' + id);
    var qEl = container.querySelector('#a-q-' + id);
    var addUBtn = container.querySelector('#a-addu-' + id);
    var addRBtn = container.querySelector('#a-addr-' + id);
    K().wireSearch && K().wireSearch(container);
    K().countUp && K().countUp(container);

    if (addUBtn) addUBtn.addEventListener('click', function () { window.AccessUI.setBtnLoading(addUBtn, true); window.AccessUserSheet.add({ onChanged: load }).then(function () { window.AccessUI.setBtnLoading(addUBtn, false); }); });
    if (addRBtn) addRBtn.addEventListener('click', function () { openAddRowModal(tableName, state.columns, state.pk, state.auto, state.stamped, load); });

    var searchTimer = null;
    qEl.addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(function () { state.search = qEl.value.trim(); state.page = 1; load(); }, 300); });
    container.querySelector('#a-ref-' + id).addEventListener('click', load);
    container.querySelector('#a-exp-' + id).addEventListener('click', function () { window.AccessAPI.download('/api/access/tables/export-csv', { table: tableName }); });
    container.querySelector('#a-dens-' + id).addEventListener('click', function () {
      var on = !document.documentElement.classList.contains('density-compact');
      document.documentElement.classList.toggle('density-compact', on);
      try { localStorage.setItem('access_density', on ? 'compact' : 'comfortable'); } catch (e) {}
      window.AccessToast.info('Density', on ? 'Compact rows.' : 'Comfortable rows.', 1800);
    });
    container.querySelector('#a-cols-' + id).addEventListener('click', function (e) {
      var items = [{ header: { title: 'Columns', sub: 'Show or hide columns' } }];
      state.columns.forEach(function (c) {
        items.push({ label: Nav.columnLabel(c), icon: state.hidden[c] ? null : 'check', onSelect: function () { state.hidden[c] = !state.hidden[c]; renderGrid(); } });
      });
      K().menu(e.currentTarget, items);
    });

    function load() {
      gridEl.innerHTML = K().skeleton(8, Math.max(4, Math.min(8, state.columns.length || 6)));
      window.AccessAPI.get('/api/access/tables/rows', { table: tableName, page: state.page, pageSize: state.pageSize, search: state.search })
        .then(function (data) {
          if (!data || !data.success) { gridEl.innerHTML = emptyState('Could not load this table.'); pagerEl.innerHTML = ''; return; }
          if (!data.available) { gridEl.innerHTML = emptyState(data.message || 'Table no longer available.'); pagerEl.innerHTML = ''; return; }
          state.canEdit = !!data.canEdit; state.canManageUsers = isUsers && !!data.canManageUsers;
          state.pk = data.pk || []; state.auto = data.auto || []; state.stamped = data.stamped || []; state.stampedOnEdit = data.stampedOnEdit || []; state.columns = data.columns || []; state.rows = data.rows || []; state.total = data.total || 0;
          if (addUBtn) addUBtn.style.display = state.canEdit ? '' : 'none';
          if (addRBtn) addRBtn.style.display = state.canEdit ? '' : 'none';
          renderGrid();
        }).catch(function () { gridEl.innerHTML = emptyState('Could not reach the server.'); pagerEl.innerHTML = ''; });
    }

    function visibleCols() { return state.columns.filter(function (c) { return !state.hidden[c]; }); }

    function renderGrid() {
      var cols = visibleCols();
      if (!cols.length || !state.rows.length) {
        gridEl.innerHTML = state.search ? emptyState('No rows match “' + esc(state.search) + '”. Clear the search to see all rows.') : emptyState('No rows found.');
        renderPager(); return;
      }
      var hasActions = state.canEdit || state.canManageUsers;
      var html = '<table class="access-table"><thead><tr>';
      cols.forEach(function (c) { html += '<th data-tip="' + esc(Nav.columnLabel(c)) + '" data-tip-raw="' + esc(c) + '">' + esc(Nav.columnLabel(c)) + '</th>'; });
      if (hasActions) html += '<th class="c-actions">Actions</th>';
      html += '</tr></thead><tbody class="acc-enter">';
      state.rows.forEach(function (row, i) {
        var blocked = isUsers && String(row.status || '') === 'blocked';
        html += '<tr' + (blocked ? ' class="acc-user-blocked"' : '') + '>';
        cols.forEach(function (c) { html += formatCell(c, row[c], isUsers); });
        if (hasActions) html += '<td class="c-actions">' + rowActions(row, i, state) + '</td>';
        html += '</tr>';
      });
      html += '</tbody></table>';
      gridEl.innerHTML = html;
      wireRowActions(gridEl, state, tableName, load);
      renderPager();
      // remove stagger class after first paint so sorts/refreshes don't re-animate
      var tb = gridEl.querySelector('tbody'); if (tb) setTimeout(function () { tb.classList.remove('acc-enter'); }, 500);
    }

    function renderPager() {
      var totalPages = Math.max(1, Math.ceil(state.total / state.pageSize));
      var from = state.total ? (state.page - 1) * state.pageSize + 1 : 0;
      var to = Math.min(state.page * state.pageSize, state.total);
      pagerEl.innerHTML = '<span>Showing <b>' + from + '–' + to + '</b> of <b>' + K().fmtNum(state.total) + '</b></span>' +
        '<span class="acc-spacer"></span>' +
        '<label>Rows <select class="acc-input" id="a-ps-' + id + '" aria-label="Rows per page">' + [10, 25, 50, 100].map(function (n) { return '<option value="' + n + '"' + (n === state.pageSize ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select></label>' +
        '<button type="button" class="acc-btn" id="a-prev-' + id + '"' + (state.page <= 1 ? ' disabled' : '') + '>' + I('chevron-left', 16) + ' Prev</button>' +
        '<span>Page <b>' + state.page + '</b> of <b>' + totalPages + '</b></span>' +
        '<button type="button" class="acc-btn" id="a-next-' + id + '"' + (state.page >= totalPages ? ' disabled' : '') + '>Next ' + I('chevron-right', 16) + '</button>';
      pagerEl.querySelector('#a-ps-' + id).addEventListener('change', function (e) { state.pageSize = Number(e.target.value) || 25; state.page = 1; load(); });
      pagerEl.querySelector('#a-prev-' + id).addEventListener('click', function () { state.page = Math.max(1, state.page - 1); load(); });
      pagerEl.querySelector('#a-next-' + id).addEventListener('click', function () { state.page = Math.min(totalPages, state.page + 1); load(); });
    }

    load();
  }

  function formatCell(col, v, isUsers) {
    if (isUsers && col === 'status') return '<td>' + userStatusBadge(v) + '</td>';
    if (v == null || v === '') return '<td>' + empty('Not recorded') + '</td>';
    var s = String(v), cl = String(col).toLowerCase();
    // dates
    if ((/_at$|_date$|^date$|^created|^updated|^modified|last_login|transact/.test(cl) || /^\d{4}-\d{2}-\d{2}/.test(s)) && K().fmtDate && K().fmtDate(s)) {
      return '<td data-tip="' + esc(K().relTime(s)) + '"><span class="tabnum">' + esc(K().fmtDate(s)) + '</span></td>';
    }
    // booleans / flags
    if (s === '0' || s === '1') {
      if (/enabled|active|allowed|required|flag|checkable|blocked/.test(cl)) return '<td>' + (s === '1' ? '<span class="acc-pill plain is-success">Yes</span>' : '<span class="acc-pill plain">No</span>') + '</td>';
    }
    // numeric-looking
    if (/^-?\d+(\.\d+)?$/.test(s) && (cl === 'id' || /_id$|count|qty|rows|size|price|amount|year|len$|speed|hp|cc/.test(cl))) {
      return '<td class="c-num">' + (cl === 'id' || /_id$|code|vin|no$/.test(cl) ? '<span class="acc-mono">' + esc(s) + '</span>' : esc(s)) + '</td>';
    }
    // codes / ids / vin-like
    if (cl === 'id' || /_id$|code$|^vin$|^vfam$|^wmi$|oem|serial|ref$|prefix|^sku/.test(cl)) return '<td class="c-code">' + esc(s) + '</td>';
    if (s.length > 60) return '<td class="c-long" data-tip="' + esc(s) + '">' + esc(s) + '</td>';
    return '<td>' + esc(s) + '</td>';
  }

  function rowActions(row, i, state) {
    var isSelf = window.ACCESS_USER && Number(window.ACCESS_USER.id) === Number(row.id);
    var blocked = String(row.status || '') === 'blocked';
    var html = '<div class="acc-row-actions">';
    if (state.canEdit) html += '<button type="button" class="acc-btn acc-row-edit" data-idx="' + i + '" data-tip="Edit" aria-label="Edit row">' + I('edit', 16) + '</button>';
    // ⋯ menu for secondary/destructive actions
    html += '<button type="button" class="acc-icon-btn acc-row-more" data-idx="' + i + '" data-tip="More actions" aria-label="More actions" aria-haspopup="menu">' + I('more', 18) + '</button>';
    html += '</div>';
    return html;
  }

  function wireRowActions(gridEl, state, tableName, load) {
    Array.prototype.forEach.call(gridEl.querySelectorAll('.acc-row-edit'), function (btn) {
      btn.addEventListener('click', function () { openEditModal(tableName, state.columns, state.rows[Number(btn.dataset.idx)], state.pk, load, state.stampedOnEdit); });
    });
    Array.prototype.forEach.call(gridEl.querySelectorAll('.acc-row-more'), function (btn) {
      btn.addEventListener('click', function () {
        var row = state.rows[Number(btn.dataset.idx)];
        var isSelf = window.ACCESS_USER && Number(window.ACCESS_USER.id) === Number(row.id);
        var blocked = String(row.status || '') === 'blocked';
        var items = [];
        if (state.canManageUsers) {
          items.push({ label: 'Reset password', icon: 'key', disabled: isSelf, tip: isSelf ? 'Change your own password from Account security' : 'Set a new password', onSelect: function () { window.AccessPermissions.confirmResetPassword(row.id, row.username, load, { fullname: row.fullname || '', role: row.role || '' }); } });
          items.push({ label: blocked ? 'Unblock user' : 'Block user', icon: blocked ? 'unlock' : 'ban', disabled: isSelf, tip: isSelf ? 'You cannot block your own account' : '', onSelect: function () { window.AccessPermissions.confirmToggleBlock(row.id, row.username, blocked, load); } });
          items.push({ sep: true });
        }
        if (state.canEdit) items.push({ label: 'Delete', icon: 'trash', danger: true, onSelect: function () { confirmDelete(tableName, row, state.pk, load); } });
        if (!items.length) items.push({ label: 'No actions available', disabled: true });
        K().menu(btn, items);
      });
    });
  }

  function emptyState(msg) { return '<div class="acc-emptystate">' + I('search', 28) + '<div>' + msg + '</div></div>'; }

  // ---- users helpers (kept for status column rendering) ---------------
  var ICON_KEY = I('key', 16), ICON_BLOCK = I('ban', 16), ICON_UNLOCK = I('unlock', 16);
  function userStatusBadge(v) {
    var s = String(v == null ? '' : v) || 'active';
    return s === 'blocked' ? '<span class="acc-pill plain is-danger">Blocked</span>' : '<span class="acc-pill plain is-success">' + esc(s.charAt(0).toUpperCase() + s.slice(1)) + '</span>';
  }
  function userActionButtons() { return ''; } // actions moved to ⋯ menu
  function pkValuesFor(row, pkCols) { var pk = {}; (pkCols || []).forEach(function (c) { pk[c] = row[c]; }); return pk; }

  // ---- lookup assist (unchanged logic) ---------------------------------
  var ENGINE_CYLINDER_LOOKUP_TABLE = '5_engine';
  var LOOKUP_SOURCES = {
    '5_engine': { enginelayout: { url: '/api/vin/enginelayouts', key: 'engineLayouts' } },
    '3v_supplementary': {
      make: { url: '/api/vin/makes', key: 'makes' }, model: { url: '/api/vin/models', key: 'models' },
      engine: { url: '/api/vin/engines', key: 'engines' }, module: { url: '/api/vin/modules', key: 'modules' },
      modulesub: { url: '/api/vin/module-subs', key: 'moduleSubs' }, body: { url: '/api/vin/bodytypes', key: 'bodyTypes' },
      bodytype: { url: '/api/vin/bodytypes', key: 'bodyTypes' }, currency: { url: '/api/vin/currencies', key: 'currencies' },
      englayout: { url: '/api/vin/enginelayouts', key: 'engineLayouts' }, category: { url: '/api/catego/cats', key: 'cats' },
      FuelTypePrimary: { url: '/api/vin/fueltypes', key: 'fuelTypes' }, FuelTypeSecondary: { url: '/api/vin/fueltypes', key: 'fuelTypes' }
    }
  };

  function fieldHtml(c, v, lookups, isEngine, idPrefix) {
    var val = v == null ? '' : String(v);
    var has = !!lookups[c] || (isEngine && c === 'numberofcylinders');
    var list = has ? ' list="' + idPrefix + safeId(c) + '"' : '';
    var label = Nav.columnLabel(c);
    return '<div class="access-modal-field"><label data-tip="' + esc(label) + '" data-tip-raw="' + esc(c) + '">' + esc(label) + '</label>' +
      '<input type="text" data-col="' + esc(c) + '"' + list + ' value="' + esc(val) + '" placeholder="' + esc(label) + '">' +
      (has ? '<datalist id="' + idPrefix + safeId(c) + '"></datalist>' : '') + '</div>';
  }
  function fillLookups(el, lookups, isEngine, idPrefix) {
    Object.keys(lookups).forEach(function (col) {
      var dl = el.querySelector('#' + idPrefix + safeId(col)); if (!dl) return;
      window.AccessAPI.get(lookups[col].url).then(function (data) { var list = (data && data[lookups[col].key]) || []; dl.innerHTML = list.map(function (v) { return '<option value="' + esc(v) + '">'; }).join(''); }).catch(function () {});
    });
    if (isEngine) wireEngineCylinderLookup(el);
  }

  // What the server fills in itself, said in a note at the top of Add row /
  // Edit row (their fields are left out): the ID, the dates, Personnel.
  var PERSON_RE = /^person+el$/i;
  function stampNote(auto, stamped, edit) {
    var names = function (list) { return list.map(function (c) { return '<strong>' + esc(Nav.columnLabel(c)) + '</strong>'; }).join(', '); };
    var verb = function (list) { return list.length === 1 ? ' is' : ' are'; };
    var who = stamped.filter(function (c) { return PERSON_RE.test(c); });
    var when = stamped.filter(function (c) { return !PERSON_RE.test(c); });
    var me = (window.ACCESS_USER && window.ACCESS_USER.username) || 'you';
    var lines = [];
    if (auto.length) lines.push(names(auto) + verb(auto) + ' assigned automatically when the row is added.');
    if (when.length) lines.push(names(when) + verb(when) + ' set to the current date and time' + (edit ? ' when you save.' : '.'));
    if (who.length) lines.push(names(who) + verb(who) + ' set to you (<strong>' + esc(me) + '</strong>).');
    return lines.length ? '<p class="acc-auto-note">' + I('info', 14) + '<span>' + lines.join(' ') + '</span></p>' : '';
  }

  function openEditModal(tableName, columns, row, pkCols, onSaved, stampedCols) {
    var stamped = stampedCols || [];
    var editable = columns.filter(function (c) { return pkCols.indexOf(c) === -1 && stamped.indexOf(c) === -1 && !(tableName === '5_priv_users' && c === 'password'); });
    var lookups = LOOKUP_SOURCES[String(tableName).toLowerCase()] || {};
    var isEngine = tableName === ENGINE_CYLINDER_LOOKUP_TABLE;
    var pkSummary = pkCols.map(function (c) { return c + ' = ' + row[c]; }).join(', ');
    window.AccessModal.open({
      title: 'Edit row', sub: '<span class="acc-mono">' + esc(tableName) + '</span> · ' + esc(pkSummary),
      // In the middle of the page, not a drawer from the right (user, 2026-11-26).
      wide: editable.length > 6, bodyClass: editable.length > 6 ? 'grid-2' : '',
      bodyHtml: stampNote([], stamped.filter(function (c) { return columns.indexOf(c) !== -1; }), true)
        + (editable.length ? editable.map(function (c) { return fieldHtml(c, row[c], lookups, isEngine, 'acc-dl-'); }).join('') : '<div class="access-modal-sub">No editable columns.</div>'),
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="save">Save changes</button>',
      onMount: function (el, close) {
        fillLookups(el, lookups, isEngine, 'acc-dl-');
        var saveBtn = el.querySelector('[data-act="save"]');
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        saveBtn.addEventListener('click', function () {
          var values = {}; Array.prototype.forEach.call(el.querySelectorAll('[data-col]'), function (inp) { values[inp.dataset.col] = inp.value; });
          window.AccessUI.setBtnLoading(saveBtn, true);
          window.AccessAPI.post('/api/access/tables/update-row', { table: tableName, pk: pkValuesFor(row, pkCols), values: values })
            .then(function (res) { window.AccessUI.setBtnLoading(saveBtn, false); if (res && res.success) { window.AccessToast.success('Row updated', res.message || 'Saved.'); close(); onSaved(); } else window.AccessToast.error('Update failed', (res && res.message) || 'Could not save changes.'); })
            .catch(function () { window.AccessUI.setBtnLoading(saveBtn, false); window.AccessToast.error('Update failed', 'Could not reach the server.'); });
        });
      }
    });
  }

  // An auto-increment column (the ID) has no field: MySQL numbers the row.
  // Nor has a stamped column (created_at, transactdate, personnel...): the
  // server fills it with the current date and time or the signed-in user
  // (TableRegistry::stampedColumns()).
  // The pop-up says both (user, 2026-11-26). A key that is not numbered by
  // itself (a code, a composite key) is still typed in.
  function openAddRowModal(tableName, columns, pkCols, autoCols, stampedCols, onSaved) {
    var lookups = LOOKUP_SOURCES[String(tableName).toLowerCase()] || {};
    var isEngine = tableName === ENGINE_CYLINDER_LOOKUP_TABLE;
    var auto = autoCols || [], stamped = (stampedCols || []).filter(function (c) { return auto.indexOf(c) === -1; });
    var fields = columns.filter(function (c) { return auto.indexOf(c) === -1 && stamped.indexOf(c) === -1; });
    var autoNote = stampNote(auto, stamped.filter(function (c) { return columns.indexOf(c) !== -1; }), false);

    window.AccessModal.open({
      title: 'Add row', sub: '<span class="acc-mono">' + esc(tableName) + '</span>',
      // In the middle of the page, not a drawer from the right.
      wide: fields.length > 6, bodyClass: fields.length > 6 ? 'grid-2' : '',
      bodyHtml: autoNote + (fields.length
        ? fields.map(function (c) { return fieldHtml(c, '', lookups, isEngine, 'acc-dla-'); }).join('')
        : '<div class="access-modal-sub">Nothing to fill in.</div>'),
      actionsHtml: '<button type="button" class="access-btn" data-act="cancel">Cancel</button><button type="button" class="access-btn primary" data-act="save">Add row</button>',
      onMount: function (el, close) {
        fillLookups(el, lookups, isEngine, 'acc-dla-');
        var saveBtn = el.querySelector('[data-act="save"]');
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        saveBtn.addEventListener('click', function () {
          var values = {}; Array.prototype.forEach.call(el.querySelectorAll('[data-col]'), function (inp) { values[inp.dataset.col] = inp.value; });
          window.AccessUI.setBtnLoading(saveBtn, true);
          window.AccessAPI.post('/api/access/tables/add-row', { table: tableName, values: values })
            .then(function (res) { window.AccessUI.setBtnLoading(saveBtn, false); if (res && res.success) { window.AccessToast.success('Row added', res.message || 'Added.'); close(); onSaved(); } else window.AccessToast.error('Add failed', (res && res.message) || 'Could not add row.'); })
            .catch(function () { window.AccessUI.setBtnLoading(saveBtn, false); window.AccessToast.error('Add failed', 'Could not reach the server.'); });
        });
      }
    });
  }

  function wireEngineCylinderLookup(el) {
    var layoutInput = el.querySelector('[data-col="enginelayout"]');
    var cylInput = el.querySelector('[data-col="numberofcylinders"]');
    if (!layoutInput || !cylInput) return;
    var listId = cylInput.getAttribute('list');
    var dl = listId ? el.querySelector('#' + listId) : null; if (!dl) return;
    var map = null;
    function apply() { if (!map) return; var l = layoutInput.value.trim().toLowerCase(), cyls = []; Object.keys(map).forEach(function (k) { if (k.trim().toLowerCase() === l) cyls = map[k]; }); dl.innerHTML = cyls.map(function (n) { return '<option value="' + n + '">'; }).join(''); }
    window.AccessAPI.get('/api/vin/cylinders-by-layout').then(function (data) { map = (data && data.cylindersByLayout) || {}; apply(); }).catch(function () {});
    layoutInput.addEventListener('input', apply);
  }

  function confirmDelete(tableName, row, pkCols, onDeleted) {
    var pkSummary = pkCols.map(function (c) { return c + ' = ' + row[c]; }).join(', ');
    window.AccessModal.confirm({
      title: 'Delete row?', sub: tableName, danger: true, confirmLabel: 'Delete', cancelLabel: 'Cancel',
      message: 'This permanently deletes one row from <b>' + esc(tableName) + '</b> (<span class="acc-mono">' + esc(pkSummary) + '</span>). This cannot be undone.'
    }).then(function (ok) {
      if (!ok) return;
      window.AccessAPI.post('/api/access/tables/delete-row', { table: tableName, pk: pkValuesFor(row, pkCols) })
        .then(function (res) { if (res && res.success) { window.AccessToast.success('Row deleted', res.message || 'Deleted.'); onDeleted(); } else window.AccessToast.error('Delete failed', (res && res.message) || 'Could not delete row.'); })
        .catch(function () { window.AccessToast.error('Delete failed', 'Could not reach the server.'); });
    });
  }

  function safeId(s) { return String(s).replace(/[^a-zA-Z0-9_]/g, '_'); }
  function escapeHtml(s) { return (K().esc || function (x) { return String(x); })(s); }
  window.AccessTables = { render: render };
})();
