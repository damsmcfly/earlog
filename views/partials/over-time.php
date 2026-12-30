<?php
/**
 * Listening over time of an artist, release, track or label: the running total at the end of each month since the account's first
 * listen (one line, as the Overview's chart), then its pixel grid (one square per day since its first listen, shaded against its
 * own busiest days; a day with listens links to that day). Loaded into the page's window (over-time-chart.php), or shown alone on
 * its own page. Expects $otDetail (App\Services\OverTime::detail(), null: no listens) and $otName.
 */
if (empty($otDetail)): ?>
<div class="empty-small"><?= e(t('No listens yet')) ?></div>
<?php return; endif;
$otMonths = $otDetail['months'];
$otCount = count($otMonths);
$otAxis = \App\Services\Timeline::dualAxis((float)max(1, $otDetail['total']), 1.0);
$otCompact = static function (float $v): string {
    if ($v >= 1e6) return rtrim(rtrim(number_format($v / 1e6, 2, '.', ''), '0'), '.') . 'M';
    if ($v >= 1e3) return rtrim(rtrim(number_format($v / 1e3, 2, '.', ''), '0'), '.') . 'k';
    return (string)(int)$v;
};
$otPoints = [];
foreach ($otMonths as $i => $m) {
    $otPoints[] = ($i + 0.5) . ',' . round(100 - $m['total'] / $otAxis['left'] * 100, 2);
}
// Year labels: the first year ever at the first month, then each January, every other year past 12 labels (from the first year).
$otFirstYear = $otMonths[0]['year'];
$otYearsAt = [0 => $otFirstYear];
foreach ($otMonths as $i => $m) {
    if ($m['month'] === 1 && $m['year'] !== $otFirstYear) $otYearsAt[$i] = $m['year'];
}
$otStride = max(1, (int)ceil(count($otYearsAt) / 12));
if ($otStride > 1) $otYearsAt = array_filter($otYearsAt, static fn(int $y): bool => ($y - $otFirstYear) % $otStride === 0);
$otGrid = $otDetail['grid'];
?>
<p class="ot-summary"><?= e(t('{listens} on {days}, since {date}', ['listens' => tn($otDetail['total'], '{n} listen', '{n} listens'), 'days' => tn($otDetail['days'], '{n} day', '{n} days'), 'date' => ldate('M j, Y', $otDetail['first'])])) ?></p>

<section class="ot-section">
  <h3 class="ot-heading"><?= e(t('Listens')) ?></h3>
  <p class="ot-sub"><?= e(your_t('Running totals at the end of each month, since your first listen')) ?></p>
  <div class="linechart ot-linechart">
    <div class="linechart-plot">
      <?php for ($k = 0; $k <= $otAxis['steps']; $k++): $otPos = round($k / $otAxis['steps'] * 100, 3); ?>
      <div class="linechart-grid" style="bottom:<?= $otPos ?>%"></div>
      <span class="linechart-y linechart-y-left" style="bottom:<?= $otPos ?>%"><?= e($otCompact($otAxis['left'] / $otAxis['steps'] * $k)) ?></span>
      <?php endfor; ?>
      <svg class="linechart-svg" viewBox="0 0 <?= $otCount ?> 100" preserveAspectRatio="none" role="img" aria-label="<?= e(t('By {month}: {listens}', ['month' => $otMonths[$otCount - 1]['label'], 'listens' => tn($otDetail['total'], '{n} listen', '{n} listens')])) ?>">
        <polyline class="linechart-line linechart-scrobbles" vector-effect="non-scaling-stroke" points="<?= implode(' ', $otPoints) ?>"/>
      </svg>
      <div class="linechart-bands">
        <?php foreach ($otMonths as $m): ?><div class="linechart-band" data-tip="<?= e($m['label']) ?>" data-n="<?= (int)$m['total'] ?>"></div><?php endforeach; ?>
      </div>
      <?php $otNth = 0; foreach ($otYearsAt as $i => $y): ?>
      <span class="linechart-x<?= $otNth++ % 2 === 1 ? ' linechart-x-odd' : '' ?>" style="left:<?= round($i / $otCount * 100, 3) ?>%"><?= (int)$y ?></span>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="ot-section">
  <h3 class="ot-heading"><?= e(t('One square per day')) ?></h3>
  <p class="ot-sub"><?= e(t('From the first listen of {name}. Shades rank each day against its own busiest days.', ['name' => $otName])) ?></p>
  <div class="px-chart">
    <div class="px-weekdays" aria-hidden="true"><?php foreach (range(1, 7) as $d): ?><span><?= e(mb_substr(\App\I18n::ucfirst(ldate('l', gmmktime(12, 0, 0, 1, $d, 2024))), 0, 1)) ?></span><?php endforeach; ?></div>
    <div class="px-scroll" data-scroll-to="<?= (int)$otDetail['lastCol'] ?>">
      <div class="px-labels" style="--weeks:<?= (int)$otGrid['weeks'] ?>">
        <?php foreach ($otGrid['yearLabels'] as $l): ?><span class="px-year-label" style="grid-column:<?= (int)$l['col'] + 1 ?>"><?= e($l['text']) ?></span><?php endforeach; ?>
      </div>
      <div class="px-labels" style="--weeks:<?= (int)$otGrid['weeks'] ?>">
        <?php foreach ($otGrid['monthLabels'] as $l): ?><span class="px-month-label" style="grid-column:<?= (int)$l['col'] + 1 ?>"><?= e($l['text']) ?></span><?php endforeach; ?>
      </div>
      <div class="px-grid">
        <?php foreach ($otGrid['cells'] as $c): ?>
          <?php if ($c === null): ?><span class="px px-blank"></span>
          <?php elseif ($c['n'] > 0): ?><a class="px px-<?= (int)$c['shade'] ?>" href="<?= e(purl('/' . $c['date'] . '.html')) ?>"<?= day_cell_attrs($c) ?>></a>
          <?php else: ?><span class="px px-0"<?= day_cell_attrs($c) ?>></span>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="px-legend">
    <span><?= e(t('fewer')) ?></span><i class="px-0"></i><i class="px-1"></i><i class="px-2"></i><i class="px-3"></i><i class="px-4"></i><i class="px-5"></i><span><?= e(t('more')) ?></span>
  </div>
</section>
