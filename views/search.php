<?php
/**
 * Top-bar search results by kind: artists, releases (each with its List / Covers menu), then tracks; a few of each with "Show all",
 * or one kind in full ($type), 100 a page. The matching listens (to delete some) are one link away (type=listens).
 * Expects $search, $type ('' | artists | releases | tracks), $sections [kind => [rows, total]], $pageNum, $perPage, $listenCount.
 */
$searchUrl = static fn(array $params): string => purl('/history') . '?' . http_build_query(['q' => $search] + $params);
$titles = ['artists' => [t_key('{n} artist'), t_key('{n} artists'), t_key('ARTIST')], 'releases' => [t_key('{n} release'), t_key('{n} releases'), t_key('RELEASE')], 'tracks' => [t_key('{n} track'), t_key('{n} tracks'), t_key('TRACK')]];
$total = array_sum(array_map(static fn(array $s): int => (int)$s['total'], $sections));

// The artist of a release or track as shown: the label (Various Artists, artists edited by hand), else its own artist.
$artistOf = static function (array $r): string {
    if (isset($r['artist_label'])) {
        $id = $r['label_artist_id'] !== null ? (int)$r['label_artist_id'] : null;
        return $id !== null ? link_or_text(artist_href($id, (string)$r['artist_label']), (string)$r['artist_label']) . artist_badges($id) : e((string)$r['artist_label']);
    }
    $id = $r['artist_id'] !== null ? (int)$r['artist_id'] : null;
    return $r['artist_name'] !== '' ? link_or_text(artist_href($id, (string)$r['artist_name']), (string)$r['artist_name']) . artist_badges($id) : '';
};
$pager = static function (string $kind, int $total) use ($pageNum, $perPage, $searchUrl): string {
    if ($perPage <= 0 || $total <= $perPage) return '';
    $out = '<div class="pagination"><span>' . e(t('Page {page} · {from}–{to} of {total}', ['page' => $pageNum, 'from' => num(($pageNum - 1) * $perPage + 1), 'to' => num(min($total, $pageNum * $perPage)), 'total' => num($total)])) . '</span><div>';
    if ($pageNum > 1) $out .= '<a class="button subtle small" rel="prev" title="' . e(t('Keyboard shortcut: Left arrow')) . '" href="' . e($searchUrl(['type' => $kind, 'page' => $pageNum - 1])) . '">' . e(t('← Previous')) . '</a> ';
    if ($pageNum * $perPage < $total) $out .= '<a class="button subtle small" rel="next" title="' . e(t('Keyboard shortcut: Right arrow')) . '" href="' . e($searchUrl(['type' => $kind, 'page' => $pageNum + 1])) . '">' . e(t('Next →')) . '</a>';
    return $out . '</div></div>';
};
?>
<div class="page-heading">
  <div>
    <p class="eyebrow"><?= e(your('YOUR MUSIC')) ?></p>
    <h1><?= e(t('Search: “{q}”', ['q' => $search])) ?></h1>
    <p class="muted">
      <?php if ($type !== ''): ?><a href="<?= e($searchUrl([])) ?>">&larr; <?= e(t('All results')) ?></a> · <?php endif; ?>
      <a href="<?= e($searchUrl(['type' => 'listens'])) ?>"><?= e(tn($listenCount, '{n} matching listen', '{n} matching listens')) ?></a>
      <span class="small-text"><?= e(t('(artist, track or release)')) ?></span> ·
      <a class="clear-link" href="<?= e(purl('/today.html')) ?>"><?= e(t('Clear')) ?></a>
    </p>
  </div>
</div>

<?php if ($total === 0): ?>
<section class="panel">
  <div class="empty-state">
    <div class="empty-icon">◷</div>
    <strong><?= e(t('No artist, release or track named like that')) ?></strong>
    <p><?= e($listenCount > 0 ? t('Some listens still match it: see the matching listens above.') : t('Try a different search.')) ?></p>
  </div>
</section>
<?php endif; ?>

<?php foreach ($sections as $kind => $section):
  $rows = $section['rows'];
  if (!$rows) continue;
  $isArtists = $kind === 'artists';
  $isTracks = $kind === 'tracks';
  $gridKind = $isArtists ? 'artist' : 'release';
  $covers = !$isTracks && list_view($gridKind) === 'covers';
?>
<section class="panel search-section" id="search-<?= e($kind) ?>">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn((int)$section['total'], $titles[$kind][0], $titles[$kind][1])) ?></h2>
      <?php if ($type === '' && $section['total'] > count($rows)): ?>
      <a class="show-all" href="<?= e($searchUrl(['type' => $kind])) ?>"><?= e(t('Show all {n}', ['n' => num((int)$section['total'])])) ?></a>
      <?php endif; ?>
    </div>
    <div class="panel-tools">
      <?php if (!$isTracks): $viewKind = $gridKind; require __DIR__ . '/partials/view-menu.php'; endif; ?>
    </div>
  </div>
  <?= $pager($kind, (int)$section['total']) ?>
  <div class="library-grid<?= $isTracks ? '' : ' release-grid' ?><?= $covers ? ' is-covers' : '' ?>"<?= $isTracks ? '' : ' data-' . $gridKind . '-grid' ?>>
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name"><?= e(t($titles[$kind][2])) ?></div>
      <?php if (!$isTracks): ?><div class="library-mb"></div><?php endif; ?>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last"><?= e(t('LAST')) ?></div>
    </div>
    <?php foreach ($rows as $r):
      if ($isArtists) {
          $href = artist_href((int)$r['artist_id'], (string)$r['name']);
      } elseif ($isTracks) {
          $href = track_href($r['artist_id'], (string)$r['artist_name'], $r['release_id'], (string)$r['release_name'], (int)$r['track_id'], (string)$r['name']);
      } else {
          $href = release_href($r['artist_id'], (string)$r['artist_name'], (int)$r['release_id'], (string)$r['name']);
      }
      $plays = (int)$r['plays'];
      $credited = $isArtists ? (int)$r['credited'] : 0;
    ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($href, $r['artwork_url'] ?? null, $isTracks ? '♫' : '♪') ?></div>
      <div class="library-name">
        <strong><?= $isArtists ? artist_mb_link($r['mbid']) : (!$isTracks ? release_mb_link($r['mbid'] !== '' ? $r['mbid'] : null) : '') ?><?= link_or_text($href, (string)$r['name']) ?><?= $isArtists ? artist_badges((int)$r['artist_id']) : '' ?></strong>
        <?php if ($isTracks): ?>
        <span><?= $artistOf($r) ?><?php if ($r['release_name'] !== ''): ?> · <?= link_or_text(release_href($r['artist_id'], (string)$r['artist_name'], $r['release_id'], (string)$r['release_name']), (string)$r['release_name']) ?><?php endif; ?></span>
        <?php elseif (!$isArtists): ?>
        <span><?= $artistOf($r) ?></span>
        <?php endif; ?>
      </div>
      <?php if (!$isTracks): ?><div class="library-mb"><?= $isArtists ? artist_mb_anchor($r['mbid']) : release_mb_anchor($r['mbid'] !== '' ? $r['mbid'] : null) ?></div><?php endif; ?>
      <?php /* as in My Library: the plays as a number (no bar), and an artist's credited plays after them */ ?>
      <div class="library-plays plays-plain"><?php if ($plays > 0): ?><?= num($plays) ?><span class="plays-word"> <?= e(\App\I18n::plural($plays, 'play', 'plays')) ?></span><?php endif; ?><?php if ($credited > 0): ?><span class="plays-credited" title="<?= e(t('Listens of combinations this artist is part of ("A & B"). The rank counts only its own plays.')) ?>"><?= e($plays > 0 ? tn($credited, '+ {n} credited|one credited play', '+ {n} credited|several credited plays') : tn($credited, '{n} credited play', '{n} credited plays')) ?></span><?php endif; ?></div>
      <div class="library-date library-last"><?= !empty($r['last_played']) ? played_date_link((int)$r['last_played']) : '—' ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= $pager($kind, (int)$section['total']) ?>
</section>
<?php endforeach; ?>
