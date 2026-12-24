<?php
/**
 * One "top" panel. Expects $topTitle, $topItems (see Timeline::topArtists / topReleases) and $periodName.
 * Bars are linear against the first entry of the list.
 */
?>
<section class="panel">
  <div class="panel-heading"><div><h2><?= e($topTitle) ?></h2><p><?= e($periodName) ?></p></div></div>
  <?php if (!$topItems): ?>
    <div class="empty-small">Nothing played in this period.</div>
  <?php else: ?>
    <div class="top-list">
      <?php foreach ($topItems as $i => $it): ?>
        <div class="top-row">
          <span class="top-rank"><?= $i + 1 ?></span>
          <div class="top-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
          <div class="top-text">
            <strong><?= link_or_text($it['href'], $it['name']) ?><?= artist_badges($it['aid'] ?? null) ?></strong>
            <?php if ($it['sub'] !== null): ?><span><?= link_or_text($it['subHref'], $it['sub']) ?><?= artist_badges($it['subAid'] ?? null) ?></span><?php endif; ?>
          </div>
          <div class="top-bar" title="<?= count_title((int)$it['plays'], 'play', 'plays') ?>"><span style="width:<?= round($it['pct'], 3) ?>%"></span></div>
          <span class="top-count"><?= number_format($it['plays']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
