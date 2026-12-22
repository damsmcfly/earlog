/* Lifespans (views/overview-lifespans.php), for each panel (artists, releases): the order of the rows (kept in the address, in the
   panel's data-param: ?sort=plays|span|last for the artists, ?release-sort=… for the releases), a summary of what that order shows,
   and a box with the month under the pointer: the item, that month's listens. */
(function () {
  'use strict';
  var tip = document.createElement('div');
  tip.className = 'tip';
  tip.hidden = true;
  document.body.appendChild(tip);
  var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  document.querySelectorAll('[data-lifespans]').forEach(setup);

  function setup(root) {
  var noun = root.getAttribute('data-noun') || 'artists';
  var param = root.getAttribute('data-param') || 'sort';
  var list = root.querySelector('[data-ls-rows]');
  var rows = Array.prototype.slice.call(list.children);
  var buttons = root.querySelectorAll('[data-ls-sort]');
  var months = parseInt(root.getAttribute('data-months'), 10);
  var y0 = parseInt(root.getAttribute('data-start-year'), 10), m0 = parseInt(root.getAttribute('data-start-month'), 10);
  var num = function (row, k) { return parseInt(row.getAttribute('data-' + k), 10); };
  var orders = {
    first: function (a, b) { return num(a, 'first') - num(b, 'first'); },
    plays: function (a, b) { return num(b, 'plays') - num(a, 'plays'); },
    span: function (a, b) { return (num(b, 'last') - num(b, 'first')) - (num(a, 'last') - num(a, 'first')); },
    last: function (a, b) { return num(b, 'last') - num(a, 'last'); }
  };

  /* ---- the summary above the chart, one per order, written from the rows ---- */
  var summary = root.querySelector('[data-ls-summary]');
  var YEAR = 365.25 * 86400, nowS = Date.now() / 1000;
  var info = rows.map(function (r) {
    return { name: r.getAttribute('data-name'), first: num(r, 'first'), last: num(r, 'last'), plays: num(r, 'plays') };
  });
  var yearOf = function (t) { return new Date(t * 1000).getFullYear(); };
  var fmt = function (n) { return n.toLocaleString('en-US'); };
  var years = function (s) { var y = Math.round(s / YEAR); return y <= 1 ? 'about a year' : y + ' years'; };
  var monthYear = function (t) { return new Date(t * 1000).toLocaleDateString('en-US', { month: 'long', year: 'numeric' }); };
  /** "A, B and C" (bold), "A, B, C and 4 more" past max. */
  function names(list, max) {
    max = max || 3;
    var shown = list.slice(0, max).map(function (a) { return '<strong>' + esc(a.name) + '</strong>'; });
    var more = list.length - shown.length;
    if (more > 0) return shown.join(', ') + ' and ' + more + ' more';
    return shown.length > 1 ? shown.slice(0, -1).join(', ') + ' and ' + shown[shown.length - 1] : shown.join('');
  }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
  var byPlays = function (a, b) { return b.plays - a.plays; };
  var texts = {
    first: function () {
      var y0 = Math.min.apply(null, info.map(function (a) { return yearOf(a.first); }));
      var y1 = Math.max.apply(null, info.map(function (a) { return yearOf(a.first); }));
      var old = info.filter(function (a) { return yearOf(a.first) === y0; }).sort(byPlays);
      var fresh = info.filter(function (a) { return yearOf(a.first) === y1; }).sort(byPlays);
      var t = old.length + ' of these ' + info.length + ' ' + noun + ' were already there in ' + y0 + ', the first year: ' + names(old) + '.';
      if (y1 > y0) t += ' The newest arrivals, from ' + y1 + ': ' + names(fresh) + '.';
      return t;
    },
    plays: function () {
      var s = info.slice().sort(byPlays), all = 0, top10 = 0;
      s.forEach(function (a, i) { all += a.plays; if (i < 10) top10 += a.plays; });
      var t = '<strong>' + esc(s[0].name) + '</strong> leads with ' + fmt(s[0].plays) + ' listens';
      if (s.length > 2) {
        t += s[0].plays > s[1].plays + s[2].plays
          ? ', more than <strong>' + esc(s[1].name) + '</strong> and <strong>' + esc(s[2].name) + '</strong> together.'
          : ', ahead of <strong>' + esc(s[1].name) + '</strong> (' + fmt(s[1].plays) + ') and <strong>' + esc(s[2].name) + '</strong> (' + fmt(s[2].plays) + ').';
      } else t += '.';
      if (s.length > 10) t += ' The top 10 make up ' + Math.round(top10 / all * 100) + ' % of the listens of these ' + s.length + ' ' + noun + '.';
      return t;
    },
    span: function () {
      var s = info.slice().sort(function (a, b) { return (b.last - b.first) - (a.last - a.first); });
      var long = s[0], short = s[s.length - 1];
      var over = info.filter(function (a) { return a.last - a.first > 15 * YEAR; }).length;
      var t = '<strong>' + esc(long.name) + '</strong> spans the longest: ' + years(long.last - long.first) + ', from ' + yearOf(long.first) + ' to ' + yearOf(long.last) + '.';
      if (over > 1) t += ' ' + over + ' ' + noun + ' span more than 15 years.';
      if (short !== long) t += ' The shortest, <strong>' + esc(short.name) + '</strong>, fits in ' + years(Math.max(short.last - short.first, 1)) + ' and still has ' + fmt(short.plays) + ' listens.';
      return t;
    },
    last: function () {
      var recent = info.filter(function (a) { return nowS - a.last < 30 * 86400; }).sort(function (a, b) { return b.last - a.last; });
      var gone = info.slice().sort(function (a, b) { return a.last - b.last; })[0];
      var newest = Math.max.apply(null, info.map(function (a) { return yearOf(a.first); }));
      var fresh = info.filter(function (a) { return yearOf(a.first) >= newest - 1; }).sort(byPlays);
      var t = recent.length
        ? 'Played in the last 30 days: ' + names(recent, 4) + '.'
        : 'None of these ' + noun + ' was played in the last 30 days.';
      if (fresh.length && fresh.length < info.length / 2) t += ' First heard since ' + (newest - 1) + ': ' + names(fresh) + '.';
      if (nowS - gone.last > 90 * 86400) t += ' Gone the longest: <strong>' + esc(gone.name) + '</strong>, last played in ' + monthYear(gone.last) + '.';
      return t;
    }
  };

  function sortBy(key, keep) {
    if (!orders[key]) key = 'first';
    if (summary) summary.innerHTML = texts[key]().replace(/\.(<\/strong>)\./g, '.$1');   // a name ending in ".": no second one
    rows.slice().sort(orders[key]).forEach(function (r) { list.appendChild(r); });
    buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-ls-sort') === key ? 'true' : 'false'); });
    if (keep) {
      var q = new URLSearchParams(location.search);
      if (key === 'first') q.delete(param); else q.set(param, key);
      var s = q.toString();
      history.replaceState(null, '', location.pathname + (s ? '?' + s : ''));
    }
  }
  buttons.forEach(function (b) { b.addEventListener('click', function () { sortBy(b.getAttribute('data-ls-sort'), true); }); });
  sortBy(new URLSearchParams(location.search).get(param) || 'first', false);

  // the month under the pointer
  list.addEventListener('pointermove', function (ev) {
    var svg = ev.target.closest('.ls-track');
    if (!svg) { tip.hidden = true; return; }
    var r = svg.getBoundingClientRect();
    var i = Math.floor((ev.clientX - r.left) / r.width * months);
    if (i < 0 || i >= months) { tip.hidden = true; return; }
    var cell = svg.querySelector('rect[data-n][x="' + i + '"]');
    var n = cell ? parseInt(cell.getAttribute('data-n'), 10) : 0;
    var mm = m0 - 1 + i;
    tip.innerHTML = '';
    var head = document.createElement('strong');
    head.textContent = monthNames[mm % 12] + ' ' + (y0 + Math.floor(mm / 12));
    var line = document.createElement('span');
    line.textContent = svg.closest('.ls-row').getAttribute('data-name') + ' — ' + (n ? n.toLocaleString('en-US') + ' listen' + (n === 1 ? '' : 's') : 'no listens');
    tip.appendChild(head);
    tip.appendChild(line);
    tip.hidden = false;
    var tx = ev.clientX + 14, ty = ev.clientY + 14;
    if (tx + tip.offsetWidth > window.innerWidth - 8) tx = ev.clientX - tip.offsetWidth - 14;
    if (ty + tip.offsetHeight > window.innerHeight - 8) ty = ev.clientY - tip.offsetHeight - 14;
    tip.style.left = tx + 'px';
    tip.style.top = ty + 'px';
  });
  list.addEventListener('pointerleave', function () { tip.hidden = true; });
  }
})();
