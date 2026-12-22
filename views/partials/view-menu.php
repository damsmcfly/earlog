<?php
/**
 * Layout menu of a list of releases or artists: "List" (rows) or "Covers" (a grid of large covers). Optional $viewKind
 * ('release', the default, 'artist' or 'label'); the current layout comes from list_view(). Every menu of a kind switches every
 * list of that kind on the page together ([data-release-grid] / [data-artist-grid] / [data-label-grid]); the choice is kept in the
 * release_view / artist_view / label_view cookie, read by the server so the page opens in it (see app.js).
 */
$viewKind = in_array($viewKind ?? 'release', ['artist', 'label'], true) ? $viewKind : 'release';
$currentView = list_view($viewKind);
$views = [
    'list' => ['List', 'Rows with plays and dates', '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 3h12M2 8h12M2 13h12"/></svg>'],
    'covers' => ['Covers', 'Large artwork in a grid', '<svg viewBox="0 0 16 16" aria-hidden="true"><rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/><rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/></svg>'],
];
?>
<div class="view-menu" data-view-menu="<?= e($viewKind) ?>">
  <button class="button subtle small view-menu-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-label="Layout" data-view-toggle>
    <span class="view-icon" data-view-icon><?= $views[$currentView][2] ?></span><span data-view-current><?= e($views[$currentView][0]) ?></span> <span aria-hidden="true">▾</span>
  </button>
  <div class="view-menu-list">
    <div class="button-group" role="group" aria-label="Layout">
      <?php foreach ($views as $key => [$label, $help, $icon]): ?>
        <button class="button<?= $key === $currentView ? ' is-current' : '' ?>" type="button" data-view="<?= e($key) ?>" aria-pressed="<?= $key === $currentView ? 'true' : 'false' ?>">
          <span class="view-icon"><?= $icon ?></span><span class="view-text"><b><?= e($label) ?></b><small><?= e($help) ?></small></span>
        </button>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php unset($viewKind); ?>
