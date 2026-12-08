/**
 * Sign-in details as a PDF (user, 2026-11-20: "when i add users i can export
 * the users with username and the password created for them, not hashed, as
 * a pdf nicely designed ... so i can save and send by whatsapp or email").
 *
 * A password exists as typed only in this window, at the moment it is typed
 * (Add users, a new password in Edit all) or generated (Reset password): the
 * server stores nothing but its hash, so it can never be read back later.
 * That is when AccessCredentials.show() offers the PDF, laid out in tables,
 * column heads over the data (user, 2026-11-20: "redesign the pdf
 * professional, let the details show in table heads and data"):
 *  - one person's PDF: one A4 page - the account (full name, role, username,
 *    temporary password), where to sign in, the steps, keep it private;
 *  - several people's: one table, a row each, the sign-in address and the
 *    steps given once - 30 people fit on two pages, not 30.
 * Every one of these users has to choose their own password at their first
 * sign-in.
 *
 * The PDF is written here, with no library: PDF 1.4 with the standard
 * Helvetica, Helvetica-Bold and Courier-Bold fonts (WinAnsi), so it opens on
 * any phone or computer. Nothing is sent to the server.
 */
(function () {
  'use strict';

  const W = 595.28;          // A4, in points
  const H = 841.89;
  const M = 48;              // page margin

  // Character widths (per 1000) of ASCII 32-126 - Helvetica and Helvetica-Bold (Adobe AFM).
  const HELV = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
    278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667,
    944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500,
    278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
  const HELVB = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
    333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667,
    944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556,
    333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];
  // WinAnsi codes of the characters above 127 that it has.
  const WIN = { '€': 128, '‚': 130, 'ƒ': 131, '„': 132, '…': 133, '†': 134, '‡': 135, 'ˆ': 136, '‰': 137, 'Š': 138, '‹': 139, 'Œ': 140, 'Ž': 142,
    '‘': 145, '’': 146, '“': 147, '”': 148, '•': 149, '–': 150, '—': 151, '˜': 152, '™': 153, 'š': 154, '›': 155, 'œ': 156, 'ž': 158, 'Ÿ': 159 };

  function winCode(ch) {
    const c = ch.charCodeAt(0);
    if (c >= 32 && c < 127) return c;
    if (c >= 160 && c <= 255) return c;
    return WIN[ch] || 63;   // "?"
  }
  // Text as a PDF string literal, (…), in WinAnsi.
  function lit(s) {
    let out = '(';
    Array.from(String(s == null ? '' : s)).forEach(function (ch) {
      const c = winCode(ch);
      if (c === 40 || c === 41 || c === 92) out += '\\' + String.fromCharCode(c);
      else if (c < 127) out += String.fromCharCode(c);
      else out += '\\' + c.toString(8).padStart(3, '0');
    });
    return out + ')';
  }
  // Widths (Helvetica, Helvetica-Bold) of the WinAnsi characters above 127 used in these pages.
  const HIGH = { 133: [1000, 1000], 145: [222, 278], 146: [222, 278], 147: [333, 500], 148: [333, 500], 149: [350, 350], 150: [556, 556], 151: [1000, 1000], 183: [278, 278] };
  // Width in points of a text in a font ('F1' Helvetica, 'F2' bold, 'F3' Courier-Bold), spacing included.
  function width(s, font, size, spacing) {
    let w = 0;
    let n = 0;
    Array.from(String(s == null ? '' : s)).forEach(function (ch) {
      const c = winCode(ch);
      n++;
      if (font === 'F3') { w += 600; return; }
      const t = font === 'F2' ? HELVB : HELV;
      w += c >= 32 && c < 127 ? t[c - 32] : (HIGH[c] ? HIGH[c][font === 'F2' ? 1 : 0] : 556);
    });
    return w * size / 1000 + (spacing || 0) * n;
  }
  // A text broken into lines no wider than max: between words, and a word longer than a line is broken too.
  // exact: broken between any two characters, nothing dropped or squeezed (a password, spaces and all).
  function wrap(s, font, size, max, exact) {
    const text = String(s == null ? '' : s);
    const lines = [];
    if (exact) {
      let line = '';
      Array.from(text).forEach(function (ch) {
        if (line && width(line + ch, font, size) > max) { lines.push(line); line = ch; } else line += ch;
      });
      lines.push(line);
      return lines;
    }
    text.split(/\n/).forEach(function (para) {
      let line = '';
      para.split(/\s+/).filter(Boolean).forEach(function (word) {
        while (word.length > 1 && width(word, font, size) > max) {
          let n = word.length - 1;
          while (n > 1 && width(word.slice(0, n), font, size) > max) n--;
          if (line) { lines.push(line); line = ''; }
          lines.push(word.slice(0, n));
          word = word.slice(n);
        }
        const next = line ? line + ' ' + word : word;
        if (line && width(next, font, size) > max) { lines.push(line); line = word; } else line = next;
      });
      lines.push(line);
    });
    return lines;
  }
  const f = function (n) { return (Math.round(n * 100) / 100).toString(); };
  const hex = function (h) {
    const v = parseInt(h.slice(1), 16);
    return f((v >> 16 & 255) / 255) + ' ' + f((v >> 8 & 255) / 255) + ' ' + f((v & 255) / 255);
  };

  // One page's drawing, top-down (y from the top of the page).
  function Page() {
    const ops = [];
    const Y = function (top) { return H - top; };
    return {
      ops: ops,
      rect: function (x, top, w, h, fill, stroke, lw) {
        ops.push((fill ? hex(fill) + ' rg ' : '') + (stroke ? hex(stroke) + ' RG ' + f(lw || 1) + ' w ' : '')
          + f(x) + ' ' + f(Y(top + h)) + ' ' + f(w) + ' ' + f(h) + ' re ' + (fill && stroke ? 'B' : fill ? 'f' : 'S'));
      },
      round: function (x, top, w, h, r, fill, stroke, lw) {
        const k = 0.5523 * r;
        const x2 = x + w;
        const yT = Y(top);
        const yB = Y(top + h);
        ops.push((fill ? hex(fill) + ' rg ' : '') + (stroke ? hex(stroke) + ' RG ' + f(lw || 1) + ' w ' : '')
          + f(x + r) + ' ' + f(yT) + ' m ' + f(x2 - r) + ' ' + f(yT) + ' l '
          + f(x2 - r + k) + ' ' + f(yT) + ' ' + f(x2) + ' ' + f(yT - r + k) + ' ' + f(x2) + ' ' + f(yT - r) + ' c '
          + f(x2) + ' ' + f(yB + r) + ' l ' + f(x2) + ' ' + f(yB + r - k) + ' ' + f(x2 - r + k) + ' ' + f(yB) + ' ' + f(x2 - r) + ' ' + f(yB) + ' c '
          + f(x + r) + ' ' + f(yB) + ' l ' + f(x + r - k) + ' ' + f(yB) + ' ' + f(x) + ' ' + f(yB + r - k) + ' ' + f(x) + ' ' + f(yB + r) + ' c '
          + f(x) + ' ' + f(yT - r) + ' l ' + f(x) + ' ' + f(yT - r + k) + ' ' + f(x + r - k) + ' ' + f(yT) + ' ' + f(x + r) + ' ' + f(yT) + ' c '
          + (fill && stroke ? 'B' : fill ? 'f' : 'S'));
      },
      line: function (x1, top1, x2, top2, color, lw) {
        ops.push(hex(color) + ' RG ' + f(lw || 1) + ' w ' + f(x1) + ' ' + f(Y(top1)) + ' m ' + f(x2) + ' ' + f(Y(top2)) + ' l S');
      },
      // align: 'left' | 'right' | 'center' (x is the left edge, the right edge or the middle).
      text: function (s, x, baseline, font, size, color, align, spacing) {
        const w = width(s, font, size, spacing);
        const left = align === 'right' ? x - w : align === 'center' ? x - w / 2 : x;
        ops.push('BT /' + font + ' ' + f(size) + ' Tf ' + hex(color) + ' rg ' + (spacing ? f(spacing) + ' Tc ' : '0 Tc ')
          + f(left) + ' ' + f(Y(baseline)) + ' Td ' + lit(s) + ' Tj ET');
        return w;
      }
    };
  }

  const INK = '#111418';
  const TEXT = '#3F4650';
  const MUTE = '#6B7280';
  const LINE = '#DCDFE4';
  const SOFT = '#F3F4F6';        // a light table head
  const ZEBRA = '#F8F9FA';
  const HEAD = '#1F252D';        // a dark table head
  const HEAD_LINE = '#3A424D';
  const COPPER = '#C9793D';
  const COPPER_DARK = '#8A4F22';
  const TINT = '#FBF3EC';
  const TINT_LINE = '#EBCFB8';
  const INNER = W - 2 * M;
  const FOOT = H - 54;           // the footer's rule

  // What each kind of PDF says.
  const KIND = {
    new: {
      doc: 'New account', docs: 'New accounts', done: 'were created',
      lead: 'An account has been created for you on the Quick Fix workflow console. Use the details below to sign in. You will then choose a password of your own.'
    },
    reset: {
      doc: 'Password reset', docs: 'Password resets', done: 'were given new temporary passwords',
      lead: 'Your password has been reset. Use the details below to sign in. You will be asked to choose a new password of your own straight away.'
    },
    changed: {
      doc: 'New password', docs: 'New passwords', done: 'were given new passwords',
      lead: 'A new password has been set for your account. Use the details below to sign in. You will be asked to choose a new password of your own straight away.'
    }
  };
  const roleName = function (r) { return r ? String(r).charAt(0).toUpperCase() + String(r).slice(1) : '-'; };

  /*
   * A table: a row of column heads, then rows of data.
   * cols: [{ head, w, font?, size?, color?, align?, exact? }]
   * rows: [[cell, …]] - a cell is a text, or { t, font?, size?, color?, bg?, align?, exact? }
   * opts.head: 'dark' (white on ink) | 'light' (a grey band, framed) | 'open' (no band or frame: a rule above and below)
   */
  const TABLE = { head: 'dark', headH: 24, font: 'F1', size: 10, color: INK, padX: 10, padY: 8, zebra: false };
  function cellsOf(cols, row, st) {
    return row.map(function (cell, i) {
      const c = cols[i];
      const o = cell !== null && typeof cell === 'object' ? cell : { t: cell };
      const font = o.font || c.font || st.font;
      const size = o.size || c.size || st.size;
      const room = c.w - 2 * st.padX - (st.padX ? 0 : 12);
      return { o: o, font: font, size: size, lh: Math.round(size * 13.8) / 10, lines: wrap(o.t, font, size, room, o.exact || c.exact) };
    });
  }
  function rowHeight(cells, st) {
    return Math.max.apply(null, cells.map(function (c) { return c.lines.length * c.lh; })) + 2 * st.padY;
  }
  // Draws it with its top at `top`; returns the y below it.
  function table(p, x, top, cols, rows, opts) {
    const st = Object.assign({}, TABLE, opts || {});
    const tw = cols.reduce(function (s, c) { return s + c.w; }, 0);
    const xs = [];
    cols.reduce(function (a, c) { xs.push(a); return a + c.w; }, x);
    const anchor = function (i, align) {
      if (align === 'center') return xs[i] + cols[i].w / 2;
      if (align === 'right') return xs[i] + cols[i].w - (st.padX || 12);
      return xs[i] + st.padX;
    };
    const hh = st.headH;
    if (st.head === 'dark') p.rect(x, top, tw, hh, HEAD);
    else if (st.head === 'light') p.rect(x, top, tw, hh, SOFT);
    else p.line(x, top, x + tw, top, INK, 1.1);
    cols.forEach(function (c, i) {
      if (i && st.head === 'dark') p.line(xs[i], top, xs[i], top + hh, HEAD_LINE, 0.6);
      p.text(String(c.head).toUpperCase(), anchor(i, c.align), top + hh / 2 + 2.6, 'F2', 7.2, st.head === 'dark' ? '#FFFFFF' : MUTE, c.align, 0.75);
    });
    const bodyTop = top + hh;
    let y = bodyTop;
    if (st.head !== 'dark') p.line(x, bodyTop, x + tw, bodyTop, LINE, 0.7);
    rows.forEach(function (row, r) {
      const cells = cellsOf(cols, row, st);
      const rh = rowHeight(cells, st);
      if (st.zebra && r % 2 === 1) p.rect(x, y, tw, rh, ZEBRA);
      cells.forEach(function (c, i) {
        const align = c.o.align || cols[i].align;
        if (c.o.bg) p.rect(xs[i], y, cols[i].w, rh, c.o.bg);
        const blockTop = y + (rh - c.lines.length * c.lh) / 2;
        const mid = c.font === 'F3' ? 0.31 : 0.355;     // half the height of a capital or a digit
        c.lines.forEach(function (l, n) {
          p.text(l, anchor(i, align), blockTop + n * c.lh + c.lh / 2 + mid * c.size, c.font, c.size, c.o.color || cols[i].color || st.color, align);
        });
      });
      y += rh;
      if (r < rows.length - 1) p.line(x, y, x + tw, y, LINE, 0.6);
    });
    if (st.head === 'open') { p.line(x, y, x + tw, y, INK, 1.1); return y; }
    for (let i = 1; i < cols.length; i++) p.line(xs[i], bodyTop, xs[i], y, LINE, 0.6);
    p.rect(x, st.head === 'dark' ? bodyTop : top, tw, y - (st.head === 'dark' ? bodyTop : top), null, LINE, 0.8);
    return y;
  }

  // The letterhead: the mark and name, the document's title and a Confidential tag, and a rule.
  function letterhead(p) {
    const right = W - M;
    p.rect(0, 0, W, 4, COPPER);
    p.round(M, 34, 36, 36, 8, COPPER);
    p.text('QF', M + 18, 56.5, 'F2', 13, '#FFFFFF', 'center');
    p.text('Quick Fix', M + 48, 50, 'F2', 15, INK);
    p.text('Workflow console', M + 48, 65, 'F1', 9.5, MUTE);
    p.text('SIGN-IN CREDENTIALS', right, 50, 'F2', 13, INK, 'right', 0.7);
    const tag = 'CONFIDENTIAL';
    const tw = width(tag, 'F2', 7, 1) + 14;
    p.round(right - tw, 57, tw, 14, 7, TINT, COPPER, 0.7);
    p.text(tag, right - tw / 2 + 0.5, 66.6, 'F2', 7, COPPER_DARK, 'center', 1);
    p.line(M, 88, right, 88, LINE, 0.8);
  }
  // The document's details under the letterhead: four heads and their data. Returns the y below.
  function docInfo(p, pairs) {
    const ws = [112, 150, 112, INNER - 374];
    return table(p, M, 104, pairs.map(function (x, i) { return { head: x[0], w: ws[i], font: i ? 'F1' : 'F2' }; }),
      [pairs.map(function (x) { return x[1]; })], { head: 'open', headH: 22, size: 9.5, padX: 0, padY: 7 });
  }
  // A numbered section heading; returns the top of what follows it.
  function heading(p, n, s, baseline) {
    p.text(n, M, baseline, 'F2', 9, COPPER, 'left', 0.6);
    p.text(s, M + 21, baseline, 'F2', 12, INK);
    return baseline + 10;
  }
  // A tinted note with a mark, a title and its text; returns the y below.
  function notice(p, top, title, body) {
    const lines = wrap(body, 'F1', 9.2, INNER - 66);
    const h = 36 + lines.length * 12.5;
    p.rect(M, top, INNER, h, TINT, TINT_LINE, 0.6);
    p.rect(M, top, 3, h, COPPER);
    p.round(M + 18, top + 12, 20, 20, 10, COPPER);
    p.text('!', M + 28, top + 26.5, 'F2', 11, '#FFFFFF', 'center');
    p.text(title, M + 50, top + 22, 'F2', 9.8, COPPER_DARK);
    lines.forEach(function (l, n) { p.text(l, M + 50, top + 36 + n * 12.5, 'F1', 9.2, COPPER_DARK); });
    return top + h;
  }
  function footer(p, left, page, pages) {
    p.line(M, FOOT, W - M, FOOT, LINE, 0.6);
    p.text(left, M, FOOT + 17, 'F1', 8, MUTE);
    p.text('Page ' + page + ' of ' + pages, W - M, FOOT + 17, 'F1', 8, MUTE, 'right');
  }

  // One user's page. u: { fullname, username, role, password }; meta: { kind, url, issuer, when, hint, page, pages }.
  function slip(u, meta) {
    const p = Page();
    const k = KIND[meta.kind] || KIND.new;
    const who = u.fullname || u.username;
    letterhead(p);
    let y = docInfo(p, [['Document', k.doc], ['Prepared for', who], ['Date issued', meta.when], ['Issued by', meta.issuer || 'The administrator']]);

    y += 40;
    p.text('Your sign-in details', M, y, 'F2', 20, INK);
    y += 22;
    wrap(k.lead, 'F1', 10.5, INNER).forEach(function (l) { p.text(l, M, y, 'F1', 10.5, TEXT); y += 15; });

    // 01 The account: name, role, username and the password.
    y = heading(p, '01', 'Account details', y + 20);
    y = table(p, M, y, [
      { head: 'Full name', w: 150, font: 'F2' },
      { head: 'Role', w: 76 },
      { head: 'Username', w: 124, font: 'F3', size: 11, exact: true },
      { head: 'Temporary password', w: INNER - 350, font: 'F3', size: 12.5, exact: true }
    ], [[u.fullname || '-', roleName(u.role), u.username, { t: u.password, bg: TINT }]]);

    // 02 Where: the sign-in address.
    y = heading(p, '02', 'Where to sign in', y + 30);
    y = table(p, M, y, [
      { head: 'Sign-in address', w: 290, font: 'F2', color: COPPER_DARK },
      { head: 'Password status', w: INNER - 290 }
    ], [[meta.url, 'Temporary: you choose your own at your first sign-in']]);

    // 03 What to do next.
    const rules = meta.hint && meta.hint !== 'Any password.' ? ' Rules for it: ' + meta.hint : '';
    const steps = [
      'Open the sign-in address in your browser. Enter your username and temporary password exactly as shown: capital letters matter.',
      'When asked, choose a new password of your own.' + rules,
      'Keep your password to yourself. No one from the team will ever ask you for it.'
    ];
    y = heading(p, '03', 'What to do next', y + 30);
    y = table(p, M, y, [
      { head: 'Step', w: 54, align: 'center', font: 'F2', color: COPPER_DARK },
      { head: 'What to do', w: INNER - 54 }
    ], steps.map(function (s, i) { return [String(i + 1), s]; }), { head: 'light', headH: 22, color: TEXT });

    notice(p, y + 26, 'Keep this document private',
      'It contains a password. Send it only to ' + who + ', and delete it once you have signed in and chosen your own password.');
    footer(p, 'Confidential: prepared for ' + who + ' only', meta.page, meta.pages);
    return p.ops.join('\n');
  }

  // A PDF of several users (user, 2026-11-20: "if, let's say, 30 people - unless I scroll to the bottom"): one
  // table, a row each - name, role, username and password - with the sign-in address above it and what to do
  // next below it, given once. About 18 rows on the first page and 26 on each after it, the heads repeated.
  // Each person's own one-page PDF stays on their row in the window. Returns the pages, footers not yet drawn
  // (the page count is known only once they are made).
  const REG_COLS = [
    { head: 'No.', w: 34, align: 'center', color: MUTE },
    { head: 'Full name', w: 152, font: 'F2' },
    { head: 'Role', w: 66 },
    { head: 'Username', w: 112, font: 'F3', size: 9.5, exact: true },
    { head: 'Temporary password', w: INNER - 364, font: 'F3', size: 10, exact: true }
  ];
  const REG_FIRST = 326;     // where the table starts on the first page, under the title, text and sign-in address
  const REG_NEXT = 138;      // and on the pages after it
  function register(users, meta) {
    const k = KIND[meta.kind] || KIND.new;
    const n = users.length;
    const st = Object.assign({}, TABLE, { zebra: true, size: 9.5, padY: 5 });
    const row = function (u, i) { return [String(i + 1), u.fullname || '-', roleName(u.role), u.username, u.password]; };
    const heights = users.map(function (u, i) { return rowHeight(cellsOf(REG_COLS, row(u, i), st), st); });
    const limit = FOOT - 20;
    const pages = [];
    const page = function () { const p = Page(); letterhead(p); pages.push(p); return p; };

    // Page 1: the document's details, the title, and where to sign in.
    let p = page();
    docInfo(p, [['Document', k.docs], ['Accounts', String(n)], ['Date issued', meta.when], ['Issued by', meta.issuer || 'The administrator']]);
    let y = 190;
    p.text('Sign-in register', M, y, 'F2', 20, INK);
    y += 22;
    wrap('The ' + n + ' accounts below ' + k.done + ' on ' + meta.when + '. Each person signs in at the address below with the username and temporary password on their row, then chooses a password of their own.',
      'F1', 10.5, INNER).forEach(function (l) { p.text(l, M, y, 'F1', 10.5, TEXT); y += 15; });
    table(p, M, Math.max(y + 10, 256), [
      { head: 'Sign-in address', w: 290, font: 'F2', color: COPPER_DARK },
      { head: 'Password status', w: INNER - 290 }
    ], [[meta.url, 'Temporary: each person chooses their own at first sign-in']]);

    // The accounts, a page at a time.
    let i = 0;
    y = REG_FIRST;
    while (i < n) {
      if (i) { p = page(); p.text('Sign-in register (continued)', M, 124, 'F2', 14, INK); y = REG_NEXT; }
      let bottom = y + st.headH;
      const start = i;
      while (i < n && (i === start || bottom + heights[i] <= limit)) { bottom += heights[i]; i++; }
      y = table(p, M, y, REG_COLS, users.slice(start, i).map(function (u, j) { return row(u, start + j); }), st);
    }

    // What to do next, and keep it private: under the table, or on a page of their own when there is no room.
    const rules = meta.hint && meta.hint !== 'Any password.' ? ' Rules for it: ' + meta.hint : '';
    const steps = [
      'Open the sign-in address in your browser. Enter the username and temporary password on your row exactly as shown: capital letters matter.',
      'When asked, choose a new password of your own.' + rules,
      'Keep your password to yourself. No one from the team will ever ask you for it.'
    ];
    const stepCols = [{ head: 'Step', w: 54, align: 'center', font: 'F2', color: COPPER_DARK }, { head: 'What to do', w: INNER - 54 }];
    const stepRows = steps.map(function (s, j) { return [String(j + 1), s]; });
    const stepSt = Object.assign({}, TABLE, { head: 'light', headH: 22, color: TEXT, size: 9.5, padY: 6 });
    const note = 'It lists the passwords of ' + n + ' people. Share it only with the people named in it, and delete it once everyone has signed in and chosen their own password.';
    const need = 30 + 10 + stepSt.headH + stepRows.reduce(function (s, r) { return s + rowHeight(cellsOf(stepCols, r, stepSt), stepSt); }, 0)
      + 22 + 36 + wrap(note, 'F1', 9.2, INNER - 66).length * 12.5;
    if (y + need > limit) { p = page(); y = REG_NEXT - 30; }
    p.text('What to do next', M, y + 30, 'F2', 12, INK);
    y += 40;
    y = table(p, M, y, stepCols, stepRows, stepSt);
    notice(p, y + 22, 'Keep this document private', note);
    return pages;
  }

  // The PDF file's bytes: one page per content stream.
  function pdfBytes(contents, title, author) {
    const objs = [];
    const add = function (s) { objs.push(s); return objs.length; };
    add('<< /Type /Catalog /Pages 2 0 R >>');
    add('');
    add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
    add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
    add('<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>');
    const d = new Date();
    const two = function (n) { return String(n).padStart(2, '0'); };
    const stamp = 'D:' + d.getFullYear() + two(d.getMonth() + 1) + two(d.getDate()) + two(d.getHours()) + two(d.getMinutes()) + two(d.getSeconds());
    add('<< /Title ' + lit(title) + ' /Author ' + lit(author || '') + ' /Creator (ATL Admin Console) /CreationDate (' + stamp + ') >>');
    const kids = [];
    contents.forEach(function (c) {
      const cid = add('<< /Length ' + c.length + ' >>\nstream\n' + c + '\nendstream');
      kids.push(add('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + W + ' ' + H + '] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents ' + cid + ' 0 R >>') + ' 0 R');
    });
    objs[1] = '<< /Type /Pages /Kids [' + kids.join(' ') + '] /Count ' + kids.length + ' >>';
    let out = '%PDF-1.4\n%âãÏÓ\n';
    const at = [];
    objs.forEach(function (o, i) { at.push(out.length); out += (i + 1) + ' 0 obj\n' + o + '\nendobj\n'; });
    const xref = out.length;
    out += 'xref\n0 ' + (objs.length + 1) + '\n0000000000 65535 f \n'
      + at.map(function (n) { return String(n).padStart(10, '0') + ' 00000 n \n'; }).join('')
      + 'trailer\n<< /Size ' + (objs.length + 1) + ' /Root 1 0 R /Info 6 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';
    const bytes = new Uint8Array(out.length);
    for (let i = 0; i < out.length; i++) bytes[i] = out.charCodeAt(i) & 255;
    return bytes;
  }

  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function nowText() {
    const d = new Date();
    return d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + ', ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
  }
  // Where users sign in: the workflow console's own sign-in page on this site.
  function signInUrl() {
    const base = window.AccessAPI ? window.AccessAPI.getBaseUrl() : (window.APP_BASE_PATH || '');
    return window.location.origin + base + '/login';
  }
  const safe = function (s) { return String(s || '').replace(/[^A-Za-z0-9._-]+/g, '_').replace(/^_+|_+$/g, '') || 'user'; };

  /**
   * The PDF of users' sign-in details: one user's page, or several users in one table.
   * @param {Array<{fullname:string, username:string, role:string, password:string}>} users
   * @param {{kind?: 'new'|'reset'|'changed'}} opts
   * @returns {{blob: Blob, bytes: Uint8Array, name: string}}
   */
  function credentialsPdf(users, opts) {
    const meta = {
      kind: (opts && opts.kind) || 'new', url: signInUrl(), when: nowText(),
      issuer: (window.ACCESS_USER && (window.ACCESS_USER.fullname || window.ACCESS_USER.username)) || '',
      hint: window.ACCESS_PASSWORD_HINT || ''
    };
    // One user: their own page. Several: all of them in one table.
    let pages;
    if (users.length === 1) {
      pages = [slip(users[0], Object.assign({}, meta, { page: 1, pages: 1 }))];
    } else {
      const reg = register(users, meta);
      pages = reg.map(function (p, i) {
        footer(p, 'Confidential: contains the passwords of ' + users.length + ' people', i + 1, reg.length);
        return p.ops.join('\n');
      });
    }
    const d = new Date();
    const day = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const name = users.length === 1 ? 'Sign-in-' + safe(users[0].username) + '.pdf' : 'Sign-in-' + users.length + '-users-' + day + '.pdf';
    const bytes = pdfBytes(pages, users.length === 1 ? 'Sign-in details - ' + users[0].username : 'Sign-in details - ' + users.length + ' users', meta.issuer);
    return { blob: new Blob([bytes], { type: 'application/pdf' }), bytes: bytes, name: name };
  }
  function download(file) {
    const url = URL.createObjectURL(file.blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = file.name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
  }
  // The phone's or computer's own Share (WhatsApp, email, …), where the browser offers it for files.
  function canShareFiles() {
    try {
      return !!(navigator.canShare && window.File && navigator.canShare({ files: [new File(['x'], 'x.pdf', { type: 'application/pdf' })] }));
    } catch (e) { return false; }
  }
  function share(file, who) {
    const f = new File([file.blob], file.name, { type: 'application/pdf' });
    return navigator.share({ files: [f], title: 'Sign-in details' + (who ? ' - ' + who : ''), text: 'Your sign-in details for Quick Fix (PDF).' });
  }

  window.AccessPdf = { credentials: credentialsPdf, download: download, canShare: canShareFiles, share: share };

  // ---- The window that offers them (after Add users, Edit all with new passwords, Reset password) ----
  const esc = function (s) { return window.AccessModal.esc(s); };
  const DOC_SVG = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path><path d="M12 12v6"></path><path d="m9 15 3 3 3-3"></path></svg>';
  const SHARE_SVG = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<circle cx="18" cy="5" r="2.6"></circle><circle cx="6" cy="12" r="2.6"></circle><circle cx="18" cy="19" r="2.6"></circle><path d="m8.3 10.8 7.4-4.4"></path><path d="m8.3 13.2 7.4 4.4"></path></svg>';

  /**
   * @param {Array<{fullname:string, username:string, role:string, password:string}>} users
   * @param {{kind?: 'new'|'reset'|'changed'}} opts
   */
  function show(users, opts) {
    if (!users || !users.length) return;
    const kind = (opts && opts.kind) || 'new';
    const many = users.length > 1;
    const shareOk = canShareFiles();
    let kept = false;      // a PDF downloaded or shared, or the passwords copied
    const rows = users.map(function (u, i) {
      return '<tr><td><strong>' + esc(u.fullname || '-') + '</strong><span class="acp-role">' + esc(u.role || '') + '</span></td>'
        + '<td class="acp-mono">' + esc(u.username) + '</td>'
        + '<td class="acp-mono"><span class="acp-pw" data-pw="' + i + '">••••••••</span></td>'
        + '<td class="acp-acts"><button type="button" class="access-btn acp-btn" data-pdf="' + i + '" title="Download ' + esc(u.username) + '’s sign-in PDF">' + DOC_SVG + 'PDF</button>'
        + (shareOk ? '<button type="button" class="access-btn acp-btn" data-share="' + i + '" title="Send ' + esc(u.username) + '’s PDF by WhatsApp, email…">' + SHARE_SVG + 'Share</button>' : '')
        + '</td></tr>';
    }).join('');
    const title = kind === 'reset' ? (many ? 'New passwords for ' + users.length + ' users' : 'Password reset') : kind === 'changed'
      ? 'New password' + (many ? 's' : '') + ' set'
      : (many ? users.length + ' users added' : 'User added');
    window.AccessModal.open({
      title: title,
      sub: 'Their sign-in details as a PDF, to send by WhatsApp or email. The password' + (many ? 's are' : ' is')
        + ' shown only now — once this window is closed ' + (many ? 'they' : 'it') + ' cannot be shown again.',
      wide: true,
      cls: 'acp-modal',
      sticky: true,
      bodyHtml: '<div class="acp-tools"><label class="acp-show"><input type="checkbox" id="acp-show"> Show password' + (many ? 's' : '') + '</label></div>'
        + '<div class="acp-wrap"><table class="acp-table"><thead><tr><th>Name</th><th>Username</th><th>Temporary password</th><th><span class="acp-sr">Send</span></th></tr></thead>'
        + '<tbody>' + rows + '</tbody></table></div>'
        + '<p class="acp-note">' + (many ? 'Each of them' : (users[0].fullname || users[0].username)) + ' must choose their own password at their first sign-in. Send a PDF only to the person it is for.</p>',
      actionsHtml: '<button type="button" class="access-btn" data-acp="copy">Copy as text</button>'
        + (many ? '<button type="button" class="access-btn" data-acp="all" title="All ' + users.length + ' in one table: a row each">' + DOC_SVG + 'All in one PDF</button>' : '')
        + '<button type="button" class="access-btn primary" data-acp="done">Done</button>',
      onMount: function (el, close) {
        // Done, and the window's ✕: before any PDF is kept, asked first - the passwords cannot be shown again.
        const finish = function () {
          if (kept) { close(); return; }
          window.AccessModal.confirm({
            title: 'Close without a PDF?', sticky: true, confirmLabel: 'Close', cancelLabel: 'Keep it open',
            message: 'The password' + (many ? 's' : '') + ' cannot be shown again once this window is closed. '
              + 'Without ' + (many ? 'them' : 'it') + ', you would have to reset ' + (many ? 'each' : 'the') + ' password to send sign-in details.'
          }).then(function (yes) { if (yes) close(); });
        };
        el.addEventListener('click', function (e) {
          if (!e.target.closest || !e.target.closest('.access-modal-close')) return;
          e.stopPropagation();
          e.preventDefault();
          finish();
        }, true);
        el.querySelector('#acp-show').addEventListener('change', function (e) {
          el.querySelectorAll('.acp-pw').forEach(function (s) {
            s.textContent = e.target.checked ? users[Number(s.getAttribute('data-pw'))].password : '••••••••';
          });
        });
        el.addEventListener('click', function (e) {
          const b = e.target.closest ? e.target.closest('button') : null;
          if (!b) return;
          if (b.hasAttribute('data-pdf')) {
            const u = users[Number(b.getAttribute('data-pdf'))];
            download(credentialsPdf([u], { kind: kind }));
            kept = true;
            window.AccessToast.success('PDF Downloaded', u.username + '’s sign-in details are saved.', 2500);
          } else if (b.hasAttribute('data-share')) {
            const u = users[Number(b.getAttribute('data-share'))];
            share(credentialsPdf([u], { kind: kind }), u.fullname || u.username).then(function () { kept = true; }).catch(function () { /* closed */ });
          } else if (b.getAttribute('data-acp') === 'all') {
            download(credentialsPdf(users, { kind: kind }));
            kept = true;
            window.AccessToast.success('PDF Downloaded', users.length + ' users’ sign-in details in one table.', 2500);
          } else if (b.getAttribute('data-acp') === 'copy') {
            const text = users.map(function (u) {
              return (u.fullname ? u.fullname + '\n' : '') + 'Sign in: ' + signInUrl() + '\nUsername: ' + u.username + '\nTemporary password: ' + u.password;
            }).join('\n\n');
            const done = function () { kept = true; window.AccessToast.success('Copied', 'Sign-in details copied as text.', 2500); };
            if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done).catch(fallback); else fallback();
            function fallback() {
              const ta = document.createElement('textarea');
              ta.value = text;
              ta.style.position = 'fixed';
              ta.style.opacity = '0';
              document.body.appendChild(ta);
              ta.select();
              try { document.execCommand('copy'); done(); } catch (x) { window.AccessToast.error('Not Copied', 'The browser did not allow copying.'); }
              ta.remove();
            }
          } else if (b.getAttribute('data-acp') === 'done') {
            finish();
          }
        });
      }
    });
  }

  // ---- Sign-in PDFs for users chosen from the list (user, 2026-11-20: "add a
  // button apart from the add user pop-up: when clicked I can tick specific
  // users and export them as PDF with the fullname, username and password") ----
  // A stored password is a one-way hash: it can never be shown or put in a
  // PDF. So each user ticked is given a new temporary password (as Reset
  // password does, one by one: signed out, a new password due at next
  // sign-in, logged, and alerted), and that is the password in their PDF.
  // Asked first; self and accounts out of reach are not offered.
  // users: the Users list's rows; onDone(): the list redrawn after.
  function pick(users, onDone) {
    const me = window.ACCESS_USER || {};
    const isDev = me.role === 'developer';
    const list = (users || []).filter(function (u) { return Number(u.id) !== Number(me.id) && (isDev || u.role !== 'developer'); })
      .slice().sort(function (a, b) {
        // Not signed in yet first (new users), then by name.
        return (b.must_change ? 1 : 0) - (a.must_change ? 1 : 0) || String(a.fullname || a.username).localeCompare(String(b.fullname || b.username));
      });
    if (!list.length) { window.AccessToast.info('No Users', 'There is no other user to send sign-in details to.'); return; }
    const chosen = new Set();
    let busy = false;      // new passwords being set: the window stays open
    const badge = function (u) {
      if (u.status === 'blocked') return '<span class="acp-badge is-blocked" title="Blocked: cannot sign in until unblocked">Blocked</span>';
      if (u.must_change) return '<span class="acp-badge is-new" title="Has a temporary password and has not chosen their own yet">Temporary password</span>';
      return '<span class="acp-badge" title="Has chosen their own password: it stops working when a new one is set">Own password</span>';
    };
    const rowsHtml = list.map(function (u) {
      const hay = (String(u.fullname || '') + ' ' + u.username + ' ' + String(u.role || '')).toLowerCase();
      return '<tr data-id="' + esc(String(u.id)) + '" data-hay="' + esc(hay) + '">'
        + '<td class="acp-tick"><input type="checkbox" class="acp-pick" data-id="' + esc(String(u.id)) + '" aria-label="Choose ' + esc(u.username) + '"></td>'
        + '<td><strong>' + esc(u.fullname || '-') + '</strong><span class="acp-role">' + esc(u.role || '') + '</span></td>'
        + '<td class="acp-mono">' + esc(u.username) + '</td>'
        + '<td>' + badge(u) + '</td></tr>';
    }).join('');
    window.AccessModal.open({
      title: 'Sign-in PDFs',
      sub: 'Tick the users to send sign-in details to: full name, username and a password, as a PDF for WhatsApp or email. '
        + 'Stored passwords are kept only as a one-way hash and can never be shown, so each user ticked gets a <b>new temporary password</b>, which goes in their PDF.',
      wide: true,
      cls: 'acp-modal acp-pick-modal',
      locked: function () { return busy; },
      bodyHtml: '<div class="acp-tools acp-pick-tools">'
        + '<input type="search" class="access-input acp-find" placeholder="Find a name, username or role…" autocomplete="off" aria-label="Find a user">'
        + '<label class="acp-show"><input type="checkbox" class="acp-all"> Tick all shown</label></div>'
        + '<div class="acp-wrap"><table class="acp-table"><thead><tr><th class="acp-tick"><span class="acp-sr">Choose</span></th><th>Name</th><th>Username</th><th>Password now</th></tr></thead>'
        + '<tbody>' + rowsHtml + '</tbody></table></div>'
        + '<p class="acp-note">Their current passwords stop working once the new ones are set, they are signed out, and each must choose their own at next sign-in.</p>',
      actionsHtml: '<span class="acp-count" aria-live="polite">None ticked</span>'
        + '<button type="button" class="access-btn" data-acp="cancel">Cancel</button>'
        + '<button type="button" class="access-btn primary" data-acp="make" disabled>' + DOC_SVG + 'Create PDFs</button>',
      onMount: function (el, close) {
        const make = el.querySelector('[data-acp="make"]');
        const count = el.querySelector('.acp-count');
        const all = el.querySelector('.acp-all');
        const shownBoxes = function () {
          return Array.prototype.filter.call(el.querySelectorAll('.acp-pick'), function (b) { return !b.closest('tr').hidden; });
        };
        function sync() {
          const n = chosen.size;
          count.textContent = n ? n + ' ticked' : 'None ticked';
          make.disabled = busy || !n;
          make.lastChild.textContent = n ? 'Create PDFs (' + n + ')' : 'Create PDFs';
          const shown = shownBoxes();
          all.checked = shown.length > 0 && shown.every(function (b) { return b.checked; });
          all.indeterminate = !all.checked && shown.some(function (b) { return b.checked; });
          el.querySelectorAll('tbody tr').forEach(function (tr) { tr.classList.toggle('is-on', chosen.has(tr.getAttribute('data-id'))); });
        }
        el.addEventListener('change', function (e) {
          const b = e.target;
          if (b.classList.contains('acp-pick')) {
            if (b.checked) chosen.add(b.getAttribute('data-id')); else chosen.delete(b.getAttribute('data-id'));
            sync();
          } else if (b === all) {
            shownBoxes().forEach(function (x) {
              x.checked = all.checked;
              if (all.checked) chosen.add(x.getAttribute('data-id')); else chosen.delete(x.getAttribute('data-id'));
            });
            sync();
          }
        });
        // A click anywhere on a row ticks it.
        el.querySelector('tbody').addEventListener('click', function (e) {
          if (e.target.closest('input')) return;
          const tr = e.target.closest('tr');
          if (!tr) return;
          const b = tr.querySelector('.acp-pick');
          b.checked = !b.checked;
          b.dispatchEvent(new Event('change', { bubbles: true }));
        });
        el.querySelector('.acp-find').addEventListener('input', function (e) {
          const q = e.target.value.trim().toLowerCase();
          el.querySelectorAll('tbody tr').forEach(function (tr) { tr.hidden = !!q && tr.getAttribute('data-hay').indexOf(q) === -1; });
          sync();
        });
        el.querySelector('[data-acp="cancel"]').addEventListener('click', function () { if (!busy) close(); });
        make.addEventListener('click', function () {
          const picked = list.filter(function (u) { return chosen.has(String(u.id)); });
          if (!picked.length || busy) return;
          const names = picked.map(function (u) { return u.fullname || u.username; });
          const own = picked.filter(function (u) { return !u.must_change; }).length;
          window.AccessModal.confirm({
            title: 'Set new passwords for ' + picked.length + ' user' + (picked.length === 1 ? '' : 's') + '?',
            danger: true, sticky: true, confirmLabel: 'Set new passwords', cancelLabel: 'Cancel',
            message: '<b>' + names.slice(0, 8).map(esc).join(', ') + (names.length > 8 ? ' and ' + (names.length - 8) + ' more' : '') + '</b> '
              + (picked.length === 1 ? 'gets' : 'each get') + ' a new temporary password for the PDF. '
              + (own ? (own === 1 ? 'One of them has' : own + ' of them have') + ' chosen their own password, which stops working now. ' : '')
              + 'They are signed out and must choose their own at next sign-in.'
          }).then(async function (yes) {
            if (!yes) return;
            busy = true;
            sync();
            const out = [];
            const failed = [];
            for (let i = 0; i < picked.length; i++) {
              const u = picked[i];
              make.lastChild.textContent = 'Setting ' + (i + 1) + ' of ' + picked.length + '…';
              try {
                const res = await window.AccessAPI.post('/api/access/permissions/reset-password', { user_id: u.id });
                if (res && res.success && res.temp_password) out.push({ fullname: u.fullname || '', username: u.username, role: u.role || '', password: res.temp_password });
                else failed.push(u.username + ((res && res.message) ? ' (' + res.message + ')' : ''));
              } catch (e) { failed.push(u.username + ' (could not reach the server)'); }
            }
            busy = false;
            close();
            if (onDone) onDone();
            if (failed.length) window.AccessToast.error('Not All Set', failed.join(', ') + (failed.length === 1 ? ' was' : ' were') + ' not given a new password.');
            if (out.length) show(out, { kind: 'reset' });
          });
        });
        sync();
      }
    });
  }

  window.AccessCredentials = { show: show, pick: pick };
})();
