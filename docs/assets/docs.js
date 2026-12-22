/* Earlog documentation: the phone menu, the "On this page" list, anchors on headings, the compact bar, and copy buttons on code. */
(function () {
  document.documentElement.classList.remove('no-js');

  // Phone menu: the ☰ button opens the sidebar; a link, the backdrop or Escape closes it.
  var button = document.querySelector('[data-menu]');
  function close() { document.body.classList.remove('nav-open'); if (button) button.setAttribute('aria-expanded', 'false'); }
  if (button) {
    button.addEventListener('click', function () {
      var open = document.body.classList.toggle('nav-open');
      button.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  document.addEventListener('click', function (e) {
    if (!document.body.classList.contains('nav-open')) return;
    if (e.target.closest('.sidebar a') || (!e.target.closest('.sidebar') && !e.target.closest('[data-menu]'))) close();
  });

  // Anchors on headings, and the "On this page" list built from the h2s.
  var content = document.querySelector('.content');
  var toc = document.querySelector('[data-toc]');
  if (!content) return;
  var headings = Array.prototype.slice.call(content.querySelectorAll('h2[id], h3[id]'));
  headings.forEach(function (h) {
    var a = document.createElement('a');
    a.className = 'anchor';
    a.href = '#' + h.id;
    a.textContent = '#';
    a.setAttribute('aria-label', 'Link to this section');
    h.appendChild(a);
  });
  var h2s = headings.filter(function (h) { return h.tagName === 'H2'; });
  if (toc && h2s.length > 1) {
    var title = document.createElement('div');
    title.className = 'toc-title';
    title.textContent = 'On this page';
    toc.appendChild(title);
    var links = {};
    h2s.forEach(function (h) {
      var a = document.createElement('a');
      a.href = '#' + h.id;
      a.textContent = h.firstChild.textContent.trim();
      toc.appendChild(a);
      links[h.id] = a;
    });
    if ('IntersectionObserver' in window) {
      var visible = {};
      var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) { visible[e.target.id] = e.isIntersecting; });
        var current = null;
        for (var i = 0; i < h2s.length; i++) {
          if (visible[h2s[i].id]) { current = h2s[i].id; break; }
          if (h2s[i].getBoundingClientRect().top < 0) current = h2s[i].id;
        }
        Object.keys(links).forEach(function (id) { links[id].classList.toggle('is-active', id === current); });
      }, { rootMargin: '0px 0px -70% 0px' });
      h2s.forEach(function (h) { observer.observe(h); });
    }
  }

  // Copy buttons on code blocks.
  if (navigator.clipboard) {
    content.querySelectorAll('pre').forEach(function (pre) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'copy-button';
      b.textContent = 'Copy';
      b.addEventListener('click', function () {
        navigator.clipboard.writeText(pre.querySelector('code') ? pre.querySelector('code').textContent : pre.textContent).then(function () {
          b.textContent = 'Copied';
          setTimeout(function () { b.textContent = 'Copy'; }, 1500);
        });
      });
      pre.appendChild(b);
    });
  }

  // Compact bar: once the page title has scrolled away, the page's title and the section being read stay at the top of the screen
  // (on phones, inside the top bar, which already stays there). The title goes back to the top, the section to its start.
  var h1 = content.querySelector('h1');
  if (h1 && 'IntersectionObserver' in window) {
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var go = function (y) { window.scrollTo({ top: y, behavior: still ? 'auto' : 'smooth' }); };
    var bar = document.createElement('div');
    bar.className = 'page-bar';
    bar.setAttribute('aria-hidden', 'true');   // it repeats the page
    var pageName = document.createElement('button');
    pageName.type = 'button'; pageName.tabIndex = -1; pageName.className = 'page-bar-title';
    pageName.textContent = h1.textContent.trim();
    var section = document.createElement('button');
    section.type = 'button'; section.tabIndex = -1; section.className = 'page-bar-section'; section.hidden = true;
    bar.appendChild(pageName); bar.appendChild(section);
    var topbar = document.querySelector('.topbar');
    var phone = window.matchMedia('(max-width: 860px)');
    var place = function () { (phone.matches && topbar ? topbar : document.body).appendChild(bar); };
    place();
    if (phone.addEventListener) phone.addEventListener('change', place);
    var sections = Array.prototype.slice.call(content.querySelectorAll('h2'));
    var currentH2 = null;
    var edge = function () { return phone.matches && topbar ? topbar.getBoundingClientRect().bottom : bar.offsetHeight; };
    var update = function () {
      var line = edge() + 30, found = null;   // a heading reached by a link stops just below the bar (scroll-padding-top)
      sections.forEach(function (h) { if (h.getBoundingClientRect().top <= line) found = h; });
      currentH2 = found;
      section.hidden = !found;
      if (found) section.textContent = found.firstChild.textContent.trim();
    };
    var ticking = false;
    window.addEventListener('scroll', function () {
      if (ticking || !document.body.classList.contains('page-bar-on')) return;
      ticking = true;
      requestAnimationFrame(function () { ticking = false; update(); });
    }, { passive: true });
    new IntersectionObserver(function (entries) {
      var gone = !entries[0].isIntersecting && entries[0].boundingClientRect.top < 0;
      document.body.classList.toggle('page-bar-on', gone);
      if (gone) update();
    }).observe(h1);
    pageName.addEventListener('click', function () { go(0); });
    section.addEventListener('click', function () {
      if (currentH2) go(window.scrollY + currentH2.getBoundingClientRect().top - edge() - 12);
    });
  }

  // Tables scroll sideways on narrow screens.
  content.querySelectorAll('table').forEach(function (t) {
    if (t.parentElement.classList.contains('table-wrap')) return;
    var w = document.createElement('div');
    w.className = 'table-wrap';
    t.parentNode.insertBefore(w, t);
    w.appendChild(t);
  });
})();
