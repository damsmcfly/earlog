<?php
/**
 * Every year: three tabs (like the tabs of the library), artists, releases (?kind=releases) and tracks (?kind=tracks) heard in every calendar year of the
 * history, then those that missed only a few years (Overviews::EVERY_YEAR_MISSES). One row each: a cell per year, brighter the more
 * it was played that year (against the row's own busiest year), a missed year as an empty dashed cell. Expects $sections:
 * kind => Overviews::everyYear() (years, items).
 */
$miniBar = 'sections tabs';   // the compact bar (app.js), with the three tabs
require __DIR__ . '/partials/timeline-head.php';
use App\Services\Overviews;

$eyActive = ['releases' => 'release', 'tracks' => 'track'][$_GET['kind'] ?? ''] ?? 'artist';
$tabItems = ['artists' => ['/every-year.html', 'Artists'], 'releases' => ['/every-year.html?kind=releases', 'Releases'], 'tracks' => ['/every-year.html?kind=tracks', 'Tracks']];
$activeTab = $eyActive . 's';
$tabsLabel = 'Every year';
require __DIR__ . '/partials/tabs.php';

$sec = $sections[$eyActive];
$years = $sec['years'];
$nYears = count($years);
$one = $eyActive;
$noun = $one . 's';
$current = (int)date('Y');
// "2011", "2011 & 2015", "2009, 2011 & 2015"
$eyList = static function (array $ys): string {
    $last = array_pop($ys);
    return $ys === [] ? (string)$last : implode(', ', $ys) . ' & ' . $last;
};
$eyWho = static fn(array $r): string => '<strong>' . e($r['name']) . '</strong>' . ($r['sub'] !== null ? ' by ' . e($r['sub']) : '');
$groups = [];
foreach ($sec['items'] as $r) {
    $groups[count($r['missed'])][] = $r;
}
$stride = $nYears > 24 ? 2 : 1;
?>
<?php if ($nYears < 2): ?>
  <section class="panel"><div class="empty-small">Come back next year: this page needs two calendar years of listens or more.</div></section>
<?php elseif ($sec['items'] === []): ?>
  <section class="panel"><div class="empty-small">No <?= e($one) ?> was heard in every year since <?= (int)$years[0] ?>, or missed only <?= Overviews::EVERY_YEAR_MISSES ?> of them.</div></section>
<?php else: $full = $groups[0] ?? []; $first = true; ?>
<?php foreach ($groups as $miss => $rows): ?>
<section class="panel ey-panel">
  <div class="panel-heading">
    <div>
      <h2><?= $miss === 0 ? 'Every year' : 'Missed ' . $miss . ($miss === 1 ? ' year' : ' years') ?> <span class="ey-count"><?= number_format(count($rows)) ?> <?= count($rows) === 1 ? e($one) : e($noun) ?></span></h2>
      <p><?= $miss === 0 ? 'Played in all ' . $nYears . ' years since ' . (int)$years[0] : ($miss === 1 ? 'One year' : $miss . ' years') . ' without a single listen (the dashed cells)' ?>; each cell is a year, brighter the more you played them</p>
    </div>
  </div>
  <?php if ($first): $first = false; ?>
  <blockquote class="ls-summary">
  <?php if ($full !== []): $t = $full[0]; ?>
    <?= count($full) === 1 ? 'One ' . e($one) . ' was' : number_format(count($full)) . ' ' . e($noun) . ' were' ?> heard in all <?= $nYears ?> years since <?= (int)$years[0] ?>.
    The most played: <?= $eyWho($t) ?>, with <?= count_title((int)$t['total'], 'listen', 'listens') ?>, <?= number_format(min($t['plays'])) ?> in its quietest year (<?= (int)$years[array_search(min($t['plays']), $t['plays'], true)] ?>) and <?= number_format($t['peak']) ?> in its busiest (<?= (int)$years[array_search($t['peak'], $t['plays'], true)] ?>).
  <?php else: $t = $sec['items'][0]; ?>
    No <?= e($one) ?> was heard in all <?= $nYears ?> years since <?= (int)$years[0] ?>. The closest: <?= $eyWho($t) ?>, missing only <?= e($eyList($t['missed'])) ?>.
  <?php endif; ?>
  </blockquote>
  <?php endif; ?>
  <div class="ey-chart" style="--ey-years:<?= $nYears ?>">
    <div class="ey-row ey-axis" aria-hidden="true">
      <span></span>
      <div class="ey-cells"><?php foreach ($years as $i => $y): ?><span><?= ($nYears - 1 - $i) % $stride === 0 ? (int)$y : '' ?></span><?php endforeach; ?></div>
      <span>listens</span>
    </div>
    <?php foreach ($rows as $r): ?>
    <div class="ey-row">
      <div class="ls-name"<?= $r['sub'] !== null ? ' title="' . e($r['name'] . ' · ' . $r['sub']) . '"' : '' ?>><span class="ls-art"><?= art_link($r['href'], $r['art'] ?? null) ?></span><span class="ls-title"><?= link_or_text($r['href'], $r['name']) ?><?= artist_badges($r['aid'] ?? null) ?></span><small<?= $r['sub'] !== null ? ' class="ls-sub"' : '' ?>><?= e($r['sub'] ?? ($r['missed'] === [] ? 'every year' : 'not in ' . $eyList($r['missed']))) ?><?= artist_badges($r['subAid'] ?? null) ?></small></div>
      <div class="ey-cells">
        <?php foreach ($r['plays'] as $i => $c): $y = (int)$years[$i]; ?><i<?= $c === 0 ? ' class="is-miss"' : ' style="--o:' . round(0.2 + 0.8 * ($c / $r['peak']) ** 0.6, 2) . '"' ?> data-tip="<?= $y ?><?= $y === $current ? ' (so far)' : '' ?>" data-n="<?= (int)$c ?>"></i><?php endforeach; ?>
      </div>
      <span class="ls-plays"><?= number_format($r['total']) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<?php endif; ?>
