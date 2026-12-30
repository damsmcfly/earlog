<?php
/**
 * Listening over time, the small chart in the heading of an artist, release, track or label page: one bar per year since the
 * account's first listen, an artist's credited plays stacked on its own plays; each bar has the common tooltip (tooltip.js; a tap
 * shows it on a phone, data-tip-touch). A click opens the window (#overTimeModal), which loads the running total and the pixel grid
 * then (GET /<kind>/<id>/over-time); on a phone the chart is all there is. Without JavaScript the link opens that page.
 * Expects $overTime (App\Services\OverTime::years(), null: nothing shown), $otKind, $otId and $otName.
 */
if (empty($overTime)) return;
$otUrl = purl('/' . $otKind . '/' . (int)$otId . '/over-time');
$otYears = $overTime['years'];
$otMax = max(1, (int)$overTime['max']);
?>
<a class="ot-mini" href="<?= e($otUrl) ?>" data-over-time-open data-tip-touch aria-label="<?= e(t('Listening over time of {name}: listens per year since {year}. Opens a chart and a pixel grid.', ['name' => $otName, 'year' => $otYears[0]['year']])) ?>">
  <span class="ot-mini-head"><span class="ot-mini-title"><?= e(t('Listening over time')) ?></span><span class="ot-mini-open" aria-hidden="true"><?= e(t('Open')) ?> ↗</span></span>
  <span class="ot-bars" aria-hidden="true">
    <?php foreach ($otYears as $y): $otTotal = $y['own'] + $y['credited']; ?>
    <span class="ot-bar<?= $otTotal === 0 ? ' ot-bar-empty' : '' ?>" data-tip="<?= (int)$y['year'] ?>" data-n="<?= $otTotal ?>"<?= $y['credited'] > 0 ? ' data-tip-extra="' . e(tn($y['own'], '{n} play', '{n} plays') . ' + ' . tn($y['credited'], '{n} credited play', '{n} credited plays')) . '"' : '' ?>>
      <?php if ($y['credited'] > 0): ?><span class="ot-cred" style="height:<?= round($y['credited'] / $otMax * 100, 2) ?>%"></span><?php endif; ?>
      <?php if ($y['own'] > 0): ?><span class="ot-own" style="height:<?= round($y['own'] / $otMax * 100, 2) ?>%"></span><?php endif; ?>
    </span>
    <?php endforeach; ?>
  </span>
  <span class="ot-mini-foot" aria-hidden="true">
    <span><?= (int)$otYears[0]['year'] ?></span>
    <?php if ($overTime['credited']): ?><span class="ot-keys"><span class="ot-key ot-key-own"><?= e(t('plays')) ?></span><span class="ot-key ot-key-cred"><?= e(t('credited')) ?></span></span><?php endif; ?>
    <span><?= (int)$otYears[count($otYears) - 1]['year'] ?></span>
  </span>
</a>
<dialog id="overTimeModal" class="merge-modal over-time-modal" aria-labelledby="overTimeTitle">
  <div class="next-modal-head">
    <h2 class="merge-title" id="overTimeTitle"><?= e($otName) ?> · <?= e(t('Listening over time')) ?></h2>
    <button class="button subtle small" type="button" onclick="this.closest('dialog').close()" aria-label="<?= e(t('Close')) ?>">✕</button>
  </div>
  <div data-over-time-body><div class="empty-small"><?= e(t('Loading…')) ?></div></div>
</dialog>
