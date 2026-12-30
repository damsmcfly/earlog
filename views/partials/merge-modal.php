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
 *   $mergeEdit   optional, releases only: Merger::releaseEdits() of this release, for the warning when a merge would drop artists set by hand
 * Artists, releases and tracks can be ticked several at a time (other_ids[]) and are merged into this one in a single
 * all-or-nothing operation; labels are merged one at a time (other_id).
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
$mergeText = [   // [title, how to find, search placeholder, search label, what merging does]
    'artist' => ['Merge artist', 'Tick the artists to merge into this one. Close matches are listed first; search to find others.', 'Search artists…', 'Search artists',
        "In your library, the merged artist's releases, tracks and listens are moved to the kept artist, and the merged artist no longer appears. Future scrobbles of it go to the kept artist automatically. Other accounts are not affected. You can undo it later in Settings › Merges. Several artists are merged all at once: if one of them cannot be merged, none is."],
    'release' => ['Merge release', 'Tick the releases to merge into this one. Close matches are listed first; search to find others.', 'Search releases…', 'Search releases',
        "In your library, the merged release's tracks and listens are moved to the kept release, and the merged release no longer appears. Future scrobbles of it go to the kept release automatically. Other accounts are not affected. You can undo it later in Settings › Merges. Several releases are merged all at once: if one of them cannot be merged, none is."],
    'track' => ['Merge track', 'Tick the tracks to merge into this one. Close matches are listed first; search to find others.', 'Search tracks…', 'Search tracks',
        "In your library, the merged track's listens are moved to the kept track, and the merged track no longer appears. Future scrobbles of it go to the kept track automatically. Other accounts are not affected. You can undo it later in Settings › Merges. Several tracks are merged all at once: if one of them cannot be merged, none is."],
    'label' => ['Merge label', 'Search for the label to merge with this one. Close matches are listed first.', 'Search labels…', 'Search labels',
        'In your library, the releases of the merged label are listed under the kept label, and the merged label no longer appears. Releases that come in later with the merged label go to the kept one too. MusicBrainz data and other accounts are not affected. You can undo it later in Settings › Merges.'],
][$mergeKind];
$mergeMulti = $mergeKind !== 'label';
?>
<dialog id="mergeModal" class="merge-modal" data-search-url="/merge/search" data-kind="<?= e($mergeKind) ?>" data-id="<?= (int)$mergeId ?>" data-label="<?= e($mergeLabel) ?>" data-sub="<?= e($mergeSub ?? '') ?>" data-edit="<?= e($mergeEdit['edit'] ?? '') ?>" data-artists="<?= e($mergeEdit['artists'] ?? '') ?>" data-multi="<?= $mergeMulti ? '1' : '0' ?>">
  <form method="post" action="<?= e($mergePath) ?>" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div data-merge-ids hidden></div>
    <h2 class="merge-title"><?= e(t($mergeText[0])) ?></h2>
    <p class="muted small-text"><?= e(t($mergeText[1])) ?></p>
    <input class="merge-search" type="search" placeholder="<?= e(t($mergeText[2])) ?>" autocomplete="off" aria-label="<?= e(t($mergeText[3])) ?>">
    <?php if ($mergeMulti): ?>
    <div class="merge-bulk"><label><input type="checkbox" data-merge-all> <span><?= e(t('Select all shown')) ?></span></label><span class="muted small-text" data-merge-count><?= e(t('{n} selected', ['n' => num(0)])) ?></span></div>
    <?php endif; ?>
    <ul class="merge-results" aria-live="polite"></ul>
    <label class="merge-reverse"><input type="checkbox" name="reverse" value="1"> <span><?= e(t('Reverse merge order')) ?></span></label>
    <?php if ($mergeKind === 'release'): ?>
    <label class="merge-reverse"><input type="checkbox" name="various" value="1"<?= !empty($mergeVarious) ? ' checked' : '' ?>> <span><?= e(t('Mark the kept release as Various Artists')) ?></span></label>
    <p class="muted small-text"><?= e(t('For a compilation: its tracks keep their own artists, and the release is listed as “Various Artists” instead of under a single artist. Later scrobbles of the same compilation (same release MBID, or an artist\'s first track with the same title) join it automatically.')) ?></p>
    <?php endif; ?>
    <div class="merge-summary" aria-live="polite"></div>
    <p class="muted small-text merge-warning"><?= e(t($mergeText[4])) ?></p>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled><?= e(t('Merge')) ?></button>
      <button class="button subtle" type="button" data-merge-cancel><?= e(t('Cancel')) ?></button>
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
  var current = { label: dlg.getAttribute('data-label'), sub: dlg.getAttribute('data-sub'), edit: dlg.getAttribute('data-edit') || '', artists: dlg.getAttribute('data-artists') || '' };
  var selected = [];   // the chosen items, in the order they were chosen (at most one unless several can be ticked)
  var shown = [];      // the items of the last search
  var timer = null, ctrl = null, seq = 0;
  var pickText = { artist: earlogT('Pick the artists to merge with, from the list above.'), release: earlogT('Pick the releases to merge with, from the list above.'),
    track: earlogT('Pick the tracks to merge with, from the list above.'), label: earlogT('Pick the label to merge with, from the list above.') }[noun];
  var noneText = { artist: earlogT('No matching artist found.'), release: earlogT('No matching release found.'), track: earlogT('No matching track found.'),
    label: earlogT('No matching label found.') }[noun];

  function full(item) { return item.sub ? item.label + ' \u2014 ' + item.sub : item.label; }
  function isSelected(id) { return selected.some(function (s) { return s.id === id; }); }
  // Releases only: a merged release loses the artists set on it by hand (Edit artists); the kept one keeps its own. One line per
  // release whose list differs from the kept release's artists.
  function editWarnings() {
    if (noun !== 'release' || !selected.length) return [];
    var rev = selected.length === 1 && reverse && reverse.checked;
    var keep = rev ? selected[0] : current;
    var gone = rev ? [current] : selected;
    return gone.filter(function (it) { return it.edit && it.edit !== (keep.artists || ''); }).map(function (it) {
      return earlogT('The artists you set on \u0022{title}\u0022 ({artists}) are dropped: the kept release keeps its own ({kept}). Set them again on it afterwards if needed.',
        { title: it.label, artists: it.edit, kept: keep.artists || '' });
    });
  }

  function renderSummary() {
    summary.textContent = '';
    if (!selected.length) {
      summary.textContent = pickText;
      return;
    }
    var rows;
    if (selected.length === 1) {
      var rev = reverse && reverse.checked;
      rows = [[earlogT('Kept (primary): '), full(rev ? selected[0] : current)], [noun === 'label' ? earlogT('Merged into it: ') : earlogT('Merged into it and deleted: '), full(rev ? current : selected[0])]];
    } else {
      var names = selected.map(full);
      rows = [[earlogT('Kept (primary): '), full(current)],
              [earlogT('Merged into it and deleted ({n}): ', { n: selected.length }), names.slice(0, 8).join(', ') + (names.length > 8 ? earlogT(' and {n} more', { n: names.length - 8 }) : '')]];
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
      v.textContent = earlogT('The kept release is marked as Various Artists; its tracks keep their own artists.');
      summary.appendChild(v);
    }
    editWarnings().forEach(function (text) {
      var w = document.createElement('p');
      w.className = 'merge-edit-warning';
      w.textContent = '\u26A0 ' + text;
      summary.appendChild(w);
    });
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
    submit.textContent = selected.length > 1 ? { artist: earlogT('Merge {n} artists', { n: selected.length }), release: earlogT('Merge {n} releases', { n: selected.length }),
      track: earlogT('Merge {n} tracks', { n: selected.length }) }[noun] : earlogT('Merge');
    if (counter) counter.textContent = earlogT('{n} selected', { n: selected.length });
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
    if (!results.length) { note(noneText, 'merge-empty'); sync(); return; }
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
        cb.setAttribute('aria-label', earlogT('Select {name}', { name: item.label }));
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
      var credited = Number(item.credited || 0);   // an artist with no listens of its own: the plays of the combinations it is part of
      meta.textContent = (item.sub ? item.sub + ' \u00B7 ' : '') + (Number(item.plays) === 0 && credited > 0
        ? earlogTn(credited, '{n} credited play', '{n} credited plays') : earlogTn(Number(item.plays), '{n} play', '{n} plays'));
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
    note(earlogT('Searching\u2026'), 'merge-empty');
    var url = dlg.getAttribute('data-search-url') + '?kind=' + encodeURIComponent(noun) + '&id=' + encodeURIComponent(dlg.getAttribute('data-id')) + '&q=' + encodeURIComponent(search.value.trim());
    try {
      var res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
      var text = await res.text();
      var data = null;
      try { data = JSON.parse(text); } catch (e) { data = null; }
      if (mine !== seq) return;
      if (!res.ok || !data || data.ok !== true) {
        note(earlogT('Search failed: {error}', { error: 'HTTP ' + res.status + ' ' + ((data && data.error) || earlogT('unexpected response')) + (res.status === 404 ? ' ' + earlogT('(session expired? reload and log in again)') : '') }), 'merge-error');
        return;
      }
      render(data.results || []);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (mine === seq) note(earlogT('Search failed: {error}', { error: err && err.message ? err.message : err }), 'merge-error');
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
      msg = earlogT('Merge \u0022{gone}\u0022 into \u0022{keep}\u0022?\n\n\u0022{gone}\u0022 will be merged into it. You can undo it later in Settings › Merges.', { gone: full(gone), keep: full(keep) });
    } else {
      var lines = selected.slice(0, 10).map(function (it) { return '- ' + full(it); }).join('\n');
      if (selected.length > 10) lines += '\n' + earlogT('- and {n} more', { n: selected.length - 10 });
      var many = { n: selected.length, keep: full(current), lines: lines };
      msg = { artist: earlogT('Merge {n} artists into \u0022{keep}\u0022?\n\n{lines}\n\nThey will be merged into it, all at once or not at all. Each can be undone later in Settings › Merges.', many),
        release: earlogT('Merge {n} releases into \u0022{keep}\u0022?\n\n{lines}\n\nThey will be merged into it, all at once or not at all. Each can be undone later in Settings › Merges.', many),
        track: earlogT('Merge {n} tracks into \u0022{keep}\u0022?\n\n{lines}\n\nThey will be merged into it, all at once or not at all. Each can be undone later in Settings › Merges.', many) }[noun];
    }
    if (various && various.checked) msg += '\n\n' + earlogT('The kept release will be marked as Various Artists.');
    editWarnings().forEach(function (text) { msg += '\n\n' + text; });
    if (!window.confirm(msg)) e.preventDefault();
  });
})();
</script>
