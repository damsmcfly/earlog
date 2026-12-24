<?php
/**
 * "Editions…" window of a label page: moves the label's releases to their editions on another label. Pick the label, then each release
 * is checked on MusicBrainz, one at a time (POST /label/{id}/editions/find): the edition of the same release group on that label with
 * as many tracks, official first, then the earliest. The rows found are ticked; Switch sends them (POST /label/{id}/editions), and each
 * gets that MBID as with Edit › MBID. Expects $lid, $name and $mergeInfo (a label merged into this one: this label is offered too).
 */
$editionsSelf = (int)($mergeInfo['total'] ?? 0) > 0;
?>
<dialog id="editionsModal" class="merge-modal editions-modal" data-id="<?= (int)$lid ?>" data-label="<?= e($name) ?>" data-self="<?= $editionsSelf ? '1' : '0' ?>">
  <form method="post" action="/label/<?= (int)$lid ?>/editions" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="target" value="" data-ed-target>
    <h2 class="merge-title">Switch to editions on another label</h2>
    <div data-ed-step="pick">
      <p class="muted small-text">Pick the label. Each release of &ldquo;<?= e($name) ?>&rdquo; is then looked up on MusicBrainz for an edition of the same album on that label, with as many tracks: official editions first, then the earliest.</p>
      <input class="merge-search" type="search" placeholder="Search labels…" autocomplete="off" aria-label="Search labels" data-ed-search>
      <ul class="merge-results" aria-live="polite" data-ed-labels></ul>
    </div>
    <div data-ed-step="check" hidden>
      <p class="editions-head"><span>To <strong data-ed-name></strong></span> <button class="button subtle small" type="button" data-ed-change>Change label</button></p>
      <p class="muted small-text" aria-live="polite" data-ed-progress></p>
      <ul class="merge-results editions-list" data-ed-rows></ul>
      <p class="muted small-text merge-warning">Switching gives each ticked release the MusicBrainz ID of the edition shown, as Edit › MBID does: its cover, date and labels come from that edition, for every account on this server. Your listens do not change.</p>
    </div>
    <div class="merge-actions">
      <button class="button primary" type="submit" disabled data-ed-submit>Switch</button>
      <button class="button subtle" type="button" data-ed-cancel>Cancel</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  var dlg = document.getElementById('editionsModal');
  if (!dlg) return;
  var form = dlg.querySelector('form');
  var csrf = form.querySelector('input[name=_csrf]').value;
  var lid = dlg.getAttribute('data-id');
  var search = dlg.querySelector('[data-ed-search]');
  var labels = dlg.querySelector('[data-ed-labels]');
  var rows = dlg.querySelector('[data-ed-rows]');
  var progress = dlg.querySelector('[data-ed-progress]');
  var submit = dlg.querySelector('[data-ed-submit]');
  var targetInput = dlg.querySelector('[data-ed-target]');
  var target = null, seq = 0, timer = null, checking = false;

  function step(name) {
    Array.prototype.forEach.call(dlg.querySelectorAll('[data-ed-step]'), function (s) { s.hidden = s.getAttribute('data-ed-step') !== name; });
  }
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function art(url) {
    if (url && /^\/(artwork|label-logo)\//.test(url)) { var i = el('img', 'merge-result-art'); i.src = url; i.alt = ''; i.width = 44; i.height = 44; i.loading = 'lazy'; return i; }
    return el('span', 'merge-result-art-fallback', '♪');
  }
  function note(list, text, cls) { list.textContent = ''; list.appendChild(el('li', cls, text)); }
  function sync() {
    var n = rows.querySelectorAll('input[type=checkbox]:checked').length;
    submit.disabled = checking || n === 0;
    submit.textContent = n > 0 ? 'Switch ' + n + ' ' + (n === 1 ? 'release' : 'releases') : 'Switch';
  }
  // "2003 · XE · CD · Epitaph Europe · 86675-2"
  function about(ed) {
    return [ed.date, ed.country, ed.format, (ed.labels || []).map(function (l) { return l.name; }).join(', '), ed.catno].filter(Boolean).join(' · ') || 'no details';
  }

  // Step 1: the labels to pick from (this label too, when others were merged into it: their releases can come to it for real).
  async function searchLabels() {
    var mine = ++seq;
    note(labels, 'Searching…', 'merge-empty');
    try {
      var res = await fetch('/merge/search?kind=label&id=' + encodeURIComponent(lid) + '&q=' + encodeURIComponent(search.value.trim()), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = await res.json();
      if (mine !== seq) return;
      if (!data || data.ok !== true) throw new Error((data && data.error) || 'HTTP ' + res.status);
      var list = data.results || [];
      if (dlg.getAttribute('data-self') === '1' && search.value.trim() === '') list.unshift({ id: Number(lid), label: dlg.getAttribute('data-label'), sub: 'this label, with the labels merged into it', plays: null, art: null });
      labels.textContent = '';
      if (!list.length) { note(labels, 'No matching label found.', 'merge-empty'); return; }
      list.forEach(function (item) {
        var li = el('li', 'merge-result');
        li.tabIndex = 0;
        li.setAttribute('role', 'option');
        var text = el('div', 'merge-result-text');
        text.appendChild(el('strong', '', item.label));
        text.appendChild(el('span', '', (item.sub || '') + (item.plays != null ? ' · ' + Number(item.plays).toLocaleString() + (Number(item.plays) === 1 ? ' play' : ' plays') : '')));
        li.appendChild(art(item.art));
        li.appendChild(text);
        li.addEventListener('click', function () { pick(item); });
        li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(item); } });
        labels.appendChild(li);
      });
    } catch (err) {
      if (mine === seq) note(labels, 'Search failed: ' + (err && err.message ? err.message : err), 'merge-error');
    }
  }

  // Step 2: the releases to check, then each one in turn.
  async function pick(item) {
    var mine = ++seq;
    target = item;
    targetInput.value = String(item.id);
    dlg.querySelector('[data-ed-name]').textContent = item.label;
    step('check');
    note(rows, 'Listing the releases…', 'merge-empty');
    progress.textContent = '';
    checking = true; sync();
    var data;
    try {
      var res = await fetch('/label/' + lid + '/editions?target=' + encodeURIComponent(item.id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      data = await res.json();
      if (!data || data.ok !== true) throw new Error((data && data.error) || 'HTTP ' + res.status);
    } catch (err) {
      if (mine === seq) { note(rows, (err && err.message ? err.message : String(err)), 'merge-error'); checking = false; sync(); }
      return;
    }
    if (mine !== seq) return;
    var skipped = [];
    if (data.already) skipped.push(data.already + ' already on ' + item.label);
    if (data.no_mbid) skipped.push(data.no_mbid + ' without a MusicBrainz ID');
    var extra = skipped.length ? ' (' + skipped.join(', ') + ', left as they are)' : '';
    rows.textContent = '';
    if (!data.releases.length) { note(rows, 'No release to check' + extra + '.', 'merge-empty'); checking = false; sync(); return; }
    var items = data.releases.map(function (r) {
      var li = el('li', 'merge-result edition-row');
      var text = el('div', 'merge-result-text');
      var title = el('strong'); var a = el('a', '', r.title); a.href = r.href; a.target = '_blank'; title.appendChild(a);
      text.appendChild(title);
      text.appendChild(el('span', '', r.artist));
      var status = el('span', 'edition-status', 'Waiting…');
      text.appendChild(status);
      var cb = el('input', 'merge-check');   // ticked once an edition is found; stays disabled without one
      cb.type = 'checkbox'; cb.disabled = true;
      cb.setAttribute('aria-label', 'Switch ' + r.title);
      cb.addEventListener('change', sync);
      li.appendChild(cb);
      li.appendChild(art(r.art));
      li.appendChild(text);
      rows.appendChild(li);
      return { r: r, li: li, status: status, cb: cb };
    });
    var found = 0;
    for (var i = 0; i < items.length; i++) {
      if (mine !== seq) return;
      progress.textContent = 'Checking ' + (i + 1) + ' of ' + items.length + ' on MusicBrainz…' + extra;
      var it = items[i];
      it.status.textContent = 'Looking on MusicBrainz…';
      var out = null;
      for (var attempt = 0; attempt < 6 && mine === seq; attempt++) {
        try {
          var body = new FormData();
          body.append('_csrf', csrf); body.append('release_id', String(it.r.id)); body.append('target', String(item.id));
          var resp = await fetch('/label/' + lid + '/editions/find', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
          out = await resp.json();
        } catch (err) { out = { ok: false, error: err && err.message ? err.message : String(err) }; }
        if (out && out.ok) break;
        if (!(out && out.backoff)) break;
        it.status.textContent = 'No answer from MusicBrainz, trying again in a few seconds…';
        await new Promise(function (r) { setTimeout(r, 8000); });
      }
      if (mine !== seq) return;
      it.status.textContent = '';
      if (out && out.ok && out.status === 'found') {
        found++;
        it.cb.name = 'switch[' + it.r.id + ']'; it.cb.value = out.edition.mbid; it.cb.disabled = false; it.cb.checked = true;
        it.li.classList.add('edition-found');
        it.li.addEventListener('click', function (e) { if (e.target.closest('a, input')) return; var c = this.querySelector('input'); c.checked = !c.checked; sync(); });
        it.status.appendChild(document.createTextNode((out.current ? about(out.current) : 'current edition') + ' → '));
        var link = el('a', '', about(out.edition));
        link.href = 'https://musicbrainz.org/release/' + out.edition.mbid; link.target = '_blank'; link.rel = 'noopener noreferrer';
        it.status.appendChild(link);
        if (out.note) it.li.querySelector('.merge-result-text').appendChild(el('span', 'edition-note', out.note));
      } else {
        it.li.classList.add('edition-none');
        it.status.textContent = out && out.ok ? (out.note || 'No edition found.') : 'Check failed: ' + ((out && out.error) || 'unknown error');
      }
      sync();
    }
    checking = false;
    progress.textContent = found + ' of ' + items.length + ' ' + (items.length === 1 ? 'release has' : 'releases have') + ' an edition on ' + item.label + extra + '. Untick the ones to keep as they are.';
    sync();
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-editions-open]'), function (b) {
    b.addEventListener('click', function () {
      seq++; checking = false; target = null; targetInput.value = '';
      rows.textContent = ''; search.value = '';
      step('pick'); sync();
      dlg.showModal();
      searchLabels();
      search.focus();
    });
  });
  dlg.querySelector('[data-ed-change]').addEventListener('click', function () { seq++; checking = false; rows.textContent = ''; step('pick'); sync(); searchLabels(); search.focus(); });
  dlg.querySelector('[data-ed-cancel]').addEventListener('click', function () { seq++; dlg.close(); });
  dlg.addEventListener('close', function () { seq++; });
  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(searchLabels, 250); });
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  form.addEventListener('submit', function (e) {
    var n = rows.querySelectorAll('input[type=checkbox]:checked').length;
    if (!n || !target) { e.preventDefault(); return; }
    if (!window.confirm('Switch ' + n + ' ' + (n === 1 ? 'release' : 'releases') + ' to ' + (n === 1 ? 'its edition' : 'their editions') + ' on "' + target.label + '"?\n\nEach gets the MusicBrainz ID of the edition shown, as with Edit › MBID, for every account on this server.')) e.preventDefault();
  });
})();
</script>
