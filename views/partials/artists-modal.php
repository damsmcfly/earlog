<?php
/**
 * The ONE modal for choosing artists (a release's artists, a track's artists, the credited artists of an artist).
 * It saves the whole list at once. Each entry is an existing artist of your library, or a NEW artist given by name and optional MBID
 * (created when you save, like a credited artist). Fields sent: a_id[], a_name[], a_mbid[] (one of each per entry, same order).
 *
 * The texts ($amTitle, $amIntro, $amHint, $amResetLabel, $amResetConfirm) come already translated (t()).
 * Expects: $amId (dialog id; open it with a button data-am-open="<id>" or from script: dialog.raOpen({artists, trackIds, note})),
 *   $amAction, $amTitle, $amIntro, $amInitial [[id|null, name, sub?, mbid?], ...].
 * Optional: $amHidden [name => value], $amMulti (several tracks: Set / Add choice, track ids from script), $amEdited (show the reset button),
 *   $amResetLabel, $amResetName ('reset' | 'remove'), $amResetConfirm, $amHint, $amMin (fewest artists, default 1),
 *   $amSplit + $amSplitName (a helper that fills the list by splitting a name on a word or sign), $amNew (allow new artists, default true),
 *   $amNoMb (a "Not on MusicBrainz" box for new artists: sent as the MBID "none", never looked up).
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
$amHidden = $amHidden ?? [];
$amMulti = !empty($amMulti);
$amEdited = !empty($amEdited);
$amHint = $amHint ?? '';
$amResetLabel = $amResetLabel ?? t('Reset to original');
$amResetName = $amResetName ?? 'reset';
$amResetConfirm = $amResetConfirm ?? '';
$amMin = max(1, (int)($amMin ?? 1));
$amSplit = !empty($amSplit);
$amSplitName = (string)($amSplitName ?? '');
$amNew = !isset($amNew) || !empty($amNew);
$amCombine = !empty($amCombine);
$amNoMb = !empty($amNoMb);
?>
<dialog id="<?= e($amId) ?>" class="merge-modal am-modal" data-search-url="/artist-search" data-min="<?= $amMin ?>" data-split-name="<?= e($amSplitName) ?>" data-initial="<?= e((string)json_encode(array_values($amInitial), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
  <form method="post" action="<?= e($amAction) ?>" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <?php foreach ($amHidden as $amK => $amV): ?><input type="hidden" name="<?= e((string)$amK) ?>" value="<?= e((string)$amV) ?>"><?php endforeach; ?>
    <div data-am-injected hidden></div>
    <h2 class="merge-title"><?= e($amTitle) ?></h2>
    <p class="muted small-text"><?= e($amIntro) ?></p>
    <p class="muted small-text am-note" hidden></p>
    <?php if ($amMulti): ?>
    <div class="am-modes">
      <label><input type="radio" name="mode" value="set" checked> <span><?= e(t('Set exactly these artists on every selected track')) ?></span></label>
      <label><input type="radio" name="mode" value="add"> <span><?= e(t('Add these artists to each selected track (keep their current artists)')) ?></span></label>
    </div>
    <?php endif; ?>
    <?php if ($amSplit): ?>
    <div class="cr-split">
      <span class="muted small-text"><?= e(t('Fill the list by splitting “{name}” on a word or sign:', ['name' => $amSplitName])) ?></span>
      <div class="cr-split-row"><input type="text" class="mbid-input am-sep" placeholder="<?= e(t('for example E, and, +')) ?>" aria-label="<?= e(t('Separator')) ?>"><button type="button" class="button subtle small" data-am-split><?= e(t('Split')) ?></button></div>
    </div>
    <?php endif; ?>
    <ul class="ra-list" aria-live="polite"></ul>
    <p class="muted small-text ra-empty" hidden></p>
    <?php if ($amCombine): ?>
    <div class="am-combine" hidden>
      <label class="am-combine-toggle" for="<?= e($amId) ?>-combine-name"><?= e(t('These artists are saved as one credited artist, named:')) ?></label>
      <div class="am-combine-name">
        <input type="text" name="combine_name" id="<?= e($amId) ?>-combine-name" class="mbid-input" maxlength="255" placeholder="<?= e(t('Name of the credited artist')) ?>">
        <p class="muted small-text"><?= e(t('Its credited artists are the ones listed (an artist of that name is reused), and the listens count for it. The listed artists, their pages and their other releases are not touched; the release or track also shows on each of their pages.')) ?></p>
      </div>
    </div>
    <?php endif; ?>
    <input class="merge-search" type="search" placeholder="<?= e(t('Add an artist from your library…')) ?>" autocomplete="off" aria-label="<?= e(t('Search artists')) ?>">
    <ul class="merge-results" aria-live="polite"></ul>
    <?php if ($amNew): ?>
    <div class="am-new">
      <span class="muted small-text"><?= e(t('Not in your library? Add an artist by name (and MBID, if you have it):')) ?></span>
      <div class="am-new-row">
        <input type="text" class="mbid-input am-new-name" placeholder="<?= e(t('Artist name')) ?>" maxlength="255" aria-label="<?= e(t('New artist name')) ?>">
        <input type="text" class="mbid-input am-new-mbid" placeholder="<?= e(t('MBID or MusicBrainz link (optional)')) ?>" autocomplete="off" aria-label="<?= e(t('New artist MBID or link')) ?>">
        <button type="button" class="button subtle small" data-am-add-new><?= e(t('Add')) ?></button>
      </div>
      <?php if ($amNoMb): ?><label class="am-nomb small-text"><input type="checkbox" class="am-new-none"> <?= e(t('Not on MusicBrainz (no MBID, never looked up)')) ?></label><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($amHint !== ''): ?><p class="muted small-text"><?= e($amHint) ?></p><?php endif; ?>
    <p class="muted small-text am-message" hidden></p>
    <div class="merge-actions">
      <?php if ($amEdited || $amMulti): ?><button class="button subtle" type="submit" name="<?= e($amResetName) ?>" value="1" formnovalidate<?= $amResetConfirm !== '' ? ' onclick="return confirm(' . e((string)json_encode($amResetConfirm)) . ');"' : '' ?>><?= e($amResetLabel) ?></button><?php endif; ?>
      <button class="button primary" type="submit" data-ra-save><?= e(t('Save')) ?></button>
      <button class="button subtle" type="button" data-ra-cancel><?= e(t('Cancel')) ?></button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var ID = <?= json_encode($amId) ?>;
  var dlg = document.getElementById(ID);
  if (!dlg) return;
  var MIN = Number(dlg.getAttribute('data-min')) || 1;
  var initial = [];
  try { initial = JSON.parse(dlg.getAttribute('data-initial') || '[]'); } catch (e) { initial = []; }
  var list = dlg.querySelector('.ra-list');
  var search = dlg.querySelector('.merge-search');
  var results = dlg.querySelector('.merge-results');
  var save = dlg.querySelector('[data-ra-save]');
  var empty = dlg.querySelector('.ra-empty');
  var noteBox = dlg.querySelector('.am-note');
  var message = dlg.querySelector('.am-message');
  var injected = dlg.querySelector('[data-am-injected]');
  var newName = dlg.querySelector('.am-new-name');
  var newMbid = dlg.querySelector('.am-new-mbid');
  var newNone = dlg.querySelector('.am-new-none');
  if (newNone) newNone.addEventListener('change', function () { newMbid.disabled = newNone.checked; if (newNone.checked) newMbid.value = ''; });
  var combineBox = dlg.querySelector('.am-combine');
  var combineName = combineBox ? combineBox.querySelector('input[name=combine_name]') : null;
  var combineEdited = false;
  var timer = null, ctrl = null, seq = 0;

  function items() { return Array.prototype.slice.call(list.querySelectorAll('.ra-item')); }
  function existingIds() { return items().map(function (li) { return li.getAttribute('data-id'); }).filter(Boolean); }
  function refresh() {
    var n = list.children.length;
    save.disabled = n < MIN;
    empty.hidden = n >= MIN;
    empty.textContent = n < MIN ? earlogTn(MIN, 'At least {n} artist is needed: add one below, or cancel.', 'At least {n} artists are needed: add one below, or cancel.') : '';
    updateCombine();
  }
  function shortMbid(m) { return m ? 'MB ' + m.slice(0, 8) : ''; }

  // entry: {id, name, sub, mbid}. An entry with an id is an existing artist; without, a new artist (created when saving).
  function addEntry(a) {
    var isNew = !a.id;
    if (!isNew && existingIds().indexOf(String(a.id)) !== -1) return false;
    if (isNew) {
      var key = (a.name || '').toLowerCase() + '|' + (a.mbid || '');
      var dup = items().some(function (li) { return !li.getAttribute('data-id') && li.getAttribute('data-key') === key; });
      if (dup) return false;
    }
    var li = document.createElement('li');
    li.className = 'ra-item';
    li.setAttribute('data-id', isNew ? '' : String(a.id));
    li.setAttribute('data-key', isNew ? (a.name || '').toLowerCase() + '|' + (a.mbid || '') : '');
    [['a_id[]', isNew ? '' : String(a.id)], ['a_name[]', isNew ? a.name : ''], ['a_mbid[]', isNew ? (a.mbid || '') : '']].forEach(function (f) {
      var input = document.createElement('input');
      input.type = 'hidden'; input.name = f[0]; input.value = f[1];
      li.appendChild(input);
    });
    var text = document.createElement('div');
    text.className = 'ra-text';
    var name = document.createElement('strong');
    name.className = 'ra-name'; name.textContent = a.name;
    text.appendChild(name);
    var sub = [a.sub || '', isNew ? earlogT('new artist') + (a.mbid === 'none' ? ' \u00B7 ' + earlogT('not on MusicBrainz') : a.mbid ? ' \u00B7 ' + shortMbid(a.mbid) : '') : ''].filter(Boolean).join(' \u00B7 ');
    if (sub) { var s = document.createElement('span'); s.className = 'ra-sub'; s.textContent = sub; text.appendChild(s); }
    var remove = document.createElement('button');
    remove.type = 'button'; remove.className = 'button subtle small'; remove.setAttribute('data-ra-remove', ''); remove.textContent = earlogT('Remove');
    li.appendChild(text); li.appendChild(remove);
    list.appendChild(li);
    refresh();
    return true;
  }
  function setList(entries) { list.textContent = ''; (entries || []).forEach(addEntry); refresh(); }
  function setTracks(trackIds) {
    injected.textContent = '';
    (trackIds || []).forEach(function (id) {
      var i = document.createElement('input');
      i.type = 'hidden'; i.name = 'track_ids[]'; i.value = String(id);
      injected.appendChild(i);
    });
  }
  function say(text) { message.hidden = !text; message.textContent = text || ''; }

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
  function render(found) {
    var taken = existingIds();
    found = found.filter(function (a) { return taken.indexOf(String(a.id)) === -1; });
    results.textContent = '';
    if (!found.length) { note(earlogT('No other matching artist in your library.'), 'merge-empty'); return; }
    found.forEach(function (a) {
      var li = document.createElement('li');
      li.className = 'merge-result';
      li.setAttribute('role', 'option');
      li.tabIndex = 0;
      var text = document.createElement('div');
      text.className = 'merge-result-text';
      var name = document.createElement('strong');
      name.textContent = a.name;
      var meta = document.createElement('span');
      meta.textContent = (a.sub ? a.sub + ' \u00B7 ' : '') + earlogTn(Number(a.plays), '{n} play', '{n} plays');
      text.appendChild(name); text.appendChild(meta);
      li.appendChild(text);
      var pick = function () { say(''); addEntry({ id: a.id, name: a.name, sub: a.sub }); search.value = ''; run(); };
      li.addEventListener('click', pick);
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
      results.appendChild(li);
    });
  }
  async function run() {
    var mine = ++seq;
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    note(earlogT('Searching\u2026'), 'merge-empty');
    try {
      var res = await fetch(dlg.getAttribute('data-search-url') + '?q=' + encodeURIComponent(search.value.trim()), { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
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

  // A new artist: name + optional MBID (a bare MBID or a MusicBrainz artist link).
  var addNew = dlg.querySelector('[data-am-add-new]');
  if (addNew) addNew.addEventListener('click', function () {
    var name = newName.value.trim().replace(/\s+/g, ' ');
    var raw = newMbid.value.trim();
    if (!name) { say(earlogT('Type the name of the artist.')); return; }
    var mbid = newNone && newNone.checked ? 'none' : '';
    if (raw && !mbid) {
      var m = raw.toLowerCase().match(/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/);
      if (!m) { say(earlogT('That is not a MusicBrainz artist MBID or link.')); return; }
      mbid = m[0];
    }
    say('');
    addEntry({ id: null, name: name, mbid: mbid });
    newName.value = ''; newMbid.value = '';
    if (newNone) { newNone.checked = false; newMbid.disabled = false; }
    newName.focus();
  });

  // Credited artists: fill the list by splitting the artist's name on a word or sign ("E" in "Pedro Lima E Os Leonenses").
  var split = dlg.querySelector('[data-am-split]');
  if (split) split.addEventListener('click', function () {
    var sep = dlg.querySelector('.am-sep').value.trim();
    var full = dlg.getAttribute('data-split-name') || '';
    if (!sep) { say(earlogT('Type the word or sign to split on.')); return; }
    var esc = sep.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    var re = /^[A-Za-z0-9\u00C0-\u024F]+$/.test(sep) ? new RegExp('\\s+' + esc + '\\s+', 'i') : new RegExp('\\s*' + esc + '\\s*', 'i');
    var parts = full.split(re).map(function (p) { return p.trim(); }).filter(Boolean);
    if (parts.length < 2) { say(earlogT('\u201C{word}\u201D does not split this name into two or more artists.', { word: sep })); return; }
    say('');
    setList(parts.map(function (p) { return { id: null, name: p, mbid: '' }; }));
  });

  // Two or more artists are saved as ONE credited artist ("A & B"), named after the combination unless you type another name.
  // Added to tracks (the "add" choice), each track's list is combined under its own name.
  function updateCombine() {
    if (!combineBox) return;
    var addMode = dlg.querySelector('input[name=mode][value=add]');
    var names = items().map(function (li) { return li.querySelector('.ra-name').textContent; });
    combineBox.hidden = names.length < 2 || !!(addMode && addMode.checked);
    if (!combineEdited) combineName.value = names.length < 3 ? names.join(' & ') : names.slice(0, -1).join(', ') + ' & ' + names[names.length - 1];   // "A, B & C"
  }
  if (combineBox) {
    combineName.addEventListener('input', function () { combineEdited = true; });
    Array.prototype.forEach.call(dlg.querySelectorAll('input[name=mode]'), function (r) { r.addEventListener('change', updateCombine); });
  }

  // Open the modal. opts (all optional): artists = the list to start with, trackIds = tracks to edit, note = a hint line.
  dlg.raOpen = function (opts) {
    opts = opts || {};
    combineEdited = false;
    setList(opts.artists !== undefined ? opts.artists : initial);
    if (opts.trackIds) setTracks(opts.trackIds);
    noteBox.hidden = !opts.note;
    noteBox.textContent = opts.note || '';
    say('');
    var set = dlg.querySelector('input[name=mode][value=set]');
    if (set) set.checked = true;
    search.value = '';
    dlg.showModal();
    run();
    search.focus();
  };

  Array.prototype.forEach.call(document.querySelectorAll('[data-am-open="' + ID + '"]'), function (b) {
    b.addEventListener('click', function () { dlg.raOpen(); });
  });
  dlg.querySelector('[data-ra-cancel]').addEventListener('click', function () { dlg.close(); });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 250); });
  [search, newName, newMbid].forEach(function (el) {
    if (el) el.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();                       // Enter must not save
      if (el !== search && addNew) addNew.click();
    });
  });
  setList(initial);
})();
</script>
