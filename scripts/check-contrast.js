/* Contrast check for the admin console palette (access/css/tokens.css).
 *
 * Every text / background pair the console draws, in light and dark, must
 * reach WCAG AA: 4.5:1 for text. Glass is checked at its worst case, laid
 * over each of the gradient-mesh blobs at full strength, as well as over the
 * plain base. Translucent colours are composited onto what is behind them
 * before the ratio is taken.
 *
 * Run:  node scripts/check-contrast.js
 *   or  jsc scripts/check-contrast.js   (JavaScriptCore, macOS)
 * Exits non-zero (node) / prints FAIL lines when a pair is below AA.
 *
 * Keep the values below in step with tokens.css.
 */
(function () {
  var out = typeof console !== 'undefined' && console.log ? function (s) { console.log(s); } : print;

  var THEMES = {
    light: {
      base: '#F3F6F9', text: '#0F1720', text2: '#3E4C59', text3: '#566370',
      brand: '#0E7C66', brand2: '#0F7F86', onBrand: '#FFFFFF',
      info: '#1F5FD6', success: '#117A47', warning: '#A15C07', danger: '#C42B1C',
      dev: '#6D28D9', devBg: '#EDE9FE',
      infoBg: '#E6EEFC', successBg: '#EDF8F1', warningBg: '#FDF0DC', dangerBg: '#FCE8E6', brandBg: '#EAF6F3', neutralBg: '#E9EEF3',
      glass: 'rgba(255,255,255,0.62)', glassStrong: 'rgba(255,255,255,0.80)', solid: 'rgba(255,255,255,0.92)', solid2: '#F7F9FB',
      field: '#FFFFFF',
      mesh: ['rgba(14,124,102,0.12)', 'rgba(31,95,214,0.09)', 'rgba(124,58,237,0.07)']
    },
    dark: {
      base: '#0B1018', text: '#EEF2F6', text2: '#B8C2CC', text3: '#8F9BA8',
      brand: '#34D3A6', brand2: '#4FD8C4', onBrand: '#0B1018',
      info: '#6FA2FF', success: '#43D17F', warning: '#F5B54A', danger: '#FF6B5E',
      dev: '#C4B5FD', devBg: 'rgba(109,40,217,0.25)',
      infoBg: 'rgba(111,162,255,0.14)', successBg: 'rgba(67,209,127,0.14)', warningBg: 'rgba(245,181,74,0.14)',
      dangerBg: 'rgba(255,107,94,0.14)', brandBg: 'rgba(52,211,166,0.14)', neutralBg: 'rgba(255,255,255,0.08)',
      glass: 'rgba(22,28,38,0.58)', glassStrong: 'rgba(22,28,38,0.80)', solid: 'rgba(18,23,31,0.92)', solid2: '#151C26',
      field: '#111821',
      mesh: ['rgba(31,184,154,0.18)', 'rgba(53,96,200,0.20)', 'rgba(124,58,237,0.14)']
    }
  };

  function parse(c) {
    c = c.trim();
    var m = c.match(/^#([0-9a-f]{6})$/i);
    if (m) return { r: parseInt(m[1].slice(0, 2), 16), g: parseInt(m[1].slice(2, 4), 16), b: parseInt(m[1].slice(4, 6), 16), a: 1 };
    m = c.match(/^rgba?\(([^)]+)\)$/i);
    if (m) {
      var p = m[1].split(',').map(function (x) { return parseFloat(x); });
      return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
    }
    throw new Error('Unreadable colour ' + c);
  }
  function over(top, bottom) {          // top composited onto an opaque bottom
    var t = parse(top), b = typeof bottom === 'string' ? parse(bottom) : bottom;
    return { r: t.r * t.a + b.r * (1 - t.a), g: t.g * t.a + b.g * (1 - t.a), b: t.b * t.a + b.b * (1 - t.a), a: 1 };
  }
  function lum(c) {
    function ch(v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }
    return 0.2126 * ch(c.r) + 0.7152 * ch(c.g) + 0.0722 * ch(c.b);
  }
  function ratio(a, b) {
    var l1 = lum(a), l2 = lum(b);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
  }
  function hex(c) {
    function h(v) { var s = Math.round(v).toString(16); return s.length < 2 ? '0' + s : s; }
    return '#' + h(c.r) + h(c.g) + h(c.b);
  }

  var fails = 0, checks = 0;
  Object.keys(THEMES).forEach(function (name) {
    var t = THEMES[name];
    var base = parse(t.base);
    // Everything that can sit behind a surface: the base, and the base under
    // each mesh blob at its strongest.
    var behinds = [{ label: 'base', c: base }].concat(t.mesh.map(function (m, i) { return { label: 'mesh blob ' + (i + 1), c: over(m, base) }; }));

    var surfaces = [];
    behinds.forEach(function (bh) {
      surfaces.push({ label: 'glass over ' + bh.label, c: over(t.glass, bh.c) });
      surfaces.push({ label: 'strong glass over ' + bh.label, c: over(t.glassStrong, bh.c) });
      surfaces.push({ label: 'solid over ' + bh.label, c: over(t.solid, bh.c) });
      surfaces.push({ label: bh.label, c: bh.c });
    });
    surfaces.push({ label: 'table head', c: parse(t.solid2) });
    surfaces.push({ label: 'field', c: parse(t.field) });

    var texts = ['text', 'text2', 'text3', 'brand', 'info', 'success', 'warning', 'danger'];
    // Coloured text always sits on a surface; only plain text (breadcrumb,
    // page titles) is ever drawn straight on the background.
    surfaces.forEach(function (s) {
      var bare = s.label === 'base' || s.label.indexOf('mesh blob') === 0;
      (bare ? ['text', 'text2', 'text3'] : texts).forEach(function (k) {
        var r = ratio(parse(t[k]), s.c); checks++;
        if (r < 4.5) { fails++; out('FAIL ' + name + ': ' + k + ' ' + t[k] + ' on ' + s.label + ' ' + hex(s.c) + ' = ' + r.toFixed(2)); }
      });
    });

    // Pills / alerts: the colour on its own tint, the tint laid on the solid surface.
    var solidOnBase = over(t.solid, base);
    [['info', 'infoBg'], ['success', 'successBg'], ['warning', 'warningBg'], ['danger', 'dangerBg'], ['brand', 'brandBg'],
     ['text2', 'neutralBg'], ['dev', 'devBg']].forEach(function (p) {
      var bg = over(t[p[1]], solidOnBase);
      var r = ratio(parse(t[p[0]]), bg); checks++;
      if (r < 4.5) { fails++; out('FAIL ' + name + ': ' + p[0] + ' on ' + p[1] + ' ' + hex(bg) + ' = ' + r.toFixed(2)); }
    });

    // Text on brand buttons (both ends of the gradient).
    ['brand', 'brand2'].forEach(function (k) {
      var r = ratio(parse(t.onBrand), parse(t[k])); checks++;
      if (r < 4.5) { fails++; out('FAIL ' + name + ': button text ' + t.onBrand + ' on ' + k + ' ' + t[k] + ' = ' + r.toFixed(2)); }
    });
  });

  out((fails ? 'FAILED: ' : 'PASSED: ') + (checks - fails) + ' of ' + checks + ' pairs reach WCAG AA (4.5:1).');
  if (fails && typeof process !== 'undefined' && process.exit) process.exit(1);
})();
