<?php $mergePart = 'notice'; require __DIR__ . '/partials/merged-here.php'; ?>
<div class="page-heading">
  <div class="entity-main">
  <p class="eyebrow"><?= e(t('TRACK')) ?></p>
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
      <p class="muted"><?= e(tn((int)$plays, '{n} play', '{n} plays')) ?><?= first_heard($firstHeard ?? null) ?></p><?= rank_line('track', $rank ?? null) ?>
      <?php $mergePart = 'line'; require __DIR__ . '/partials/merged-here.php'; ?>
      <?php if ($name !== $originalName): ?>
      <p class="muted"><?= e(t('Originally “{name}”', ['name' => $originalName])) ?></p>
      <?php endif; ?>
    </div>
  </div>
  </div>
  <div class="entity-side">
  <?php require __DIR__ . '/partials/over-time-chart.php'; ?>
  <div class="entity-menu" data-entity-menu>
  <button class="button entity-menu-toggle" type="button" aria-expanded="false" data-entity-menu-toggle><?= e(t('Actions')) ?> <span aria-hidden="true">▾</span></button>
  <div class="entity-actions">
    <?php if (can_edit()): ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true"><?= e(t('Edit')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Edit')) ?>">
      <button class="button" type="button" data-edit-open aria-label="<?= e(t('Edit name')) ?>" data-tip="<?= e(t('Rename this track. The new name only shows in your library')) ?>"><?= e(t('Name')) ?></button>
      <button class="button" type="button" data-am-open="trackArtistsModal" aria-label="<?= e(t('Edit artists')) ?>" data-tip="<?= e(t('Choose who this track is credited to, instead of the artists of its release')) ?>"><?= e(t('Artists')) ?></button>
    </div>
    </div>
    <div class="labelled-group"><span class="group-label group-label-mobile" aria-hidden="true"><?= e(t('Actions')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Actions')) ?>">
      <button class="button icon-btn" data-tip="<?= e(t('Merge into another track: its listens move there, and future scrobbles follow')) ?>" aria-label="<?= e(t('Merge into another track')) ?>" type="button" data-merge-open><?= icon('merge') ?><span class="btn-text"><?= e(t('Merge')) ?></span></button>
    </div>
    </div>
    <?php endif; ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true"><?= e(t('Look up')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Look up')) ?>">
      <a class="button icon-btn" data-tip="<?= e(t('Search Discogs')) ?>" href="https://www.discogs.com/search/?<?= e(http_build_query(['q' => trim($artist . ' ' . $name), 'type' => 'all'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Search Discogs')) ?>"><?= icon('discogs') ?><span class="btn-text">Discogs</span></a>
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
$amTitle = t('Edit track artists');
$amIntro = t('Choose who this track is by in your library: its listens then count for that artist. The artists of its release are not changed.');
$amHint = t('At least one artist is always kept. A combined credit such as "A & B" can be added as one artist: the track then also shows on the pages of A and of B.');
$amInitial = $trackArtists;
$amHidden = ['track_ids[]' => (int)$tid];
$amMulti = false;
$amEdited = $trackArtistsEdited;
$amCombine = true;
$amResetLabel = $trackDefaultArtist !== '' ? t('Reset to original ({name})', ['name' => $trackDefaultArtist]) : t('Reset to original');
require __DIR__ . '/partials/artists-modal.php';
?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn($plays, '{n} Listen', '{n} Listens')) ?><?= list_range($pg) ?></h2>
    </div>
  </div>
  <div data-pg-body>
  <div class="library-grid">
    <div class="library-row library-header">
      <div class="library-name"><?= e(t('ARTIST')) ?></div>
      <div class="library-date"><?= e(t('WHEN')) ?></div>
    </div>
    <?php foreach ($recent as $r):
      $rrid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
      $raid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
    ?>
    <div class="library-row">
      <div class="library-name"><strong><?php foreach ($r['artists'] as $k => $ra): ?><?= $k > 0 ? ' &amp; ' : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?php endforeach; ?></strong><?php if ($rrid !== null && $r['release_name']): ?><span><?= link_or_text(release_href($raid, $r['artist_name'], $rrid, $r['release_name']), $r['release_name']) ?></span><?php endif; ?></div>
      <div class="library-date"><?= e(ldate('M j, Y · H:i', (int)$r['listened_at'])) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
