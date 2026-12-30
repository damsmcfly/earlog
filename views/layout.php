<?php
/** @var string $title */
/** @var string $content */
/** @var string|null $pageTitle  tab title, when it differs from $title (which also picks the active menu entry) */
$error = flash('error');
$errorHtml = flash('error_html');   // an error built as HTML by the app itself (names escaped), e.g. with a link
$success = flash('success');
$owner = profile_owner();            // the profile shown (null outside one, e.g. settings)
$inShell = $user || $owner !== null; // visitors see a profile with the full menu too
$ownView = can_edit();               // false for a visitor: no editing controls (body.read-only hides the selection columns)
?><!doctype html>
<html lang="<?= e(\App\I18n::lang()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="<?= e(page_scheme()) ?>">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e(t($pageTitle ?? $title)) ?> - Earlog</title>
  <link rel="icon" href="<?= e(tab_icon()) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
  <?php if (\App\I18n::lang() !== 'en'): /* words the stylesheet writes (content:), in the page's language */ ?><style>:root{--t-last-played:<?= css_string(t('Last played ')) ?>;--t-colon:<?= css_string(t(':')) ?>}</style><?php endif; ?>
  <?php $jsStrings = \App\I18n::forScripts(); /* the texts scripts write: window.earlogText holds their translations (English text =>
     translation, of the texts listed in app/lang/scripts.php); window.earlogLang its locale and plural rule; earlogT(text, vars),
     earlogTn(n, one, many, vars) (the language's plural rule, numbers written the language's way) and earlogNum(n, options) (a number
     the language's way: Intl options). Here, not in app.js (deferred), so the scripts of the page's windows can use them as they run. */ ?>
  <script><?php if ($jsStrings !== []): ?>window.earlogText = <?= json_encode($jsStrings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
<?php endif; ?>window.earlogLang = <?= json_encode(\App\I18n::scriptSettings(), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
window.earlogNum = function (n, options) { return Number(n).toLocaleString(earlogLang.locale, options); };
window.earlogT = function (s, vars) {
  var out = (window.earlogText || {})[s] || s;
  return out.replace(/\{(\w+)\}/g, function (m, k) { return vars && vars[k] !== undefined ? String(vars[k]) : m; });
};
window.earlogTn = function (n, one, many, vars) {
  var v = Object.assign({ n: earlogNum(n) }, vars || {});
  return earlogT((earlogLang.plural === 'zero-one' ? Math.abs(n) < 2 : n === 1) ? one : many, v);
};
</script>
  <?php if (($themeCss = user_theme_css()) !== ''): ?><style id="user-theme"><?= $themeCss /* only validated colours and lengths (App\Services\Theme) */ ?></style><?php endif; ?>
</head>
<body<?= $ownView ? '' : ' class="read-only"' ?>>
<?php if ($inShell): ?>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <button class="nav-close" type="button" data-nav-close aria-label="<?= e(t('Close the menu')) ?>">✕</button>
    <a class="brand" href="<?= e(purl('/')) ?>"><?= brand_mark() ?><span>ear<span class="brand-light">log</span></span></a>
    <?php if ($owner !== null && !$ownView && empty($owner['solo'])): ?>   <?php /* not on a single-account server: no name shown there */ ?>
    <div class="profile-of"><?= t('Profile of {name}', ['name' => '<strong>' . e($owner['username']) . '</strong>']) ?></div>
    <?php endif; ?>
    <?php
      $nav = $nav ?? '';   // set by the timeline pages to say which of their menu entries is the current one
      $libraryActive = in_array($title, ['My Library', 'Artist', 'Release', 'Track', 'Label'], true);
      $historyActive = $title === 'Listening history' || $nav === 'years';   // the period pages (all-time, year, month, day) are the listening history
    ?>
    <div class="nav-label"><?= e(t('LIBRARY')) ?></div>
    <nav>
      <a class="<?= $title === 'Overview' ? 'active' : '' ?>" href="<?= e(purl('/')) ?>"><span>▦</span> <?= e(t('Overview')) ?></a>
      <a class="<?= $historyActive ? 'active' : '' ?>" href="<?= e(purl('/today.html')) ?>"><span>◷</span> <?= e(t('Listening history')) ?></a>
      <a class="<?= $libraryActive ? 'active' : '' ?>" href="<?= e(purl('/library')) ?>"><span>♬</span> <?= e(t($ownView ? 'My Library' : 'Library')) ?></a>
    </nav>
    <div class="nav-label nav-bottom-label"><?= e(t('HIGHLIGHTS')) ?></div>
    <nav>
      <a class="<?= $nav === 'top' ? 'active' : '' ?>" href="<?= e(purl('/top.html')) ?>"><span>★</span> <?= e(t('Top')) ?></a>
      <a class="<?= $nav === 'discovery' ? 'active' : '' ?>" href="<?= e(purl('/discovery.html')) ?>"><span>✦</span> <?= e(t('Discovery')) ?></a>
      <a class="<?= in_array($nav, ['nerd', 'monthly', 'pixel', 'y2y', 'race', 'lifespans', 'binges', 'comebacks', 'repeat', 'clock', 'curiosity', 'decades', 'fresh', 'every-year', 'weird'], true) ? 'active' : '' ?>" href="<?= e(purl('/nerd-corner.html')) ?>"><span>◈</span> <?= e(t('Nerd corner')) ?></a>
    </nav>
    <?php $searchValue = $title === 'Listening history' ? e((string)($_GET['q'] ?? '')) : ''; ?>
    <form class="topbar-search sidebar-search" method="get" action="<?= e(purl('/history')) ?>" role="search">   <!-- mobile only: the top-bar search is hidden there -->
      <input type="search" name="q" value="<?= $searchValue ?>" placeholder="<?= e(your_t('Search your listens…')) ?>" aria-label="<?= e(your_t('Search your listens')) ?>" autocomplete="off">
      <button type="submit" aria-label="<?= e(t('Search')) ?>">⌕</button>
    </form>
    <?php if ($user): ?>
    <div class="nav-label nav-bottom-label"><?= e(t('ACCOUNT')) ?></div>
    <nav>
      <?php if (!$ownView && $owner !== null): ?><a href="/u/<?= e(rawurlencode((string)$user['username'])) ?>/"><span>☺</span> <?= e(t('My profile')) ?></a><?php endif; ?>
      <a class="<?= $title === 'Settings' ? 'active' : '' ?>" href="/settings"><span>⚙</span> <?= e(t('Settings')) ?></a>
      <a href="/docs/" target="_blank" rel="noopener"><span>?</span> <?= e(t('Help')) ?></a>
    </nav>
    <?php endif; ?>
    <div class="sidebar-foot">   <!-- pinned to the bottom of the sidebar, with or without the signed-in user -->
    <?php if ($user): ?>
    <div class="sidebar-user">
      <div class="avatar"><?= e(strtoupper(substr($user['username'],0,1))) ?></div>
      <div class="user-meta">
        <strong><?= e($user['username']) ?></strong>
        <small><?= e($user['email']) ?></small>
      </div>
      <form method="post" action="/logout">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="logout" title="<?= e(t('Sign out')) ?>">↗</button>
      </form>
    </div>
    <?php elseif (!login_hidden()): ?>
    <div class="sidebar-user sidebar-signin">   <!-- visitors: in place of the user block, just above the version -->
      <div class="avatar" aria-hidden="true">
        <svg class="avatar-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="8.5" r="3.75"/>
          <path d="M4.75 20c.9-3.6 3.75-5.75 7.25-5.75s6.35 2.15 7.25 5.75"/>
        </svg>
      </div>
      <a class="signin-link" href="/login"><?= e(t('Sign in')) ?></a>
    </div>
    <?php endif; ?>
    <?php if (!$user && $owner !== null): $visitorTheme = visitor_theme(); ?>
    <div class="visitor-theme">   <!-- visitors: try the ready-made themes; kept in a cookie of their browser only -->
      <label for="visitor-theme"><?= e(t('Theme')) ?></label>
      <select id="visitor-theme" data-visitor-theme>
        <option value=""<?= $visitorTheme === '' ? ' selected' : '' ?>><?= e(t('This profile\'s theme')) ?></option>
        <option value="<?= e(\App\Services\Theme::VISITOR_ORIGINAL) ?>"<?= $visitorTheme === \App\Services\Theme::VISITOR_ORIGINAL ? ' selected' : '' ?>><?= e(t('Earlog (original, dark)')) ?></option>
        <?php foreach (['dark' => t('Dark'), 'light' => t('Light')] as $sc => $label): ?>
        <optgroup label="<?= e($label) ?>">
          <?php foreach (\App\Services\Theme::presets() as $pname => $pr): if ($pr['scheme'] !== $sc) continue; ?>
          <option value="<?= e($pname) ?>"<?= $visitorTheme === $pname ? ' selected' : '' ?>><?= e($pname) ?></option>
          <?php endforeach; ?>
        </optgroup>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <?php if ($user && ($update = \App\Services\UpdateCheck::available()) !== null): ?>
    <a class="update-button" href="<?= e($update['url']) ?>" target="_blank" rel="noopener" title="<?= e(t('What is new, and how to update')) ?>"<?= trim($update['notes']) !== '' ? ' data-release-open' : '' ?>><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 16.5v-9M8 11l4-4 4 4"/></svg><?= e(t('earlog {version} is out', ['version' => $update['version']])) ?></a>
    <?php if (trim($update['notes']) !== '') require __DIR__ . '/partials/release-modal.php'; ?>
    <?php endif; ?>
    <div class="sidebar-version">v<?= e(\App\Config::VERSION) ?> · <a class="source-link" href="<?= e(\App\Config::sourceUrl()) ?>" target="_blank" rel="noopener" title="<?= e(t('Earlog\'s source code (AGPL v3)')) ?>"><svg viewBox="0 0 16 16" width="12" height="12" aria-hidden="true" fill="currentColor"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.013 8.013 0 0016 8c0-4.42-3.58-8-8-8z"/></svg><?= e(t('Source')) ?></a></div>
    </div>
  </aside>
  <div class="nav-backdrop" data-nav-close hidden></div>
  <main class="main">
    <header class="topbar">
      <button class="nav-toggle" type="button" data-nav-toggle aria-controls="sidebar" aria-expanded="false" aria-label="<?= e(t('Open the menu')) ?>">☰</button>
      <a class="mobile-brand" href="<?= e(purl('/')) ?>"><?= brand_mark() ?><span>ear<span class="brand-light">log</span></span></a>
      <?php
      // Filled here when something plays, so the strip is part of the first paint (on phones it sits above the page: filled later by
      // now-playing.js, it would push everything down). The script then keeps it up to date.
      $npUid = (int)($owner['id'] ?? $user['id'] ?? 0);
      try { $np = $npUid > 0 ? now_playing_for(\App\Database\Database::connection(), $npUid) : null; } catch (Throwable $e) { $np = null; }
      $npArt = $np !== null && is_string($np['artwork_url'] ?? null) && str_starts_with($np['artwork_url'], '/artwork/') ? $np['artwork_url'] : null;
      $npMeta = $np !== null ? (string)$np['artist_name'] . (!empty($np['release_name']) ? ' · ' . $np['release_name'] : '') : '';
      ?>
      <div class="topbar-playing" data-now-playing data-url="<?= e(profile_base() . '/now-playing') ?>"<?= $np === null ? ' hidden' : ' title="' . e($np['track_name'] . ' — ' . $npMeta) . '"' ?>>
        <div class="np-art"><?= $npArt !== null ? '<img src="' . e($npArt) . '" alt="">' : '<span>♫</span>' ?></div>
        <div class="np-text"><span class="np-title"><?= e((string)($np['track_name'] ?? '')) ?></span><span class="np-meta"><?= e($npMeta) ?></span></div>
        <span class="live-pill"><?= e(t('LIVE')) ?></span>
      </div>
      <form class="topbar-search topbar-search-main" method="get" action="<?= e(purl('/history')) ?>" role="search">
        <input type="search" name="q" value="<?= $searchValue ?>" placeholder="<?= e(your_t('Search your listens…') . '  ( / )') ?>" aria-label="<?= e(your_t('Search your listens')) ?>" autocomplete="off">
        <button type="submit" aria-label="<?= e(t('Search')) ?>">⌕</button>
      </form>
    </header>
    <section class="content">
      <?php if ($error): ?><div class="notice error"><?= nl2br(e($error)) ?></div><?php endif; ?>
      <?php if ($errorHtml): ?><div class="notice error"><?= $errorHtml ?></div><?php endif; ?>
      <?php if ($success): ?><div class="notice success"><?= nl2br(e($success)) ?></div><?php endif; ?>
      <?= $content ?>
    </section>
  </main>
</div>
<?php else: ?>
<main class="auth-shell">
  <?php if ($error): ?><div class="notice error"><?= nl2br(e($error)) ?></div><?php endif; ?>
  <?php if ($success): ?><div class="notice success"><?= nl2br(e($success)) ?></div><?php endif; ?>
  <?= $content ?>
</main>
<?php endif; ?>
<script src="<?= e(asset('app.js')) ?>" defer></script>
<?php if ($inShell): ?><script src="<?= e(asset('now-playing.js')) ?>" defer></script><script src="<?= e(asset('tooltip.js')) ?>" defer></script><?php endif; ?>
</body></html>
