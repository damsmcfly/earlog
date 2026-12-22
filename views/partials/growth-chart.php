<?php
/**
 * Scrobbles, artists, albums and tracks over time (all-time page, and a year's page with that year's months highlighted). Expects
 * $growth (see Timeline::growth()), and $growthYear (int) on a year's page.
 * Four cumulative lines, one point per month, drawn as one SVG on a fixed viewBox stretched to the panel (preserveAspectRatio="none",
 * non-scaling strokes). Axis and year labels are HTML positioned in %, so their size does not scale. Scrobbles use the left axis,
 * artists, albums and tracks share the right one; both have the same number of steps so their gridlines line up.
 * One transparent band per month carries the shared tooltip (tooltip.js): month, scrobbles, artists · albums · tracks.
 */
$gMonths = $growth['months'];
$gCount = count($gMonths);
$gLast = $gMonths[$gCount - 1];
$gAxis = \App\Services\Timeline::dualAxis((float)$gLast['scrobbles'], (float)max($gLast['artists'], $gLast['releases'], $gLast['tracks']));
$gCompact = static function (float $v): string {
    if ($v >= 1e6) {
        return rtrim(rtrim(number_format($v / 1e6, 2, '.', ''), '0'), '.') . 'M';
    }
    if ($v >= 1e3) {
        return rtrim(rtrim(number_format($v / 1e3, 2, '.', ''), '0'), '.') . 'k';
    }

    return (string)(int)$v;
};
$gPoints = static function (string $key, float $top) use ($gMonths): string {
    $out = [];
    foreach ($gMonths as $i => $m) {
        $out[] = ($i + 0.5) . ',' . round(100 - $m[$key] / $top * 100, 2);
    }

    return implode(' ', $out);
};
$gLines = [
    // key, axis top, CSS modifier, legend label
    ['scrobbles', $gAxis['left'], 'scrobbles', 'Listens'],
    ['artists', $gAxis['right'], 'artists', 'Artists'],
    ['releases', $gAxis['right'], 'albums', 'Albums'],
    ['tracks', $gAxis['right'], 'tracks', 'Tracks'],
];
// Year labels at the start of January, thinned out to about eight.
$gYears = [];
foreach ($gMonths as $i => $m) {
    if ($m['month'] === 1) {
        $gYears[$i] = $m['year'];
    }
}
$gStride = max(1, (int)ceil(count($gYears) / 8));
if ($gStride > 1) {
    $gYears = array_filter($gYears, static fn(int $y): bool => $y % $gStride === 0);
}
if ($gYears === []) {
    $gYears = [0 => $gMonths[0]['year']];
}
// A year's page: the band of its months (first and last index), when the history covers it.
$gYear = isset($growthYear) ? (int)$growthYear : null;
$gSpan = null;
if ($gYear !== null) {
    foreach ($gMonths as $i => $m) {
        if ((int)$m['year'] === $gYear) {
            $gSpan = $gSpan === null ? [$i, $i] : [$gSpan[0], $i];
        }
    }
}
?>
<section class="panel linechart-panel">
  <div class="panel-heading">
    <div>
      <h2>Listens, artists, albums and tracks over time</h2>
      <p>Running totals at the end of each month, since your first listen<?= $gSpan !== null ? ', ' . $gYear . ' highlighted' : '' ?></p>
    </div>
  </div>
  <div class="linechart">
    <div class="linechart-plot">
      <?php for ($k = 0; $k <= $gAxis['steps']; $k++): $gPos = round($k / $gAxis['steps'] * 100, 3); ?>
      <div class="linechart-grid" style="bottom:<?= $gPos ?>%"></div>
      <span class="linechart-y linechart-y-left" style="bottom:<?= $gPos ?>%"><?= e($gCompact($gAxis['left'] / $gAxis['steps'] * $k)) ?></span>
      <span class="linechart-y linechart-y-right" style="bottom:<?= $gPos ?>%"><?= e($gCompact($gAxis['right'] / $gAxis['steps'] * $k)) ?></span>
      <?php endfor; ?>
      <?php if ($gSpan !== null): ?>
      <div class="linechart-period" style="left:<?= round($gSpan[0] / $gCount * 100, 3) ?>%;width:<?= round(($gSpan[1] - $gSpan[0] + 1) / $gCount * 100, 3) ?>%"><span><?= $gYear ?></span></div>
      <?php endif; ?>
      <svg class="linechart-svg" viewBox="0 0 <?= $gCount ?> 100" preserveAspectRatio="none" role="img" aria-label="<?= e(sprintf('By %s: %s listens, %s artists, %s albums, %s tracks', $gLast['label'], number_format($gLast['scrobbles']), number_format($gLast['artists']), number_format($gLast['releases']), number_format($gLast['tracks']))) ?>">
        <?php foreach ($gLines as [$gKey, $gTop, $gClass]): ?>
        <polyline class="linechart-line linechart-<?= $gClass ?>" vector-effect="non-scaling-stroke" points="<?= $gPoints($gKey, $gTop) ?>"/>
        <?php endforeach; ?>
      </svg>
      <div class="linechart-bands">
        <?php foreach ($gMonths as $m): ?>
        <div class="linechart-band" data-tip="<?= e($m['label']) ?>" data-n="<?= (int)$m['scrobbles'] ?>" data-tip-extra="<?= e(number_format($m['artists']) . ' artists · ' . number_format($m['releases']) . ' albums · ' . number_format($m['tracks']) . ' tracks') ?>"></div>
        <?php endforeach; ?>
      </div>
      <?php $gNth = 0; foreach ($gYears as $i => $y): ?>
      <span class="linechart-x<?= $gNth++ % 2 === 1 ? ' linechart-x-odd' : '' ?>" style="left:<?= round($i / $gCount * 100, 3) ?>%"><?= (int)$y ?></span>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="linechart-legend">
    <?php foreach ($gLines as [, , $gClass, $gLabel]): ?>
    <span class="linechart-key linechart-<?= $gClass ?>"><?= e($gLabel) ?></span>
    <?php endforeach; ?>
  </div>
</section>
