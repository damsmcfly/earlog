<?php
/**
 * The days behind the Eddington number (Weird stats): every day with at least that many listens, the busiest first, in My Library's
 * list layout. Expects $e and $days (App\Services\WeirdStats::eddingtonDays()).
 */
$crumbs = [['Nerd corner', purl('/nerd-corner.html')], ['Weird stats', purl('/weird-stats.html')], ['Eddington number', null]];
$heading = 'Eddington number';
$headSub = count_title((int)$e, 'day', 'days') . ' with ' . count_title((int)$e, 'listen', 'listens') . ' or more';
$level = 'all'; $total = 0; $prevUrl = $nextUrl = null;
require __DIR__ . '/partials/timeline-head.php';
?>
<section class="panel">
  <?php if (!$days): ?>
    <div class="empty-state"><strong>Nothing here yet</strong><p>Days appear here once you have listens.</p></div>
  <?php else: ?>
    <p class="muted ed-note">The Eddington number is the largest number E of days with at least E listens each. To reach <?= number_format($e + 1) ?>, you need <?= count_title((int)$e + 1, 'day', 'days') ?> with <?= count_title((int)$e + 1, 'listen', 'listens') ?> or more.</p>
    <div class="library-grid">
      <div class="library-row library-header">
        <div class="library-rank">#</div>
        <div class="library-art"></div>
        <div class="library-name">DAY</div>
        <div class="library-plays"><?= plays_head() ?></div>
        <div class="library-date library-last"></div>
      </div>
      <?php foreach ($days as $i => $d): $href = purl('/' . $d['ymd'] . '.html'); ?>
        <div class="library-row">
          <div class="library-rank"><?= $i + 1 ?></div>
          <div class="library-art"><?= art_link($href, $d['art']) ?></div>
          <div class="library-name"><strong><a href="<?= e($href) ?>"><?= e(date('l, F j, Y', (int)strtotime($d['ymd'] . ' 12:00'))) ?></a></strong>
            <?php if ($d['artist'] !== ''): ?><span>Most played: <?= link_or_text($d['artistHref'], $d['artist']) ?><?= artist_badges($d['aid']) ?> (<?= number_format($d['artistPlays']) ?>)</span><?php endif; ?></div>
          <div class="library-plays plays-plain"><?= number_format($d['n']) ?><span class="plays-word"> <?= (int)$d['n'] === 1 ? 'play' : 'plays' ?></span></div>
          <div class="library-date library-last"></div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
