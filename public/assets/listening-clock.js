/* Listening clock page: the year picker redraws the heatmap (cells, totals per day and per hour) from the grids in the page, shows
   that year's night and morning artists, and keeps
   the year in the address (?year=2012; none for all years). */
(function () {
  var panel = document.querySelector('[data-clock]');
  if (!panel) return;
  var grids = JSON.parse(panel.querySelector('[data-ck-grids]').textContent);
  var picker = panel.querySelector('[data-ck-year]');
  var cells = panel.querySelectorAll('.ck-cell');
  var days = panel.querySelectorAll('.ck-total');
  var hours = panel.querySelectorAll('.ck-htotal');
  function draw(year) {
    var g = grids[year] || grids.all;
    var max = 1, dayTot = [], hourTot = [];
    for (var h = 0; h < 24; h++) hourTot[h] = 0;
    g.forEach(function (row, d) {
      dayTot[d] = 0;
      row.forEach(function (n, h) { max = Math.max(max, n); dayTot[d] += n; hourTot[h] += n; });
    });
    cells.forEach(function (el, i) {
      var n = g[Math.floor(i / 24)][i % 24];
      el.setAttribute('data-n', n);
      el.style.setProperty('--v', (n / max).toFixed(3));
    });
    var dMax = Math.max.apply(null, dayTot.concat(1)), hMax = Math.max.apply(null, hourTot.concat(1));
    days.forEach(function (el, d) { el.setAttribute('data-n', dayTot[d]); el.firstElementChild.style.width = (dayTot[d] / dMax * 100).toFixed(1) + '%'; });
    hours.forEach(function (el, h) { el.setAttribute('data-n', hourTot[h]); el.firstElementChild.style.height = (hourTot[h] / hMax * 100).toFixed(1) + '%'; });
  }
  function lists(year) {
    document.querySelectorAll('[data-ck-list]').forEach(function (el) { el.hidden = el.getAttribute('data-ck-list') !== year; });
  }
  picker.addEventListener('change', function () {
    draw(picker.value);
    lists(picker.value);
    var url = new URL(location.href);
    if (picker.value === 'all') url.searchParams.delete('year'); else url.searchParams.set('year', picker.value);
    history.replaceState(null, '', url);
  });
})();
