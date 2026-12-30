<?php
// plays bars: the most played release (own or credited) and the most played track are full width
$releaseMax = max_plays($releases ?? [], $creditedReleases ?? []);
$trackMax = max_plays($tracks ?? [], $unassigned ?? []);
// Layout of the release lists: rows or a grid of covers (the menu in their headings; the choice is kept in a cookie)
$releaseView = list_view('release');
// The owner's controls (selection boxes, windows, forms) are not in a visitor's page at all.
$edit = can_edit();
// "Select all" boxes only where something can be moved (scrobbled under this artist)
$movableReleases = $edit ? count(array_filter($releases ?? [], static fn(array $r): bool => !empty($r['release_id']) && (int)($r['own_plays'] ?? $r['plays']) > 0)) : 0;
$movableTracks = $edit ? count(array_filter($tracks ?? [], static fn(array $t): bool => (int)($t['own_plays'] ?? $t['plays']) > 0)) : 0;
?>
<?php require __DIR__ . '/partials/review-bar.php'; ?>
<?php $mergePart = 'notice'; require __DIR__ . '/partials/merged-here.php'; ?>
<div class="page-heading">
  <div class="entity-main">
  <p class="eyebrow"><?= e(t('ARTIST')) ?></p>
  <div class="entity-header">
    <div class="entity-cover">
      <?php if (!empty($artistImage)): ?>
      <?= zoomable_img($artistImage, t('View the picture of {name} larger', ['name' => $name]), $zoomSet ?? [], !empty($gallery) ? '/artist/' . (int)$aid . '/image/pick' : '') ?>
      <?php else: ?>
      <div class="entity-cover-fallback">♪</div>
      <?php endif; ?>
    </div>
    <div class="entity-text">
      <h1 class="entity-title"><?php if (!empty($mbid)): ?><span class="h1-mb"><?= artist_mb_anchor($mbid) ?></span><?php endif; ?><?= e($name) ?><?= rank_badge('artist', $rank ?? null) ?><?= artist_badges((int)$aid) ?></h1>
      <?php if ($name !== $originalName): ?>
      <p class="muted"><?= e(t('Originally “{name}”', ['name' => $originalName])) ?></p>
      <?php endif; ?>
      <p class="muted"><?php $ownPlays = $ownPlays ?? $plays; $creditedPlays = $creditedPlays ?? 0; ?>
        <?php if ($ownPlays > 0 || $creditedPlays === 0): ?><?= e(tn($ownPlays, '{n} play', '{n} plays')) ?><?php endif; ?><?php if ($creditedPlays > 0): ?><?= $ownPlays > 0 ? ' + ' : '' ?><span class="credited-plays" title="<?= e(t('Listens of combinations this artist is part of ("A & B")')) ?>"><?= e(tn($creditedPlays, '{n} credited play', '{n} credited plays')) ?></span><?php endif; ?><?= first_heard($firstHeard ?? null) ?><?= !empty($sameName) ? ' · ' . e(t('artist #{id}', ['id' => (int)$aid])) : '' ?>
      </p><?= rank_line('artist', $rank ?? null) ?>
      <?php if (!empty($nextHabit)): ?><p class="muted next-line"><a class="first-heard" href="<?= e(purl('/artist/' . (int)$aid . '/next')) ?>" data-next-open><?= e(t('What comes next')) ?></a></p><?php endif; ?>
      <?php $mergePart = 'line'; require __DIR__ . '/partials/merged-here.php'; ?>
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
      <?php if (!empty($canMerge) || $name !== $originalName): ?>
      <button class="button" type="button" data-edit-open aria-label="<?= e(t('Edit name')) ?>" data-tip="<?= e(t('Rename this artist. The new name only shows in your library')) ?>"><?= e(t('Name')) ?></button>
      <?php endif; ?>
      <button class="button" type="button" onclick="document.getElementById('mbidModal').showModal()" aria-label="<?= e(t('Edit MBID')) ?>" data-tip="<?= e(t('Set, fix or delete the MusicBrainz ID of this artist')) ?>">MBID</button>
      <button class="button" type="button" data-am-open="creditsModal" aria-label="<?= e(t('Edit credited artists')) ?>" data-tip="<?= e(t('When this name combines several artists ("A & B"): the artists it credits')) ?>"><?= e(t('Credited artists')) ?></button>
      <button class="button" type="button" data-artist-image-open data-tip="<?= e(t('See the pictures of this artist, pick one, or add one')) ?>" aria-label="<?= e(t(!empty($artistImage) ? 'Edit picture' : 'Add picture')) ?>"><?= e(t('Picture')) ?></button>
    </div>
    </div>
    <div class="labelled-group"><span class="group-label group-label-mobile" aria-hidden="true"><?= e(t('Actions')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Actions')) ?>">
      <form class="inline-form" method="post" action="/artist/<?= (int)$aid ?>/refresh">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="button icon-btn" data-tip="<?= e(t('Refresh from MusicBrainz')) ?>" aria-label="<?= e(t('Refresh from MusicBrainz')) ?>" type="submit"><?= icon('refresh') ?><span class="btn-text"><?= e(t('Refresh')) ?></span></button>
      </form>
      <?php if (!empty($canMerge)): ?>
      <button class="button icon-btn" data-tip="<?= e(t('Merge into another artist: its listens move there, and future scrobbles follow')) ?>" aria-label="<?= e(t('Merge into another artist')) ?>" type="button" data-merge-open><?= icon('merge') ?><span class="btn-text"><?= e(t('Merge')) ?></span></button>
      <?php endif; ?>
    </div>
    </div>
    <?php endif; ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true"><?= e(t('Look up')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Look up')) ?>">
      <a class="button icon-btn" data-tip="<?= e(t('Search Discogs')) ?>" href="https://www.discogs.com/search/?<?= e(http_build_query(['q' => $name, 'type' => 'artist'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Search Discogs')) ?>"><?= icon('discogs') ?><span class="btn-text">Discogs</span></a>
      <?php if (!empty($mbid)): ?>
      <a class="button icon-btn" href="https://musicbrainz.org/artist/<?= e($mbid) ?>" target="_blank" rel="noopener" aria-label="<?= e(t('View in MusicBrainz')) ?>" data-tip="<?= e(t('View in MusicBrainz')) ?>"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php else: ?>
      <a class="button icon-btn" href="https://musicbrainz.org/search?<?= e(http_build_query(['query' => mb_fuzzy_field('artist', (string)$originalName) ?: (string)$originalName, 'type' => 'artist', 'method' => 'advanced'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Search MusicBrainz')) ?>" data-tip="<?= e(t('Search MusicBrainz')) ?>"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php endif; ?>
    </div>
    </div>
  </div>
  </div>
  <?php if (!empty($mbid)): ?>
  <?php endif; ?>
  </div>
</div>
<dialog id="nextModal" class="merge-modal next-modal" aria-labelledby="nextModalTitle">
  <div class="next-modal-head">
    <h2 class="merge-title" id="nextModalTitle"><?= e(t('What comes next after {name}', ['name' => $name])) ?></h2>
    <button class="button subtle small" type="button" onclick="this.closest('dialog').close()" aria-label="<?= e(t('Close')) ?>">✕</button>
  </div>
  <div data-next-body><div class="empty-small"><?= e(t('Loading…')) ?></div></div>
</dialog>
<?php if ($edit): ?>
<dialog id="mbidModal" class="merge-modal">
  <form method="post" action="/artist/<?= (int)$aid ?>/mbid" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
    <h2 class="merge-title"><?= e(t('Edit artist MBID')) ?></h2>
    <p class="muted small-text"><?= e(t('Paste a MusicBrainz artist MBID or link.')) ?><?php if (!empty($mbid)): ?> <?= e(t('Delete MBID removes a wrong one for good: scrobbles and the workers will not fill it in again.')) ?><?php endif; ?> <?= e(t('The MBID is shared by all accounts.')) ?></p>
    <input class="merge-search" name="mbid" value="<?= e($mbid ?? '') ?>" autocomplete="off" aria-label="<?= e(t('MusicBrainz artist MBID or link')) ?>">
    <div class="merge-actions">
      <?php if (!empty($mbid)): ?>
        <button class="button subtle danger-outline" type="submit" name="delete" value="1" formnovalidate onclick="return confirm(<?= e((string)json_encode(t('Delete this MBID?'))) ?>);"><?= e(t('Delete MBID')) ?></button>
      <?php endif; ?>
      <button class="button primary" type="submit"><?= e(t('Update')) ?></button>
      <button class="button subtle" type="button" onclick="this.closest('dialog').close()"><?= e(t('Cancel')) ?></button>
    </div>
  </form>
</dialog>
<?php endif; ?>
<?php
$editKind = 'artist';
$editPath = '/artist/' . (int)$aid . '/name';
$editCurrent = $name;
$editOriginal = $originalName;
require __DIR__ . '/partials/edit-name-modal.php';

$amId = 'creditsModal';
$amAction = '/artist/' . (int)$aid . '/credits';
$amTitle = t('Credited artists');
$amIntro = t('List the individual artists this name stands for, for example "Pedro Lima E Os Leonenses" = Pedro Lima + Os Leonenses, whatever the name looks like. At least two. Pick them from your library, or add them by name and MBID.');
$amHint = t('An artist without an MBID is looked up on MusicBrainz later (Look up on the credited artists card), unless you tick Not on MusicBrainz. Automatic name parsing never overwrites what you save here.');
$amInitial = array_map(static fn(array $c): array => ['id' => null, 'name' => (string)$c['name'], 'mbid' => !empty($c['locked']) && empty($c['mbid']) ? 'none' : (string)($c['mbid'] ?? '')], $credits);
$amNoMb = true;
$amHidden = [];
$amMulti = false;
$amEdited = !empty($credits);
$amMin = 2;
$amSplit = true;
$amSplitName = $originalName;
$amNew = true;
$amResetName = 'remove';
$amResetLabel = t('Remove credited artists');
$amResetConfirm = t('Remove the credited artists of this artist?');
require __DIR__ . '/partials/artists-modal.php';

require __DIR__ . '/partials/move-to-artist-modal.php';
require __DIR__ . '/partials/artist-image-modal.php';

$mergeKind = 'artist';
$mergePath = '/artist/' . (int)$aid . '/merge';
$mergeId = (int)$aid;
$mergeLabel = $name;
require __DIR__ . '/partials/merge-modal.php';
?>
<?php if (can_edit() && !empty($sameName)): ?>
<section class="panel candidate-panel">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($sameName) + 1, '{n} artist with the same name', '{n} artists with the same name')) ?></h2>
      <p><?= e(t('Other artists of your library are also called “{name}”. Each has its own page, MBID, releases and tracks.', ['name' => $originalName])) ?></p>
    </div>
  </div>
  <ul class="candidate-list">
    <li class="candidate">
      <div class="candidate-main">
        <strong><?= e($originalName) ?> <span class="candidate-meta">#<?= (int)$aid ?> · <?= e(t('this page')) ?></span></strong>
        <span class="candidate-meta"><?= !empty($mbid) ? e($mbid) : e(t('no MBID')) ?><?= $nameDefaultId === (int)$aid ? ' · ' . e(t('gets new scrobbles with this name')) : '' ?></span>
      </div>
    </li>
    <?php foreach ($sameName as $sn): ?>
    <li class="candidate">
      <div class="candidate-main">
        <strong><a href="<?= e(artist_href((int)$sn['id'], $originalName)) ?>"><?= e($originalName) ?></a> <span class="candidate-meta">#<?= (int)$sn['id'] ?></span></strong>
        <span class="candidate-meta"><?= !empty($sn['mbid']) ? e($sn['mbid']) : e(t('no MBID')) ?> · <?= e(tn((int)$sn['plays'], '{n} play', '{n} plays')) ?><?= $nameDefaultId === (int)$sn['id'] ? ' · ' . e(t('gets new scrobbles with this name')) : '' ?></span>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
  <p class="muted small-text"><?= e(t('A scrobble that carries an artist MBID always goes to the artist that has it. A scrobble with only the name “{name}” goes to the artist chosen here (by default the oldest).', ['name' => $originalName])) ?></p>
  <div class="entity-actions">
    <?php if ($nameDefaultId !== (int)$aid): ?>
    <form class="inline-form" method="post" action="/artist/<?= (int)$aid ?>/default-name">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <button class="button subtle small" type="submit"><?= e(t('Use this artist for new scrobbles named “{name}”', ['name' => $originalName])) ?></button>
    </form>
    <?php endif; ?>
    <?php if ($nameOverride): ?>
    <form class="inline-form" method="post" action="/artist/<?= (int)$aid ?>/default-name">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="clear" value="1">
      <button class="button subtle small" type="submit"><?= e(t('Back to the oldest artist by default')) ?></button>
    </form>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php if (can_edit() && !empty($credits)): ?>
<section class="panel candidate-panel">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($credits), '{n} credited artist', '{n} credited artists')) ?></h2>
      <p><?= e(t('This name combines several artists. Each one is matched to its own MusicBrainz artist.')) ?></p>
    </div>
    <div class="panel-actions">
      <div class="button-group" role="group" aria-label="<?= e(t('Credited artists')) ?>">
      <form method="post" action="/artist/<?= (int)$aid ?>/credits/lookup">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="button" type="submit" data-tip="<?= e(t('Look the credited artists without an MBID up on MusicBrainz')) ?>"><?= e(t('Look up')) ?></button>
      </form>
      <form method="post" action="/artist/<?= (int)$aid ?>/credits/hide" onsubmit="return confirm(<?= e((string)json_encode(t('Hide the credited artists? “{name}” is then treated as a single artist and its name is no longer split automatically. You can define credited artists again from “Credited artists”.', ['name' => $originalName]))) ?>);">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="button" type="submit" data-tip="<?= e(t('Treat this name as a single artist')) ?>"><?= e(t('Hide')) ?></button>
      </form>
      </div>
    </div>
  </div>
  <ul class="candidate-list">
    <?php foreach ($credits as $credit): ?>
    <?php $position = (int)$credit['position']; ?>
    <?php $creditHref = artist_href($creditPages[$position] ?? null, (string)$credit['name']); ?>
    <li class="candidate candidate-credit">
      <div class="candidate-art"><?= art_link($creditHref, $creditPictures[$position] ?? null) ?></div>
      <div class="candidate-main">
        <strong><?= link_or_text($creditHref, (string)$credit['name']) ?></strong>
        <?php if (!empty($credit['mbid'])): ?>
        <span class="candidate-meta credit-mbid"><a href="https://musicbrainz.org/artist/<?= e($credit['mbid']) ?>" target="_blank" rel="noopener noreferrer" class="mb-link" aria-label="<?= e(t('View in MusicBrainz')) ?>" data-tip="<?= e(t('View in MusicBrainz')) ?>"><?= icon('musicbrainz') ?></a><a class="mbid" href="https://musicbrainz.org/artist/<?= e($credit['mbid']) ?>" target="_blank" rel="noopener noreferrer"><?= e($credit['mbid']) ?></a></span>
        <?php elseif (!empty($credit['last_error'])): ?>
        <span class="candidate-meta"><?= e($credit['last_error']) ?></span>
        <?php else: ?>
        <span class="candidate-meta"><?= e(t('Not matched yet')) ?></span>
        <?php endif; ?>
      </div>
      <form class="credit-manual" method="post" action="/artist/<?= (int)$aid ?>/credit/<?= $position ?>/mbid">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
        <input type="text" name="mbid" placeholder="<?= e(t('MBID or MusicBrainz link')) ?>" aria-label="<?= e(t('MusicBrainz artist MBID or link for {name}', ['name' => (string)$credit['name']])) ?>">
        <button class="button subtle small" type="submit"><?= e(t(!empty($credit['mbid']) ? 'Change' : 'Set')) ?></button>
        <?php if (empty($credit['mbid']) && empty($credit['locked'])): ?>
        <button class="button subtle small" type="submit" name="none" value="1" formnovalidate data-tip="<?= e(t('No MBID: never looked up, and not taken for a same-named artist that has one')) ?>"><?= e(t('Not on MusicBrainz')) ?></button>
        <?php endif; ?>
        <?php if (!empty($credit['mbid'])): ?>
        <button class="button subtle small danger-outline" type="submit" name="delete" value="1" formnovalidate onclick="return confirm(<?= e((string)json_encode(t('Delete the MBID of “{name}”?', ['name' => (string)$credit['name']]))) ?>);"><?= e(t('Delete')) ?></button>
        <?php endif; ?>
      </form>
    </li>

    <?php foreach (($creditCandidates[$position] ?? []) as $c): ?>
    <li class="candidate candidate-suggestion">
      <div class="candidate-main">
        <strong><a href="https://musicbrainz.org/artist/<?= e($c['mbid']) ?>" target="_blank" rel="noopener noreferrer"><?= e($c['name']) ?></a></strong>
        <span class="candidate-meta"><?= e(implode(' · ', array_filter([(string)$c['disambiguation'], (string)$c['type'], (string)$c['country'], $c['begin_year'] ? t('since {year}', ['year' => $c['begin_year']]) : '', t('score {n}', ['n' => (int)$c['score']])]))) ?></span>
        <?= artist_candidate_fit($c, (string)$credit['name'], $creditCandidates[$position] ?? []) ?>
      </div>
      <form method="post" action="/artist/<?= (int)$aid ?>/credit/<?= $position ?>/mbid">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
        <input type="hidden" name="mbid" value="<?= e($c['mbid']) ?>">
        <button class="button primary small" type="submit"><?= e(t('Use this')) ?></button>
      </form>
    </li>
    <?php endforeach; ?>

    <?php if (!empty($creditCandidates[$position])): ?>
    <li class="candidate candidate-suggestion">
      <div class="candidate-main"><span class="candidate-meta"><?= e(t('None of these is right?')) ?></span></div>
      <form method="post" action="/artist/<?= (int)$aid ?>/credit/<?= $position ?>/mbid">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
        <input type="hidden" name="dismiss_candidates" value="1">
        <button class="button subtle small" type="submit"><?= e(t('Dismiss suggestions')) ?></button>
      </form>
    </li>
    <?php endif; ?>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php if (can_edit() && !empty($candidates)): ?>
<section class="panel candidate-panel">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($candidates), '{n} MusicBrainz match', '{n} MusicBrainz matches')) ?></h2>
      <p><?= e(t('Several artists on MusicBrainz could be this one. Pick the right one, or dismiss the suggestions.')) ?></p>
    </div>
    <form method="post" action="/artist/<?= (int)$aid ?>/mbid">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
      <input type="hidden" name="dismiss_candidates" value="1">
      <button class="button subtle small" type="submit"><?= e(t('None of these')) ?></button>
    </form>
  </div>
  <ul class="candidate-list">
    <?php foreach ($candidates as $c): ?>
    <li class="candidate">
      <div class="candidate-main">
        <strong><a href="https://musicbrainz.org/artist/<?= e($c['mbid']) ?>" target="_blank" rel="noopener noreferrer"><?= e($c['name']) ?></a></strong>
        <span class="candidate-meta"><?= e(implode(' · ', array_filter([(string)$c['disambiguation'], (string)$c['type'], (string)$c['country'], $c['begin_year'] ? t('since {year}', ['year' => $c['begin_year']]) : '', t('score {n}', ['n' => (int)$c['score']])]))) ?></span>
        <?= artist_candidate_fit($c, (string)$originalName, $candidates) ?>
      </div>
      <div class="candidate-actions">
        <button type="button" class="button subtle small" data-move-open data-move-mbid="<?= e($c['mbid']) ?>" data-move-name="<?= e($c['name']) ?>" disabled title="<?= e(t('Tick the releases or tracks below that belong to this artist')) ?>"><?= e(t('Move selected to this one')) ?></button>
        <form method="post" action="/artist/<?= (int)$aid ?>/mbid">
          <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
          <input type="hidden" name="mbid" value="<?= e($c['mbid']) ?>">
          <button class="button primary small" type="submit"><?= e(t('Use this')) ?></button>
        </form>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php if ($tabItems !== []) { $tabsLabel = t('Lists of the artist'); require __DIR__ . '/partials/tabs.php'; } ?>
<?php if ($activeTab === 'releases'): ?>
<?php if (!empty($releases)): $pg = list_page(count($releases), 'releases'); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($releases), '{n} Release', '{n} Releases')) ?><?= list_range($pg) ?></h2>
    </div>
    <div class="panel-tools">
      <?php if (can_edit() && $movableReleases > 0): ?>
      <label class="select-all"><input type="checkbox" data-move-all="release"> <?= e(t('Select all')) ?></label>
      <?php endif; ?>
      <?php if ($movableReleases > 0): ?><button type="button" class="button subtle small" data-move-open disabled><?= e(t('Move selected…')) ?></button><?php endif; ?>
      <?php require __DIR__ . '/partials/view-menu.php'; ?>
    </div>
  </div>
  <div data-pg-body>
  <div class="library-grid release-grid<?= $releaseView === 'covers' ? ' is-covers' : '' ?>" data-release-grid>
    <div class="library-row library-header">
      <?php if ($edit): ?><div class="library-check"><?php if ($movableReleases > 0): ?><input type="checkbox" data-move-all="release" aria-label="<?= e(t('Select all releases')) ?>"><?php endif; ?></div><?php endif; ?>
      <div class="library-art"></div>
      <div class="library-name"><?= e(t('RELEASE')) ?></div>
      <div class="library-mb"></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last"><?= e(t('LAST')) ?></div>
    </div>
    <?php foreach (list_slice($releases, $pg) as $a): $relHref = release_href($aid, $name, !empty($a['release_id']) ? (int)$a['release_id'] : null, $a['title']); ?>
    <div class="library-row">
      <?php if ($edit): ?>
      <div class="library-check">
        <?php if (!empty($a['release_id']) && (int)($a['own_plays'] ?? $a['plays']) > 0): ?>
        <label class="check-hit"><input type="checkbox" data-move-release value="<?= (int)$a['release_id'] ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$a['title']])) ?>"></label>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="library-art"><?= art_link($relHref, $a['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= release_mb_link($releaseMbids[(int)($a['release_id'] ?? 0)] ?? null) ?><?= link_or_text($relHref, (string)$a['title']) ?></strong><?php if (isset($relHints[(int)($a['release_id'] ?? 0)])): ?><span class="rel-hint"><?= e($relHints[(int)$a['release_id']]) ?></span><?php endif; ?></div>
      <div class="library-mb"><?= release_mb_anchor($releaseMbids[(int)($a['release_id'] ?? 0)] ?? null) ?></div>
      <div class="library-plays"><?= plays_bar((int)$a['plays'], $releaseMax) ?></div>
      <div class="library-date library-last"><?= !empty($a['last_played']) ? played_date_link((int)$a['last_played']) : '—' ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php endif; ?>
<?php if (!empty($creditedReleases)): $pg = list_page(count($creditedReleases), 'credited'); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($creditedReleases), '{n} Credited release', '{n} Credited releases')) ?><?= list_range($pg) ?></h2>
      <p><?= e(t('Releases credited to a combination that includes {name}.', ['name' => $name])) ?></p>
    </div>
    <?php require __DIR__ . '/partials/view-menu.php'; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid release-grid<?= $releaseView === 'covers' ? ' is-covers' : '' ?>" data-release-grid>
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name"><?= e(t('RELEASE')) ?></div>
      <div class="library-mb"></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last"><?= e(t('LAST')) ?></div>
    </div>
    <?php foreach (list_slice($creditedReleases, $pg) as $c): $cid = (int)$c['credit_id']; $relHref = release_href($cid, $c['credit_name'], (int)$c['release_id'], $c['title']); ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($relHref, $c['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= release_mb_link($releaseMbids[(int)$c['release_id']] ?? null) ?><?= link_or_text($relHref, (string)$c['title']) ?></strong><span><?= str_replace('{name}', link_or_text(artist_href($cid, $c['credit_name']), (string)$c['credit_name']), e(t('as {name}'))) ?></span></div>
      <div class="library-mb"><?= release_mb_anchor($releaseMbids[(int)$c['release_id']] ?? null) ?></div>
      <div class="library-plays"><?= plays_bar((int)$c['plays'], $releaseMax) ?></div>
      <div class="library-date library-last"><?= !empty($c['last_played']) ? played_date_link((int)$c['last_played']) : '—' ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php endif; ?>
<?php elseif ($activeTab === 'tracks'): ?>
<?php if (!empty($unassigned)): $pg = list_page(count($unassigned), 'loose'); ?>
<?php if ($edit): ?>
<form id="assignForm" method="post" action="/tracks/assign">
  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="artist_id" value="<?= (int)$aid ?>">
<?php endif; ?>
  <section class="panel"<?= list_panel_attrs($pg) ?>>
    <div class="panel-heading">
      <div>
        <h2><?= e(tn(count($unassigned), '{n} Track without a release', '{n} Tracks without a release')) ?><?= list_range($pg) ?></h2>
        <p><?= e(t('These tracks are on no release yet.')) ?><?php if ($edit): ?> <?= e(t('Select the ones that belong together and assign them to an existing release.')) ?><?php endif; ?></p>
      </div>
      <?php if ($edit): ?><button type="button" class="button primary small" data-assign-open disabled><?= e(t('Assign to a release…')) ?></button><?php endif; ?>
    </div>
    <div data-pg-body>
    <div class="library-grid">
      <div class="library-row library-header">
        <?php if ($edit): ?><div class="library-check"><input type="checkbox" data-select-all aria-label="<?= e(t('Select all tracks')) ?>"></div><?php endif; ?>
        <div class="library-name"><?= e(t('TRACK')) ?></div>
        <div class="library-plays"><?= plays_head() ?></div>
        <div class="library-date library-last"><?= e(t('LAST')) ?></div>
      </div>
      <?php foreach (list_slice($unassigned, $pg) as $u): ?>
      <div class="library-row">
        <?php if ($edit): ?><div class="library-check"><input type="checkbox" name="track_ids[]" value="<?= (int)$u['track_id'] ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$u['track_name']])) ?>"></div><?php endif; ?>
        <div class="library-name"><strong><?= link_or_text(track_href($aid, $name, 0, '', (int)$u['track_id'], $u['track_name']), (string)$u['track_name']) ?></strong></div>
        <div class="library-plays"><?= plays_bar((int)$u['plays'], $trackMax) ?></div>
        <div class="library-date library-last"><?= played_date((int)$u['last_played']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?= list_pager($pg) ?>
    </div>
  </section>
<?php if ($edit): ?>
  <?php require __DIR__ . '/partials/assign-tracks-modal.php'; ?>
</form>
<?php endif; ?>
<?php endif; ?>
<?php if (!empty($tracks)): $pg = list_page(count($tracks), 'tracks'); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($tracks), '{n} Track', '{n} Tracks')) ?><?= list_range($pg) ?></h2>
    </div>
    <?php if ($movableTracks > 0): ?><button type="button" class="button subtle small" data-move-open disabled><?= e(t('Move selected…')) ?></button><?php endif; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid">
    <div class="library-row library-header">
      <?php if ($edit): ?><div class="library-check"><?php if ($movableTracks > 0): ?><input type="checkbox" data-move-all="track" aria-label="<?= e(t('Select all tracks')) ?>"><?php endif; ?></div><?php endif; ?>
      <div class="library-art"></div>
      <div class="library-name"><?= e(t('TRACK')) ?></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last"><?= e(t('LAST')) ?></div>
    </div>
    <?php foreach (list_slice($tracks, $pg) as $t): $trel = !empty($t['release_id']) ? (int)$t['release_id'] : null; ?>
    <div class="library-row">
      <?php if ($edit): ?><div class="library-check"><?php if ((int)($t['own_plays'] ?? $t['plays']) > 0): ?><input type="checkbox" data-move-track value="<?= (int)$t['track_id'] ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$t['track_name']])) ?>"><?php endif; ?></div><?php endif; ?>
      <?php $tHref = track_href($aid, $name, $trel, $t['release_title'], (int)$t['track_id'], $t['track_name']); ?>
      <div class="library-art"><?= art_link($tHref, $t['artwork_url'] ?? null) ?></div>
      <div class="library-name"><strong><?= link_or_text($tHref, (string)$t['track_name']) ?></strong><?php if ($trel !== null && $t['release_title'] !== ''): ?><span><?= link_or_text(release_href($aid, $name, $trel, $t['release_title']), $t['release_title']) ?></span><?php endif; ?></div>
      <div class="library-plays"><?= plays_bar((int)$t['plays'], $trackMax) ?></div>
      <div class="library-date library-last"><?= played_date((int)$t['last_played']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php endif; ?>
<?php elseif ($activeTab === 'listens'): require __DIR__ . '/partials/entity-listens.php'; endif; ?>
