<?php
/**
 * Discovery panel: share of artists / releases / tracks heard for the first time in the period, and the most played new one.
 * Expects $discovery (see Timeline::discovery), $periodName and $level; optionally $discoveryYear (+ $discoverySoFar) to title it "Discovery 2026 so far" with a link to that year. Bars are linear (width = share).
 */
$discoveryCards = [['artist', 'New artists', 'artists'], ['release', 'New releases', 'releases'], ['track', 'New tracks', 'tracks']];
?>
<section class="panel">
  <div class="panel-heading">
    <div>
      <h2>Discovery<?php if (isset($discoveryYear)): ?> <a href="<?= e(purl('/' . (int)$discoveryYear . '.html')) ?>"><?= (int)$discoveryYear ?></a><?php if (!empty($discoverySoFar)): ?> <small class="so-far">so far</small><?php endif; ?><?php endif; ?></h2>
      <p><?= $level === 'all' ? 'All-time: everything you ever played counts as new' : 'Heard for the first time in ' . e($periodName) ?></p>
    </div>
  </div>
  <div class="discovery-grid">
    <?php foreach ($discoveryCards as [$kind, $label, $noun]):
      $d = $discovery[$kind];
      $share = $d['pct'] >= 10 ? round($d['pct']) : round($d['pct'], 1); ?>
      <div class="discovery-card">
        <div class="discovery-stat"><span class="discovery-pct"><?= $share ?><small> %</small></span><span class="discovery-label"><?= e($label) ?></span></div>
        <div class="discovery-bar"><span style="width:<?= round($d['pct'], 3) ?>%"></span></div>
        <p class="discovery-count"><?= number_format($d['fresh']) ?> of <?= number_format($d['total']) ?> <?= e($noun) ?> played</p>
        <div class="discovery-sub">Top discovery</div>
        <?php if ($d['top'] !== null): $it = $d['top']; ?>
          <div class="discovery-top">
            <div class="top-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
            <div class="top-text">
              <strong><?= link_or_text($it['href'], $it['name']) ?><?= artist_badges($it['aid'] ?? null) ?></strong>
              <?php if ($it['sub'] !== null && $it['sub'] !== ''): ?><span><?= link_or_text($it['subHref'], $it['sub']) ?><?= artist_badges($it['subAid'] ?? null) ?></span><?php endif; ?>
              <span><?= number_format($it['plays']) ?> <?= (int)$it['plays'] === 1 ? 'listen' : 'listens' ?></span>
            </div>
          </div>
        <?php else: ?>
          <div class="empty-small">Nothing new in this period.</div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</section>
