<?php
/**
 * One vertical bar chart in its own panel. Expects $chartKey ('hours' | 'days' | 'months') and
 * $chart = [title, subtitle, items => [[label, count, pct, tip], ...]]. Bar height is linear (pct of the largest bar).
 * The tooltip is pure CSS (data-tip on the bar area) and also shows on keyboard focus.
 */
$barCount = count($chart['items']);
?>
<section class="panel chart-panel chart-<?= e($chartKey) ?>">
  <div class="panel-heading"><div><h2><?= e($chart['title']) ?></h2><p><?= e($chart['subtitle']) ?></p></div></div>
  <div class="vchart vchart-<?= $barCount ?>">
    <?php foreach ($chart['items'] as $it):
      $pct = round($it['pct'], 3); ?>
      <div class="vbar" role="img" tabindex="0" aria-label="<?= e($it['tip']) ?>">
        <div class="vbar-area" style="--h:<?= $pct ?>%" data-tip="<?= e($it['tip']) ?>"><div class="vbar-fill" style="height:<?= $it['count'] > 0 ? 'max(' . $pct . '%,2px)' : '0' ?>"></div></div>
        <span class="vbar-label"><?= e($it['label']) ?></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>
