<?php
/**
 * My Library (artists, releases, tracks, labels), and the plain list of Weird stats' cut-over point ($plainList). My Library has the
 * Period and Sort menus (partials/library-tools.php: $libPeriod, $libSort); the tabs and the pager keep their choices.
 */
$isArtists = $kind === 'artists';
$isTracks = $kind === 'tracks';
$isLabels = $kind === 'labels';
$aid = static fn(array $r): ?int => !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
$artistLink = static fn(array $r, string $label): string => link_or_text(artist_href($aid($r), $r['artist_name'] ?? $label), $label);
$releaseLink = static fn(array $r, string $label): string => link_or_text(release_href($aid($r), $r['artist_name'] ?? '', !empty($r['release_id']) ? (int)$r['release_id'] : null, $label), $label);
$trackLink = static fn(array $r): string => link_or_text(track_href($aid($r), $r['artist_name'], !empty($r['release_id']) ? (int)$r['release_id'] : null, $r['release_name'] ?? '', !empty($r['track_id']) ? (int)$r['track_id'] : null, $r['name']), $r['name']);
?>
<?php if (!empty($plainList)): /* one list, no tabs or pages (Weird stats' cut-over point) */
  ['heading' => $heading, 'headSub' => $headSub, 'crumbs' => $crumbs] = $plainList;
  $level = 'all'; $total = 0; $prevUrl = $nextUrl = null;
  require __DIR__ . '/partials/timeline-head.php';
else: ?>
<div class="page-heading" data-mini-bar="controls">   <?php /* the compact bar: the title, the tabs and the page (app.js) */ ?>
  <div>
    <p class="eyebrow"><?= e(your_t('YOUR MUSIC')) ?></p>
    <h1><?= e(t(can_edit() ? 'My Library' : 'Library')) ?></h1>
    <p class="muted"><?= e(your_t('Your artists, releases, tracks and labels.')) ?></p>
  </div>
</div>

<?php
// The choices of the Period and Sort menus, as a query string: only what differs from all time, most listens first
$libQuery = array_filter(['period' => $libPeriod['key'] !== 'all' ? $libPeriod['key'] : null, 'from' => $libPeriod['key'] === 'custom' ? $libPeriod['fromDate'] : null,
    'to' => $libPeriod['key'] === 'custom' ? $libPeriod['toDate'] : null, 'sort' => $libSort !== 'plays' ? $libSort : null], static fn($v): bool => $v !== null);
$libQs = $libQuery ? '?' . http_build_query($libQuery) : '';
$tabItems = ['artists' => ['/artists' . $libQs, t('Artists')], 'releases' => ['/releases' . $libQs, t('Releases')], 'tracks' => ['/tracks' . $libQs, t('Tracks')], 'labels' => ['/labels' . $libQs, t('Labels')]];
$activeTab = $kind;
$tabsLabel = t('My Library');
require __DIR__ . '/partials/tabs.php';
endif;
?>
<?php
$libQuery ??= [];
$pageUrl = static fn(string $kind, int $page): string => purl('/' . $kind) . '?' . http_build_query($libQuery + ['page' => $page]);
$pager = static function (string $kind, int $pageNum, bool $hasNext, int $offset, int $count) use ($pageUrl): string {
    if ($pageNum <= 1 && !$hasNext) return '';
    $out = '<div class="pagination"><span data-mini-page>' . e(t('Page {page} · {from}–{to}', ['page' => $pageNum, 'from' => num($offset + 1), 'to' => num($offset + $count)])) . '</span><div>';
    if ($pageNum > 1) $out .= '<a class="button subtle small" rel="prev" title="' . e(t('Keyboard shortcut: Left arrow')) . '" href="' . e($pageUrl($kind, $pageNum - 1)) . '">' . e(t('← Previous')) . '</a> ';
    if ($hasNext) $out .= '<a class="button subtle small" rel="next" title="' . e(t('Keyboard shortcut: Right arrow')) . '" href="' . e($pageUrl($kind, $pageNum + 1)) . '">' . e(t('Next →')) . '</a>';

    return $out . '</div></div>';
};
$pageNum = (int)($pageNum ?? 1); $hasNext = !empty($hasNext); $offset = (int)($offset ?? 0);
// Artists and releases: "List" rows or a "Covers" grid (the menu above the list; remembered per kind, see view-menu.php)
$gridKind = $isTracks ? null : ($isArtists ? 'artist' : ($isLabels ? 'label' : 'release'));
$covers = $gridKind !== null && list_view($gridKind) === 'covers';
?>
<section class="panel">
  <?php if (empty($plainList) && isset($libPeriod)) require __DIR__ . '/partials/library-tools.php'; ?>
  <?php if (!$rows && $pageNum > 1): ?>
    <div class="empty-state"><strong><?= e(t('No more items')) ?></strong><p><a href="<?= e($pageUrl($kind, 1)) ?>"><?= e(t('Back to the first page')) ?></a></p></div>
  <?php elseif (!$rows && isset($libPeriod) && $libPeriod['key'] !== 'all'): ?>
    <div class="empty-state"><div class="empty-icon">◷</div><strong><?= e(t('No listens in this period.')) ?></strong></div>
  <?php elseif (!$rows): ?>
    <div class="empty-state">
      <div class="empty-icon">♫</div>
      <strong><?= e(t('Nothing here yet')) ?></strong>
      <p><?= e($isLabels ? your_t('Your labels appear once the releases you listened to have their labels (Settings › Metadata › Releases › Covers).') : your_t(['artists' => 'Your artists will appear once scrobbles arrive.', 'releases' => 'Your releases will appear once scrobbles arrive.', 'tracks' => 'Your tracks will appear once scrobbles arrive.'][$kind] ?? 'Your artists will appear once scrobbles arrive.')) ?></p>
    </div>
  <?php else: ?>
    <?= $pager($kind, $pageNum, $hasNext, $offset, count($rows)) ?>
    <div class="library-grid<?= $gridKind !== null ? ' release-grid' : '' ?><?= $covers ? ' is-covers' : '' ?>"<?= $gridKind !== null ? ' data-' . $gridKind . '-grid' : '' ?>>
      <div class="library-row library-header">
        <div class="library-rank">#</div>
        <div class="library-art"></div>
        <div class="library-name"><?= e(t($isArtists ? 'ARTIST' : ($isTracks ? 'TRACK' : ($isLabels ? 'LABEL' : 'RELEASE')))) ?></div>
        <?php if (!$isTracks): ?><div class="library-mb"></div><?php endif; ?>
        <div class="library-plays"><?= plays_head() ?></div>
        <div class="library-date library-last"><?= e(t('LAST')) ?></div>
      </div>
      <?php if ($isLabels): ?>
      <?php foreach ($rows as $i => $row): $lHref = label_href((int)$row['label_id'], $row['name']); ?>
        <div class="library-row">
          <div class="library-rank"><?= $offset + $i + 1 ?></div>
          <div class="library-art<?= $row['is_logo'] ? ' label-logo-tile' : '' ?>"><?= art_link($lHref, $row['artwork_url']) ?></div>
          <div class="library-name"><strong><?= !empty($row['mbid']) ? '<span class="mb-line">' . label_mb_anchor($row['mbid']) . '</span>' : '' ?><?= link_or_text($lHref, $row['name']) ?></strong>
            <span><?= e(tn((int)$row['releases'], '{n} release', '{n} releases')) ?> · <?= e(tn((int)$row['artists'], '{n} artist', '{n} artists')) ?></span></div>
          <div class="library-mb"><?= label_mb_anchor($row['mbid'] ?: null) ?></div>
          <div class="library-plays plays-plain"><?= num((int)$row['plays']) ?><span class="plays-word"> <?= e(\App\I18n::plural((int)$row['plays'], 'play', 'plays')) ?></span></div>
          <div class="library-date library-last"><?= played_date_link((int)$row['last_played']) ?></div>
        </div>
      <?php endforeach; ?>
      <?php else: ?>
      <?php foreach ($rows as $i => $row): ?>
        <div class="library-row">
          <div class="library-rank"><?= $offset + $i + 1 ?></div>
          <?php $rowHref = $isArtists ? artist_href($aid($row), $row['name'])
              : ($isTracks ? track_href($aid($row), $row['artist_name'], !empty($row['release_id']) ? (int)$row['release_id'] : null, $row['release_name'] ?? '', !empty($row['track_id']) ? (int)$row['track_id'] : null, $row['name'])
                           : release_href($aid($row), $row['artist_name'] ?? '', !empty($row['release_id']) ? (int)$row['release_id'] : null, $row['name'])); ?>
          <div class="library-art"><?= art_link($rowHref, $row['artwork_url'] ?? null) ?></div>
          <div class="library-name"><strong>
            <?= $isArtists ? artist_mb_link($row['artist_mbid']) . link_or_text(artist_href($aid($row), $row['name']), $row['name']) . artist_badges($aid($row))
                : ($isTracks ? $trackLink($row) : release_mb_link($row['release_mbid']) . $releaseLink($row, $row['name'])) ?>
          </strong>
          <?php if (!$isArtists): ?>   <?php /* releases: the artist; tracks: artist · release, under the name in small muted text */ ?>
            <span><?= !$isTracks ? artist_mb_link($row['artist_mbid']) : '' ?><?= $artistLink($row, (string)$row['artist_name']) ?><?= artist_badges($aid($row)) ?><?php if ($isTracks && !empty($row['release_name'])): ?> · <?= $releaseLink($row, (string)$row['release_name']) ?><?php endif; ?></span>
          <?php endif; ?>
          </div>
          <?php if (!$isTracks): ?><div class="library-mb"><?= $isArtists ? artist_mb_anchor($row['artist_mbid']) : release_mb_anchor($row['release_mbid']) ?></div><?php endif; ?>
          <div class="library-plays plays-plain"><?= num((int)$row['plays']) ?><span class="plays-word"> <?= e(\App\I18n::plural((int)$row['plays'], 'play', 'plays')) ?></span><?php if (!empty($row['credited_plays'])): ?><span class="plays-credited" title="<?= e(t('Listens of combinations this artist is part of ("A & B"). The rank counts only its own plays.')) ?>"><?= e(tn((int)$row['credited_plays'], '+ {n} credited|one credited play', '+ {n} credited|several credited plays')) ?></span><?php endif; ?></div>
          <div class="library-date library-last"><?= played_date_link((int)$row['last_played']) ?></div>
        </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?= $pager($kind, $pageNum, $hasNext, $offset, count($rows)) ?>
  <?php endif; ?>
</section>
