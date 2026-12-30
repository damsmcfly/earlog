<div class="page-heading" data-mini-bar="title">
  <div>
    <p class="eyebrow"><?= e(your_t('YOUR LISTENING SPACE')) ?></p>
    <h1><?= e(t('Overview')) ?></h1>
    <?php if (can_edit()): ?><p class="muted"><?= e(t('A quiet look at what you\'ve been listening to.')) ?></p><?php endif; ?>
  </div>
  <a class="button subtle" href="<?= e(purl('/today.html')) ?>"><?= e(t('View history')) ?> <span>→</span></a>
</div>
<div class="stat-grid">
  <a class="stat-card stat-listens" href="<?= e(purl('/all-time.html')) ?>">
    <span><?= e(t('Total listens')) ?></span>
    <strong><?= num($total) ?></strong>
    <small><?= e(t('Recorded listens')) ?></small>
  </a>
  <a class="stat-card stat-artists" href="<?= e(purl('/artists')) ?>">
    <span><?= e(t('Artists')) ?></span>
    <strong><?= num($artists) ?></strong>
    <small><?= e(t('Distinct artists')) ?></small>
  </a>
  <a class="stat-card stat-releases" href="<?= e(purl('/releases')) ?>">
    <span><?= e(t('Releases')) ?></span>
    <strong><?= num($releases) ?></strong>
    <small><?= e(t('Distinct releases')) ?></small>
  </a>
  <a class="stat-card stat-tracks" href="<?= e(purl('/tracks')) ?>">
    <span><?= e(t('Tracks')) ?></span>
    <strong><?= num($tracks) ?></strong>
    <small><?= e(t('Distinct tracks')) ?></small>
  </a>
  <a class="stat-card stat-labels" href="<?= e(purl('/labels')) ?>">
    <span><?= e(t('Labels')) ?></span>
    <strong><?= num((int)($labelCount ?? 0)) ?></strong>
    <small><?= e(t('Distinct labels')) ?></small>
  </a>
</div>
<?php if ($total > 0): $st = $days['stats']; ?>
<div class="ov-stats">
  <a class="ov-stat" href="<?= e(purl('/' . $st['monthKey'] . '.html')) ?>" title="<?= e(t('This month\'s listens')) ?>">
    <span><?= e(t('This month')) ?></span>
    <strong><?= num($st['month']) ?></strong>
    <?php $diff = $st['month'] - $st['prevToDate']; ?>
    <small class="<?= $diff >= 0 ? 'ov-up' : 'ov-down' ?>"><?= $diff >= 0 ? '▲ +' : '▼ ' ?><?= e(t('{n} vs last month at this point', ['n' => num($diff)])) ?></small>
  </a>
  <?php // the Pixel grid with the current streak highlighted (none going on: the longest one)
  $sFrom = $st['streakFrom'] ?? null; $sTo = $st['streakTo'] ?? null;
  if ($sFrom === null) { $sFrom = $st['longestFrom'] ?? null; $sTo = $st['longestTo'] ?? null; }
  $streakHref = purl('/pixel-grid.html') . ($sFrom !== null && $sTo !== null ? '?from=' . $sFrom . '&to=' . $sTo : ''); ?>
  <a class="ov-stat" href="<?= e($streakHref) ?>" title="<?= e(t(($st['streakFrom'] ?? null) !== null ? 'This streak on the Pixel grid' : 'The longest streak on the Pixel grid')) ?>">
    <span><?= e(t('Listening streak')) ?></span>
    <strong><?= e(tn($st['streak'], '{n} day', '{n} days')) ?></strong>
    <small><?php $longest = tn($st['longest'], '{n} day', '{n} days'); ?><?= e($st['longestTo'] ? t('Longest: {days}, until {date}', ['days' => $longest, 'date' => ldate('M j, Y', strtotime($st['longestTo']))]) : t('Longest: {days}', ['days' => $longest])) ?></small>
  </a>
  <div class="ov-stat ov-stat-linked">
    <a class="ov-stat-cover" href="<?= e(purl('/all-time.html')) ?>" title="<?= e(t('All time')) ?>" aria-label="<?= e(t('Average: all time')) ?>"></a>
    <span><?= e(t('Average')) ?></span>
    <strong><?= e(t('{n} / day', ['n' => num($st['avg'], 1)])) ?></strong>
    <small><?php if ($st['busiest']): ?><?= t('Busiest: {date} ({n})', ['date' => '<a href="' . e(purl('/' . $st['busiest'][0] . '.html')) . '">' . e(ldate('M j, Y', strtotime($st['busiest'][0]))) . '</a>', 'n' => e(num($st['busiest'][1]))]) ?><?php endif; ?></small>
  </div>
  <a class="ov-stat" href="<?= e(purl('/pixel-grid.html')) ?>#milestones" title="<?= e(t('The milestones reached so far')) ?>">
    <span><?= e(t('Next milestone')) ?></span>
    <strong><?= num($st['next']) ?></strong>
    <small><?= e(t('{n} to go', ['n' => num($st['remaining'])])) ?><?= $st['eta'] !== null ? ' · ≈ ' . e($st['etaDate']) : '' ?></small>
  </a>
</div>
<?php endif; ?>
<div class="dashboard-grid">
  <section class="panel">
    <div class="panel-heading">
      <div>
        <h2><?= e(t('Recently played')) ?></h2>
        <p><?= e(your_t('Your latest listens, refreshed automatically')) ?></p>
      </div>
      <a href="<?= e(purl('/today.html')) ?>"><?= e(t('All history')) ?> →</a>
    </div>
    <div data-recent data-url="<?= e(profile_base() . '/recent') ?>"><?php require __DIR__ . '/partials/recent-list.php'; ?></div>
  </section>
  <section class="panel ov-block" data-ov-block="top">
    <div class="panel-heading">
      <div>
        <h2><?= e(t('Top artists')) ?></h2>
        <p><?= e(t('By number of listens')) ?></p>
      </div>
      <a href="<?= e(purl('/artists')) ?>"><?= e(t('Explore')) ?> →</a>
    </div>
    <?php $ovBlock = 'top'; $ovPeriod = $topPeriod; $ovChoices = \App\Services\Dashboard::periods(); require __DIR__ . '/partials/ov-period.php'; ?>
    <div class="ov-body" data-ov-body><?php require __DIR__ . '/partials/ov-top-artists.php'; ?></div>
  </section>
</div>

<?php if ($total > 0): $hm = $days['heatmap']; ?>
<section class="panel ov-heatmap">
  <div class="panel-heading">
    <div>
      <h2><?= e(t('The last 12 months')) ?></h2>
      <p><?= e(tn((int)$hm['total'], '{n} listen', '{n} listens')) ?> · <?= e(t('one square per day')) ?></p>
    </div>
    <a href="<?= e(purl('/pixel-grid.html')) ?>"><?= e(t('Full pixel grid')) ?> →</a>
  </div>
  <div class="ov-heat-wrap">
  <div class="ov-heat-main">
  <div class="px-chart">
    <div class="px-weekdays ov-weekdays" aria-hidden="true"><span><?= e(t('M')) ?></span><span></span><span><?= e(t('W')) ?></span><span></span><span><?= e(t('F')) ?></span><span></span><span><?= e(t('S')) ?></span></div>
    <div class="px-scroll" data-scroll-end>
      <div class="px-labels" style="--weeks:<?= (int)$hm['weeks'] ?>">
        <?php foreach ($hm['monthLabels'] as $l): ?><span class="ov-month-label" style="grid-column:<?= (int)$l['col'] + 1 ?>"><?= e($l['text']) ?></span><?php endforeach; ?>
      </div>
      <div class="px-grid">
        <?php foreach ($hm['cells'] as $c): ?>
          <?php if ($c === null): ?><span class="px px-blank"></span>
          <?php else: ?><a class="px px-<?= $c['ms'] ? 'ms' : (int)$c['shade'] ?>" href="<?= e(purl('/' . $c['date'] . '.html')) ?>"<?= day_cell_attrs($c) ?>></a>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="px-legend"><span><?= e(t('fewer')) ?></span><i class="px-0"></i><i class="px-1"></i><i class="px-2"></i><i class="px-3"></i><i class="px-4"></i><i class="px-5"></i><span><?= e(t('more')) ?></span><span class="px-legend-break" aria-hidden="true"></span><i class="px-ms"></i><span><?= e(t('{n}-listen milestone', ['n' => $hm['milestoneLabel']])) ?></span></div>
  </div>
  <aside class="ov-heat-side">
    <div class="ov-fig"><span><?= e(t('Active days')) ?></span><strong><?= num($hm['active']) ?> <small>/ <?= num($hm['days']) ?></small></strong><em><?= e(t('{pct}% of days with music', ['pct' => $hm['days'] > 0 ? round($hm['active'] / $hm['days'] * 100) : 0])) ?></em></div>
    <div class="ov-fig"><span><?= e(t('Daily average')) ?></span><strong><?= num($hm['days'] > 0 ? $hm['total'] / $hm['days'] : 0, 1) ?></strong><em><?= e(t('{n} on active days', ['n' => num($hm['active'] > 0 ? $hm['total'] / $hm['active'] : 0, 1)])) ?></em></div>
    <?php if ($hm['busiest']): ?>
    <div class="ov-fig"><span><?= e(t('Busiest day')) ?></span><strong><a href="<?= e(purl('/' . $hm['busiest']['date'] . '.html')) ?>"><?= e(ldate('M j', strtotime($hm['busiest']['date']))) ?></a></strong><em><?= e(tn((int)$hm['busiest']['n'], '{n} listen', '{n} listens')) ?> · <?= e(date('Y', strtotime($hm['busiest']['date']))) ?></em></div>
    <?php endif; ?>
    <?php if ($hm['bestMonth']): ?>
    <div class="ov-fig"><span><?= e(t('Best month')) ?></span><strong><a href="<?= e(purl('/' . $hm['bestMonth']['ym'] . '.html')) ?>"><?= e(ldate('F', strtotime($hm['bestMonth']['ym'] . '-01'))) ?></a></strong><em><?= e(tn((int)$hm['bestMonth']['n'], '{n} listen', '{n} listens')) ?> · <?= e(substr($hm['bestMonth']['ym'], 0, 4)) ?></em></div>
    <?php endif; ?>
  </aside>
  </div>
</section>
<?php endif; ?>

<div class="dashboard-grid ov-pair">
  <section class="panel otd-panel">
    <div class="panel-heading">
      <div>
        <h2><?= e(t('On this day')) ?></h2>
        <p><?= e(t('{date} in previous years', ['date' => ldate('F j')])) ?></p>
      </div>
    </div>
    <?php if (!$onThisDay['days']): ?>
      <div class="empty-small"><?= $onThisDay['years'] > 0 ? e(t('Nothing was played on {date} in previous years.', ['date' => ldate('F j')])) : e(t('Nothing yet: this is the first year of listens.')) ?></div>
    <?php else: ?>
      <div class="otd-list" tabindex="0" aria-label="<?= e(t('On this day, by year')) ?>">
        <?php foreach ($onThisDay['days'] as $d): ?>
        <div class="otd-year">
          <a class="otd-head" href="<?= e($d['href']) ?>"><strong><?= (int)$d['year'] ?></strong><span><?= e(tn($d['plays'], '{n} listen', '{n} listens')) ?> →</span></a>
          <div class="otd-items">
            <?php foreach (['artist' => t('Artist'), 'release' => t('Album'), 'track' => t('Track')] as $k => $kLabel): $it = $d[$k]; if ($it === null) continue; ?>
            <div class="otd-item">
              <div class="rank-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
              <div class="otd-text">
                <small><?= e($kLabel) ?> · <?= num($it['plays']) ?></small>
                <strong><?= link_or_text($it['href'], $it['name']) ?></strong>
                <?php if (!empty($it['sub'])): ?><span><?= link_or_text($it['subHref'] ?? null, $it['sub']) ?></span><?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <section class="panel ov-block" data-ov-block="disc">
    <div class="panel-heading">
      <div>
        <h2><?= e(t('Recent discoveries')) ?></h2>
        <p><?= e(t('Artists heard for the first time')) ?></p>
      </div>
      <a href="<?= e(purl('/discovery.html')) ?>"><?= e(t('Discovery')) ?> →</a>
    </div>
    <?php $ovBlock = 'disc'; $ovPeriod = $discPeriod; $ovChoices = array_diff_key(\App\Services\Dashboard::periods(), ['all' => 1]); require __DIR__ . '/partials/ov-period.php'; ?>
    <div class="ov-body" data-ov-body><?php require __DIR__ . '/partials/ov-discoveries.php'; ?></div>
  </section>
</div>

<?php if (!empty($charts)): ?>
<div class="chart-grid chart-grid--<?= count($charts) ?>">
  <?php foreach ($charts as $chartKey => $chart): require __DIR__ . '/partials/chart-panel.php'; endforeach; ?>
</div>
<?php endif; ?>
<?php if (!empty($growth)) require __DIR__ . '/partials/growth-chart.php'; ?>

<script>
(function () {
  'use strict';
  var box = document.querySelector('[data-recent]');
  if (!box) return;
  var stamp = null, timer = null, busy = false;
  async function refresh() {
    if (busy) return;
    busy = true;
    try {
      var res = await fetch(box.getAttribute('data-url'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = await res.json();
      if (res.ok && data && data.ok === true && data.stamp !== stamp) {
        if (stamp !== null) box.innerHTML = data.html;   // our own, escaped markup; the first answer is what the page already shows
        stamp = data.stamp;
      }
    } catch (e) { /* cosmetic: try again at the next tick */ }
    busy = false;
  }
  function schedule() { clearTimeout(timer); timer = setTimeout(function () { refresh().then(schedule); }, 15000); }
  document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(timer); else { refresh(); schedule(); } });
  // A new track started: its listen is saved a little later, so look again shortly.
  document.addEventListener('earlog:now-playing', function () { setTimeout(refresh, 4000); });
  refresh();
  schedule();
})();

/* Top artists / Recent discoveries: the period dropdown reloads the block's body in place (custom ranges once both dates are set). */
(function () {
  'use strict';
  var url = <?= json_encode(profile_base() . '/overview-block', JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  document.querySelectorAll('[data-ov-period]').forEach(function (form) {
    var block = form.getAttribute('data-ov-period');
    var body = form.closest('[data-ov-block]').querySelector('[data-ov-body]');
    var menu = form.querySelector('[data-ov-menu]'), toggle = form.querySelector('[data-ov-menu-toggle]');
    var current = form.querySelector('[data-ov-current]'), custom = form.querySelector('[data-ov-custom]');
    var from = form.querySelector('[data-ov-from]'), to = form.querySelector('[data-ov-to]');
    var key = form.getAttribute('data-current'), seq = 0;
    function setOpen(open) { menu.classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    async function load() {
      var p = new URLSearchParams({ block: block, period: key });
      if (key === 'custom') {
        if (!from.value || !to.value) return;
        p.set('from', from.value);
        p.set('to', to.value);
      }
      var mine = ++seq;
      body.classList.add('is-loading');
      try {
        var res = await fetch(url + '?' + p.toString(), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        var data = await res.json();
        if (mine === seq && res.ok && data && data.ok === true) body.innerHTML = data.html;   // our own, escaped markup
      } catch (e) { /* keep what is shown */ }
      if (mine === seq) body.classList.remove('is-loading');
    }
    toggle.addEventListener('click', function () { setOpen(!menu.classList.contains('is-open')); });
    form.querySelectorAll('[data-ov-choice]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        key = btn.getAttribute('data-ov-choice');
        form.querySelectorAll('[data-ov-choice]').forEach(function (b) { b.classList.toggle('is-current', b === btn); });
        current.textContent = btn.textContent;
        setOpen(false);
        custom.hidden = key !== 'custom';
        if (key === 'custom' && !from.value) { from.focus(); return; }
        load();
      });
    });
    form.addEventListener('submit', function (ev) { ev.preventDefault(); load(); });   // Enter in a date field
    from.addEventListener('change', load);
    to.addEventListener('change', load);
    document.addEventListener('click', function (ev) { if (!menu.contains(ev.target)) setOpen(false); });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && menu.classList.contains('is-open')) { setOpen(false); toggle.focus(); }
    });
  });
})();
</script>
