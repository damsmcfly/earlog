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

  // Colours in the examples: JSON (a code block that starts with { or [) and the code blocks marked lang-shell, lang-python,
  // lang-js, lang-php, lang-html, lang-ini, lang-cron, lang-powershell or lang-cmd. Each language is a list of [pattern, kind]; the first that matches at a place wins. Only spans
  // are added: the text, and what the Copy button copies, stay the same.
  var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); };
  var str = /"(?:\\.|[^"\\\n])*"|'(?:\\.|[^'\\\n])*'/;
  var num = /\b\d+(?:\.\d+)?\b/;
  var punct = /[{}\[\]();,]/;
  var langs = {
    json: [[/"(?:\\.|[^"\\])*"(?=\s*:)/, 'key'], [/"(?:\\.|[^"\\])*"/, 'string'], [/\b(?:true|false|null)\b/, 'literal'],
      [/-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/, 'number'], [/[{}\[\],:]/, 'punct']],
    shell: [[/#.*/, 'comment'], [str, 'string'], [/^\s*[\w.\/][\w.\/-]*/, 'keyword'], [/\s-{1,2}[\w-]+/, 'attr'], [/\\$/, 'punct']],
    python: [[/#.*/, 'comment'], [str, 'string'],
      [/\b(?:import|from|as|def|return|for|in|if|elif|else|while|with|not|and|or|print)\b/, 'keyword'],
      [/\b(?:True|False|None)\b/, 'literal'], [num, 'number'], [punct, 'punct']],
    js: [[/\/\/.*/, 'comment'], [str, 'string'], [/`(?:\\.|[^`\\])*`/, 'string'],
      [/\b(?:const|let|var|await|async|function|return|for|of|in|if|else|new)\b/, 'keyword'],
      [/\b(?:true|false|null|undefined)\b/, 'literal'], [num, 'number'], [/=>/, 'keyword'], [punct, 'punct']],
    php: [[/\/\/.*/, 'comment'], [/<\?php|\?>/, 'keyword'], [str, 'string'], [/\$\w+/, 'variable'],
      [/\b(?:foreach|as|echo|function|return|if|else|new|true|false|null)\b/, 'keyword'], [num, 'number'], [/=>/, 'keyword'],
      [punct, 'punct']],
    html: [[/<!--[\s\S]*?-->/, 'comment'], [/<\/?[A-Za-z][\w-]*|\/?>/, 'tag'], [/[\w-]+(?==)/, 'attr'], [str, 'string']],
    // Settings (NAME = value), a crontab (the five time fields, then the command), Windows PowerShell and cmd.
    ini: [[/^\s*[;#].*/, 'comment'], [/^\s*[\w.]+(?=\s*=)/, 'key'], [str, 'string'], [/=/, 'punct']],
    cron: [[/#.*/, 'comment'], [/^(?:\S+[ \t]+){4}\S+/, 'number'], [/(?<!\.)\bphp\b/, 'keyword'], [/\s-{1,2}[\w-]+/, 'attr']],
    powershell: [[/#.*/, 'comment'], [str, 'string'], [/\$\w+/, 'variable'], [/\b[A-Z][a-z]+-[A-Za-z]+\b/, 'keyword'],
      [/\s-[A-Za-z]+/, 'attr']],
    cmd: [[str, 'string'], [/^\s*\w+/, 'keyword'], [/\s\/\w+/, 'attr']],
  };
  var paint = function (text, rules) {
    var re = new RegExp(rules.map(function (r) { return '(' + r[0].source + ')'; }).join('|'), 'gm');
    var html = '', last = 0, m;
    while ((m = re.exec(text)) !== null) {
      if (m[0] === '') { re.lastIndex++; continue; }
      html += esc(text.slice(last, m.index));
      for (var i = 1; i < m.length; i++) {
        if (m[i] !== undefined) { html += '<span class="tok-' + rules[i - 1][1] + '">' + esc(m[i]) + '</span>'; break; }
      }
      last = re.lastIndex;
    }
    return html + esc(text.slice(last));
  };
  // A web page: its tags, with the JavaScript of its <script> in JavaScript's colours.
  var paintHtml = function (text) {
    var re = /(<script[^>]*>)([\s\S]*?)(<\/script>)/g, html = '', last = 0, m;
    while ((m = re.exec(text)) !== null) {
      html += paint(text.slice(last, m.index) + m[1], langs.html) + paint(m[2], langs.js) + paint(m[3], langs.html);
      last = re.lastIndex;
    }
    return html + paint(text.slice(last), langs.html);
  };
  content.querySelectorAll('pre code').forEach(function (code) {
    var text = code.textContent;
    var lang = (code.className.match(/\blang-(\w+)/) || [])[1] || (/^\s*[{\[]/.test(text) ? 'json' : null);
    if (lang === 'html') code.innerHTML = paintHtml(text);
    else if (lang && langs[lang]) code.innerHTML = paint(text, langs[lang]);
  });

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
