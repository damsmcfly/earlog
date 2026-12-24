<?php
// A label's page (App\Services\Labels::page()): its artists, its releases and their tracks in your library, most played first. Same layout as the
// artist and release pages, but one list at a time, in tabs. Each list is paged by 100 (list_page()); the plays bars of a list are scaled
// on its most played row, whatever its page.
$artistMax = max_plays($artists ?? []);
$releaseMax = max_plays($releases ?? []);
$trackMax = max_plays($tracks ?? []);
$releaseView = list_view('release');
$artistView = list_view('artist');
?>
<?php $mergePart = 'notice'; $mergeKind = 'label'; require __DIR__ . '/partials/merged-here.php'; ?>
<div class="page-heading">
  <div class="entity-main">
  <p class="eyebrow">LABEL</p>
  <div class="entity-header">
    <div class="entity-cover<?= !empty($logoUrl) ? ' label-logo-tile' : '' ?>">
      <?php if (!empty($logoUrl)): ?>
      <img src="<?= e($logoUrl) ?>" alt="Logo of <?= e($name) ?>">
      <?php elseif (!empty($cover)): ?>
      <?= zoomable_img($cover, 'View the cover larger') ?>
      <?php else: ?>
      <div class="entity-cover-fallback">♪</div>
      <?php endif; ?>
    </div>
    <div class="entity-text">
      <h1 class="entity-title"><?php if (!empty($mbid)): ?><span class="h1-mb"><?= label_mb_anchor($mbid) ?></span><?php endif; ?><?= e($name) ?></h1>
      <p class="muted"><?= number_format(count($releases)) ?> <?= count($releases) === 1 ? 'release' : 'releases' ?> · <?= number_format(count($artists)) ?> <?= count($artists) === 1 ? 'artist' : 'artists' ?></p>
      <p class="muted"><?= count_title((int)$plays, 'play', 'plays') ?><?= first_heard($firstHeard ?? null) ?></p>
      <?php $mergePart = 'line'; require __DIR__ . '/partials/merged-here.php'; ?>
    </div>
  </div>
  </div>
  <div class="entity-side">
  <div class="entity-menu" data-entity-menu>
  <button class="button entity-menu-toggle" type="button" aria-expanded="false" data-entity-menu-toggle>Actions <span aria-hidden="true">▾</span></button>
  <div class="entity-actions">
    <?php if (can_edit()): ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true">Edit</span>
    <div class="button-group" role="group" aria-label="Edit">
      <button class="button" type="button" data-artwork-open data-tip="Add or replace the logo: its logo on Wikidata, an upload, a paste or a link" aria-label="<?= !empty($logoUrl) ? 'Edit logo' : 'Add logo' ?>">Logo</button>
      <?php if ($plays > 0): ?>
      <button class="button" type="button" data-editions-open data-tip="Switch its releases to their editions on another label, found on MusicBrainz" aria-label="Switch to editions on another label">Editions</button>
      <?php endif; ?>
    </div>
    </div>
    <?php if ($plays > 0): ?>
    <div class="labelled-group"><span class="group-label group-label-mobile" aria-hidden="true">Actions</span>
    <div class="button-group" role="group" aria-label="Actions">
      <button class="button icon-btn" data-tip="Merge with another label: in your library, the releases of one are listed under the other" aria-label="Merge with another label" type="button" data-merge-open><?= icon('merge') ?><span class="btn-text">Merge</span></button>
    </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true">Look up</span>
    <div class="button-group" role="group" aria-label="Look up">
      <a class="button icon-btn" data-tip="Search Discogs" href="https://www.discogs.com/search/?<?= e(http_build_query(['q' => $name, 'type' => 'label'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="Search Discogs"><?= icon('discogs') ?><span class="btn-text">Discogs</span></a>
      <?php if (!empty($mbid)): ?>
      <a class="button icon-btn" href="https://musicbrainz.org/label/<?= e($mbid) ?>" target="_blank" rel="noopener" aria-label="View in MusicBrainz" data-tip="View in MusicBrainz"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php else: ?>
      <a class="button icon-btn" href="https://musicbrainz.org/search?<?= e(http_build_query(['query' => $name, 'type' => 'label'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="Search MusicBrainz" data-tip="Search MusicBrainz"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php endif; ?>
    </div>
    </div>
  </div>
  </div>
  </div>
</div>

<?php if (can_edit()) {
    $artworkKind = 'label'; require __DIR__ . '/partials/artwork-modal.php';
    if ($plays > 0) { $mergeKind = 'label'; $mergePath = '/label/' . (int)$lid . '/merge'; $mergeId = (int)$lid; $mergeLabel = $name; $mergeSub = ''; require __DIR__ . '/partials/merge-modal.php'; require __DIR__ . '/partials/editions-modal.php'; }
} ?>

<?php if (empty($releases)): ?>
<section class="panel"><div class="empty-state"><div class="empty-icon">♫</div><strong>No listens yet</strong><p>None of the releases of this label in your library has been played.</p></div></section>
<?php else:
// The tabs: ?tab=releases, ?tab=tracks (artists without one). Only the active tab's page is sent; a tab link starts its list on page 1.
$lists = array_filter(['artists' => [$artists, 'Artists'], 'releases' => [$releases, 'Releases'], 'tracks' => [$tracks, 'Tracks']], static fn(array $l): bool => $l[0] !== []);
$firstTab = (string)array_key_first($lists);
$activeTab = isset($lists[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : $firstTab;
$labelHref = (string)label_href((int)$lid, $name);
$tabItems = [];
foreach ($lists as $key => [, $label]) $tabItems[$key] = [$labelHref . ($key === $firstTab ? '' : '?tab=' . $key), $label];
$tabsLabel = 'Lists of the label';
require __DIR__ . '/partials/tabs.php';
$pg = list_page(count($lists[$activeTab][0]), $activeTab);
$pageRows = list_slice($lists[$activeTab][0], $pg);
?>
<?php if ($activeTab === 'artists'): ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(count_title(count($artists), 'Artist', 'Artists')) ?><?= list_range($pg) ?></h2>
    </div>
    <?php $viewKind = 'artist'; require __DIR__ . '/partials/view-menu.php'; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid release-grid<?= $artistView === 'covers' ? ' is-covers' : '' ?>" data-artist-grid>
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name">ARTIST</div>
      <div class="library-mb"></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last">LAST</div>
    </div>
    <?php foreach ($pageRows as $a): $href = artist_href((int)$a['artist_id'], $a['name']); ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($href, $a['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= artist_mb_link($a['mbid'] ?? null) ?><?= link_or_text($href, (string)$a['name']) ?><?= artist_badges((int)$a['artist_id']) ?></strong><span><?= number_format((int)$a['releases']) ?> <?= (int)$a['releases'] === 1 ? 'release' : 'releases' ?></span></div>
      <div class="library-mb"><?= artist_mb_anchor($a['mbid'] ?? null) ?></div>
      <div class="library-plays"><?= plays_bar((int)$a['plays'], $artistMax) ?></div>
      <div class="library-date library-last"><?= played_date_link((int)$a['last_played']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php elseif ($activeTab === 'releases'): ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(count_title(count($releases), 'Release', 'Releases')) ?><?= list_range($pg) ?></h2>
    </div>
    <?php $viewKind = 'release'; require __DIR__ . '/partials/view-menu.php'; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid release-grid<?= $releaseView === 'covers' ? ' is-covers' : '' ?>" data-release-grid>
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name">RELEASE</div>
      <div class="library-mb"></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last">LAST</div>
    </div>
    <?php foreach ($pageRows as $r): $relHref = release_href($r['artist_id'], $r['artist_name'], (int)$r['release_id'], $r['title']); $artHref = artist_href($r['artist_id'], $r['artist_name']); ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($relHref, $r['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= release_mb_link($r['mbid'] !== '' ? $r['mbid'] : null) ?><?= link_or_text($relHref, (string)$r['title']) ?></strong><?php if (isset($relHints[(int)$r['release_id']])): ?><span class="rel-hint"><?= e($relHints[(int)$r['release_id']]) ?></span><?php endif; ?><span><?= link_or_text($artHref, (string)$r['artist_name']) ?><?= $r['artist_id'] ? artist_badges((int)$r['artist_id']) : '' ?></span></div>
      <div class="library-mb"><?= release_mb_anchor($r['mbid'] !== '' ? $r['mbid'] : null) ?></div>
      <div class="library-plays"><?= plays_bar((int)$r['plays'], $releaseMax) ?></div>
      <div class="library-date library-last"><?= played_date_link((int)$r['last_played']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php else: ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(count_title(count($tracks), 'Track', 'Tracks')) ?><?= list_range($pg) ?></h2>
    </div>
  </div>
  <div data-pg-body>
  <div class="library-grid">
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name">TRACK</div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last">LAST</div>
    </div>
    <?php foreach ($pageRows as $t):
        $tHref = track_href($t['artist_id'], $t['artist_name'], $t['release_id'], $t['release_title'], (int)$t['track_id'], $t['track_name']);
        $relHref = release_href($t['release_artist_id'], $t['release_artist_name'], $t['release_id'], $t['release_title']); ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($tHref, $t['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= link_or_text($tHref, (string)$t['track_name']) ?></strong><span><?= link_or_text(artist_href($t['artist_id'], $t['artist_name']), (string)$t['artist_name']) ?><?= $t['artist_id'] ? artist_badges((int)$t['artist_id']) : '' ?><?php if ($t['release_title'] !== ''): ?> · <?= link_or_text($relHref, $t['release_title']) ?><?php endif; ?></span></div>
      <div class="library-plays"><?= plays_bar((int)$t['plays'], $trackMax) ?></div>
      <div class="library-date library-last"><?= played_date_link((int)$t['last_played']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>
