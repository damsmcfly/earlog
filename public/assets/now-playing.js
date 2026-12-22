/* Now Playing in the top bar of every page: polls /now-playing, shows the track with its cover, hides itself when nothing plays.
 * Polls every 15 s (every 3 s while the cover of the track is still being fetched) and again when the tab becomes visible.
 * Fires "earlog:now-playing" on the document when the track changes (the Overview refreshes its recent listens on it). */
(function () {
  'use strict';
  var box = document.querySelector('[data-now-playing]');
  if (!box) return;
  var art = box.querySelector('.np-art');
  var title = box.querySelector('.np-title');
  var meta = box.querySelector('.np-meta');
  var timer = null;
  var lastKey = null;

  function render(p) {
    if (!p) { box.hidden = true; return; }
    box.hidden = false;
    title.textContent = p.track_name || '';
    meta.textContent = (p.artist_name || '') + (p.release_name ? ' \u00B7 ' + p.release_name : '');
    box.title = title.textContent + ' \u2014 ' + meta.textContent;
    var img = art.querySelector('img');
    if (p.artwork_url && /^\/artwork\//.test(p.artwork_url)) {
      if (!img) { art.textContent = ''; img = document.createElement('img'); img.alt = ''; art.appendChild(img); }
      if (img.getAttribute('src') !== p.artwork_url) img.setAttribute('src', p.artwork_url);
    } else if (img || !art.textContent.trim()) {
      art.textContent = '\u266B';
    }
  }

  async function poll() {
    var next = 15000;
    try {
      var res = await fetch(box.getAttribute('data-url'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = await res.json();
      if (!res.ok || !data || data.ok !== true) throw new Error('HTTP ' + res.status);
      render(data.playing);
      var key = data.playing ? [data.playing.track_name, data.playing.artist_name, data.playing.release_name].join('|') : '';
      if (lastKey !== null && key !== lastKey) document.dispatchEvent(new CustomEvent('earlog:now-playing', { detail: data.playing }));
      lastKey = key;
      // The cover is fetched in the background right after the scrobble: check often until it shows up.
      if (data.playing && !data.playing.artwork_url) next = 3000;
    } catch (e) {
      next = 30000;   // cosmetic: just try again later
    }
    timer = setTimeout(poll, next);
  }

  document.addEventListener('visibilitychange', function () {
    clearTimeout(timer);
    if (!document.hidden) poll();
  });
  poll();
})();
