<?php
/**
 * "Move to another artist" modal of the artist page: moves the ticked releases and tracks ([data-move-release] / [data-move-track]
 * checkboxes of the page) to another artist of the library, or to a NEW artist with the same name (its own page and MBID).
 * This is how artists that share a name are separated. Expects $aid and $originalName.
 */
?>
<dialog id="moveModal" class="merge-modal" data-search-url="/artist-search" data-artist="<?= (int)$aid ?>">
  <form method="post" action="/artist/<?= (int)$aid ?>/move" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div data-move-injected hidden></div>
    <h2 class="merge-title">Move to another artist</h2>
    <p class="muted small-text" data-move-count></p>
    <p class="muted small-text">Use this to separate artists that share the name &ldquo;<?= e($originalName) ?>&rdquo;, or to correct a wrong artist. Your listening history follows the items, and later scrobbles of them go to the other artist too. Other accounts are not affected.</p>
    <div class="am-modes">
      <label><input type="radio" name="dest" value="existing" checked> <span>An artist of my library</span></label>
      <label><input type="radio" name="dest" value="new"> <span>A new artist with its own page (same name, or another)</span></label>
    </div>
    <div data-move-existing>
      <input class="merge-search" type="search" placeholder="Search your artists…" autocomplete="off" aria-label="Search artists">
      <ul class="merge-results" aria-live="polite"></ul>
      <input type="hidden" name="dest_artist_id" value="">
    </div>
    <div data-move-new hidden class="move-new">
      <label class="muted small-text" for="moveNewName">Name</label>
      <input id="moveNewName" name="new_name" class="mbid-input" value="<?= e($originalName) ?>" maxlength="255">
      <label class="muted small-text" for="moveNewMbid">MusicBrainz artist MBID or link (optional)</label>
      <input id="moveNewMbid" name="new_mbid" class="mbid-input" placeholder="https://musicbrainz.org/artist/…" autocomplete="off">
      <p class="muted small-text">Without an MBID the two artists are told apart by their pages; add the MBID later with Edit MBID. An MBID that already belongs to an artist moves the items to that artist.</p>
    </div>
    <div class="merge-summary" aria-live="polite"></div>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled>Move</button>
      <button class="button subtle" type="button" data-move-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  // This script is included above the Releases / Tracks panels, so it must not look for their buttons and checkboxes
  // when it runs: it listens on the document instead.
  var dlg = document.getElementById('moveModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var injected = dlg.querySelector('[data-move-injected]');
  var existingBox = dlg.querySelector('[data-move-existing]');
  var newBox = dlg.querySelector('[data-move-new]');
  var search = dlg.querySelector('.merge-search');
  var results = dlg.querySelector('.merge-results');
  var destId = dlg.querySelector('input[name=dest_artist_id]');
  var newName = dlg.querySelector('input[name=new_name]');
  var newMbid = dlg.querySelector('input[name=new_mbid]');
  var submit = dlg.querySelector('button[type=submit]');
  var summary = dlg.querySelector('.merge-summary');
  var countBox = dlg.querySelector('[data-move-count]');
  var current = Number(dlg.getAttribute('data-artist'));
  var defaultName = newName.value;
  var chosen = null, timer = null, ctrl = null, seq = 0;

  function all(sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); }
  function ticked() { return all('[data-move-release]:checked').concat(all('[data-move-track]:checked')); }
  function plural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }

  function refreshOpeners() {
    var r = all('[data-move-release]:checked').length, t = all('[data-move-track]:checked').length;
    var label = r + t === 0 ? '' : (r && t ? plural(r, 'release') + ' + ' + plural(t, 'track') : r ? plural(r, 'release') : plural(t, 'track'));
    all('[data-move-open]').forEach(function (b) {
      b.disabled = r + t === 0;
      if (b.hasAttribute('data-move-mbid')) b.textContent = r + t === 0 ? 'Move selected to this one' : 'Move ' + label + ' to this one';
      else b.textContent = r + t === 0 ? 'Move selected\u2026' : 'Move ' + label + '\u2026';
    });
    ['release', 'track'].forEach(function (kind) {
      var items = all('[data-move-' + kind + ']');
      var n = items.filter(function (b) { return b.checked; }).length;
      all('[data-move-all="' + kind + '"]').forEach(function (master) {   // the list header's, and the one above the covers grid
        master.checked = items.length > 0 && n === items.length;
        master.indeterminate = n > 0 && n < items.length;
      });
    });
  }

  function mode() { return dlg.querySelector('input[name=dest]:checked').value; }
  function update() {
    var isNew = mode() === 'new';
    existingBox.hidden = isNew;
    newBox.hidden = !isNew;
    submit.disabled = isNew ? false : !chosen;
    summary.textContent = isNew
      ? (newMbid.value.trim() ? 'The selection moves to the artist with this MBID (created if it is not in your library yet).' : 'A new artist is created for the selection (no MBID yet).')
      : (chosen ? 'Move to \u201C' + chosen.name + '\u201D' + (chosen.sub ? ' (' + chosen.sub + ')' : '') + '.' : 'Pick the artist to move the selection to.');
  }

  function note(text, cls) {
    results.textContent = '';
    var li = document.createElement('li');
    li.className = cls;
    li.textContent = text;
    results.appendChild(li);
  }
  function pick(a, li) {
    chosen = a;
    destId.value = String(a.id);
    Array.prototype.forEach.call(results.children, function (n) { n.classList.remove('selected'); });
    li.classList.add('selected');
    update();
  }
  function render(items) {
    items = items.filter(function (a) { return a.id !== current; });
    results.textContent = '';
    if (!items.length) { note('No other matching artist in your library.', 'merge-empty'); return; }
    items.forEach(function (a) {
      var li = document.createElement('li');
      li.className = 'merge-result';
      li.setAttribute('role', 'option');
      li.tabIndex = 0;
      var text = document.createElement('div');
      text.className = 'merge-result-text';
      var name = document.createElement('strong');
      name.textContent = a.name;
      var meta = document.createElement('span');
      meta.textContent = (a.sub ? a.sub + ' \u00B7 ' : '') + Number(a.plays).toLocaleString() + (Number(a.plays) === 1 ? ' play' : ' plays');
      text.appendChild(name); text.appendChild(meta);
      li.appendChild(text);
      li.addEventListener('click', function () { pick(a, li); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(a, li); } });
      if (chosen && chosen.id === a.id) li.classList.add('selected');
      results.appendChild(li);
    });
  }
  async function run() {
    var mine = ++seq;
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    note('Searching\u2026', 'merge-empty');
    try {
      var res = await fetch(dlg.getAttribute('data-search-url') + '?q=' + encodeURIComponent(search.value.trim()), { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
      var data = null;
      try { data = JSON.parse(await res.text()); } catch (e) { data = null; }
      if (mine !== seq) return;
      if (!res.ok || !data || data.ok !== true) { note('Search failed: HTTP ' + res.status, 'merge-error'); return; }
      render(data.results || []);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (mine === seq) note('Search failed: ' + (err && err.message ? err.message : err), 'merge-error');
    }
  }

  function openFrom(button) {
    injected.textContent = '';
    var r = 0, t = 0;
    ticked().forEach(function (box) {
      var i = document.createElement('input');
      var isRelease = box.hasAttribute('data-move-release');
      i.type = 'hidden';
      i.name = isRelease ? 'release_ids[]' : 'track_ids[]';
      i.value = box.value;
      injected.appendChild(i);
      if (isRelease) r++; else t++;
    });
    countBox.textContent = (r ? plural(r, 'release') : '') + (r && t ? ' and ' : '') + (t ? plural(t, 'track') : '') + ' selected.';
    chosen = null; destId.value = ''; search.value = '';
    var preset = button.getAttribute('data-move-mbid');   // "Move selected to this one" on a MusicBrainz match
    if (preset) {
      dlg.querySelector('input[name=dest][value=new]').checked = true;
      newMbid.value = preset;
      newName.value = button.getAttribute('data-move-name') || defaultName;
    } else {
      dlg.querySelector('input[name=dest][value=existing]').checked = true;
      newMbid.value = '';
      newName.value = defaultName;
    }
    update();
    dlg.showModal();
    if (!preset) { run(); search.focus(); }
  }

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || !t.matches) return;
    if (t.matches('[data-move-release], [data-move-track]')) {
      refreshOpeners();
    } else if (t.matches('[data-move-all]')) {
      all('[data-move-' + t.getAttribute('data-move-all') + ']').forEach(function (b) { b.checked = t.checked; });
      refreshOpeners();
    }
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-move-open]') : null;
    if (b && !b.disabled) openFrom(b);
  });
  Array.prototype.forEach.call(dlg.querySelectorAll('input[name=dest]'), function (r) { r.addEventListener('change', update); });
  newMbid.addEventListener('input', update);
  dlg.querySelector('[data-move-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  form.addEventListener('submit', function (e) { if (mode() === 'existing' && !chosen) e.preventDefault(); });
  document.addEventListener('pg:swapped', refreshOpeners);   // another page of a list replaced the rows (pager.js)
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refreshOpeners); else refreshOpeners();
})();
</script>
