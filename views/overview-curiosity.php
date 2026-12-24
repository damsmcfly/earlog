<?php
/**
 * Curiosity meter: for each month, how many different artists in every CURIOSITY_BLOCK listens (a bar per month, with the 12-month
 * average as a line), and the most curious months (with their 3 most played artists) and the most loyal ones (with the first).
 * Expects $months, $curious, $loyal, $average and $years (Overviews::curiosity()).
 */
$miniBar = 'title';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
use App\Services\Overviews;

$cuBlock = Overviews::CURIOSITY_BLOCK;
$cuScores = array_values(array_filter(array_column($months, 'score'), static fn($v): bool => $v !== null));
$cuCount = count($months);
$cuMonth = static fn(string $ym): string => date('F Y', (int)strtotime($ym . '-01'));
$cuNum = static fn(float $v): string => (string)round($v);
?>
<?php if ($cuScores === []): ?>
  <section class="panel"><div class="empty-small">Nothing to measure yet: no month has <?= $cuBlock ?> listens.</div></section>
<?php else: ?>
<?php
$cuTop = (int)(ceil(max($cuScores) / 10) * 10);
$cuTicks = range(0, $cuTop, $cuTop > 60 ? 20 : 10);
// 12-month average, from the months with a score among the last 12 (none: a break in the line)
$cuLine = [];
$cuPoints = '';
foreach ($months as $i => $m) {
    $win = array_filter(array_column(array_slice($months, max(0, $i - 11), min(12, $i + 1)), 'score'), static fn($v): bool => $v !== null);
    $cuLine[$i] = $m['score'] !== null && count($win) >= 3 ? array_sum($win) / count($win) : null;
}
$cuPaths = [];
$cuSeg = [];
foreach ($cuLine as $i => $v) {
    if ($v === null) { if ($cuSeg) $cuPaths[] = $cuSeg; $cuSeg = []; continue; }
    $cuSeg[] = round($i + 0.5, 2) . ',' . round($cuTop - $v, 2);
}
if ($cuSeg) $cuPaths[] = $cuSeg;
$cuYears = [];
foreach ($months as $i => $m) if (substr($m['ym'], 5) === '01') $cuYears[(int)substr($m['ym'], 0, 4)] = round($i / $cuCount * 100, 3);
$cuStride = max(1, (int)ceil(count($cuYears) / 10));
$cuLast = $years ? array_key_last($years) : null;
$cuBestYear = $years ? array_search(max($years), $years, true) : null;
$cuHigh = $curious[0] ?? null;
$cuLow = $loyal[0] ?? null;
?>
<blockquote class="ls-summary cu-summary">On average, every <?= $cuBlock ?> listens hold <strong><?= e($cuNum($average)) ?> different artists</strong>.
  <?php if ($cuHigh !== null): ?>Your most curious month was <strong><?= e($cuMonth($cuHigh['ym'])) ?></strong> (<?= e($cuNum($cuHigh['score'])) ?> in <?= $cuBlock ?>);<?php endif; ?>
  <?php if ($cuLow !== null): ?>your most loyal, <strong><?= e($cuMonth($cuLow['ym'])) ?></strong> (<?= e($cuNum($cuLow['score'])) ?> in <?= $cuBlock ?><?= $cuLow['tops'] ? ', ' . e($cuNum($cuLow['tops'][0]['share'] * 100)) . '% of it ' . e($cuLow['tops'][0]['name']) : '' ?>).<?php endif; ?>
  <?php if ($cuBestYear !== null): ?>The most curious year was <?= (int)$cuBestYear ?> (<?= e($cuNum($years[$cuBestYear])) ?>)<?= $cuLast !== null && $cuLast !== $cuBestYear ? '; ' . (int)$cuLast . ' so far, ' . e($cuNum($years[$cuLast])) : '' ?>.<?php endif; ?></blockquote>

<section class="panel cu-panel">
  <div class="panel-heading"><div><h2>Month by month</h2><p>Different artists in every <?= $cuBlock ?> listens: higher is exploring, lower is sticking to a few. The line is the average of the last 12 months; click a bar to open the month</p></div></div>
  <div class="rp-chart cu-chart">
    <div class="rp-plot cu-plot">
      <?php foreach ($cuTicks as $v): ?><span class="rp-hline" style="bottom:<?= round($v / $cuTop * 100, 3) ?>%"><b><?= (int)$v ?></b></span><?php endforeach; ?>
      <span class="rp-hline cu-avg" style="bottom:<?= round($average / $cuTop * 100, 3) ?>%" title="<?= e('Average: ' . $cuNum($average)) ?>"></span>
      <?php /* the bars are drawn in an SVG stretched like the line: as HTML boxes, a month about a pixel wide (a phone) could be snapped away */ ?>
      <svg class="cu-bars" viewBox="0 0 <?= $cuCount ?> <?= $cuTop ?>" preserveAspectRatio="none"><?php foreach ($months as $i => $m): if ($m['score'] === null) continue; ?><a class="cu-bar" href="<?= e(purl('/' . $m['ym'] . '.html')) ?>" data-tip="<?= e($cuMonth($m['ym']) . ' · ' . $cuNum($m['score']) . ' artists in ' . $cuBlock . ' listens') ?>" data-n="<?= (int)$m['listens'] ?>" data-tip-extra="<?= e(number_format($m['new']) . ' new artist' . ($m['new'] === 1 ? '' : 's') . ($m['tops'] ? ' · most played: ' . $m['tops'][0]['name'] . ' (' . $cuNum($m['tops'][0]['share'] * 100) . '%)' : '')) ?>"><rect x="<?= $i + ($cuCount > 120 ? 0.1 : 0.06) ?>" y="<?= round($cuTop - $m['score'], 3) ?>" width="<?= $cuCount > 120 ? 0.8 : 0.88 ?>" height="<?= round($m['score'], 3) ?>"/></a><?php endforeach; ?></svg>
      <svg class="cu-line" viewBox="0 0 <?= $cuCount ?> <?= $cuTop ?>" preserveAspectRatio="none" aria-hidden="true"><?php foreach ($cuPaths as $p): ?><polyline points="<?= e(implode(' ', $p)) ?>" vector-effect="non-scaling-stroke"/><?php endforeach; ?></svg>
    </div>
    <div class="rp-axis" aria-hidden="true">
      <?php $k = 0; foreach ($cuYears as $y => $x): if ($k++ % $cuStride !== 0) continue; ?><span style="left:<?= $x ?>%"><?= (int)$y ?></span><?php endforeach; ?>
    </div>
  </div>
</section>

<section class="panel cu-panel">
  <div class="ck-artists">
    <?php foreach (['curious' => ['Most curious months', 'Exploring: the most different artists'], 'loyal' => ['Most loyal months', 'Comfort: the fewest different artists']] as $part => [$h2, $p]): ?>
    <div>
      <div class="panel-heading"><div><h2><?= e($h2) ?></h2><p><?= e($p) ?> in every <?= $cuBlock ?> listens, in months with <?= number_format(Overviews::CURIOSITY_LIST_MIN * $cuBlock) ?> listens or more</p></div></div>
      <?php foreach (${$part} as $i => $m): ?>
      <div class="binge-row cu-row">
        <span class="binge-rank"><?= $i + 1 ?></span>
        <?php $cuArt = $m['tops'][0] ?? null; ?>
        <div class="top-art"><?= art_link($cuArt['href'] ?? null, $cuArt['art'] ?? null) ?></div>
        <div class="top-text">
          <strong><a href="<?= e(purl('/' . $m['ym'] . '.html')) ?>"><?= e($cuMonth($m['ym'])) ?></a></strong>
          <span><?= count_title((int)$m['listens'], 'listen', 'listens') ?> · <?= number_format($m['artists']) ?> artists, <?= number_format($m['new']) ?> new</span>
          <?php if ($m['tops']): ?><span>Most played: <?= implode(', ', array_map(static fn(array $a): string => link_or_text($a['href'], $a['name']) . artist_badges($a['aid'] ?? null) . ' (' . e($cuNum($a['share'] * 100)) . '%)', $part === 'curious' ? $m['tops'] : array_slice($m['tops'], 0, 1))) ?></span><?php endif; ?>
        </div>
        <div class="top-bar" title="<?= e($cuNum($m['score']) . ' different artists in ' . $cuBlock . ' listens') ?>"><span style="width:<?= round(min(100, $m['score'] / $cuBlock * 100), 2) ?>%"></span></div>
        <div class="rp-side">
          <span class="rp-times"><?= e($cuNum($m['score'])) ?></span>
          <span class="rp-long">in <?= $cuBlock ?></span>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
