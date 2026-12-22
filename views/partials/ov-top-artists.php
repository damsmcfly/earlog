<?php
/** Body of the Overview's Top artists block. Expects $ovTop (see Dashboard::topArtists()) and $ovPeriod. The first artist gets a big square. */
?>
<?php if (!$ovTop): ?>
  <p class="ov-period-label muted"><?= e($ovPeriod['label']) ?></p>
  <div class="empty-small">Nothing played in this period.</div>
<?php else: $lead = $ovTop[0]; ?>
  <div class="ov-lead">
    <div class="ov-lead-art"><?= art_link($lead['href'], $lead['art'] ?? null) ?><span class="ov-lead-rank">#1</span></div>
    <div class="ov-lead-text">
      <span class="ov-lead-kicker">Top artist · <?= e($ovPeriod['label']) ?></span>
      <strong><?= link_or_text($lead['href'], $lead['name']) ?><?= artist_badges($lead['aid']) ?></strong>
      <span><?= number_format($lead['plays']) ?> listen<?= $lead['plays'] === 1 ? '' : 's' ?><?php if (isset($ovTop[1])): ?> · <?= number_format($lead['plays'] - $ovTop[1]['plays']) ?> ahead of #2<?php endif; ?></span>
    </div>
  </div>
  <div class="rank-list">
    <?php foreach (array_slice($ovTop, 1) as $i => $artist): ?>
    <div class="rank-row">
      <span class="rank-number"><?= $i + 2 ?></span>
      <div class="rank-art"><?= art_link($artist['href'], $artist['art'] ?? null) ?></div>
      <strong><?= link_or_text($artist['href'], $artist['name']) ?><?= artist_badges($artist['aid']) ?></strong>
      <span><?= number_format($artist['plays']) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
