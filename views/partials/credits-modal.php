<?php
/**
 * "Credited artists" modal of the artist page: split an artist into the individual artists it credits BY HAND, whatever its name looks
 * like (automatic detection only knows "&", "and", "x", "feat." ...). Expects $aid, $originalName and $credits (current rows).
 */
$crInitial = array_map(static fn(array $c): array => ['name' => (string)$c['name'], 'mbid' => (string)($c['mbid'] ?? '')], $credits ?? []);
?>
<dialog id="creditsModal" class="merge-modal" data-name="<?= e($originalName) ?>" data-initial="<?= e((string)json_encode($crInitial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
  <form method="post" action="/artist/<?= (int)$aid ?>/credits" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <h2 class="merge-title">Credited artists</h2>
    <p class="muted small-text">List the individual artists this name stands for, for example &ldquo;Pedro Lima E Os Leonenses&rdquo; &rarr; Pedro Lima and Os Leonenses. At least two. Each can get its own MusicBrainz artist (leave the MBID empty to look it up later).</p>
    <div class="cr-split">
      <span class="muted small-text">Fill the list by splitting &ldquo;<?= e($originalName) ?>&rdquo; on a word or sign:</span>
      <div class="cr-split-row"><input type="text" class="mbid-input cr-sep" placeholder="for example E, and, +" aria-label="Separator"><button type="button" class="button subtle small" data-cr-split>Split</button></div>
    </div>
    <ul class="cr-list" aria-live="polite"></ul>
    <p class="muted small-text cr-message" hidden></p>
    <button type="button" class="button subtle small" data-cr-add>Add a credited artist</button>
    <div class="merge-actions">
      <?php if (!empty($credits)): ?><button class="button subtle" type="submit" name="remove" value="1" formnovalidate onclick="return confirm('Remove the credited artists of this artist?');">Remove credited artists</button><?php endif; ?>
      <button class="button primary" type="submit" data-cr-save disabled>Save</button>
      <button class="button subtle" type="button" data-cr-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('creditsModal');
  if (!dlg) return;
  var list = dlg.querySelector('.cr-list');
  var save = dlg.querySelector('[data-cr-save]');
  var message = dlg.querySelector('.cr-message');
  var sep = dlg.querySelector('.cr-sep');
  var fullName = dlg.getAttribute('data-name') || '';
  var initial = [];
  try { initial = JSON.parse(dlg.getAttribute('data-initial') || '[]'); } catch (e) { initial = []; }

  function names() { return Array.prototype.map.call(list.querySelectorAll('input[name="names[]"]'), function (i) { return i.value.trim(); }).filter(Boolean); }
  function refresh() { save.disabled = names().length < 2; }

  function addRow(name, mbid) {
    var li = document.createElement('li');
    li.className = 'cr-item';
    var n = document.createElement('input');
    n.type = 'text'; n.name = 'names[]'; n.className = 'mbid-input'; n.placeholder = 'Artist name'; n.maxLength = 255; n.value = name || '';
    n.setAttribute('aria-label', 'Credited artist name');
    var m = document.createElement('input');
    m.type = 'text'; m.name = 'mbids[]'; m.className = 'mbid-input'; m.placeholder = 'MBID or MusicBrainz link (optional)'; m.value = mbid || '';
    m.setAttribute('aria-label', 'MusicBrainz artist MBID or link');
    var r = document.createElement('button');
    r.type = 'button'; r.className = 'button subtle small'; r.textContent = 'Remove';
    r.addEventListener('click', function () { li.remove(); refresh(); });
    n.addEventListener('input', refresh);
    li.appendChild(n); li.appendChild(m); li.appendChild(r);
    list.appendChild(li);
    refresh();
  }
  function setRows(rows) {
    list.textContent = '';
    rows.forEach(function (r) { addRow(r.name, r.mbid); });
    while (list.children.length < 2) addRow('', '');
    refresh();
  }

  function escapeRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
  dlg.querySelector('[data-cr-split]').addEventListener('click', function () {
    var word = sep.value.trim();
    message.hidden = true;
    if (!word) { message.textContent = 'Type the word or sign to split on.'; message.hidden = false; return; }
    // A word splits only between spaces ("E" in "Pedro Lima E Os Leonenses"); a sign splits anywhere.
    var re = /^[A-Za-z0-9\u00C0-\u024F]+$/.test(word) ? new RegExp('\\s+' + escapeRe(word) + '\\s+', 'i') : new RegExp('\\s*' + escapeRe(word) + '\\s*', 'i');
    var parts = fullName.split(re).map(function (p) { return p.trim(); }).filter(Boolean);
    if (parts.length < 2) { message.textContent = '\u201C' + word + '\u201D does not split this name into two or more artists.'; message.hidden = false; return; }
    setRows(parts.map(function (p) { return { name: p, mbid: '' }; }));
  });
  dlg.querySelector('[data-cr-add]').addEventListener('click', function () { addRow('', ''); });
  dlg.querySelector('[data-cr-cancel]').addEventListener('click', function () { dlg.close(); });
  Array.prototype.forEach.call(document.querySelectorAll('[data-cr-open]'), function (b) {
    b.addEventListener('click', function () { message.hidden = true; sep.value = ''; setRows(initial); dlg.showModal(); });
  });
  setRows(initial);
})();
</script>
