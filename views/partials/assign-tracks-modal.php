<?php
/**
 * "Assign to a release" modal of the artist page. Included INSIDE form#assignForm, after the track checkboxes, so the Assign
 * button submits the selected tracks (track_ids[]) with the chosen release_id to /tracks/assign, or with release_mbid: a
 * MusicBrainz release link, for a release not in the library yet (read from MusicBrainz and added). Expects $aid (artist id,
 * used to list that artist's releases first).
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
?>
<dialog id="assignModal" class="merge-modal" data-search-url="/release-search" data-artist="<?= (int)$aid ?>">
  <div class="merge-form">
    <input type="hidden" name="release_id" value="">
    <h2 class="merge-title"><?= e(t('Assign to a release')) ?></h2>
    <p class="muted small-text" data-assign-count></p>
    <input class="merge-search" type="search" placeholder="<?= e(t('Search your releases…')) ?>" autocomplete="off" aria-label="<?= e(t('Search releases')) ?>">
    <ul class="merge-results" aria-live="polite"></ul>
    <label class="field-label" for="assignMbid"><?= e(t('Not in your library? A MusicBrainz release link or MBID')) ?></label>
    <input class="merge-search" id="assignMbid" name="release_mbid" type="text" placeholder="https://musicbrainz.org/release/…" autocomplete="off" spellcheck="false" data-assign-mbid>
    <div class="merge-summary" aria-live="polite"></div>
    <p class="muted small-text"><?= e(t('Each track keeps its own artist and the release\'s artists are not changed. Later scrobbles of the same tracks go to this release too. Other accounts are not affected.')) ?></p>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled><?= e(t('Assign')) ?></button>
      <button class="button subtle" type="button" data-assign-cancel><?= e(t('Cancel')) ?></button>
    </div>
  </div>
</dialog>
<script>
(function () {
  'use strict';
  var form = document.getElementById('assignForm');
  var dlg = document.getElementById('assignModal');
  if (!form || !dlg) return;
  var openBtn = document.querySelector('[data-assign-open]');
  // Read live: another page of the list replaces the rows (pager.js, then a "pg:swapped" event).
  function boxes() { return Array.prototype.slice.call(form.querySelectorAll('input[name="track_ids[]"]')); }
  var search = dlg.querySelector('.merge-search');
  var list = dlg.querySelector('.merge-results');
  var summary = dlg.querySelector('.merge-summary');
  var count = dlg.querySelector('[data-assign-count]');
  var release = dlg.querySelector('input[name=release_id]');
  var submit = dlg.querySelector('button[type=submit]');
  var mbidInput = dlg.querySelector('[data-assign-mbid]');
  var MBID = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i;
  var timer = null, ctrl = null, seq = 0;

  function selected() { return boxes().filter(function (b) { return b.checked; }).length; }
  function plural(n) { return earlogTn(n, '{n} track', '{n} tracks'); }
  function refresh() {
    var n = selected();
    openBtn.disabled = n === 0;
    openBtn.textContent = n === 0 ? earlogT('Assign to a release\u2026') : earlogT('Assign {items} to a release\u2026', { items: plural(n) });
    var all = form.querySelector('[data-select-all]'), total = boxes().length;
    if (all) { all.checked = n > 0 && n === total; all.indeterminate = n > 0 && n < total; }
  }
  form.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;
    if (t.matches('[data-select-all]')) boxes().forEach(function (b) { b.checked = t.checked; });
    if (t.matches('[data-select-all], input[name="track_ids[]"]')) refresh();
  });
  document.addEventListener('pg:swapped', refresh);
  refresh();

  function note(text, cls) {
    list.textContent = '';
    var li = document.createElement('li');
    li.className = cls;
    li.textContent = text;
    list.appendChild(li);
  }
  function choose(item, li) {
    mbidInput.value = '';
    release.value = String(item.id);
    submit.disabled = false;
    Array.prototype.forEach.call(list.children, function (n) { n.classList.remove('selected'); n.removeAttribute('aria-selected'); });
    li.classList.add('selected');
    li.setAttribute('aria-selected', 'true');
    summary.textContent = item.sub ? earlogT('Assign {items} to \u201C{title}\u201D ({sub}).', { items: plural(selected()), title: item.label, sub: item.sub }) : earlogT('Assign {items} to \u201C{title}\u201D.', { items: plural(selected()), title: item.label });
  }
  function render(items) {
    list.textContent = '';
    if (!items.length) { note(earlogT('No matching release in your library.'), 'merge-empty'); return; }
    items.forEach(function (item) {
      var li = document.createElement('li');
      li.className = 'merge-result';
      li.setAttribute('role', 'option');
      li.tabIndex = 0;
      var art;
      if (item.art && /^\/artwork\//.test(item.art)) {
        art = document.createElement('img');
        art.className = 'merge-result-art';
        art.src = item.art; art.alt = ''; art.width = 44; art.height = 44; art.loading = 'lazy';
      } else {
        art = document.createElement('span');
        art.className = 'merge-result-art-fallback';
        art.textContent = '\u266A';
      }
      var text = document.createElement('div');
      text.className = 'merge-result-text';
      var name = document.createElement('strong');
      name.textContent = item.label;
      var meta = document.createElement('span');
      meta.textContent = (item.sub ? item.sub + ' \u00B7 ' : '') + earlogTn(Number(item.plays), '{n} play', '{n} plays');
      text.appendChild(name); text.appendChild(meta);
      li.appendChild(art); li.appendChild(text);
      li.addEventListener('click', function () { choose(item, li); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(item, li); } });
      if (release.value && Number(release.value) === item.id) { li.classList.add('selected'); li.setAttribute('aria-selected', 'true'); }
      list.appendChild(li);
    });
  }
  async function run() {
    var mine = ++seq;
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    note(earlogT('Searching\u2026'), 'merge-empty');
    var url = dlg.getAttribute('data-search-url') + '?q=' + encodeURIComponent(search.value.trim()) + '&artist_id=' + encodeURIComponent(dlg.getAttribute('data-artist'));
    try {
      var res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
      var data = null;
      try { data = JSON.parse(await res.text()); } catch (e) { data = null; }
      if (mine !== seq) return;
      if (!res.ok || !data || data.ok !== true) { note(earlogT('Search failed: {error}', { error: 'HTTP ' + res.status }), 'merge-error'); return; }
      render(data.results || []);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (mine === seq) note(earlogT('Search failed: {error}', { error: err && err.message ? err.message : err }), 'merge-error');
    }
  }

  // A MusicBrainz link instead of a release of the library: it replaces the pick, and the server reads the release.
  mbidInput.addEventListener('input', function () {
    var m = mbidInput.value.match(MBID);
    if (mbidInput.value.trim() !== '') {
      release.value = '';
      Array.prototype.forEach.call(list.children, function (n) { n.classList.remove('selected'); n.removeAttribute('aria-selected'); });
    }
    submit.disabled = !m;
    summary.textContent = m ? earlogT('Assign {items} to the MusicBrainz release {mbid}. It is added to your library with its title, and its cover is fetched.', { items: plural(selected()), mbid: m[0].toLowerCase() })
      : (mbidInput.value.trim() !== '' ? earlogT('That does not contain a MusicBrainz release MBID.') : earlogT('Pick the release the selected tracks belong to.'));
  });

  openBtn.addEventListener('click', function () {
    release.value = ''; submit.disabled = true; search.value = ''; mbidInput.value = '';
    summary.textContent = earlogT('Pick the release the selected tracks belong to.');
    count.textContent = earlogTn(selected(), '{n} track selected.', '{n} tracks selected.');
    dlg.showModal();
    run();
    search.focus();
  });
  dlg.querySelector('[data-assign-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });   // Enter must not submit the form
})();
</script>
