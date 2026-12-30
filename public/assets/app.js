// Copy buttons. Browsers give pages the clipboard only over HTTPS (or on localhost): over plain HTTP, such as a home server at
// http://192.168.1.10:4180, the older copy command is used instead; if that fails too, the text is selected for Ctrl+C.
function copyWithCommand(text) {
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.position = 'fixed';
  area.style.top = '0';
  area.style.opacity = '0';
  document.body.appendChild(area);
  area.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch { ok = false; }
  area.remove();
  return ok;
}
document.addEventListener('click', async (event) => {
  const button = event.target.closest('[data-copy]');
  if (button) {
    const target = document.querySelector(button.dataset.copy);
    if (!target) return;
    const text = target.textContent.trim();
    let ok = false;
    if (window.isSecureContext && navigator.clipboard) {
      try { await navigator.clipboard.writeText(text); ok = true; } catch { ok = false; }
    }
    if (!ok) ok = copyWithCommand(text);
    if (ok) {
      const old = button.textContent;
      button.textContent = earlogT('Copied');
      setTimeout(() => button.textContent = old, 1400);
    } else {
      const range = document.createRange();
      range.selectNodeContents(target);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      button.textContent = earlogT('Copy unavailable');
    }
  }
});
document.addEventListener('submit', (event) => {
  const form = event.target.closest('[data-confirm]');
  if (form && !window.confirm(form.dataset.confirm)) event.preventDefault();
});
// "/" jumps to the search box of the top bar (unless you are typing somewhere).
document.addEventListener('keydown', (event) => {
  if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
  const t = event.target;
  if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
  if (document.querySelector('dialog[open]')) return;
  const box = document.querySelector('.topbar-search-main input');
  if (box) { event.preventDefault(); box.focus(); box.select(); }
});
// Mobile menu: the menu button of the top bar opens the sidebar as a drawer (CSS under 620px). The backdrop, the close button,
// Escape and any link of the menu close it; focus goes into the drawer and back to the button.
(() => {
  const toggle = document.querySelector('[data-nav-toggle]');
  const sidebar = document.getElementById('sidebar');
  const backdrop = document.querySelector('.nav-backdrop');
  if (!toggle || !sidebar) return;
  const setOpen = (open) => {
    sidebar.classList.toggle('is-open', open);   // on the drawer only: a class on <body> would restyle the whole page
    toggle.setAttribute('aria-expanded', String(open));
    if (backdrop) backdrop.hidden = !open;
    if (open) (sidebar.querySelector('nav a.active') || sidebar.querySelector('nav a'))?.focus();
    else if (sidebar.contains(document.activeElement)) toggle.focus();
  };
  const isOpen = () => sidebar.classList.contains('is-open');
  toggle.addEventListener('click', () => setOpen(!isOpen()));
  document.addEventListener('click', (event) => {
    if (event.target.closest('[data-nav-close]') || (event.target.closest('#sidebar a') && isOpen())) setOpen(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && isOpen()) setOpen(false);
  });
  // Back to a wide screen with the drawer open: close it, so the page does not stay locked.
  matchMedia('(min-width: 621px)').addEventListener('change', (e) => { if (e.matches) setOpen(false); });
})();
// Entity pages on mobile: the "Actions" button opens the action buttons as a dropdown (CSS under 620px).
// A click outside, Escape or a click on one of its buttons closes it.
document.querySelectorAll('[data-entity-menu]').forEach((menu) => {   // the page's action bar, and the ones of panels (release tracks)
  const toggle = menu.querySelector('[data-entity-menu-toggle]');
  const setOpen = (open) => { menu.classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); };
  toggle.addEventListener('click', () => setOpen(!menu.classList.contains('is-open')));
  menu.querySelector('.entity-actions').addEventListener('click', (event) => { if (event.target.closest('.button')) setOpen(false); });
  document.addEventListener('click', (event) => { if (!menu.contains(event.target)) setOpen(false); });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && menu.classList.contains('is-open')) { setOpen(false); toggle.focus(); }
  });
});
// The layout menus of the release and artist lists ("List" rows or a "Covers" grid): artist page, search, My Library. One choice per
// kind for every list of that kind on the page, kept a year in the release_view / artist_view cookie (read by the server, so the page
// opens in it). A click outside or Escape closes a menu.
(() => {
  const menus = Array.from(document.querySelectorAll('[data-view-menu]'));
  if (!menus.length) return;
  const kindOf = (menu) => (['artist', 'label'].includes(menu.getAttribute('data-view-menu')) ? menu.getAttribute('data-view-menu') : 'release');
  const setOpen = (menu, open) => {
    menu.classList.toggle('is-open', open);
    menu.querySelector('[data-view-toggle]').setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  const apply = (kind, view) => {
    document.querySelectorAll('[data-' + kind + '-grid]').forEach((g) => g.classList.toggle('is-covers', view === 'covers'));
    menus.filter((menu) => kindOf(menu) === kind).forEach((menu) => {
      let chosen = null;
      menu.querySelectorAll('[data-view]').forEach((b) => {
        const on = b.getAttribute('data-view') === view;
        b.classList.toggle('is-current', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (on) chosen = b;
      });
      if (chosen) {
        menu.querySelector('[data-view-current]').textContent = chosen.querySelector('b').textContent;
        menu.querySelector('[data-view-icon]').innerHTML = chosen.querySelector('.view-icon').innerHTML;   // our own static SVG
      }
    });
    document.cookie = kind + '_view=' + view + '; path=/; max-age=31536000; samesite=lax';
  };
  menus.forEach((menu) => {
    const toggle = menu.querySelector('[data-view-toggle]');
    toggle.addEventListener('click', () => {
      const open = !menu.classList.contains('is-open');
      menus.forEach((m) => setOpen(m, false));
      setOpen(menu, open);
    });
    menu.querySelectorAll('[data-view]').forEach((b) => b.addEventListener('click', () => {
      apply(kindOf(menu), b.getAttribute('data-view'));
      setOpen(menu, false);
      toggle.focus();
    }));
    document.addEventListener('click', (event) => { if (!menu.contains(event.target)) setOpen(menu, false); });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && menu.classList.contains('is-open')) { setOpen(menu, false); toggle.focus(); }
    });
  });
})();
// Delete listens (search results and day pages): the checkboxes, "select all", the floating delete button and its confirmation,
// and the Move button next to it (its window: views/partials/move-listens-modal.php).
// Checked rows get .is-checked. The boxes are read when needed: the Listens tab of an entity page swaps its rows for another page
// of the list (pager.js, "pg:swapped"), which starts with nothing ticked.
document.querySelectorAll('[data-delete-form]').forEach((form) => {
  const boxes = () => Array.from(form.querySelectorAll('input[name="listen_ids[]"]'));
  const fab = form.querySelector('[data-delete-selected]');
  const moveFab = form.querySelector('[data-move-listens-open]');
  const count = () => boxes().filter((b) => b.checked).length;
  const refresh = () => {
    const list = boxes(), n = list.filter((b) => b.checked).length, all = form.querySelector('[data-select-all]');
    fab.hidden = n === 0;
    fab.textContent = earlogTn(n, 'Delete {n} listen', 'Delete {n} listens');
    if (moveFab) { moveFab.hidden = n === 0; moveFab.textContent = earlogTn(n, 'Move {n} listen\u2026', 'Move {n} listens\u2026'); }
    if (all) { all.checked = n > 0 && n === list.length; all.indeterminate = n > 0 && n < list.length; }
    list.forEach((b) => b.closest('.library-row').classList.toggle('is-checked', b.checked));
  };
  // Shift-click a box: every box from the one clicked before it to this one takes its state (a range in one go).
  let last = null;
  form.addEventListener('click', (event) => {
    const b = event.target.closest ? event.target.closest('input[name="listen_ids[]"]') : null;
    if (!b) return;
    const list = boxes();
    if (event.shiftKey && last !== null && last !== b && list.includes(last)) {
      const [from, to] = [list.indexOf(last), list.indexOf(b)].sort((x, y) => x - y);
      for (let i = from; i <= to; i++) list[i].checked = b.checked;
    }
    last = b;
    refresh();
  });
  form.addEventListener('change', (event) => {
    if (event.target.matches('[data-select-all]')) boxes().forEach((b) => { b.checked = event.target.checked; });
    refresh();
  });
  document.addEventListener('pg:swapped', () => { last = null; refresh(); });
  form.addEventListener('submit', (event) => {
    const n = count();
    if (n === 0) { event.preventDefault(); return; }
    const msg = earlogTn(n, 'Delete {n} listen?', 'Delete {n} listens?') + '\n\n' + earlogT('This cannot be undone. Tracks, releases and artists that nothing uses any more are removed with them; everything still in use (other listens, merges, credits, custom artwork) is kept.');
    if (!window.confirm(msg)) event.preventDefault();
  });
  refresh();
});

// Day grids (Overview's last 12 months, Pixel grid): today is at the right, so a grid wider than its box starts scrolled to the end.
// It stays there when the box is resized (a narrower window), until the visitor scrolls it themselves.
document.querySelectorAll('[data-scroll-end]').forEach((el) => {
  let pinned = !(el.querySelector('.px-grid') && /[?&]from=\d{4}-\d{2}-\d{2}/.test(location.search));   // a period to show: the code below scrolls
  let ours = false;
  const toEnd = () => {
    if (!pinned) return;
    ours = true;
    el.scrollLeft = el.scrollWidth;
    requestAnimationFrame(() => { ours = false; });
  };
  el.addEventListener('scroll', () => {
    if (!ours) pinned = el.scrollLeft + el.clientWidth >= el.scrollWidth - 4;   // scrolled back to the end: follow again
  });
  toEnd();
  window.addEventListener('load', toEnd);
  if ('ResizeObserver' in window) new ResizeObserver(toEnd).observe(el);
});

/* Release page: the line that says where the background fetch of the details and cover stands. It asks again while the fetch
   is under way (every few seconds, less often while a retry is scheduled) and reloads the page once they have arrived. */
(function () {
  var box = document.querySelector('[data-meta-status]');
  if (!box || box.getAttribute('data-status') !== 'pending') return;
  var started = Date.now();
  async function check() {
    if (document.hidden) { setTimeout(check, 4000); return; }
    try {
      var res = await fetch(box.getAttribute('data-url'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = await res.json();
      if (data && data.ok) {
        if (data.status === 'done' || data.status === 'none') { location.reload(); return; }
        box.innerHTML = data.html;
        box.setAttribute('data-status', data.status);
        if (data.status !== 'pending') return;   // failed: nothing more will happen by itself
      }
    } catch (e) { /* try again later */ }
    var busy = !!box.querySelector('.is-busy:not(.is-waiting)');   // is-waiting: a retry is scheduled, minutes away
    if (Date.now() - started < 30 * 60 * 1000) setTimeout(check, busy ? 4000 : 30000);
  }
  setTimeout(check, 3000);
})();

// Settings › Data: importing or checking big export files takes a while; say so while the server works.
(function () {
  var form = document.querySelector('form[data-import-form]');
  if (!form) return;
  // Only the files of the chosen source are listed; Check and Import wait for a source.
  var radios = form.querySelectorAll('input[name="source"]');
  function showSource() {
    var picked = form.querySelector('input[name="source"]:checked');
    form.querySelectorAll('.import-files li').forEach(function (li) { li.hidden = !!picked && li.getAttribute('data-format') !== picked.value; });
    form.querySelectorAll('.form-actions button').forEach(function (b) { b.disabled = !picked; });
  }
  radios.forEach(function (r) { r.addEventListener('change', showSource); });
  showSource();
  form.addEventListener('submit', function (ev) {
    var check = ev.submitter && ev.submitter.name === 'check';
    if (check) {   // a disabled button is not sent: carry its value in a hidden field
      var h = document.createElement('input');
      h.type = 'hidden'; h.name = 'check'; h.value = '1';
      form.appendChild(h);
    }
    form.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    // The message of the previous import or check no longer applies: the page that comes back brings the new one, if any.
    document.querySelectorAll('.content > .notice').forEach(function (n) { n.remove(); });
    var status = form.querySelector('.import-status');
    if (status) {
      status.querySelector('.import-status-text').textContent = check
        ? earlogT('Checking the files… Nothing is written. Big imports take a minute or two: keep this page open.')
        : earlogT('Importing… Big imports take several minutes: keep this page open.');
      status.hidden = false;
      var t0 = Date.now(), time = status.querySelector('.import-status-time');
      setInterval(function () {
        var s = Math.round((Date.now() - t0) / 1000);
        time.textContent = (s >= 60 ? Math.floor(s / 60) + ' min ' : '') + (s % 60) + ' s';
      }, 1000);
    }
  });
})();

(function () {
  // The export is written before the page comes back: show that it is working (one export at a time).
  var forms = document.querySelectorAll('form[data-export-form]');
  forms.forEach(function (form) { form.addEventListener('submit', function () {
    document.querySelectorAll('form[data-export-form] button, form[data-export-form] a.button').forEach(function (b) { b.disabled = true; b.classList.add('is-disabled'); });
    var status = form.querySelector('.import-status');
    if (!status) return;
    var pictures = form.querySelector('input[name="pictures"]');
    status.querySelector('.import-status-text').textContent = pictures && pictures.checked
      ? earlogT('Exporting your account with its pictures… This takes a minute or two: keep this page open.')
      : earlogT('Exporting… Big histories take a minute: keep this page open.');
    status.hidden = false;
    var t0 = Date.now(), time = status.querySelector('.import-status-time');
    setInterval(function () {
      var s = Math.round((Date.now() - t0) / 1000);
      time.textContent = (s >= 60 ? Math.floor(s / 60) + ' min ' : '') + (s % 60) + ' s';
    }, 1000);
  }); });
})();

/* Artist picture and release cover: a click shows the large version in a window; a click anywhere, ✕ or Escape closes it. When the
   artist has other pictures (data-zoom-set), arrows and the ← → keys go through them; with data-zoom-pick (the account's own
   pages), "Use this picture" makes the one on screen the account's pick and reloads the page. A picture from Wikimedia Commons shows
   its author and licence under it. */
(function () {
  'use strict';
  var dlg = null, img = null, count = null, credit = null, pickBtn = null, set = [], at = 0, big = null, hint = 0, pickUrl = '', csrf = '';
  function build() {
    dlg = document.createElement('dialog');
    dlg.className = 'zoom-modal';
    dlg.setAttribute('aria-label', earlogT('Picture'));
    dlg.innerHTML = '<button class="zoom-close" type="button" aria-label="' + earlogT('Close') + '">\u2715</button><img alt="">'
      + '<button class="zoom-nav zoom-prev" type="button" aria-label="' + earlogT('Previous picture') + '">\u2039</button>'
      + '<button class="zoom-nav zoom-next" type="button" aria-label="' + earlogT('Next picture') + '">\u203a</button>'
      + '<p class="zoom-credit"></p>'
      + '<p class="zoom-count" aria-live="polite"></p>'
      + '<p class="zoom-pick"><button class="button" type="button"></button></p>'
      + '<p class="zoom-loading" role="status"><span class="zoom-spinner" aria-hidden="true"></span>' + earlogT('Loading a larger version\u2026') + '</p>';
    img = dlg.querySelector('img');
    count = dlg.querySelector('.zoom-count');
    credit = dlg.querySelector('.zoom-credit');
    pickBtn = dlg.querySelector('.zoom-pick button');
    dlg.addEventListener('click', function (ev) {
      var nav = ev.target.closest('.zoom-nav');
      if (nav) { go(nav.classList.contains('zoom-prev') ? -1 : 1); return; }
      if (ev.target.closest('.zoom-pick')) { if (ev.target === pickBtn) pick(); return; }
      if (ev.target.closest('.zoom-credit')) return;   // its links open in a new tab; the window stays
      dlg.close();   // the picture, the backdrop or ✕
    });
    dlg.addEventListener('keydown', function (ev) {
      if (set.length < 2 || ev.altKey || ev.ctrlKey || ev.metaKey) return;
      if (ev.key === 'ArrowLeft') { ev.preventDefault(); go(-1); }
      else if (ev.key === 'ArrowRight') { ev.preventDefault(); go(1); }
    });
    dlg.addEventListener('close', function () { img.removeAttribute('src'); dlg.classList.remove('is-loading'); if (big) big.onload = big.onerror = null; });
    document.body.appendChild(dlg);
  }
  function show(thumb, full) {
    img.src = thumb;   // the small one at once, replaced by the large one when it has loaded
    if (big) big.onload = big.onerror = null;   // a picture left before its large version came
    clearTimeout(hint);
    dlg.classList.remove('is-loading');
    var b = big = new Image(), done = false;
    // The large one may have to be fetched by the server first (a second or two): say so, unless it shows up at once (already there).
    hint = setTimeout(function () { if (!done) dlg.classList.add('is-loading'); }, 200);
    var finish = function () { done = true; clearTimeout(hint); dlg.classList.remove('is-loading'); };
    b.onload = function () { finish(); if (dlg.open && big === b) img.src = b.src; };
    b.onerror = finish;   // the small one stays
    b.src = full;
  }
  function link(href, text) {
    var a = document.createElement('a');
    a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = text;
    return a;
  }
  function showCredit() {   // "Photo: <author> · <licence> · Wikimedia Commons", the author linking to the file's page
    credit.textContent = '';
    var c = set[at] && set[at].credit;
    if (!c || !/^https:\/\/commons\.wikimedia\.org\//.test(c.page || '')) return;
    credit.append(earlogT('Photo:') + ' ', link(c.page, c.author || earlogT('unknown author')));
    if (c.license) { credit.append(' \u00b7 '); credit.append(/^https?:\/\//.test(c.license_url || '') ? link(c.license_url, c.license) : c.license); }
    credit.append(' \u00b7 Wikimedia Commons');
  }
  function pickState() {
    var p = !!pickUrl && set.length > 1;
    dlg.classList.toggle('can-pick', p);
    if (!p) return;
    var mine = !!set[at].mine;
    pickBtn.disabled = mine;
    pickBtn.textContent = mine ? '\u2713 ' + earlogT('Your pick') : earlogT('Use this picture');
    pickBtn.title = earlogT(mine ? 'Your pages show this picture' : 'Show this picture for this artist on your pages');
  }
  function pick() {
    if (pickBtn.disabled) return;
    var body = new URLSearchParams();
    body.set('_csrf', csrf);
    body.set('picture', set[at].id);
    pickBtn.disabled = true;
    pickBtn.textContent = earlogT('Saving\u2026');
    fetch(pickUrl, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return null; }).then(function (d) { if (!r.ok || !d || d.ok !== true) throw new Error((d && d.error) || 'HTTP ' + r.status); }); })
      .then(function () { window.location.reload(); })
      .catch(function (e) { pickBtn.disabled = false; pickBtn.textContent = earlogT('Use this picture'); window.alert(earlogT('The pick was not saved: {error}', { error: e.message })); });
  }
  function go(step) {
    at = (at + step + set.length) % set.length;
    show(set[at].thumb, set[at].full);
    count.textContent = (at + 1) + ' / ' + set.length;
    showCredit();
    pickState();
    new Image().src = set[(at + step + set.length) % set.length].thumb;   // the next one in that direction, ready
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target.closest('[data-zoom]');
    if (!t) return;
    if (!dlg) build();
    try { set = JSON.parse(t.getAttribute('data-zoom-set') || '[]'); } catch (e) { set = []; }
    at = 0;
    pickUrl = t.getAttribute('data-zoom-pick') || '';
    csrf = t.getAttribute('data-zoom-csrf') || '';
    dlg.classList.toggle('has-set', set.length > 1);
    pickState();
    count.textContent = set.length > 1 ? '1 / ' + set.length : '';
    showCredit();
    var small = t.querySelector('img');
    show(small ? small.currentSrc || small.src : '', t.getAttribute('data-zoom'));
    if (set.length > 1) { new Image().src = set[1].thumb; new Image().src = set[set.length - 1].thumb; }
    dlg.showModal();
  });
})();


// Pixel grid with ?from=YYYY-MM-DD&to=YYYY-MM-DD (the Overview's streak block): the days of that period get a border,
// the grid scrolls to them, and a line above says which days they are.
(function () {
  'use strict';
  var grid = document.querySelector('.px-grid');
  var q = new URLSearchParams(location.search), from = q.get('from') || '', to = q.get('to') || '';
  var ok = /^\d{4}-\d{2}-\d{2}$/;
  if (!grid || !ok.test(from) || !ok.test(to) || from > to) return;
  var first = null, last = null, n = 0;
  grid.querySelectorAll('a.px').forEach(function (a) {
    var m = /(\d{4}-\d{2}-\d{2})\.html$/.exec(a.getAttribute('href') || '');
    if (m && m[1] >= from && m[1] <= to) { a.classList.add('px-in-range'); first = first || a; last = a; n++; }
  });
  if (!first) return;
  grid.classList.add('has-range');
  var fmt = function (s) { return new Date(s + 'T12:00:00').toLocaleDateString(earlogLang.locale, { month: 'short', day: 'numeric', year: 'numeric' }); };
  var note = document.querySelector('[data-px-range-note]');
  if (note) {
    note.innerHTML = '';
    note.appendChild(document.createTextNode(earlogTn(n, 'Highlighted: {from} – {to} ({n} day)', 'Highlighted: {from} – {to} ({n} days)', { from: fmt(from), to: fmt(to) }) + ' \u00b7 '));
    var all = document.createElement('a');
    all.href = location.pathname;
    all.textContent = earlogT('Show all days');
    note.appendChild(all);
    note.hidden = false;
  }
  var box = grid.closest('.px-scroll');
  var center = function () {
    if (!box) return;
    var b = box.getBoundingClientRect(), f = first.getBoundingClientRect(), l = last.getBoundingClientRect();
    box.scrollLeft += (f.left + l.right) / 2 - (b.left + b.width / 2);   // the middle of the period in the middle of the box
  };
  center();
  window.addEventListener('load', center);
})();

/* Artist page: "what comes next" opens a window and loads its list then (GET /artist/{id}/next), once. */
(function () {
  var link = document.querySelector('[data-next-open]');
  var dialog = document.getElementById('nextModal');
  if (!link || !dialog || typeof dialog.showModal !== 'function') return;
  var body = dialog.querySelector('[data-next-body]');
  var loaded = false;
  link.addEventListener('click', function (event) {
    event.preventDefault();
    dialog.showModal();
    if (loaded) return;
    loaded = true;
    fetch(link.href, { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) { body.innerHTML = html; })
      .catch(function () { loaded = false; body.innerHTML = '<div class="empty-small">The list could not be loaded. Close and try again.</div>'; });
  });
  dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });   // a click outside the window closes it
})();
// Paged lists (label, artist, release, track and period pages; list_pager() in helpers.php). A page link loads that page and swaps only that
// list's rows ([data-pg-body]) and its range in the title: the other lists and the panel's tools stay as they are. The address gets
// the new page (?tracks=3), so a reload, Back and a shared link show the same thing. If the list's top is off the screen, the view
// moves to it (at once when the system asks for less motion), and the focus goes to its title. Scripts that read the rows
// listen for "pg:swapped". Without JavaScript the links open the page at the list (#list-tracks).
(function () {
  'use strict';
  var ctrl = null;
  function swapIn(doc, panel) {
    var name = panel.getAttribute('data-pg');
    var fresh = doc.querySelector('[data-pg="' + name + '"]');
    if (!fresh) return false;
    [['[data-pg-body]'], ['[data-pg-range]']].forEach(function (sel) {
      var a = panel.querySelector(sel[0]), b = fresh.querySelector(sel[0]);
      if (a && b) a.replaceWith(document.importNode(b, true));
    });
    panel.dispatchEvent(new CustomEvent('pg:swapped', { bubbles: true }));
    return true;
  }
  function load(url, panels, after) {
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    panels.forEach(function (p) { p.classList.add('is-loading'); });
    return fetch(url, { credentials: 'same-origin', signal: ctrl.signal })
      .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var ok = panels.every(function (p) { return swapIn(doc, p); });
        panels.forEach(function (p) { p.classList.remove('is-loading'); });
        if (!ok) { location.href = url; return; }
        if (after) after();
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        location.href = url;   // could not swap: open the page normally
      });
  }
  document.addEventListener('click', function (ev) {
    var link = ev.target instanceof Element ? ev.target.closest('a[data-pg-link]') : null;
    if (!link || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var panel = link.closest('[data-pg]');
    if (!panel || !window.fetch || !window.DOMParser) return;
    ev.preventDefault();
    var url = link.href.split('#')[0];
    load(url, [panel], function () {
      history.pushState({ pg: true }, '', url);
      var top = panel.getBoundingClientRect().top;
      var bar = document.querySelector('.mini-bar');
      var gap = 12 + (bar ? bar.offsetHeight : 0);   // the compact bar (below) covers the top of the screen once the header is gone
      if (top < gap || top > window.innerHeight - 80) {   // above the screen, or below it (paged with the ← → keys from higher up)
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({ top: window.scrollY + top - gap, behavior: still ? 'auto' : 'smooth' });
      }
      var title = panel.querySelector('.panel-heading h2');
      if (title) { title.setAttribute('tabindex', '-1'); title.focus({ preventScroll: true }); }
    });
  });
  // Back / Forward between pages of the lists: every paged list takes the page of that address.
  window.addEventListener('popstate', function () {
    var panels = Array.prototype.slice.call(document.querySelectorAll('[data-pg]'));
    if (panels.length) load(location.href, panels, null);
  });
  // ← / →: the previous / next page of the list being read, on every page with a pager: the paged lists above, and the pagers
  // that open a whole page (listening history, search, My Library). With several lists on the page (an artist's releases and
  // tracks), the one taking the most of the screen; with none on the screen, the first one of the page (the view then moves to it).
  // A day page has no pager: there they go to the previous / next day (the < > of its header).
  // Not while typing, with a window open, or with a modifier key (Alt+← is Back).
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight') return;
    if (ev.defaultPrevented || ev.altKey || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
    var t = ev.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
    if (document.querySelector('dialog[open]')) return;
    var pagers = document.querySelectorAll('.list-pager, .pagination');
    var best = pagers[0] || null, bestSeen = 0, h = window.innerHeight;
    pagers.forEach(function (pager) {
      var box = pager.closest('[data-pg], .panel, form, section') || pager.parentElement;
      var r = box.getBoundingClientRect();
      var seen = Math.min(r.bottom, h) - Math.max(r.top, 0);
      if (seen > bestSeen) { bestSeen = seen; best = pager; }
    });
    if (!best) best = document.querySelector('[data-day-keys] .period-nav');
    if (!best) return;
    var link = best.querySelector(ev.key === 'ArrowLeft' ? 'a[rel="prev"]' : 'a[rel="next"]');
    if (!link) return;
    ev.preventDefault();
    link.click();   // a paged list swaps its rows in place (the click handler above); the other pagers open their page
  });
})();
// Compact bar: once the page's header has scrolled out of view, a slim bar slides in at the top of the screen. Hidden from screen
// readers (it repeats the page); its buttons and links are out of the Tab order.
//  - Artist, release, track and label pages: the picture, the kind and the name (and the artists of a release or track), and on the
//    right the list being read with its page ("1,250 Tracks · page 3 of 13"). The name goes back to the top, the list part to the
//    top of that list. Built from the header and the panels' titles, so it follows renames and page changes.
//  - Other pages, by the data-mini-bar of their header:
//      period    day, month, year and all time: the date, the number of listens and the previous / next arrows of the header;
//      title     the page's title;
//      sections  the title (and the open tab, on a page in tabs), and on the right the section being read (the title of the
//                panel under the bar); "sections tabs": the page's tabs too, after the section (Every year);
//      controls  the title, the tabs and the order buttons ([data-mini-controls]) of the page: an order picked in the bar is
//                picked in the page, and the view goes back to the top; and the page of the list ([data-mini-page], My Library).
//    The title goes back to the top.
(function () {
  'use strict';
  var main = document.querySelector('.main');
  var content = document.querySelector('.main > .content');
  if (!main || !content || !('IntersectionObserver' in window)) return;
  var heading = content.querySelector(':scope > .page-heading');
  var entity = heading && heading.querySelector('.entity-header');
  var head = entity ? null : content.querySelector('[data-mini-bar]');
  var watched = entity || head;
  if (!watched) return;
  var opts = entity ? ['entity'] : (head.getAttribute('data-mini-bar') || 'title').split(/\s+/);   // "sections tabs": a mode, and the page's tabs too
  var mode = opts[0], withTabs = opts.indexOf('tabs') > 0;
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; }
  function clean(node, drop) {   // the text of a title without its MusicBrainz icon, rank, badges or page range
    var c = node.cloneNode(true);
    c.querySelectorAll(drop).forEach(function (x) { x.remove(); });
    return c.textContent.replace(/\s+/g, ' ').trim();
  }
  var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function toTop() { window.scrollTo({ top: 0, behavior: still ? 'auto' : 'smooth' }); }
  var wrap = el('div', 'mini-bar-wrap');
  var bar = el('div', 'mini-bar');
  bar.setAttribute('aria-hidden', 'true');
  var inner = el('div', 'mini-inner');
  var who = el('button', 'mini-who'); who.type = 'button'; who.tabIndex = -1;
  var text = el('span', 'mini-text');
  var where = null, whereList = null, wherePage = null;
  function cloneTabs() {   // the page's tabs, small, with their colours; a tab opens its page as usual
    var tabs = content.querySelector('.tabs');
    if (!tabs) return null;
    var t = tabs.cloneNode(true);
    t.className = 'mini-tabs';
    t.removeAttribute('aria-label');
    t.querySelectorAll('a').forEach(function (a) { a.tabIndex = -1; a.className = a.className.replace(/\btab\b/, 'mini-tab'); });
    return t;
  }
  function makeWhere() {
    where = el('button', 'mini-where'); where.type = 'button'; where.tabIndex = -1; where.hidden = true;
    whereList = el('span', 'mini-list'); wherePage = el('span', 'mini-page');
    where.appendChild(whereList); where.appendChild(wherePage);
  }
  if (mode === 'entity') {
    var art = el('span', 'mini-art');
    var cover = entity.querySelector('.entity-cover img');
    if (cover) { var img = el('img'); img.src = cover.currentSrc || cover.src; img.alt = ''; art.appendChild(img); } else art.textContent = '♪';
    if (entity.querySelector('.entity-cover.label-logo-tile')) art.classList.add('is-logo');
    var kind = heading.querySelector('.eyebrow');
    if (kind) text.appendChild(el('span', 'mini-kind', kind.textContent.trim()));
    var title = entity.querySelector('.entity-title');
    text.appendChild(el('span', 'mini-name', title ? clean(title, '.h1-mb, .entity-rank, [class*="badge"]') : document.title));
    var by = entity.querySelector('.entity-by');
    if (by && by.textContent.trim()) text.appendChild(el('span', 'mini-sub', by.textContent.replace(/\s+/g, ' ').trim()));
    who.appendChild(art); who.appendChild(text);
    inner.appendChild(who);
    makeWhere(); inner.appendChild(where);
  } else {
    // The title as the header writes it (a date's long and short forms: the header's CSS picks one by screen width).
    bar.classList.add('is-period', 'is-' + mode);
    var h1 = head.querySelector('h1');
    var name = el('span', 'mini-name mini-date');
    if (h1) name.innerHTML = h1.innerHTML;
    text.appendChild(name);
    var count = head.querySelector('.period-title > .muted');
    if (mode === 'period' && count) text.appendChild(el('span', 'mini-sub', count.textContent.trim()));
    who.appendChild(text);
    inner.appendChild(who);
    if (mode === 'period') {
      var nav = head.querySelector('.period-nav');
      if (nav) {
        var arrows = nav.cloneNode(true);
        arrows.className = 'period-nav mini-nav';
        arrows.querySelectorAll('a, button').forEach(function (a) { a.tabIndex = -1; });
        inner.appendChild(arrows);
      }
    } else if (mode === 'sections') {
      var tabOn = content.querySelector('.tabs .tab.is-active');   // a page in tabs: which one ("At a glance", "Releases")
      if (tabOn && !withTabs) text.appendChild(el('span', 'mini-sub mini-tabname', tabOn.textContent.trim()));
      makeWhere();
      var tabsCopy = withTabs ? cloneTabs() : null;
      if (tabsCopy) {   // the section, then the tabs, on the right
        bar.classList.add('has-tabs');
        var right = el('div', 'mini-tools');
        right.appendChild(where); right.appendChild(tabsCopy);
        inner.appendChild(right);
      } else inner.appendChild(where);
    } else if (mode === 'controls') {
      var tools = el('div', 'mini-tools');
      var t = cloneTabs();
      if (t) tools.appendChild(t);
      var group = content.querySelector('[data-mini-controls]');
      if (group) {
        var originals = Array.prototype.slice.call(group.querySelectorAll('button'));
        var g = el('div', 'button-group mini-controls');
        var copies = originals.map(function (b) {
          var c = el('button', 'button', b.textContent.trim()); c.type = 'button'; c.tabIndex = -1;
          c.addEventListener('click', function () { b.click(); toTop(); });
          g.appendChild(c);
          return c;
        });
        var sync = function () { originals.forEach(function (b, i) { copies[i].setAttribute('aria-pressed', b.getAttribute('aria-pressed') || 'false'); }); };
        sync();
        new MutationObserver(sync).observe(group, { attributes: true, subtree: true, attributeFilter: ['aria-pressed'] });
        tools.appendChild(g);
      }
      var pageInfo = content.querySelector('[data-mini-page]');   // My Library: "Page 3 · 201–300"
      if (pageInfo) tools.appendChild(el('span', 'mini-sub mini-pageinfo', pageInfo.textContent.trim()));
      inner.appendChild(tools);
    }
  }
  bar.appendChild(inner); wrap.appendChild(bar);
  main.insertBefore(wrap, content);
  document.body.classList.add('has-mini-bar');

  // A panel's title for the bar; a count after it (.ey-count: Every year, Weird stats) gets a colon: "Every year: 6 artists".
  function sectionName(h2) {
    var count = h2.querySelector('.ey-count');
    var name = clean(h2, '[data-pg-range], .mb-link, .ey-count');
    return count && count.textContent.trim() ? name + ': ' + count.textContent.trim() : name;
  }
  var current = null;
  function panels() {
    return Array.prototype.filter.call(content.querySelectorAll('.panel'), function (p) {
      return p.offsetParent !== null && !p.closest('dialog') && !p.parentElement.closest('.panel') && p.querySelector('.panel-heading h2');
    });
  }
  function update() {
    if (!where) return;
    // The panel(s) last scrolled into (still under the bar, or just above it while the next one is not there yet): side by side
    // (two columns), both are named, left first.
    var line = bar.offsetHeight + 4, under = [], top = -Infinity;
    panels().forEach(function (p) { var t = p.getBoundingClientRect().top; if (t <= line && t > top) top = t; });
    panels().forEach(function (p) { if (Math.abs(p.getBoundingClientRect().top - top) < 4) under.push(p); });
    under.sort(function (a, b) { return a.getBoundingClientRect().left - b.getBoundingClientRect().left; });
    var found = under[0] || null;
    current = found;
    if (!found) { where.hidden = true; return; }
    whereList.textContent = under.map(function (p) { return sectionName(p.querySelector('.panel-heading h2')); }).join('  ·  ');
    var range = found.querySelector('[data-pg-range]');
    var page = range ? Number(range.getAttribute('data-page') || 1) : 1, pages = range ? Number(range.getAttribute('data-pages') || 1) : 1;
    wherePage.textContent = pages > 1 ? earlogT('page {page} of {pages}', { page: page, pages: pages }) : '';
    wherePage.hidden = pages <= 1;
    where.hidden = false;
  }
  var ticking = false;
  function onScroll() { if (!ticking) { ticking = true; requestAnimationFrame(function () { ticking = false; if (bar.classList.contains('is-shown')) update(); }); } }
  new IntersectionObserver(function (entries) {
    var gone = !entries[0].isIntersecting && entries[0].boundingClientRect.top < 0;
    bar.classList.toggle('is-shown', gone);
    if (gone) update();
  }).observe(watched);
  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('resize', onScroll);
  document.addEventListener('pg:swapped', function () { if (bar.classList.contains('is-shown')) update(); });
  who.addEventListener('click', toTop);
  if (where) where.addEventListener('click', function () {
    if (!current) return;
    window.scrollTo({ top: window.scrollY + current.getBoundingClientRect().top - bar.offsetHeight - 12, behavior: still ? 'auto' : 'smooth' });
  });
})();

// My Library's Period and Sort menus (partials/library-tools.php): each is a GET form whose choices are submit buttons. Delegated,
// so it keeps working when a page of the list is swapped in. "Custom range…" shows the two dates instead of sending the form.
(function () {
  function setOpen(menu, open) {
    menu.classList.toggle('is-open', open);
    var toggle = menu.querySelector('[data-lib-menu-toggle]');
    if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  function closeAll(except) {
    document.querySelectorAll('[data-lib-menu].is-open').forEach(function (m) { if (m !== except) setOpen(m, false); });
  }
  document.addEventListener('click', function (ev) {
    var toggle = ev.target.closest('[data-lib-menu-toggle]');
    if (toggle) {
      var menu = toggle.closest('[data-lib-menu]');
      closeAll(menu);
      setOpen(menu, !menu.classList.contains('is-open'));
      return;
    }
    var custom = ev.target.closest('[data-lib-custom-choice]');
    if (custom) {
      ev.preventDefault();
      var form = custom.closest('form'), fields = form.querySelector('[data-lib-custom]');
      closeAll();
      if (fields) { fields.hidden = false; var from = fields.querySelector('input[name="from"]'); if (from) from.focus(); }
      return;
    }
    if (!ev.target.closest('[data-lib-menu]')) closeAll();
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
      var open = document.querySelector('[data-lib-menu].is-open');
      if (open) { setOpen(open, false); var t = open.querySelector('[data-lib-menu-toggle]'); if (t) t.focus(); }
      return;
    }
    if (ev.key === 'Enter' && ev.target.matches('[data-lib-custom] input')) {
      ev.preventDefault();
      var go = ev.target.closest('[data-lib-custom]').querySelector('[data-lib-custom-go]');
      if (go) go.click();
    }
  });
})();

// "earlog x.y.z is out" (layout.php): opens the release notes window (partials/release-modal.php) instead of the release page.
(function () {
  var link = document.querySelector('[data-release-open]');
  var dialog = document.getElementById('releaseModal');
  if (!link || !dialog || typeof dialog.showModal !== 'function') return;
  link.addEventListener('click', function (event) {
    event.preventDefault();
    dialog.showModal();
    var notes = dialog.querySelector('.release-notes');
    if (notes) notes.scrollTop = 0;
  });
  dialog.querySelector('[data-release-close]').addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });   // a click outside the window closes it
})();

// Visitors (not signed in): the sidebar's theme menu. The choice is kept in a cookie of this browser only, and the page is loaded
// again so the server draws it in that theme (no flash of the old colours). "This profile's theme" removes the cookie.
(function () {
  var select = document.querySelector('[data-visitor-theme]');
  if (!select) return;
  select.addEventListener('change', function () {
    document.cookie = select.value === ''
      ? 'earlog_theme=; path=/; max-age=0; samesite=lax'
      : 'earlog_theme=' + encodeURIComponent(select.value) + '; path=/; max-age=31536000; samesite=lax';
    location.reload();
  });
})();

// Artist, release, track and label pages: "Listening over time" (over-time-chart.php) opens a window and loads its chart and pixel
// grid then (GET /<kind>/<id>/over-time), once. On a phone there is no window: the small chart is all there is, and a tap on a bar
// shows its tooltip (tooltip.js). The pixel grid opens on the week of the item's last listen (data-scroll-to: its column), a few
// weeks from the right edge; on the page of its own too.
(function () {
  function toLastListen(root) {
    root.querySelectorAll('[data-scroll-to]').forEach(function (el) {
      var col = Number(el.getAttribute('data-scroll-to')) || 0;
      el.scrollLeft = Math.max(0, (col + 1) * 16 - el.clientWidth + 48);   // a column is 12 px + a 4 px gap
    });
  }
  toLastListen(document);
  var link = document.querySelector('[data-over-time-open]');
  var dialog = document.getElementById('overTimeModal');
  if (!link || !dialog || typeof dialog.showModal !== 'function') return;
  var phone = window.matchMedia('(max-width: 620px)');
  var body = dialog.querySelector('[data-over-time-body]');
  var loaded = false;
  link.addEventListener('click', function (event) {
    event.preventDefault();
    if (phone.matches) return;
    dialog.showModal();
    if (loaded) return;
    loaded = true;
    fetch(link.href, { credentials: 'same-origin', headers: { 'X-Earlog-Part': '1' } })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) { body.innerHTML = html; toLastListen(body); })
      .catch(function () {
        loaded = false;
        body.innerHTML = '<div class="empty-small"></div>';
        body.firstChild.textContent = earlogT('The chart could not be loaded. Close and try again.');
      });
  });
  dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });   // a click outside the window closes it
})();
