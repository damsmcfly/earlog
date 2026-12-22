/* Artist race (views/artist-race.php): the running totals of the artists picked, as an SVG line chart.
   Absolute: every artist on the calendar. Relative: every artist from its own first listen (day 0).
   The choice and the mode live in the address (?a=1,2,3&mode=relative). The listens per day come from data-url?ids=…, once per artist. */
(function () {
  'use strict';
  var root = document.querySelector('[data-race]');
  if (!root) return;
  var url = root.getAttribute('data-url');
  var max = parseInt(root.getAttribute('data-max'), 10) || 10;
  var chipsBox = root.querySelector('[data-race-chips]');
  var chips = Array.prototype.slice.call(chipsBox.querySelectorAll('.race-chip'));
  var search = root.querySelector('[data-race-search]');
  var note = root.querySelector('[data-race-note]');
  var status = root.querySelector('[data-race-status]');
  var help = root.querySelector('[data-race-help]');
  var box = root.querySelector('[data-race-chart]');
  var modeButtons = root.querySelectorAll('[data-race-mode]');
  var SVG = 'http://www.w3.org/2000/svg';
  var DAY = 86400000;

  // Line colours: the theme's own first, then fixed ones that read on dark and light backgrounds.
  var css = getComputedStyle(document.documentElement);
  var themed = ['--accent', '--milestone', '--green'].map(function (v) { return css.getPropertyValue(v).trim(); }).filter(Boolean);
  var palette = themed.concat(['#6aa9ff', '#c58af9', '#ff9e64', '#4fd1c5', '#f7768e', '#9ece6a', '#e0af68', '#7dcfff']);

  var known = {};      // id -> {id, name, first, last, days: [day...], cum: [total...]} (cum[i]: total at the end of days[i])
  var today = null;
  var picked = [];     // ids, in the order they were picked (their colour follows it)
  var mode = 'absolute';

  /* ---- the address ---- */
  var params = new URLSearchParams(location.search);
  (params.get('a') || '').split(',').forEach(function (s) {
    var id = parseInt(s, 10);
    if (id > 0 && picked.indexOf(id) < 0 && picked.length < max && chipsBox.querySelector('.race-chip[data-id="' + id + '"]')) picked.push(id);
  });
  if (!picked.length) chips.slice(0, 5).forEach(function (c) { picked.push(parseInt(c.getAttribute('data-id'), 10)); });
  if (params.get('mode') === 'relative') mode = 'relative';

  function remember() {
    var q = new URLSearchParams(location.search);
    q.set('a', picked.join(','));
    if (mode === 'relative') q.set('mode', 'relative'); else q.delete('mode');
    history.replaceState(null, '', location.pathname + '?' + q.toString().replace(/%2C/g, ','));
  }

  function colourOf(id) { return palette[picked.indexOf(id) % palette.length]; }

  /* ---- the chips ---- */
  function paintChips() {
    chips.forEach(function (c) {
      var id = parseInt(c.getAttribute('data-id'), 10);
      var on = picked.indexOf(id) >= 0;
      c.setAttribute('aria-pressed', on ? 'true' : 'false');
      c.style.setProperty('--chip', on ? colourOf(id) : '');
    });
  }
  chipsBox.addEventListener('click', function (ev) {
    var c = ev.target.closest('.race-chip');
    if (!c) return;
    var id = parseInt(c.getAttribute('data-id'), 10);
    var at = picked.indexOf(id);
    note.hidden = true;
    if (at >= 0) picked.splice(at, 1);
    else if (picked.length >= max) { note.textContent = 'Up to ' + max + ' artists at once: remove one first.'; note.hidden = false; return; }
    else picked.push(id);
    paintChips();
    remember();
    load();
  });
  root.querySelector('[data-race-reset]').addEventListener('click', function () {
    picked = chips.slice(0, 5).map(function (c) { return parseInt(c.getAttribute('data-id'), 10); });
    search.value = '';
    chips.forEach(function (c) { c.hidden = false; });
    chipsBox.scrollTop = 0;
    note.hidden = true;
    paintChips();
    remember();
    load();
  });
  search.addEventListener('input', function () {
    var q = search.value.trim().toLowerCase();
    chips.forEach(function (c) { c.hidden = q !== '' && c.textContent.toLowerCase().indexOf(q) < 0; });
  });
  modeButtons.forEach(function (b) {
    b.addEventListener('click', function () {
      mode = b.getAttribute('data-race-mode');
      modeButtons.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      remember();
      draw();
    });
  });
  modeButtons.forEach(function (x) { x.setAttribute('aria-pressed', x.getAttribute('data-race-mode') === mode ? 'true' : 'false'); });

  /* ---- the data ---- */
  var loading = 0;
  function load() {
    var missing = picked.filter(function (id) { return !known[id]; });
    if (!missing.length) { draw(); return; }
    var ticket = ++loading;
    status.textContent = 'Loading…';
    fetch(url + '?ids=' + missing.join(','), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(function (data) {
        today = data.today;
        data.artists.forEach(function (a) {
          var days = [], cum = [], total = 0;
          a.days.forEach(function (p) { total += p[1]; days.push(p[0]); cum.push(total); });
          known[a.id] = { id: a.id, name: a.name, days: days, cum: cum, first: days[0], total: total };
        });
        missing.forEach(function (id) { if (!known[id]) known[id] = { id: id, name: '', days: [], cum: [], first: null, total: 0 }; });
        if (ticket === loading) status.textContent = '';
        draw();
      })
      .catch(function (e) { status.textContent = 'Could not load the listens (' + e.message + ').'; });
  }

  /* ---- the chart ---- */
  function el(name, attrs, parent) {
    var n = document.createElementNS(SVG, name);
    Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (parent) parent.appendChild(n);
    return n;
  }
  function niceMax(v) {
    if (v <= 0) return 1;
    var p = Math.pow(10, Math.floor(Math.log10(v))), f = v / p;
    var steps = [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10];
    for (var i = 0; i < steps.length; i++) if (f <= steps[i]) return steps[i] * p;
    return 10 * p;
  }
  function compact(v) {
    if (v >= 1e6) return (+(v / 1e6).toFixed(2)) + 'M';
    if (v >= 1e3) return (+(v / 1e3).toFixed(1)) + 'k';
    return String(Math.round(v));
  }
  function dateOf(day) { return new Date(day * DAY); }
  function fmtDay(day) { return dateOf(day).toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', year: 'numeric' }); }
  function fmtSpan(d) {
    var y = Math.floor(d / 365.25), m = Math.floor((d - y * 365.25) / 30.44);
    return (y ? y + ' yr ' : '') + m + ' mo';
  }
  /** Total of artist a at the end of x (a day, or days since its first listen). */
  function totalAt(a, x) {
    var day = mode === 'relative' ? a.first + x : x;
    var lo = 0, hi = a.days.length - 1, best = -1;
    while (lo <= hi) { var mid = (lo + hi) >> 1; if (a.days[mid] <= day) { best = mid; lo = mid + 1; } else hi = mid - 1; }
    return best < 0 ? 0 : a.cum[best];
  }

  var hover = null;
  function draw() {
    var shown = picked.map(function (id) { return known[id]; }).filter(function (a) { return a && a.days.length; });
    box.innerHTML = '';
    help.textContent = '';
    if (!shown.length || today === null) {
      if (!picked.length) box.innerHTML = '<div class="empty-small">Pick an artist on the left.</div>';
      return;
    }
    var W = Math.max(320, box.clientWidth), H = W < 560 ? 300 : 420;
    var m = { l: 44, r: W < 560 ? 12 : 120, t: 14, b: 26 };
    var iw = W - m.l - m.r, ih = H - m.t - m.b;
    var x0, x1;
    if (mode === 'relative') {
      x0 = 0;
      x1 = Math.max.apply(null, shown.map(function (a) { return today - a.first; }));
    } else {
      x0 = Math.min.apply(null, shown.map(function (a) { return a.first; }));
      x1 = today;
    }
    if (x1 <= x0) x1 = x0 + 1;
    var top = niceMax(Math.max.apply(null, shown.map(function (a) { return a.total; })));
    var X = function (v) { return m.l + (v - x0) / (x1 - x0) * iw; };
    var Y = function (v) { return m.t + ih - v / top * ih; };

    var svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'race-svg', role: 'img',
      'aria-label': shown.map(function (a) { return a.name + ': ' + a.total.toLocaleString('en-US') + ' listens'; }).join(', ') });

    // gridlines and the left axis
    for (var k = 0; k <= 5; k++) {
      var v = top / 5 * k, y = Y(v);
      el('line', { x1: m.l, x2: m.l + iw, y1: y, y2: y, class: k === 0 ? 'race-axis' : 'race-grid' }, svg);
      el('text', { x: m.l - 8, y: y + 3.5, class: 'race-tick', 'text-anchor': 'end' }, svg).textContent = compact(v);
    }
    // the time axis: years (absolute) or years since the first listen (relative), thinned to fit
    var ticks = [];
    if (mode === 'relative') {
      var years = (x1 - x0) / 365.25, step = Math.max(1, Math.ceil(years / Math.max(2, Math.floor(iw / 70))));
      for (var t = 0; t * 365.25 <= x1; t += step) ticks.push([t * 365.25, t + ' yr']);
    } else {
      var y0 = dateOf(x0).getUTCFullYear(), y1 = dateOf(x1).getUTCFullYear();
      var ystep = Math.max(1, Math.ceil((y1 - y0 + 1) / Math.max(2, Math.floor(iw / 60))));
      for (var yr = y0 + 1; yr <= y1; yr++) {
        if ((yr - y0 - 1) % ystep) continue;
        ticks.push([Math.round(Date.UTC(yr, 0, 1) / DAY), String(yr)]);
      }
      if (y1 === y0) ticks.push([x0, fmtDay(x0)]);
    }
    ticks.forEach(function (t) {
      var x = X(t[0]);
      if (x < m.l - 1 || x > m.l + iw + 1) return;
      el('line', { x1: x, x2: x, y1: m.t + ih, y2: m.t + ih + 4, class: 'race-axis' }, svg);
      el('text', { x: x, y: H - 6, class: 'race-tick', 'text-anchor': t[0] === x0 && x <= m.l + 1 ? 'start' : 'middle' }, svg).textContent = t[1];
    });

    // one line per artist, and its name at the end of it
    var labels = [];
    shown.forEach(function (a) {
      var off = mode === 'relative' ? a.first : 0;
      var pts = [[X(a.first - off), Y(0)]];
      for (var i = 0; i < a.days.length; i++) pts.push([X(a.days[i] - off), Y(a.cum[i])]);
      var endX = X(today - off);
      pts.push([endX, Y(a.total)]);
      // fewer points than pixels: keep the last point of each pixel column
      var d = '', lastX = -1;
      for (var j = 0; j < pts.length; j++) {
        var px = Math.round(pts[j][0] * 2) / 2;
        if (j > 0 && j < pts.length - 1 && px === lastX && Math.round(pts[j + 1][0] * 2) / 2 === px) continue;
        d += (d ? 'L' : 'M') + pts[j][0].toFixed(1) + ',' + pts[j][1].toFixed(1);
        lastX = px;
      }
      el('path', { d: d, class: 'race-line', stroke: colourOf(a.id) }, svg);
      labels.push({ a: a, x: endX, y: Y(a.total) });
    });
    if (m.r > 40) {
      labels.sort(function (p, q) { return p.y - q.y; });
      for (var n = 1; n < labels.length; n++) if (labels[n].y - labels[n - 1].y < 13) labels[n].y = labels[n - 1].y + 13;   // no overlap
      labels.forEach(function (l) {
        var t = el('text', { x: l.x + 6, y: l.y + 4, class: 'race-label', fill: colourOf(l.a.id) }, svg);
        t.textContent = l.a.name.length > 16 ? l.a.name.slice(0, 15) + '…' : l.a.name;
        var title = el('title', {}, t);
        title.textContent = l.a.name + ': ' + l.a.total.toLocaleString('en-US') + ' listens';
      });
    }

    // hover: a vertical guide and every artist's total at that point
    var guide = el('line', { y1: m.t, y2: m.t + ih, class: 'race-guide', visibility: 'hidden' }, svg);
    var hit = el('rect', { x: m.l, y: m.t, width: iw, height: ih, fill: 'transparent' }, svg);
    box.appendChild(svg);
    if (!hover) {
      hover = document.createElement('div');
      hover.className = 'tip race-tip';
      hover.hidden = true;
      document.body.appendChild(hover);
    }
    var move = function (ev) {
      var r = svg.getBoundingClientRect(), sx = (ev.clientX - r.left) * W / r.width;
      var v = Math.round(x0 + Math.min(Math.max(sx - m.l, 0), iw) / iw * (x1 - x0));
      guide.setAttribute('x1', X(v)); guide.setAttribute('x2', X(v)); guide.setAttribute('visibility', 'visible');
      var rows = shown.map(function (a) {
        if (mode === 'relative' && a.first + v > today) return null;
        return { a: a, n: totalAt(a, v) };
      }).filter(Boolean).sort(function (p, q) { return q.n - p.n; });
      hover.innerHTML = '';
      var head = document.createElement('strong');
      head.textContent = mode === 'relative' ? fmtSpan(v) + ' after the first listen' : fmtDay(v);
      hover.appendChild(head);
      rows.forEach(function (row) {
        var line = document.createElement('span');
        line.className = 'race-tip-row';
        var dot = document.createElement('i');
        dot.style.background = colourOf(row.a.id);
        line.appendChild(dot);
        line.appendChild(document.createTextNode(row.a.name + ' — ' + row.n.toLocaleString('en-US')));
        hover.appendChild(line);
      });
      hover.hidden = false;
      var tx = ev.clientX + 14, ty = ev.clientY + 14;
      if (tx + hover.offsetWidth > window.innerWidth - 8) tx = ev.clientX - hover.offsetWidth - 14;
      if (ty + hover.offsetHeight > window.innerHeight - 8) ty = ev.clientY - hover.offsetHeight - 14;
      hover.style.left = tx + 'px'; hover.style.top = ty + 'px';
    };
    hit.addEventListener('pointermove', move);
    hit.addEventListener('pointerdown', move);
    hit.addEventListener('pointerleave', function () { guide.setAttribute('visibility', 'hidden'); hover.hidden = true; });

    help.textContent = mode === 'relative'
      ? 'Each line starts at that artist’s first listen: who caught on fastest.'
      : 'Running totals on the calendar since the first listen of the artists picked.';
  }

  var resized = 0;
  window.addEventListener('resize', function () { clearTimeout(resized); resized = setTimeout(draw, 120); });
  paintChips();
  remember();
  load();
})();
