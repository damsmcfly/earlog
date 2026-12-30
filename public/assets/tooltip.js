/* Instant tooltip for the day squares / bars (pixel grid, year to year) and the action buttons of artist, release and track pages,
 * shown on hover and on keyboard focus.
 * Reads from the element: data-tip (date), data-n (scrobbles) and, on a milestone day, data-tip-milestone, data-tip-extra
 * (artist - track) and data-tip-art (cover). It follows the pointer over .y2y-day bars and the month bands of the all-time
 * growth chart (there data-tip-extra is "N artists · N albums · N tracks"), and shows the artist badges (data-tip only, see
 * app/Services/ArtistBadges.php); no native title delay. Loaded on every signed-in page by layout.php. */
(function () {
  'use strict';
  var tip = null;
  var current = null;
  // The hour/day/month bar charts (.vbar-area) have a pure CSS tooltip of their own.
  var SEL = '[data-tip]:not(.vbar-area)';
  // The texts are in the page's language: earlogT() / earlogTn() (layout.php).

  function build() {
    tip = document.createElement('div');
    tip.className = 'tip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.appendChild(tip);
  }

  function line(cls, text) {
    var n = document.createElement('div');
    n.className = cls;
    n.textContent = text;
    return n;
  }

  // The text lines go in a column of their own; on a milestone day with a cover, the cover sits in a column on their left.
  function fill(el) {
    tip.textContent = '';
    tip.classList.toggle('tip-line', !!el.closest('.artist-badges'));   // badge tooltips stay on one line
    tip.classList.toggle('tip-action', !!el.closest('.entity-actions'));   // page buttons: a short explanation, wrapped
    var art = el.getAttribute('data-tip-art');
    var hasArt = !!(art && /^\/artwork\//.test(art));
    tip.classList.toggle('tip-has-art', hasArt);
    if (hasArt) {
      var img = document.createElement('img');
      img.className = 'tip-art';
      img.alt = '';
      img.src = art;
      tip.appendChild(img);
    }
    var body = document.createElement('div');
    body.className = 'tip-body';
    body.appendChild(line('tip-date', el.getAttribute('data-tip') || ''));
    var n = el.getAttribute('data-n');
    if (n !== null) {
      var v = Number(n);
      body.appendChild(line('tip-count', earlogTn(v, '{n} listen', '{n} listens')));
    }
    var ms = el.getAttribute('data-tip-milestone');
    if (ms) body.appendChild(line('tip-milestone', earlogT('Milestone {n}', { n: ms })));
    var extra = el.getAttribute('data-tip-extra');
    if (extra) body.appendChild(line('tip-extra', extra));
    tip.appendChild(body);
  }

  function place(x, y) {
    var w = tip.offsetWidth, h = tip.offsetHeight;
    var left = x + 14, top = y + 16;
    if (left + w > window.innerWidth - 8) left = Math.max(8, x - w - 14);
    if (top + h > window.innerHeight - 8) top = Math.max(8, y - h - 14);
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  }

  function show(el, x, y) {
    if (!tip) build();
    // A window opened with showModal() is drawn above the whole page, the tooltip too: inside one, the tooltip goes in it.
    var host = el.closest('dialog[open]') || document.body;
    if (tip.parentNode !== host) host.appendChild(tip);
    if (current !== el) { fill(el); current = el; }
    tip.hidden = false;
    place(x, y);
  }

  // In the mobile Actions menu the icon buttons show their text, so no tooltip there.
  function inMobileMenu(el) {
    return !!el.closest('.entity-menu') && window.matchMedia('(max-width: 620px)').matches;
  }

  function hide() {
    if (tip) tip.hidden = true;
    current = null;
  }

  document.addEventListener('pointerover', function (e) {
    var el = e.target.closest ? e.target.closest(SEL) : null;
    if (el && inMobileMenu(el)) el = null;
    if (el) show(el, e.clientX, e.clientY);
  });
  document.addEventListener('pointermove', function (e) {
    if (!current || !tip || tip.hidden) return;
    // Away from its element (a tooltip shown on focus, e.g. when a window gives the focus back to the button that opened it): gone.
    if (!current.contains(e.target)) { hide(); return; }
    place(e.clientX, e.clientY);
  });
  // A click (opening a window…) ends the tooltip. A touch has no hover: inside [data-tip-touch] (the small chart of listening over
  // time) a tap shows the tooltip of what it touches instead, and keeps it until the next tap or a scroll.
  var touchHeld = false;
  document.addEventListener('pointerdown', function (e) {
    var el = e.pointerType !== 'mouse' && e.target.closest && e.target.closest('[data-tip-touch]') ? e.target.closest(SEL) : null;
    touchHeld = !!el;
    if (el) show(el, e.clientX, e.clientY); else hide();
  });
  document.addEventListener('pointerout', function (e) {
    if (touchHeld && e.pointerType !== 'mouse') return;
    var el = e.target.closest ? e.target.closest(SEL) : null;
    if (el && el === current && !(e.relatedTarget && el.contains(e.relatedTarget))) hide();
  });
  document.addEventListener('focusin', function (e) {
    var el = e.target.closest ? e.target.closest(SEL) : null;
    if (!el || inMobileMenu(el)) return;
    // Keyboard focus only: not the focus a closing window gives back to its button, nor a mouse click.
    try { if (!e.target.matches(':focus-visible')) return; } catch (err) { /* old browser: show it */ }
    var r = el.getBoundingClientRect();
    show(el, r.left, r.bottom);
  });
  document.addEventListener('focusout', hide);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
  window.addEventListener('scroll', hide, true);

  // Give screen readers the same text as the tooltip (artist badges carry their own aria-label).
  Array.prototype.forEach.call(document.querySelectorAll('[data-tip][data-n]'), function (el) {
    var n = Number(el.getAttribute('data-n') || 0);
    el.setAttribute('aria-label', el.getAttribute('data-tip') + ': ' + n.toLocaleString('en-US') + (n === 1 ? ' listen' : ' listens'));
  });
})();
