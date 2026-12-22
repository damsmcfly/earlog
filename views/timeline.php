<div class="timeline">
<?php $miniBar = true; require __DIR__ . '/partials/timeline-head.php'; ?>

<div class="bar-list">
  <?php foreach ($bars as $b):
    $fill = $b['count'] > 0 ? 'width:max(' . round($b['pct'], 3) . '%,2px)' : 'width:0';
    $inner = '<span class="bar-label">' . e($b['label']) . '</span><span class="bar-count">' . ($b['future'] ? '' : number_format($b['count'])) . '</span>'
           . '<span class="bar-track"><span class="bar-fill" style="' . $fill . '"></span>'
           . ($b['top'] !== null ? '<span class="bar-top">' . e($b['top']) . '</span>' : '') . '</span>';
  ?>
    <?php if ($b['future']): ?>
      <div class="bar-row is-future" aria-disabled="true"><?= $inner ?></div>
    <?php else: ?>
      <a class="bar-row" href="<?= e($b['href']) ?>" title="<?= number_format($b['count']) ?> <?= (int)$b['count'] === 1 ? 'listen' : 'listens' ?>"><?= $inner ?></a>
    <?php endif; ?>
  <?php endforeach; ?>
</div>

<?php if (!empty($discovery) && $level !== 'all') require __DIR__ . '/partials/discovery-panel.php'; ?>

<div class="top-grid">
  <?php $topTitle = 'Top artists'; $topItems = $topArtists; require __DIR__ . '/partials/top-list.php'; ?>
  <?php $topTitle = 'Top releases'; $topItems = $topReleases; require __DIR__ . '/partials/top-list.php'; ?>
</div>

<div class="chart-grid chart-grid--<?= count($charts) ?>">
  <?php foreach ($charts as $chartKey => $chart): require __DIR__ . '/partials/chart-panel.php'; endforeach; ?>
</div>

<?php if (!empty($growth)) require __DIR__ . '/partials/growth-chart.php'; ?>

<?php $pg = list_page($total, 'listens', $pageNum, $perPage); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading"><div><h2>Listens<?= list_range($pg) ?></h2><p><?= e($periodName === 'all-time' ? your('All your listens, newest first') : 'Listens of ' . $periodName . ', newest first') ?></p></div></div>
  <div data-pg-body>
  <?php if (!$listens): ?>
    <div class="empty-small">No listens in this period.</div>
  <?php else: ?>
    <div class="library-grid">
      <div class="library-row library-header">
        <div class="library-art"></div>
        <div class="library-name">TRACK</div>
        <div class="library-date">WHEN</div>
      </div>
      <?php foreach ($listens as $row): $timeFormat = 'M j, Y · H:i'; require __DIR__ . '/partials/listen-row.php'; endforeach; ?>
    </div>
    <?= list_pager($pg) ?>
  <?php endif; ?>
  </div>
</section>
</div>
