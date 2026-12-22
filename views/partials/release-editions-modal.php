<?php
/**
 * "Editions" window of a release page: every edition of its album on MusicBrainz (POST /release/{id}/editions), the current one
 * first, then those with as many tracks, then the others; a filter narrows them. Picking one and "Use this edition" posts its MBID to
 * Edit MBID (/release/{id}/mbid). Expects $rid and $mbid.
 */
?>
<dialog id="releaseEditionsModal" class="merge-modal editions-modal" data-id="<?= (int)$rid ?>">
  <form method="post" action="/release/<?= (int)$rid ?>/mbid" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
    <input type="hidden" name="mbid" value="" data-re-mbid>
    <h2 class="merge-title">Editions of this album</h2>
    <p class="muted small-text">Every edition of this album on MusicBrainz. Those with as many tracks as this one come first. Picking one does what Edit MBID does: its cover, date and labels then come from that edition, for every account on this server. Your listens do not change.</p>
    <input class="merge-search" type="search" placeholder="Filter: a label, a country, a format, a year…" autocomplete="off" aria-label="Filter the editions" data-re-filter>
    <p class="muted small-text" aria-live="polite" data-re-progress></p>
    <ul class="merge-results editions-list" role="listbox" aria-label="Editions" data-re-rows></ul>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled data-re-submit>Use this edition</button>
      <button class="button subtle" type="button" data-re-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  var dlg = document.getElementById('releaseEditionsModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var csrf = form.querySelector('input[name=_csrf]').value;
  var rows = dlg.querySelector('[data-re-rows]');
  var filter = dlg.querySelector('[data-re-filter]');
  var progress = dlg.querySelector('[data-re-progress]');
  var submit = dlg.querySelector('[data-re-submit]');
  var picked = dlg.querySelector('[data-re-mbid]');
  var seq = 0, loaded = false, summary = '';

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function cover(mbid) {
    // Inside the note, so it loads lazily (only once scrolled to) and covers the note once loaded; without a cover the note stays.
    var box = el('span', 'merge-result-art-fallback edition-art', '♪');
    var img = el('img', 'merge-result-art');
    img.alt = ''; img.width = 44; img.height = 44; img.loading = 'lazy'; img.referrerPolicy = 'no-referrer';
    img.addEventListener('load', function () { img.classList.add('is-loaded'); });
    img.addEventListener('error', function () { img.remove(); });
    img.src = 'https://coverartarchive.org/release/' + mbid + '/front-250';
    box.appendChild(img);
    return box;
  }
  function select(li, ed) {
    Array.prototype.forEach.call(rows.querySelectorAll('.selected'), function (o) { o.classList.remove('selected'); o.removeAttribute('aria-selected'); });
    li.classList.add('selected'); li.setAttribute('aria-selected', 'true');
    picked.value = ed.mbid;
    submit.disabled = false;
  }
  var currentTitle = '';
  function bare(t) { return String(t || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ''); }   // "Best... I" = "Best…I"
  function row(ed, current) {
    var li = el('li', 'merge-result edition-row' + (current ? ' edition-current' : ' edition-found') + (current || ed.same ? '' : ' edition-other'));
    li.setAttribute('role', 'option');
    var text = el('div', 'merge-result-text');
    var head = el('strong', '', [ed.date || 'no date', ed.country, ed.format].filter(Boolean).join(' · '));
    if (current) head.appendChild(el('span', 'edition-badge', 'Current'));
    text.appendChild(head);
    text.appendChild(el('span', 'edition-status', [(ed.labels || []).map(function (l) { return l.name; }).join(', ') || 'no label', ed.catno].filter(Boolean).join(' · ')));
    var meta = el('span', '', [ed.tracks ? ed.tracks + ' tracks' : '', ed.status ? ed.status.toLowerCase() : '', bare(ed.title) !== bare(currentTitle) ? ed.title : ''].filter(Boolean).join(' · ') + ' · ');
    var mb = el('a', '', 'MusicBrainz'); mb.href = 'https://musicbrainz.org/release/' + ed.mbid; mb.target = '_blank'; mb.rel = 'noopener noreferrer';
    meta.appendChild(mb);
    text.appendChild(meta);
    li.appendChild(cover(ed.mbid));
    li.appendChild(text);
    li.setAttribute('data-text', [ed.date, ed.country, ed.format, ed.catno, ed.title, ed.status, (ed.labels || []).map(function (l) { return l.name; }).join(' ')].join(' ').toLowerCase());
    if (!current) {
      li.tabIndex = 0;
      li.addEventListener('click', function (e) { if (!e.target.closest('a')) select(li, ed); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); select(li, ed); } });
    }
    return li;
  }
  function applyFilter() {
    var words = filter.value.toLowerCase().split(/\s+/).filter(Boolean), shown = 0, total = 0;
    Array.prototype.forEach.call(rows.querySelectorAll('[data-text]'), function (li) {
      if (li.classList.contains('edition-current')) return;
      total++;
      var hit = words.every(function (w) { return li.getAttribute('data-text').indexOf(w) !== -1; });
      li.hidden = !hit;
      if (hit) shown++;
    });
    Array.prototype.forEach.call(rows.querySelectorAll('.editions-sep'), function (s) { s.hidden = words.length > 0; });
    if (loaded) progress.textContent = words.length ? shown + ' of ' + total + ' other editions match.' : summary;
  }

  async function load() {
    var mine = ++seq, data = null;
    rows.textContent = ''; rows.appendChild(el('li', 'merge-empty', 'Asking MusicBrainz…'));
    for (var attempt = 0; attempt < 6 && mine === seq; attempt++) {
      try {
        var body = new FormData(); body.append('_csrf', csrf);
        var res = await fetch('/release/' + dlg.getAttribute('data-id') + '/editions', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        data = await res.json();
      } catch (err) { data = { ok: false, error: err && err.message ? err.message : String(err) }; }
      if (data.ok || !data.backoff) break;
      rows.textContent = ''; rows.appendChild(el('li', 'merge-empty', 'No answer from MusicBrainz, trying again in a few seconds…'));
      await new Promise(function (r) { setTimeout(r, 8000); });
    }
    if (mine !== seq) return;
    rows.textContent = '';
    if (!data || !data.ok) { rows.appendChild(el('li', 'merge-error', 'Could not list the editions: ' + ((data && data.error) || 'unknown error'))); return; }
    currentTitle = data.current ? data.current.title : '';
    if (data.current) rows.appendChild(row(data.current, true));
    var same = data.editions.filter(function (ed) { return ed.same; }).length;
    var other = data.editions.length - same;
    if (same) rows.appendChild(el('li', 'editions-sep', same + ' other ' + (same === 1 ? 'edition' : 'editions') + ' with ' + data.tracks + ' tracks'));
    data.editions.forEach(function (ed, i) {
      if (i === same && other) rows.appendChild(el('li', 'editions-sep', other + ' ' + (other === 1 ? 'edition' : 'editions') + (data.tracks ? ' with another number of tracks' : '')));
      rows.appendChild(row(ed, false));
    });
    if (!data.editions.length) rows.appendChild(el('li', 'merge-empty', 'MusicBrainz knows no other edition of this album.'));
    loaded = true;
    summary = (data.editions.length + 1) + ' editions on MusicBrainz.' + (data.current ? '' : ' The current MBID is not among them any more.');
    applyFilter();
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-release-editions-open]'), function (b) {
    b.addEventListener('click', function () {
      dlg.showModal();
      filter.focus();
      if (!loaded) load();
    });
  });
  dlg.querySelector('[data-re-cancel]').addEventListener('click', function () { dlg.close(); });
  filter.addEventListener('input', applyFilter);
  filter.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  form.addEventListener('submit', function (e) { if (!picked.value) e.preventDefault(); });
})();
</script>
