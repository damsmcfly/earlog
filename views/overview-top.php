<?php
/**
 * Top of each year, in two tabs. "At a glance" (top.html): three columns, the #1 artist, release and track of every year, a row each,
 * level across the columns, to read eras down a column. "Detailed" (top.html?view=detailed): a panel per year like Discovery's, the
 * #1's listens as the big number with its share of the year's listens, then the 3 most played, each with a bar against the #1.
 * Expects $rows (Overviews::top()).
 */
$miniBar = 'sections';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
$tyDetailed = ($_GET['view'] ?? '') === 'detailed';
$tabItems = ['glance' => ['/top.html', 'At a glance'], 'detailed' => ['/top.html?view=detailed', 'Detailed']];
$activeTab = $tyDetailed ? 'detailed' : 'glance';
$tabsLabel = 'Top of each year';
require __DIR__ . '/partials/tabs.php';
$tyKinds = ['artist' => ['Top artists', 'Top artist'], 'release' => ['Top releases', 'Top release'], 'track' => ['Top tracks', 'Top track']];
$tyListens = static fn(int $n): string => number_format($n) . ' ' . ($n === 1 ? 'listen' : 'listens');
$tyShare = static function (int $n, int $of): string {
    $v = $of > 0 ? $n / $of * 100 : 0;
    return $v >= 10 ? (string)round($v) : ($v >= 0.1 ? (string)round($v, 1) : '<0.1');
};
?>
<?php if (!$rows): ?>
  <section class="panel"><div class="empty-small">No listens yet.</div></section>
<?php elseif (!$tyDetailed): ?>
<div class="top-grid top-grid--3 top-year">
  <?php foreach ($tyKinds as $key => [$title]): ?>
  <section class="panel">
    <div class="panel-heading"><div><h2><?= e($title) ?></h2><p>The #1 of each year</p></div></div>
    <div class="top-list">
      <?php foreach ($rows as $row): $it = $row[$key]; ?>
        <?php if ($it === null): ?>
          <div class="top-row top-row-pad" aria-hidden="true"></div>   <?php /* keeps the columns level */ ?>
        <?php else: ?>
          <div class="top-row">
            <a class="top-year-label" href="<?= e(purl('/' . (int)$row['year'] . '.html')) ?>"><?= (int)$row['year'] ?></a>
            <div class="top-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
            <div class="top-text">
              <strong><?= link_or_text($it['href'], $it['name']) ?><?= artist_badges($it['aid'] ?? null) ?></strong>
              <?php if ($it['sub'] !== null): ?><span><?= link_or_text($it['subHref'], $it['sub']) ?><?= artist_badges($it['subAid'] ?? null) ?></span><?php endif; ?>
            </div>
            <span class="top-count"><?= number_format($it['plays']) ?></span>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
</div>
<?php else: ?>
  <?php foreach ($rows as $row): $y = (int)$row['year']; ?>
  <section class="panel ty-panel">
    <div class="panel-heading">
      <div>
        <h2>Top <a href="<?= e(purl('/' . $y . '.html')) ?>"><?= $y ?></a><?php if ($row['soFar']): ?> <small class="so-far">so far</small><?php endif; ?></h2>
        <p><?= e($tyListens($row['listens'])) ?> in <?= $y ?></p>
      </div>
    </div>
    <div class="discovery-grid">
      <?php foreach ($tyKinds as $key => [, $label]): $list = $row['tops'][$key]; $first = $list[0] ?? null; ?>
      <div class="discovery-card">
        <?php if ($first === null): ?>
          <div class="discovery-stat"><span class="discovery-label"><?= e($label) ?></span></div>
          <div class="empty-small">Nothing played.</div>
        <?php else: ?>
          <div class="discovery-stat"><span class="discovery-pct"><?= number_format($first['plays']) ?><small> listens</small></span><span class="discovery-label"><?= e($label) ?></span></div>
          <p class="discovery-count"><?= e($tyShare($first['plays'], $row['listens'])) ?>% of <?= $y ?>'s listens</p>
          <div class="discovery-sub">Top 3</div>
          <div class="ty-list">
            <?php foreach ($list as $i => $it): ?>
            <div class="ty-row">
              <span class="binge-rank"><?= $i + 1 ?></span>
              <div class="top-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
              <div class="top-text">
                <strong><?= link_or_text($it['href'], $it['name']) ?><?= artist_badges($it['aid'] ?? null) ?></strong>
                <?php if ($it['sub'] !== null && $it['sub'] !== ''): ?><span><?= link_or_text($it['subHref'], $it['sub']) ?><?= artist_badges($it['subAid'] ?? null) ?></span><?php endif; ?>
              </div>
              <div class="top-bar" title="<?= e($tyListens($it['plays']) . ' · ' . $tyShare($it['plays'], $row['listens']) . '% of ' . $y . "'s listens") ?>"><span style="width:<?= round($it['plays'] / $first['plays'] * 100, 2) ?>%"></span></div>
              <span class="ty-count"><?= number_format($it['plays']) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
<?php endif; ?>
