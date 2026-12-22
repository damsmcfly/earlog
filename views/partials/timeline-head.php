<?php
/**
 * Breadcrumb + title + previous/next buttons of the period pages. Expects:
 *   $crumbs [[label, href|null], ...]   $heading   $total   $level   $prevUrl / $nextUrl (null = disabled)
 *   optional $miniBar: the compact bar (app.js) shown once this header scrolls away: true for the period pages (the date, the count,
 *   the arrows), else 'title', 'sections' (and the section being read) or 'controls' (and the tabs and order buttons)
 */
?>
<nav class="crumbs" aria-label="Breadcrumb">
  <?php foreach ($crumbs as $i => $crumb): ?>
    <?php if ($i > 0): ?><span class="crumb-sep">›</span><?php endif; ?>
    <?php if ($crumb[1] !== null): ?><a href="<?= e($crumb[1]) ?>"><?= e($crumb[0]) ?></a><?php else: ?><span aria-current="page"><?= e($crumb[0]) ?></span><?php endif; ?>
  <?php endforeach; ?>
</nav>
<div class="period-head<?= isset($headSub) ? ' has-sub' : '' ?>"<?= !empty($miniBar) ? ' data-mini-bar="' . e($miniBar === true ? 'period' : (string)$miniBar) . '"' : '' ?>>   <?php /* has-sub: a written subtitle, under the title on phones */ ?>
  <div class="period-title">
    <h1><?php if (!empty($headingShort)): ?><span class="date-full"><?= e($heading) ?></span><span class="date-short"><?= e($headingShort) ?></span><?php else: ?><?= e($heading) ?><?php endif; ?></h1>
    <span class="muted"><?= isset($headSub) ? e($headSub) : number_format($total) . ($total === 1 ? ' listen' : ' listens') ?></span>
  </div>
  <?php if ($level !== 'all'): ?>
    <div class="period-nav">
      <?php if ($prevUrl !== null): ?><a class="button subtle period-btn" href="<?= e($prevUrl) ?>" rel="prev" aria-label="Previous period" title="<?= $level === 'day' ? 'Keyboard shortcut: Left arrow' : 'Previous period' ?>">&lt;</a>
      <?php else: ?><span class="button subtle period-btn is-disabled" aria-disabled="true" title="Nothing earlier">&lt;</span><?php endif; ?>
      <?php if ($nextUrl !== null): ?><a class="button subtle period-btn" href="<?= e($nextUrl) ?>" rel="next" aria-label="Next period" title="<?= $level === 'day' ? 'Keyboard shortcut: Right arrow' : 'Next period' ?>">&gt;</a>
      <?php else: ?><span class="button subtle period-btn is-disabled" aria-disabled="true" title="This is the current period">&gt;</span><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
