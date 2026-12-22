<?php
/** Switch between the whole-history views. Expects $tab: years | top | discovery | pixel | y2y. */
$timelineTabs = [
    'years' => ['/all-time.html', 'Years'],
    'top' => ['/top.html', 'Top of each year'],
    'discovery' => ['/discovery.html', 'Discovery of each year'],
    'pixel' => ['/pixel-grid.html', 'Pixel grid'],
    'y2y' => ['/year-to-year.html', 'Year to year'],
];
?>
<nav class="timeline-tabs" aria-label="Timeline views">
  <?php foreach ($timelineTabs as $key => [$href, $label]): ?>
    <a class="button subtle small<?= ($tab ?? '') === $key ? ' is-active' : '' ?>" href="<?= e(purl($href)) ?>"<?= ($tab ?? '') === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
