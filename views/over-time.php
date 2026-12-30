<?php
/** Listening over time of an artist, release, track or label on a page of its own (its window's content, see over-time.php). */
?>
<div class="page-heading">
  <div>
    <nav class="crumbs" aria-label="<?= e(t('Breadcrumb')) ?>"><?php if (!empty($otBack)): ?><a href="<?= e($otBack) ?>"><?= e($otName) ?></a><?php else: ?><span><?= e($otName) ?></span><?php endif; ?><span class="crumb-sep">›</span><span aria-current="page"><?= e(t('Listening over time')) ?></span></nav>
    <h1><?= e(t('Listening over time')) ?></h1>
  </div>
</div>
<section class="panel over-time-page">
  <?php require __DIR__ . '/partials/over-time.php'; ?>
</section>
