<?php
/**
 * "Move listens to another release" window of day pages and listen searches: moves the ticked listens (listen_ids[] of the
 * [data-delete-form] around them) to a release of the library or to a new one (App\Services\ListenMoves). Past listens only: later
 * scrobbles go where they always went. Opened by [data-move-listens-open]; the form's q, page and back fields are copied, so the
 * page comes back after the move. Included after that form.
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
?>
<dialog id="moveListensModal" class="merge-modal" data-search-url="/release-search">
  <form method="post" action="/history/move-listens" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div data-ml-injected hidden></div>
    <h2 class="merge-title"><?= e(t('Move listens to another release')) ?></h2>
    <p class="muted small-text" data-ml-count></p>
    <p class="muted small-text"><?= e(t('For listens filed under the wrong release: a song heard from a compilation, a single or another edition. Each listen keeps its artist and joins the track of the same name on the release you pick. Only these listens move: later scrobbles go where they always went. You can undo the move in Settings › Merges.')) ?></p>
    <div class="am-modes">
      <label><input type="radio" name="dest" value="existing" checked> <span><?= e(t('A release of my library')) ?></span></label>
      <label><input type="radio" name="dest" value="new"> <span><?= e(t('A new release with its own page')) ?></span></label>
    </div>
    <div data-ml-existing>
      <input class="merge-search" type="search" placeholder="<?= e(t('Search your releases…')) ?>" autocomplete="off" aria-label="<?= e(t('Search releases')) ?>">
      <ul class="merge-results" aria-live="polite"></ul>
      <input type="hidden" name="dest_release_id" value="">
    </div>
    <div data-ml-new hidden class="move-new">
      <label class="muted small-text" for="moveListensTitle"><?= e(t('Title')) ?></label>
      <input id="moveListensTitle" name="new_title" class="mbid-input" value="" maxlength="255">
      <label class="muted small-text" for="moveListensMbid"><?= e(t('MusicBrainz release MBID or link (optional)')) ?></label>
      <input id="moveListensMbid" name="new_mbid" class="mbid-input" placeholder="https://musicbrainz.org/release/…" autocomplete="off">
      <p class="muted small-text"><?= e(t('The new release belongs to the artist of the listens. A release MBID that already exists here with that title moves the listens to that release.')) ?></p>
    </div>
    <div class="merge-summary" aria-live="polite"></div>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled><?= e(t('Move')) ?></button>
      <button class="button subtle" type="button" data-ml-cancel><?= e(t('Cancel')) ?></button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('moveListensModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var injected = dlg.querySelector('[data-ml-injected]');
  var existingBox = dlg.querySelector('[data-ml-existing]');
  var newBox = dlg.querySelector('[data-ml-new]');
  var search = dlg.querySelector('.merge-search');
  var results = dlg.querySelector('.merge-results');
  var destId = dlg.querySelector('input[name=dest_release_id]');
  var newTitle = dlg.querySelector('input[name=new_title]');
  var newMbid = dlg.querySelector('input[name=new_mbid]');
  var submit = dlg.querySelector('button[type=submit]');
  var summary = dlg.querySelector('.merge-summary');
  var countBox = dlg.querySelector('[data-ml-count]');
  var chosen = null, timer = null, ctrl = null, seq = 0, artistId = 0;

  function mode() { return dlg.querySelector('input[name=dest]:checked').value; }
  function update() {
    var isNew = mode() === 'new';
    existingBox.hidden = isNew;
    newBox.hidden = !isNew;
    submit.disabled = isNew ? newTitle.value.trim() === '' : !chosen;
    summary.textContent = isNew
      ? earlogT(newTitle.value.trim() === '' ? 'Enter a title for the new release.' : (newMbid.value.trim() ? 'The listens move to the release with this MBID (created if it does not exist yet).' : 'A new release is created for the listens (no MBID yet).'))
      : (chosen ? earlogT(chosen.sub ? 'Move to \u201C{title}\u201D ({sub}).' : 'Move to \u201C{title}\u201D.', { title: chosen.label, sub: chosen.sub }) : earlogT('Pick the release to move the listens to.'));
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
    results.textContent = '';
    if (!found.length) { note(earlogT('No matching release in your library.'), 'merge-empty'); return; }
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
      // The releases of the listens' artist come first, so an empty search already shows them.
      var url = dlg.getAttribute('data-search-url') + '?q=' + encodeURIComponent(search.value.trim()) + (artistId > 0 ? '&artist_id=' + artistId : '');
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

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-move-listens-open]') : null;
    if (!b || b.hidden) return;
    var source = b.closest('form');
    var boxes = Array.prototype.slice.call(source.querySelectorAll('input[name="listen_ids[]"]:checked'));
    if (!boxes.length) return;
    injected.textContent = '';
    boxes.forEach(function (box) {
      var i = document.createElement('input');
      i.type = 'hidden'; i.name = 'listen_ids[]'; i.value = box.value;
      injected.appendChild(i);
    });
    ['q', 'page', 'back'].forEach(function (n) {   // where to come back to
      var f = source.querySelector('input[type=hidden][name="' + n + '"]');
      if (!f) return;
      var i = document.createElement('input');
      i.type = 'hidden'; i.name = n; i.value = f.value;
      injected.appendChild(i);
    });
    artistId = Number(boxes[0].getAttribute('data-artist-id')) || 0;
    countBox.textContent = earlogTn(boxes.length, '{n} listen selected.', '{n} listens selected.');
    chosen = null; destId.value = ''; search.value = ''; newMbid.value = ''; newTitle.value = '';
    dlg.querySelector('input[name=dest][value=existing]').checked = true;
    update();
    dlg.showModal();
    run();
    search.focus();
  });
  Array.prototype.forEach.call(dlg.querySelectorAll('input[name=dest]'), function (r) { r.addEventListener('change', update); });
  newMbid.addEventListener('input', update);
  newTitle.addEventListener('input', update);
  dlg.querySelector('[data-ml-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  form.addEventListener('submit', function (e) {
    if (mode() === 'existing' ? !chosen : newTitle.value.trim() === '') { e.preventDefault(); return; }
    submit.disabled = true;
  });
})();
</script>
