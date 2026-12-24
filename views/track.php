<?php $mergePart = 'notice'; require __DIR__ . '/partials/merged-here.php'; ?>
<div class="page-heading">
  <div class="entity-main">
  <p class="eyebrow">TRACK</p>
  <div class="entity-header">
    <div class="entity-cover">
      <?php if (!empty($artwork_url)): ?>
      <img src="<?= e($artwork_url) ?>" alt="" class="entity-cover-img">
      <?php else: ?>
      <div class="entity-cover-fallback">♪</div>
      <?php endif; ?>
    </div>
    <?php
    // As on a release page, but only the artists carry a MusicBrainz icon.
    $byLine = implode(' &amp; ', array_map(static fn(array $ta): string => artist_credit_links((int)$ta['id'], (string)$ta['name'], $ta['members'] ?? [], (string)($ta['mbid'] ?? '')), $trackArtists));
    ?>
    <div class="entity-text">
      <h1 class="entity-title"><?= e($name) ?><?= rank_badge('track', $rank ?? null) ?></h1>
      <?php if ($byLine !== ''): ?><p class="entity-by"><?= $byLine ?></p><?php endif; ?>
      <p class="muted"><?= count_title((int)$plays, 'play', 'plays') ?><?= first_heard($firstHeard ?? null) ?></p><?= rank_line('track', $rank ?? null) ?>
      <?php $mergePart = 'line'; require __DIR__ . '/partials/merged-here.php'; ?>
      <?php if ($name !== $originalName): ?>
      <p class="muted">Originally “<?= e($originalName) ?>”</p>
      <?php endif; ?>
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
      <button class="button" type="button" data-edit-open aria-label="Edit name" data-tip="Rename this track. The new name only shows in your library">Name</button>
      <button class="button" type="button" data-am-open="trackArtistsModal" aria-label="Edit artists" data-tip="Choose who this track is credited to, instead of the artists of its release">Artists</button>
    </div>
    </div>
    <div class="labelled-group"><span class="group-label group-label-mobile" aria-hidden="true">Actions</span>
    <div class="button-group" role="group" aria-label="Actions">
      <button class="button icon-btn" data-tip="Merge into another track: its listens move there, and future scrobbles follow" aria-label="Merge into another track" type="button" data-merge-open><?= icon('merge') ?><span class="btn-text">Merge</span></button>
    </div>
    </div>
    <?php endif; ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true">Look up</span>
    <div class="button-group" role="group" aria-label="Look up">
      <a class="button icon-btn" data-tip="Search Discogs" href="https://www.discogs.com/search/?<?= e(http_build_query(['q' => trim($artist . ' ' . $name), 'type' => 'all'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="Search Discogs"><?= icon('discogs') ?><span class="btn-text">Discogs</span></a>
    </div>
    </div>
  </div>
  </div>
  </div>
</div>
<?php
$mergeKind = 'track';
$mergePath = '/track/' . (int)$tid . '/merge';
$mergeId = (int)$tid;
$mergeLabel = $name;
require __DIR__ . '/partials/merge-modal.php';

$editKind = 'track';
$editPath = '/track/' . (int)$tid . '/name';
$editCurrent = $name;
$editOriginal = $originalName;
require __DIR__ . '/partials/edit-name-modal.php';

$amId = 'trackArtistsModal';
$amAction = '/tracks/artists';
$amTitle = 'Edit track artists';
$amIntro = 'Choose who this track is by in your library. The artists of its release are not changed, and neither are the plays.';
$amHint = 'At least one artist is always kept. A combined credit such as "A & B" can be added as one artist: the track then also shows on the pages of A and of B.';
$amInitial = $trackArtists;
$amHidden = ['track_ids[]' => (int)$tid];
$amMulti = false;
$amEdited = $trackArtistsEdited;
$amCombine = true;
$amResetLabel = 'Reset to original' . ($trackDefaultArtist !== '' ? ' (' . $trackDefaultArtist . ')' : '');
require __DIR__ . '/partials/artists-modal.php';
?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(count_title($plays, 'Listen', 'Listens')) ?><?= list_range($pg) ?></h2>
    </div>
  </div>
  <div data-pg-body>
  <div class="library-grid">
    <div class="library-row library-header">
      <div class="library-name">ARTIST</div>
      <div class="library-date">WHEN</div>
    </div>
    <?php foreach ($recent as $r):
      $rrid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
      $raid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
    ?>
    <div class="library-row">
      <div class="library-name"><strong><?php foreach ($r['artists'] as $k => $ra): ?><?= $k > 0 ? ' &amp; ' : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?php endforeach; ?></strong><?php if ($rrid !== null && $r['release_name']): ?><span><?= link_or_text(release_href($raid, $r['artist_name'], $rrid, $r['release_name']), $r['release_name']) ?></span><?php endif; ?></div>
      <div class="library-date"><?= e(date('M j, Y · H:i', (int)$r['listened_at'])) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
