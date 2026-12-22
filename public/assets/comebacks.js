/* Comebacks page, for each panel (artists, releases): the three orders (longest silence, latest, gaps), one shown at a time, kept
   in the address under the panel's data-param (?order=latest for the artists, ?release-order=gaps for the releases). */
(function () {
  document.querySelectorAll('[data-comebacks]').forEach(function (panel) {
    var param = panel.getAttribute('data-param') || 'order';
    var buttons = panel.querySelectorAll('[data-cb-order]');
    function show(order, keep) {
      if (order !== 'latest' && order !== 'gaps') order = 'longest';
      buttons.forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-cb-order') === order)); });
      panel.querySelectorAll('[data-cb-rows]').forEach(function (el) { el.hidden = el.getAttribute('data-cb-rows') !== order; });
      panel.querySelectorAll('[data-cb-summary]').forEach(function (el) { el.hidden = el.getAttribute('data-cb-summary') !== order; });
      if (keep) {
        var url = new URL(location.href);
        if (order !== 'longest') url.searchParams.set(param, order); else url.searchParams.delete(param);
        history.replaceState(null, '', url);
      }
    }
    buttons.forEach(function (b) {
      b.addEventListener('click', function () { show(b.getAttribute('data-cb-order'), true); });
    });
    show(new URLSearchParams(location.search).get(param), false);
  });
})();
