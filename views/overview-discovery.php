<?php $miniBar = 'sections'; require __DIR__ . '/partials/timeline-head.php'; ?>
<?php if (!$years): ?>
  <section class="panel"><div class="empty-small">Discovery needs at least two years of listening.</div></section>
<?php else: ?>
  <?php foreach ($years as $y):
    $discovery = $y['discovery'];
    $level = 'year';
    $periodName = (string)$y['year'];
    $discoveryYear = $y['year'];
    $discoverySoFar = $y['soFar'];
    require __DIR__ . '/partials/discovery-panel.php';
  endforeach; ?>
<?php endif; ?>
