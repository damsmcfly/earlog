<?php
/**
 * "Edit artists" modal of the release page: add, remove or replace the artists this release is credited to in YOUR library.
 * The whole list is saved at once (artist_ids[]). Tracks keep their own artists. Expects $rid, $releaseArtists [[id, name, sub]],
 * $releaseArtistsEdited (a hand-made list exists) and $releaseDefaultArtist (the release's own artist).
 */
?>
<dialog id="releaseArtistsModal" class="merge-modal" data-search-url="/artist-search">
  <form method="post" action="/release/<?= (int)$rid ?>/artists" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <h2 class="merge-title">Edit release artists</h2>
    <p class="muted small-text">Choose who this release is credited to in your library. This never changes the artist of a track: every track keeps its own artist.</p>
    <ul class="ra-list" aria-live="polite">
      <?php foreach ($releaseArtists as $ra): ?>
        <li class="ra-item" data-id="<?= (int)$ra['id'] ?>">
          <input type="hidden" name="artist_ids[]" value="<?= (int)$ra['id'] ?>">
          <div class="ra-text"><strong class="ra-name"><?= e($ra['name']) ?></strong><?php if (!empty($ra['sub'])): ?><span class="ra-sub"><?= e($ra['sub']) ?></span><?php endif; ?></div>
          <button class="button subtle small" type="button" data-ra-remove>Remove</button>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="muted small-text ra-empty" hidden>No artist left: add one, or cancel. For a compilation use &ldquo;Mark as Various Artists&rdquo; instead.</p>
    <input class="merge-search" type="search" placeholder="Add an artist from your library…" autocomplete="off" aria-label="Search artists">
    <ul class="merge-results" aria-live="polite"></ul>
    <p class="muted small-text">A combined credit such as &ldquo;A &amp; B&rdquo; can be added as one artist: the release then also shows on the pages of A and of B. For a compilation of many artists, use &ldquo;Mark as Various Artists&rdquo; rather than listing them.</p>
    <div class="merge-actions">
      <?php if ($releaseArtistsEdited): ?><button class="button subtle" type="submit" name="reset" value="1" formnovalidate>Reset to original<?= $releaseDefaultArtist !== '' ? ' (' . e($releaseDefaultArtist) . ')' : '' ?></button><?php endif; ?>
      <button class="button primary" type="submit" data-ra-save>Save</button>
      <button class="button subtle" type="button" data-ra-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('releaseArtistsModal');
  if (!dlg) return;
  var list = dlg.querySelector('.ra-list');
  var search = dlg.querySelector('.merge-search');
  var results = dlg.querySelector('.merge-results');
  var save = dlg.querySelector('[data-ra-save]');
  var empty = dlg.querySelector('.ra-empty');
  var timer = null, ctrl = null, seq = 0;

  function ids() { return Array.prototype.map.call(list.querySelectorAll('.ra-item'), function (li) { return li.getAttribute('data-id'); }); }
  function refresh() { var n = list.children.length; save.disabled = n === 0; empty.hidden = n !== 0; }

  function addItem(a) {
    if (ids().indexOf(String(a.id)) !== -1) return;
    var li = document.createElement('li');
    li.className = 'ra-item';
    li.setAttribute('data-id', String(a.id));
    var input = document.createElement('input');
    input.type = 'hidden'; input.name = 'artist_ids[]'; input.value = String(a.id);
    var text = document.createElement('div');
    text.className = 'ra-text';
    var name = document.createElement('strong');
    name.className = 'ra-name'; name.textContent = a.name;
    text.appendChild(name);
    if (a.sub) { var sub = document.createElement('span'); sub.className = 'ra-sub'; sub.textContent = a.sub; text.appendChild(sub); }
    var remove = document.createElement('button');
    remove.type = 'button'; remove.className = 'button subtle small'; remove.setAttribute('data-ra-remove', ''); remove.textContent = 'Remove';
    li.appendChild(input); li.appendChild(text); li.appendChild(remove);
    list.appendChild(li);
    refresh();
  }

  list.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-ra-remove]') : null;
    if (!b) return;
    b.closest('.ra-item').remove();
    refresh();
    run();
  });

  function note(text, cls) {
    results.textContent = '';
    var li = document.createElement('li');
    li.className = cls;
    li.textContent = text;
    results.appendChild(li);
  }
  function render(items) {
    var taken = ids();
    items = items.filter(function (a) { return taken.indexOf(String(a.id)) === -1; });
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
      var pick = function () { addItem(a); search.value = ''; run(); };
      li.addEventListener('click', pick);
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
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

  Array.prototype.forEach.call(document.querySelectorAll('[data-ra-open]'), function (b) {
    b.addEventListener('click', function () { search.value = ''; refresh(); dlg.showModal(); run(); search.focus(); });
  });
  dlg.querySelector('[data-ra-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });   // Enter must not save
  refresh();
})();
</script>
