<?php
/**
 * Release decades: the listens by the year (and decade) their release first came out, a bar per release year; each year of listening
 * as a column split by decade; and the most played releases of each decade. Every decade keeps its own color (dc-cN classes).
 * Expects $listens, $dated, $decades, $years, $releaseYears, $avgAge and $median (Overviews::decades()).
 */
$miniBar = 'sections';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
use App\Services\Overviews;

$dcSlot = static fn(int $dec): int => ((intdiv(2020 - $dec, 10) % 8) + 8) % 8 + 1;   // the decade's color, the same on every chart
$dcPct = static fn(float $v): string => $v > 0 && $v < 1 ? '<1' : (string)round($v);
?>
<?php if ($dated === 0): ?>
  <section class="panel"><div class="empty-small">No original release dates yet. They come from MusicBrainz with each release's details: run <strong>Lookup</strong>, then <strong>Covers</strong>, in Settings › Metadata › Releases.</div></section>
<?php else: ?>
<?php
$dcTop = $decades ? max(array_column($decades, 'listens')) : 0;
$dcLead = $decades ? array_search($dcTop, array_column($decades, 'listens', 'decade'), true) : null;
$dcYearKeys = array_keys($years);
$dcFirstY = $dcYearKeys ? $dcYearKeys[0] : null;
$dcLastY = $dcYearKeys ? end($dcYearKeys) : null;
$dcAge = static fn(?float $v): string => $v === null ? '–' : round($v) . ' year' . (round($v) == 1 ? '' : 's');
$dcCoverage = $listens > 0 ? $dated / $listens * 100 : 0;
$dcRY = array_keys($releaseYears);
$dcFrom = intdiv((int)$dcRY[0], 10) * 10;
$dcTo = (int)end($dcRY);
$dcSpan = $dcTo - $dcFrom + 1;
$dcMaxRY = max($releaseYears);
// a round step for the scale (1, 2, 2.5 or 5 times a power of ten), 3 to 5 lines
$dcMag = 10 ** (int)floor(log10(max(1, $dcMaxRY / 4)));
$dcStep = $dcMag;
foreach ([1, 2, 2.5, 5, 10] as $f) { if ($dcMaxRY / ($f * $dcMag) <= 5) { $dcStep = $f * $dcMag; break; } }
$dcScale = (int)(ceil($dcMaxRY / $dcStep) * $dcStep);
$dcTick = static fn(float $v): string => $v >= 1000 ? rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k' : (string)(int)$v;
?>
<blockquote class="ls-summary">The music you play is, on average, <strong><?= e($dcAge($avgAge)) ?> old</strong> when you play it; half of it came out in <strong><?= (int)$median ?></strong> or before.
  <?php if ($dcLead !== null): ?>The <strong><?= e(Overviews::decadeLabel((int)$dcLead)) ?></strong> lead, with <?= e($dcPct($dcTop / $dated * 100)) ?>% of the listens.<?php endif; ?>
  <?php if ($dcFirstY !== null && $dcLastY !== $dcFirstY && $years[$dcFirstY]['avgAge'] !== null && $years[$dcLastY]['avgAge'] !== null): ?>In <?= (int)$dcFirstY ?> it was <?= e($dcAge($years[$dcFirstY]['avgAge'])) ?> old; in <?= (int)$dcLastY ?>, <?= e($dcAge($years[$dcLastY]['avgAge'])) ?>.<?php endif; ?></blockquote>

<section class="panel dc-panel">
  <div class="panel-heading"><div><h2>By release year</h2><p>Listens by the year the release first came out. Based on <?= count_title((int)$dated, 'listen', 'listens') ?> (<?= e($dcPct($dcCoverage)) ?>%) whose release has a known original date; compilations are left out</p></div></div>
  <div class="rp-chart dc-chart">
    <div class="rp-plot dc-plot">
      <?php for ($v = $dcStep; $v <= $dcScale; $v += $dcStep): ?><span class="rp-hline" style="bottom:<?= round($v / $dcScale * 100, 3) ?>%"><b><?= e($dcTick($v)) ?></b></span><?php endfor; ?>
      <?php foreach ($releaseYears as $ry => $n): $dec = Overviews::decadeOf((int)$ry); ?><span class="dc-bar dc-c<?= $dcSlot($dec) ?>" style="left:<?= round(((int)$ry - $dcFrom) / $dcSpan * 100, 3) ?>%;width:<?= round(100 / $dcSpan, 3) ?>%;height:<?= round($n / $dcScale * 100, 2) ?>%" data-tip="<?= e('Released in ' . $ry) ?>" data-n="<?= (int)$n ?>"></span><?php endforeach; ?>
    </div>
    <div class="rp-axis" aria-hidden="true">
      <?php for ($d = $dcFrom; $d <= $dcTo; $d += $dcSpan > 90 ? 20 : 10): ?><span style="left:<?= round(($d - $dcFrom) / $dcSpan * 100, 3) ?>%"><?= $d ?></span><?php endfor; ?>
    </div>
  </div>
  <div class="dc-legend">
    <?php foreach ($decades as $dec => $d): ?><span><i class="dc-c<?= $dcSlot((int)$dec) ?>"></i><?= e(Overviews::decadeLabel((int)$dec)) ?></span><?php endforeach; ?>
  </div>
</section>

<section class="panel dc-panel">
  <div class="panel-heading"><div><h2>Year by year</h2><p>Each year of listening, split by the decade the music came from (bottom: the oldest)</p></div></div>
  <div class="rp-chart st-chart">
    <div class="rp-plot st-plot">
      <?php foreach ([25, 50, 75, 100] as $v): ?><span class="rp-hline" style="bottom:<?= $v ?>%"><b><?= $v ?>%</b></span><?php endforeach; ?>
      <div class="st-cols" style="--cols:<?= count($years) ?>">
        <?php foreach ($years as $y => $row): ?>
        <div class="st-col">
          <?php foreach ($row['decades'] as $dec => $n): $share = $row['dated'] > 0 ? $n / $row['dated'] * 100 : 0; ?><span class="st-seg dc-c<?= $dcSlot((int)$dec) ?>" style="flex-grow:<?= round($share, 3) ?>" data-tip="<?= e($y . ' · ' . Overviews::decadeLabel((int)$dec)) ?>" data-n="<?= (int)$n ?>" data-tip-extra="<?= e($dcPct($share) . '% of the year · music ' . $dcAge($row['avgAge']) . ' old on average') ?>"></span><?php endforeach; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="st-axis" style="--cols:<?= count($years) ?>" aria-hidden="true">
      <?php $k = 0; $dcStride = max(1, (int)ceil(count($years) / 12)); $dcPhone = $dcStride * max(2, (int)ceil(count($years) / 6 / $dcStride)); foreach ($years as $y => $row): $i = $k++; ?><span<?= $i % $dcPhone !== 0 ? ' class="st-minor"' : '' ?>><?= $i % $dcStride === 0 ? (int)$y : '' ?></span><?php endforeach; ?>
    </div>
  </div>
</section>

<section class="panel dc-panel">
  <div class="panel-heading"><div><h2>Each decade</h2><p>Its share of the listens and its most played releases</p></div></div>
  <?php foreach (array_reverse($decades, true) as $dec => $d): $top = $d['tops'][0] ?? null; ?>
  <div class="binge-row dc-row">
    <span class="dc-swatch dc-c<?= $dcSlot((int)$dec) ?>" aria-hidden="true"></span>
    <div class="top-art"><?= art_link($top['href'] ?? null, $top['art'] ?? null) ?></div>
    <div class="top-text">
      <strong><?= e(Overviews::decadeLabel((int)$dec)) ?></strong>
      <span><?= count_title((int)$d['listens'], 'listen', 'listens') ?> · <?= number_format($d['releases']) ?> release<?= $d['releases'] === 1 ? '' : 's' ?></span>
      <?php if ($d['tops']): ?><span>Most played: <?= implode(', ', array_map(static fn(array $r): string => link_or_text($r['href'], $r['name']) . ' (' . (int)$r['year'] . ')', $d['tops'])) ?></span><?php endif; ?>
    </div>
    <div class="top-bar" title="<?= e($dcPct($d['listens'] / $dated * 100) . '% of the listens') ?>"><span class="dc-c<?= $dcSlot((int)$dec) ?>" style="width:<?= round($d['listens'] / $dcTop * 100, 2) ?>%"></span></div>
    <div class="rp-side">
      <span class="rp-times"><?= e($dcPct($d['listens'] / $dated * 100)) ?>%</span>
      <span class="rp-long">of listens</span>
    </div>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
