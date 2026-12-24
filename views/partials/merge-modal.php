<?php
/**
 * Merge modal shared by the artist, release, track and label pages (views/partials/merge-modal.php).
 * Expects, set by the including view:
 *   $mergeKind   'artist' | 'release' | 'track' | 'label'
 *   $mergePath   POST target, e.g. '/artist/12/merge'
 *   $mergeId     id of the item shown on this page
 *   $mergeLabel  display name of this item (artist name, release title, track name)
 *   $mergeVarious optional, releases only: whether the "Various Artists" box starts ticked (the release is one already)
 *   $mergeSub    optional second line (artist of a release, artist · release of a track)
 * Releases can be ticked several at a time (other_ids[]) and are merged into this one in a single all-or-nothing operation;
 * artists, tracks and labels are merged one at a time (other_id).
 */
$mergeChildren = ['artist' => 'releases, tracks and listens', 'release' => 'tracks and listens', 'track' => 'listens', 'label' => 'releases'][$mergeKind];
$mergeNoun = ['artist' => 'artist', 'release' => 'release', 'track' => 'track', 'label' => 'label'][$mergeKind];
$mergeMulti = $mergeKind === 'release';
?>
<dialog id="mergeModal" class="merge-modal" data-search-url="/merge/search" data-kind="<?= e($mergeKind) ?>" data-id="<?= (int)$mergeId ?>" data-label="<?= e($mergeLabel) ?>" data-sub="<?= e($mergeSub ?? '') ?>" data-multi="<?= $mergeMulti ? '1' : '0' ?>">
  <form method="post" action="<?= e($mergePath) ?>" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div data-merge-ids hidden></div>
    <h2 class="merge-title">Merge <?= e($mergeNoun) ?></h2>
    <p class="muted small-text"><?= $mergeMulti ? 'Tick the releases to merge into this one. Close matches are listed first; search to find others.' : 'Search for the ' . e($mergeNoun) . ' to merge with this one. Close matches are listed first.' ?></p>
    <input class="merge-search" type="search" placeholder="Search <?= e($mergeNoun) ?>s…" autocomplete="off" aria-label="Search <?= e($mergeNoun) ?>s">
    <?php if ($mergeMulti): ?>
    <div class="merge-bulk"><label><input type="checkbox" data-merge-all> <span>Select all shown</span></label><span class="muted small-text" data-merge-count>0 selected</span></div>
    <?php endif; ?>
    <ul class="merge-results" aria-live="polite"></ul>
    <label class="merge-reverse"><input type="checkbox" name="reverse" value="1"> <span>Reverse merge order</span></label>
    <?php if ($mergeKind === 'release'): ?>
    <label class="merge-reverse"><input type="checkbox" name="various" value="1"<?= !empty($mergeVarious) ? ' checked' : '' ?>> <span>Mark the kept release as Various Artists</span></label>
    <p class="muted small-text">For a compilation: its tracks keep their own artists, and the release is listed as &ldquo;Various Artists&rdquo; instead of under a single artist. Later scrobbles of the same compilation (same release MBID, or an artist's first track with the same title) join it automatically.</p>
    <?php endif; ?>
    <div class="merge-summary" aria-live="polite"></div>
    <?php if ($mergeKind === 'label'): ?>
    <p class="muted small-text merge-warning">In your library, the releases of the merged label are listed under the kept label, and the merged label no longer appears. Releases that come in later with the merged label go to the kept one too. MusicBrainz data and other accounts are not affected. You can undo it later in Settings › Merges.</p>
    <?php else: ?>
    <p class="muted small-text merge-warning">In your library, the merged <?= e($mergeNoun) ?>'s <?= e($mergeChildren) ?> are moved to the kept <?= e($mergeNoun) ?>, and the merged <?= e($mergeNoun) ?> no longer appears. Future scrobbles of it go to the kept <?= e($mergeNoun) ?> automatically. Other accounts are not affected. You can undo it later in Settings › Merges.<?= $mergeMulti ? ' Several releases are merged all at once: if one of them cannot be merged, none is.' : '' ?></p>
    <?php endif; ?>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled>Merge</button>
      <button class="button subtle" type="button" data-merge-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('mergeModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var search = dlg.querySelector('.merge-search');
  var list = dlg.querySelector('.merge-results');
  var summary = dlg.querySelector('.merge-summary');
  var reverse = dlg.querySelector('input[name=reverse]');
  var various = dlg.querySelector('input[name=various]');   // only on release pages
  var idsBox = dlg.querySelector('[data-merge-ids]');
  var selAll = dlg.querySelector('[data-merge-all]');
  var counter = dlg.querySelector('[data-merge-count]');
  var submit = dlg.querySelector('button[type=submit]');
  var noun = dlg.getAttribute('data-kind');
  var multi = dlg.getAttribute('data-multi') === '1';
  var current = { label: dlg.getAttribute('data-label'), sub: dlg.getAttribute('data-sub') };
  var selected = [];   // the chosen items, in the order they were chosen (at most one unless several can be ticked)
  var shown = [];      // the items of the last search
  var timer = null, ctrl = null, seq = 0;

  function full(item) { return item.sub ? item.label + ' \u2014 ' + item.sub : item.label; }
  function isSelected(id) { return selected.some(function (s) { return s.id === id; }); }

  function renderSummary() {
    summary.textContent = '';
    if (!selected.length) {
      summary.textContent = 'Pick the ' + noun + (multi ? 's' : '') + ' to merge with, from the list above.';
      return;
    }
    var rows;
    if (selected.length === 1) {
      var rev = reverse && reverse.checked;
      rows = [['Kept (primary): ', full(rev ? selected[0] : current)], [noun === 'label' ? 'Merged into it: ' : 'Merged into it and deleted: ', full(rev ? current : selected[0])]];
    } else {
      var names = selected.map(full);
      rows = [['Kept (primary): ', full(current)],
              ['Merged into it and deleted (' + selected.length + '): ', names.slice(0, 8).join(', ') + (names.length > 8 ? ' and ' + (names.length - 8) + ' more' : '')]];
    }
    rows.forEach(function (pair) {
      var p = document.createElement('p');
      var b = document.createElement('strong');
      b.textContent = pair[1];
      p.appendChild(document.createTextNode(pair[0]));
      p.appendChild(b);
      summary.appendChild(p);
    });
    if (various && various.checked) {
      var v = document.createElement('p');
      v.textContent = 'The kept release is marked as Various Artists; its tracks keep their own artists.';
      summary.appendChild(v);
    }
  }

  // Everything that depends on the selection: hidden fields, button, counter, ticks, summary.
  function sync() {
    idsBox.textContent = '';
    selected.forEach(function (it) {
      var i = document.createElement('input');
      i.type = 'hidden';
      i.name = multi ? 'other_ids[]' : 'other_id';
      i.value = String(it.id);
      idsBox.appendChild(i);
    });
    submit.disabled = selected.length === 0;
    submit.textContent = selected.length > 1 ? 'Merge ' + selected.length + ' ' + noun + 's' : 'Merge';
    if (counter) counter.textContent = selected.length + ' selected';
    if (reverse) {
      reverse.disabled = selected.length > 1;   // with several, the page you are on is always the one kept
      if (selected.length > 1) reverse.checked = false;
    }
    if (selAll) {
      var n = shown.filter(function (it) { return isSelected(it.id); }).length;
      selAll.checked = shown.length > 0 && n === shown.length;
      selAll.indeterminate = n > 0 && n < shown.length;
    }
    Array.prototype.forEach.call(list.children, function (li) {
      var on = isSelected(Number(li.getAttribute('data-id')));
      li.classList.toggle('selected', on);
      if (on) li.setAttribute('aria-selected', 'true'); else li.removeAttribute('aria-selected');
      var cb = li.querySelector('input[type=checkbox]');
      if (cb) cb.checked = on;
    });
    renderSummary();
  }

  function toggle(item) {
    if (multi) {
      if (isSelected(item.id)) selected = selected.filter(function (s) { return s.id !== item.id; });
      else selected.push(item);
    } else {
      selected = [item];
    }
    sync();
  }

  function note(text, cls) {
    list.textContent = '';
    var li = document.createElement('li');
    li.className = cls;
    li.textContent = text;
    list.appendChild(li);
  }

  function render(results) {
    shown = results;
    list.textContent = '';
    if (!results.length) { note('No matching ' + noun + ' found.', 'merge-empty'); sync(); return; }
    results.forEach(function (item) {
      var li = document.createElement('li');
      li.className = 'merge-result';
      li.setAttribute('role', 'option');
      li.setAttribute('data-id', String(item.id));
      li.tabIndex = 0;
      if (multi) {
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'merge-check';
        cb.setAttribute('aria-label', 'Select ' + item.label);
        cb.addEventListener('click', function (e) { e.stopPropagation(); });
        cb.addEventListener('change', function () { toggle(item); });
        li.appendChild(cb);
      }
      var art;
      if (item.art && /^\/artwork\//.test(item.art)) {
        art = document.createElement('img');
        art.className = 'merge-result-art';
        art.src = item.art;
        art.alt = '';
        art.width = 44; art.height = 44;
        art.loading = 'lazy';
      } else {
        art = document.createElement('span');
        art.className = 'merge-result-art-fallback';
        art.textContent = '\u266A';
      }
      var text = document.createElement('div');
      text.className = 'merge-result-text';
      var name = document.createElement('strong');
      name.textContent = item.label;
      li.title = item.label + (item.sub ? ' — ' + item.sub : '');
      var meta = document.createElement('span');
      meta.textContent = (item.sub ? item.sub + ' \u00B7 ' : '') + Number(item.plays).toLocaleString() + (Number(item.plays) === 1 ? ' play' : ' plays');
      text.appendChild(name);
      text.appendChild(meta);
      li.appendChild(art);
      li.appendChild(text);
      li.addEventListener('click', function () { toggle(item); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(item); } });
      list.appendChild(li);
    });
    sync();
  }

  async function run() {
    var mine = ++seq;
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    note('Searching\u2026', 'merge-empty');
    var url = dlg.getAttribute('data-search-url') + '?kind=' + encodeURIComponent(noun) + '&id=' + encodeURIComponent(dlg.getAttribute('data-id')) + '&q=' + encodeURIComponent(search.value.trim());
    try {
      var res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
      var text = await res.text();
      var data = null;
      try { data = JSON.parse(text); } catch (e) { data = null; }
      if (mine !== seq) return;
      if (!res.ok || !data || data.ok !== true) {
        note('Search failed: HTTP ' + res.status + ' ' + ((data && data.error) || 'unexpected response') + (res.status === 404 ? ' (session expired? reload and log in again)' : ''), 'merge-error');
        return;
      }
      render(data.results || []);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (mine === seq) note('Search failed: ' + (err && err.message ? err.message : err), 'merge-error');
    }
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-merge-open]'), function (b) {
    b.addEventListener('click', function () {
      selected = []; shown = [];
      reverse.checked = false;
      if (various) various.checked = various.defaultChecked;
      search.value = '';
      sync();
      dlg.showModal();
      run();   // empty query: lists the closest names to this item straight away
      search.focus();
    });
  });
  dlg.querySelector('[data-merge-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  reverse.addEventListener('change', renderSummary);
  if (various) various.addEventListener('change', renderSummary);
  if (selAll) selAll.addEventListener('change', function () {
    if (selAll.checked) shown.forEach(function (it) { if (!isSelected(it.id)) selected.push(it); });
    else selected = selected.filter(function (s) { return !shown.some(function (it) { return it.id === s.id; }); });
    sync();
  });
  form.addEventListener('submit', function (e) {
    if (!selected.length) { e.preventDefault(); return; }
    var msg;
    if (selected.length === 1) {
      var rev = reverse.checked;
      var keep = rev ? selected[0] : current;
      var gone = rev ? current : selected[0];
      msg = 'Merge "' + full(gone) + '" into "' + full(keep) + '"?\n\n"' + full(gone) + '" will be merged into it. You can undo it later in Settings › Merges.';
    } else {
      var lines = selected.slice(0, 10).map(function (it) { return '- ' + full(it); }).join('\n');
      if (selected.length > 10) lines += '\n- and ' + (selected.length - 10) + ' more';
      msg = 'Merge ' + selected.length + ' ' + noun + 's into "' + full(current) + '"?\n\n' + lines + '\n\nThey will be merged into it, all at once or not at all. Each can be undone later in Settings › Merges.';
    }
    if (various && various.checked) msg += '\n\nThe kept release will be marked as Various Artists.';
    if (!window.confirm(msg)) e.preventDefault();
  });
})();
</script>
