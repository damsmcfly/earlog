<?php $miniBar = 'title'; require __DIR__ . '/partials/timeline-head.php'; ?>
<section class="panel">
  <div class="panel-heading"><div><h2>One bar per day</h2><p><span class="wide-only">One row per year, newest first. Every month starts at the same position in every row.</span><span class="phone-only">One column per year, newest on the left. Every month starts at the same height in every column.</span></p></div></div>
  <div class="y2y-scroll">
    <div class="y2y">
      <div class="y2y-row y2y-months-row"><span></span>
        <div class="y2y-months"><?php foreach ($monthLabels as $l): ?><span style="--at:<?= (int)$l['col'] + 1 ?>"><?= e($l['text']) ?></span><?php endforeach; ?></div>
      </div>
      <?php foreach ($rows as $row): ?>
        <div class="y2y-row">
          <a class="y2y-year" href="<?= e(purl('/' . (int)$row['year'] . '.html')) ?>"><?= (int)$row['year'] ?></a>
          <div class="y2y-days">
            <?php foreach ($row['cells'] as $c): ?>
              <?php if ($c === null): ?><span class="y2y-blank"></span>
              <?php else: ?><a class="y2y-day px-<?= $c['ms'] ? 'ms' : (int)$c['shade'] ?>" href="<?= e(purl('/' . $c['date'] . '.html')) ?>"<?= day_cell_attrs($c) ?>></a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php require __DIR__ . '/partials/px-legend.php'; ?>
</section>
<?php require __DIR__ . '/partials/milestones.php'; ?>
