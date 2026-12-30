<?php
/**
 * "Move tracks to another release" modal of the release page: moves the ticked tracks ([data-track-select] checkboxes) to another
 * release of the library, or to a NEW release with the same title (its own page and MBID). This is how releases that share a title are
 * separated. Included after the tracks panel; it listens on the document anyway. Expects $rid and $originalName (the title).
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
?>
<dialog id="moveTracksModal" class="merge-modal" data-search-url="/release-search" data-release="<?= (int)$rid ?>">
  <form method="post" action="/release/<?= (int)$rid ?>/move-tracks" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div data-mt-injected hidden></div>
    <h2 class="merge-title"><?= e(t('Move tracks to another release')) ?></h2>
    <p class="muted small-text" data-mt-count></p>
    <p class="muted small-text"><?= e(t('Use this to separate releases that share the title “{title}”, or to put a track on the right release. Each track keeps its own artist. Your listening history follows the tracks, and later scrobbles of them go to the other release too. Other accounts are not affected.', ['title' => $originalName])) ?></p>
    <div class="am-modes">
      <label><input type="radio" name="dest" value="existing" checked> <span><?= e(t('A release of my library')) ?></span></label>
      <label><input type="radio" name="dest" value="new"> <span><?= e(t('A new release with its own page (same title, or another)')) ?></span></label>
    </div>
    <div data-mt-existing>
      <input class="merge-search" type="search" placeholder="<?= e(t('Search your releases…')) ?>" autocomplete="off" aria-label="<?= e(t('Search releases')) ?>">
      <ul class="merge-results" aria-live="polite"></ul>
      <input type="hidden" name="dest_release_id" value="">
    </div>
    <div data-mt-new hidden class="move-new">
      <label class="muted small-text" for="moveNewTitle"><?= e(t('Title')) ?></label>
      <input id="moveNewTitle" name="new_title" class="mbid-input" value="<?= e($originalName) ?>" maxlength="255">
      <label class="muted small-text" for="moveNewReleaseMbid"><?= e(t('MusicBrainz release MBID or link (optional)')) ?></label>
      <input id="moveNewReleaseMbid" name="new_mbid" class="mbid-input" placeholder="https://musicbrainz.org/release/…" autocomplete="off">
      <p class="muted small-text"><?= e(t('Without an MBID the releases are told apart by their pages; add the MBID later with Edit MBID. A release MBID that already exists here moves the tracks to that release.')) ?></p>
    </div>
    <div class="merge-summary" aria-live="polite"></div>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled><?= e(t('Move')) ?></button>
      <button class="button subtle" type="button" data-mt-cancel><?= e(t('Cancel')) ?></button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('moveTracksModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var injected = dlg.querySelector('[data-mt-injected]');
  var existingBox = dlg.querySelector('[data-mt-existing]');
  var newBox = dlg.querySelector('[data-mt-new]');
  var search = dlg.querySelector('.merge-search');
  var results = dlg.querySelector('.merge-results');
  var destId = dlg.querySelector('input[name=dest_release_id]');
  var newTitle = dlg.querySelector('input[name=new_title]');
  var newMbid = dlg.querySelector('input[name=new_mbid]');
  var submit = dlg.querySelector('button[type=submit]');
  var summary = dlg.querySelector('.merge-summary');
  var countBox = dlg.querySelector('[data-mt-count]');
  var current = Number(dlg.getAttribute('data-release'));
  var defaultTitle = newTitle.value;
  var chosen = null, timer = null, ctrl = null, seq = 0;

  function all(sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); }
  function ticked() { return all('[data-track-select]:checked'); }
  function plural(n) { return earlogTn(n, '{n} track', '{n} tracks'); }
  function refreshOpeners() {
    var n = ticked().length;
    all('[data-move-tracks-open]').forEach(function (b) {
      b.disabled = n === 0;
      b.textContent = n === 0 ? earlogT('Move selected tracks to another release\u2026') : earlogT('Move {items} to another release\u2026', { items: earlogTn(n, '{n} track', '{n} tracks') });
    });
  }
  function mode() { return dlg.querySelector('input[name=dest]:checked').value; }
  function update() {
    var isNew = mode() === 'new';
    existingBox.hidden = isNew;
    newBox.hidden = !isNew;
    submit.disabled = isNew ? false : !chosen;
    summary.textContent = isNew
      ? (newMbid.value.trim() ? earlogT('The tracks move to the release with this MBID (created if it does not exist yet).') : earlogT('A new release is created for the tracks (no MBID yet).'))
      : (chosen ? (chosen.sub ? earlogT('Move to \u201C{title}\u201D ({sub}).', { title: chosen.label, sub: chosen.sub }) : earlogT('Move to \u201C{title}\u201D.', { title: chosen.label })) : earlogT('Pick the release to move the tracks to.'));
  }
  function note(text, cls) {
    results.textContent = '';
    var li = document.createElement('li');
    li.className = cls;
    li.textContent = text;
    results.appendChild(li);
  }
  function pick(item, li) {
    chosen = item;
    destId.value = String(item.id);
    Array.prototype.forEach.call(results.children, function (n) { n.classList.remove('selected'); });
    li.classList.add('selected');
    update();
  }
  function render(found) {
    found = found.filter(function (it) { return it.id !== current; });
    results.textContent = '';
    if (!found.length) { note(earlogT('No other matching release in your library.'), 'merge-empty'); return; }
    found.forEach(function (item) {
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
      li.addEventListener('click', function () { pick(item, li); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(item, li); } });
      if (chosen && chosen.id === item.id) li.classList.add('selected');
      results.appendChild(li);
    });
  }
  async function run() {
    var mine = ++seq;
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    note(earlogT('Searching\u2026'), 'merge-empty');
    try {
      var q = search.value.trim() || defaultTitle;   // start with the releases that carry the same title
      var res = await fetch(dlg.getAttribute('data-search-url') + '?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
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

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t && t.matches && t.matches('[data-track-select], [data-track-all]')) refreshOpeners();
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-move-tracks-open]') : null;
    if (!b || b.disabled) return;
    injected.textContent = '';
    ticked().forEach(function (box) {
      var i = document.createElement('input');
      i.type = 'hidden'; i.name = 'track_ids[]'; i.value = box.value;
      injected.appendChild(i);
    });
    countBox.textContent = earlogTn(ticked().length, '{n} track selected.', '{n} tracks selected.');
    chosen = null; destId.value = ''; search.value = ''; newMbid.value = ''; newTitle.value = defaultTitle;
    dlg.querySelector('input[name=dest][value=existing]').checked = true;
    update();
    dlg.showModal();
    run();
    search.focus();
  });
  Array.prototype.forEach.call(dlg.querySelectorAll('input[name=dest]'), function (r) { r.addEventListener('change', update); });
  newMbid.addEventListener('input', update);
  dlg.querySelector('[data-mt-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  form.addEventListener('submit', function (e) { if (mode() === 'existing' && !chosen) e.preventDefault(); });
  document.addEventListener('pg:swapped', refreshOpeners);   // another page of a list replaced the rows (pager.js)
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refreshOpeners); else refreshOpeners();
})();
</script>
