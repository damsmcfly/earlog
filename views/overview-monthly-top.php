<?php
/**
 * Artist of the month: the most played artist of every month, one row of twelve per year, newest year first. Expects $years
 * (Overviews::monthlyTop()). The picture opens the month's page, the name the artist's.
 */
$miniBar = 'title';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
?>
<?php if (!$years): ?>
  <section class="panel"><div class="empty-small">No listens yet.</div></section>
<?php else: ?>
<section class="panel">
  <div class="panel-heading"><div><h2>Every month</h2><p>The most played artist of each month; the picture opens the month, the name the artist</p></div></div>
  <div class="mt-years">
    <?php foreach ($years as $row): ?>
    <div class="mt-year">
      <a class="mt-year-label" href="<?= e(purl('/' . (int)$row['year'] . '.html')) ?>"><?= (int)$row['year'] ?></a>
      <div class="mt-months">
        <?php foreach ($row['months'] as $i => $c): ?>
          <?php if ($c === null): ?>
          <div class="mt-cell mt-empty" aria-hidden="true"><span class="mt-month"><?= e(['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][$i]) ?></span></div>
          <?php else: $share = $c['total'] > 0 ? (int)round($c['plays'] / $c['total'] * 100) : 0; ?>
          <div class="mt-cell">
            <a class="mt-art" href="<?= e(purl('/' . $c['key'] . '.html')) ?>" data-tip="<?= e($c['label']) ?>" data-n="<?= (int)$c['plays'] ?>" data-tip-extra="<?= e($c['name'] . ' · ' . $share . ' % of ' . count_title((int)$c['total'], 'listen', 'listens')) ?>"<?= !empty($c['art']) ? ' data-tip-art="' . e($c['art']) . '"' : '' ?>>
              <?php if (!empty($c['art'])): ?><img src="<?= e($c['art']) ?>" alt="" loading="lazy"><?php else: ?><span class="mt-fallback">♪</span><?php endif; ?>
              <span class="mt-month"><?= e($c['short']) ?></span>
            </a>
            <span class="mt-name"><?= link_or_text($c['href'], $c['name']) ?><?= artist_badges($c['aid'] ?? null) ?></span>
            <span class="mt-plays"><?= number_format($c['plays']) ?> <?= $c['plays'] === 1 ? 'play' : 'plays' ?></span>
          </div>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
