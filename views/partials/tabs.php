<?php
/**
 * Tab strip that sits on top of a panel. Expects $tabItems [key => [href, label, optional number of rows]] and $activeTab (a key);
 * optional $tabsLabel for screen readers. Each tab is a link to a page, so tabs work without JavaScript. An href may carry a query
 * string (/lifespans.html?kind=releases): only its path goes through purl().
 */
$tabHref = static function (string $href): string {
    $parts = explode('?', $href, 2);
    return purl($parts[0]) . (isset($parts[1]) ? '?' . $parts[1] : '');
};
?>
<nav class="tabs" aria-label="<?= e($tabsLabel ?? t('Sections')) ?>">
  <?php foreach ($tabItems as $key => $tabItem): [$href, $label] = $tabItem; ?>
    <a class="tab tab-<?= e($key) ?><?= $key === $activeTab ? ' is-active' : '' ?>" href="<?= e($tabHref($href)) ?>"<?= $key === $activeTab ? ' aria-current="page"' : '' ?>><?= e($label) ?><?php if (isset($tabItem[2])): ?> <span class="tab-count"><?= num((int)$tabItem[2]) ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</nav>
