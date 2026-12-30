<?php
// plays bars: the most played track of the release is full width
$trackMax = max_plays($tracks ?? []);
$edit = can_edit();   // the owner's controls (selection boxes, windows, forms) are not in a visitor's page at all
?>
<?php require __DIR__ . '/partials/review-bar.php'; ?>
<?php $mergePart = 'notice'; require __DIR__ . '/partials/merged-here.php'; ?>
<div class="page-heading">
  <div class="entity-main">
  <p class="eyebrow"><?= e(t('RELEASE')) ?></p>
  <div class="entity-header">
    <div class="entity-cover">
      <?php if (!empty($artwork_url)): ?>
      <?= zoomable_img($artwork_url, t('View the cover of {name} larger', ['name' => $name])) ?>
      <?php else: ?>
      <div class="entity-cover-fallback">♪</div>
      <?php endif; ?>
    </div>
    <?php
    // The artists line, each name after its MusicBrainz icon (same size as the title's: both names line up when both have one).
    $byLine = !empty($various) ? e($artist) : implode(' &amp; ', array_map(static fn(array $ra): string => artist_credit_links((int)$ra['id'], (string)$ra['name'], $ra['members'] ?? [], (string)($ra['mbid'] ?? '')), $releaseArtists));
    ?>
    <div class="entity-text">
      <h1 class="entity-title"><?php if (!empty($mbid)): ?><span class="h1-mb"><?= release_mb_anchor($mbid) ?></span><?php endif; ?><?= e($name) ?><?= rank_badge('release', $rank ?? null) ?></h1>
      <p class="entity-by"><?= $byLine ?></p>
      <?php if ($name !== $originalName): ?>
      <p class="muted"><?= e(t('Originally “{name}”', ['name' => $originalName])) ?></p>
      <?php endif; ?>
      <?php
      // Released May 12, 1997 · Label A, Label B and 3 more (all of them in the tooltip and behind "more")
      $relDate = mb_date_text($originalDate ?? null);
      $labelLinks = array_map(static fn(array $l): string => '<a class="first-heard" href="' . e((string)label_href((int)$l['id'], (string)$l['name'])) . '">' . e((string)$l['name']) . '</a>', $labels ?? []);
      $labelShown = 3;
      $labelText = '';
      if ($labelLinks !== []) {
          $labelText = count($labelLinks) <= $labelShown + 1
              ? implode(', ', $labelLinks)
              : implode(', ', array_slice($labelLinks, 0, $labelShown)) . '<details class="label-more"><summary> <span>' . e(t('and {n} more', ['n' => num(count($labelLinks) - $labelShown)])) . '</span></summary>, ' . implode(', ', array_slice($labelLinks, $labelShown)) . '</details>';
      }
      ?>
      <?php if ($relDate !== null || $labelText !== ''): ?>
      <div class="muted release-facts"><?php if ($relDate !== null): ?><?= e(t('Released {date}', ['date' => $relDate])) ?><?php endif; ?><?php if ($relDate !== null && $labelText !== ''): ?> · <?php endif; ?><?php if ($labelText !== ''): ?><span class="release-labels"><?= str_replace('{labels}', $labelText, e(t(count($labelLinks) > 1 ? 'Labels: {labels}' : 'Label: {labels}'))) ?></span><?php endif; ?></div>
      <?php endif; ?>
      <p class="muted"><?= e(tn((int)$plays, '{n} play', '{n} plays')) ?><?= first_heard($firstHeard ?? null) ?></p><?= rank_line('release', $rank ?? null) ?>
      <?php if (!empty($nextHabit)): ?><p class="muted next-line"><a class="first-heard" href="<?= e(purl('/release/' . (int)$rid . '/next')) ?>" data-next-open><?= e(t('What comes next')) ?></a></p><?php endif; ?>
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
      <button class="button" type="button" data-edit-open aria-label="<?= e(t('Edit name')) ?>" data-tip="<?= e(t('Rename this release. The new name only shows in your library')) ?>"><?= e(t('Name')) ?></button>
      <button class="button" type="button" onclick="document.getElementById('mbidModal').showModal()" aria-label="<?= e(t('Edit MBID')) ?>" data-tip="<?= e(t('Set, fix or delete the MusicBrainz ID of this release')) ?>">MBID</button>
      <?php if (!empty($mbid)): ?>
      <button class="button" type="button" data-release-editions-open aria-label="<?= e(t('Pick another edition')) ?>" data-tip="<?= e(t('Every edition of this album on MusicBrainz: pick another one (another label, country or format)')) ?>"><?= e(t('Editions')) ?></button>
      <?php endif; ?>
      <?php if (empty($various)): ?>
      <button class="button" type="button" data-am-open="releaseArtistsModal" aria-label="<?= e(t('Edit artists')) ?>" data-tip="<?= e(t('Choose who this release is credited to. Its tracks follow, unless you edited theirs')) ?>"><?= e(t('Artists')) ?></button>
      <?php endif; ?>
      <button class="button" type="button" data-artwork-open data-tip="<?= e(t('Add or replace the cover: upload, paste, a link or a suggestion')) ?>" aria-label="<?= e(t(!empty($artwork_url) ? 'Edit artwork' : 'Add artwork')) ?>"><?= e(t('Artwork')) ?></button>
    </div>
    </div>
    <div class="labelled-group"><span class="group-label group-label-mobile" aria-hidden="true"><?= e(t('Actions')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Actions')) ?>">
      <form method="post" action="/release/<?= (int)$rid ?>/refresh" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="button icon-btn" data-tip="<?= e(t('Refresh from MusicBrainz')) ?>" aria-label="<?= e(t('Refresh from MusicBrainz')) ?>" type="submit"><?= icon('refresh') ?><span class="btn-text"><?= e(t('Refresh')) ?></span></button>
      </form>
      <button class="button icon-btn" data-tip="<?= e(t('Merge into another release: its listens move there, and future scrobbles follow')) ?>" aria-label="<?= e(t('Merge into another release')) ?>" type="button" data-merge-open><?= icon('merge') ?><span class="btn-text"><?= e(t('Merge')) ?></span></button>
      <form method="post" action="/release/<?= (int)$rid ?>/various" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="various" value="<?= !empty($various) ? '0' : '1' ?>">
        <?php $vaTip = t(!empty($various) ? 'Marked as Various Artists: click to unmark' : 'Mark as Various Artists (a compilation): each track is then credited to its own artists'); ?>
        <button class="button icon-btn<?= !empty($various) ? ' is-on' : '' ?>" type="submit" data-tip="<?= e($vaTip) ?>" aria-label="<?= e(t('Various Artists')) ?>" aria-pressed="<?= !empty($various) ? 'true' : 'false' ?>"><?= icon('various') ?><span class="btn-text"><?= e(t(!empty($various) ? 'Not Various Artists' : 'Mark as Various Artists')) ?></span></button>
      </form>
      <?php if (!empty($releaseEmpty)): ?>
      <form method="post" action="/release/<?= (int)$rid ?>/delete-empty" class="inline-form" data-confirm="<?= e(t('Delete this release? Nobody has listened to it. Its empty tracks are removed too.')) ?>">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <button class="button danger-outline" type="submit"><?= e(t('Delete empty release')) ?></button>
      </form>
      <?php endif; ?>
    </div>
    </div>
    <?php endif; ?>
    <div class="labelled-group"><span class="group-label" aria-hidden="true"><?= e(t('Look up')) ?></span>
    <div class="button-group" role="group" aria-label="<?= e(t('Look up')) ?>">
      <a class="button icon-btn" data-tip="<?= e(t('Search Discogs')) ?>" href="https://www.discogs.com/search/?<?= e(http_build_query(['q' => trim($artist . ' ' . $name), 'type' => 'release'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Search Discogs')) ?>"><?= icon('discogs') ?><span class="btn-text">Discogs</span></a>
      <?php if (!empty($mbid)): ?>
      <a class="button icon-btn" href="https://musicbrainz.org/release/<?= e($mbid) ?>" target="_blank" rel="noopener" aria-label="<?= e(t('View in MusicBrainz')) ?>" data-tip="<?= e(t('View in MusicBrainz')) ?>"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php else: ?>
      <a class="button icon-btn" href="https://musicbrainz.org/search?<?= e(http_build_query(['query' => implode(' AND ', array_filter([mb_fuzzy_field('release', (string)$name), mb_fuzzy_field('artist', (string)$artist)])), 'type' => 'release', 'method' => 'advanced'])) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Search MusicBrainz')) ?>" data-tip="<?= e(t('Search MusicBrainz')) ?>"><?= icon('musicbrainz') ?><span class="btn-text">MusicBrainz</span></a>
      <?php endif; ?>
    </div>
    </div>
  </div>
  </div>
  <?php if (!empty($mbid)): ?>
  <?php if (can_edit() && ($metaLine = release_metadata_line($metaJob ?? null)) !== ''): ?>
  <div data-meta-status data-url="/release/<?= (int)$rid ?>/metadata-status" data-status="<?= e((string)($metaJob['status'] ?? '')) ?>"><?= $metaLine ?></div>
  <?php endif; ?>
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
  <form method="post" action="/release/<?= (int)$rid ?>/mbid" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
    <h2 class="merge-title"><?= e(t('Edit release MBID')) ?></h2>
    <p class="muted small-text"><?= e(t('Paste a MusicBrainz release MBID or link.')) ?><?php if (!empty($mbid)): ?> <?= e(t('Delete MBID removes a wrong one for good: scrobbles and the workers will not fill it in again.')) ?><?php endif; ?> <?= e(t('The MBID is shared by all accounts, like the cover it brings.')) ?></p>
    <input class="merge-search" name="mbid" value="<?= e($mbid ?? '') ?>" autocomplete="off" aria-label="<?= e(t('MusicBrainz release MBID or link')) ?>">
    <?php if (!empty($sameTitleOthers)):
        $n = count($sameTitleOthers);
        $names = array_slice(array_values(array_unique(array_filter(array_column($sameTitleOthers, 'artist')))), 0, 4); ?>
    <label class="same-title-line">
      <input type="checkbox" name="same_title" value="1" checked data-modal-same-title>
      <span><?= e(tn($n, 'Also use it for the other release titled “{title}”', 'Also use it for the {n} other releases titled “{title}”', ['title' => $originalName])) ?>
        <span class="muted">(<?= e(implode(', ', $names)) ?><?= $n > count($names) ? ', …' : '' ?>)</span></span>
    </label>
    <label class="same-title-line same-title-merge">
      <input type="checkbox" name="merge_various" value="1" checked data-modal-merge-various>
      <span><?= e(tn($n, '…and merge it into this release, marked as Various Artists', '…and merge them into this release, marked as Various Artists')) ?>
        <span class="muted"><?= e(t('(only if MusicBrainz credits the release to Various Artists; each track keeps its artist, and every merge can be undone)')) ?></span></span>
    </label>
    <script>
    (function () {   /* merging needs the first box */
      var box = document.querySelector('[data-modal-same-title]'), merge = document.querySelector('[data-modal-merge-various]');
      if (!box || !merge) return;
      box.addEventListener('change', function () { merge.disabled = !box.checked; });
    })();
    </script>
    <?php endif; ?>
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
<?php if ($edit && !empty($mbid)) require __DIR__ . '/partials/release-editions-modal.php'; ?>
<?php
$editKind = 'release';
$editPath = '/release/' . (int)$rid . '/name';
$editCurrent = $name;
$editOriginal = $originalName;
require __DIR__ . '/partials/edit-name-modal.php';

if (empty($various)) {
    $amId = 'releaseArtistsModal';
    $amAction = '/release/' . (int)$rid . '/artists';
    $amTitle = t('Edit release artists');
    $amIntro = t('Choose who this release is credited to in your library: its listens then count for that artist (tracks whose artists you edited keep theirs).');
    $amHint = t('An artist that is not in your library can be added by name (and MBID). A combined credit such as "A & B" can be added as one artist: the release then also shows on the pages of A and of B. For a compilation of many artists, use "Mark as Various Artists" rather than listing them.');
    $amInitial = $releaseArtists;
    $amHidden = [];
    $amMulti = false;
    $amEdited = $releaseArtistsEdited;
    $amCombine = true;
    $amResetLabel = $releaseDefaultArtist !== '' ? t('Reset to original ({name})', ['name' => $releaseDefaultArtist]) : t('Reset to original');
    require __DIR__ . '/partials/artists-modal.php';
}

$amId = 'trackArtistsModal';
$amAction = '/tracks/artists';
$amTitle = t('Edit track artists');
$amIntro = t('Choose who the selected tracks are by in your library: their listens then count for that artist. The artists of this release are not changed.');
$amHint = t('At least one artist is always kept. Reset puts the selected tracks back on the artist they were scrobbled with.');
$amInitial = [];
$amHidden = ['release_id' => (int)$rid];
$amMulti = true;
$amEdited = true;
$amCombine = true;
$amResetLabel = t('Reset to the scrobbled artists');
require __DIR__ . '/partials/artists-modal.php';

$mergeVarious = !empty($various);
$mergeKind = 'release';
$mergePath = '/release/' . (int)$rid . '/merge';
$mergeId = (int)$rid;
$mergeLabel = $name;
require __DIR__ . '/partials/merge-modal.php';

$customArtwork = $customArtwork ?? null;
require __DIR__ . '/partials/artwork-modal.php';
?>
<?php if (can_edit() && !empty($sameTitle)): ?>
<section class="panel candidate-panel">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($sameTitle) + 1, '{n} release with the same title', '{n} releases with the same title')) ?></h2>
      <p><?= e(t('Other releases of your library are also called “{title}” by the same artist. Each has its own page, MBID and tracks.', ['title' => $originalName])) ?></p>
    </div>
  </div>
  <ul class="candidate-list">
    <li class="candidate">
      <div class="candidate-main">
        <strong><?= e($originalName) ?> <span class="candidate-meta">#<?= (int)$rid ?> · <?= e(t('this page')) ?></span></strong>
        <span class="candidate-meta"><?= !empty($mbid) ? e($mbid) : e(t('no MBID')) ?><?= $titleDefaultId === (int)$rid ? ' · ' . e(t('gets new scrobbles with this title')) : '' ?></span>
      </div>
    </li>
    <?php foreach ($sameTitle as $st): ?>
    <li class="candidate">
      <div class="candidate-main">
        <strong><a href="<?= e(release_href((int)$aid, $artist, (int)$st['id'], $originalName)) ?>"><?= e($originalName) ?></a> <span class="candidate-meta">#<?= (int)$st['id'] ?></span></strong>
        <span class="candidate-meta"><?= !empty($st['mbid']) ? e($st['mbid']) : e(t('no MBID')) ?> · <?= e(tn((int)$st['plays'], '{n} play', '{n} plays')) ?><?= $titleDefaultId === (int)$st['id'] ? ' · ' . e(t('gets new scrobbles with this title')) : '' ?></span>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
  <p class="muted small-text"><?= e(t('A scrobble that carries a release MBID goes to the release that has it. A scrobble with only the title goes to the release chosen here (by default the oldest). To separate their tracks, tick tracks below and move them.')) ?></p>
  <div class="entity-actions">
    <?php if ($titleDefaultId !== (int)$rid): ?>
    <form class="inline-form" method="post" action="/release/<?= (int)$rid ?>/default-name">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <button class="button subtle small" type="submit"><?= e(t('Use this release for new scrobbles of “{title}”', ['title' => $originalName])) ?></button>
    </form>
    <?php endif; ?>
    <?php if ($titleOverride): ?>
    <form class="inline-form" method="post" action="/release/<?= (int)$rid ?>/default-name">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="clear" value="1">
      <button class="button subtle small" type="submit"><?= e(t('Back to the oldest release by default')) ?></button>
    </form>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php if (can_edit() && !empty($candidates)): ?>
<section class="panel candidate-panel">
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($candidates), '{n} MusicBrainz match', '{n} MusicBrainz matches')) ?></h2>
      <p><?= e(t('Several releases on MusicBrainz could be this release (editions and reissues share a title). Pick the right one, or dismiss the suggestions.')) ?></p>
    </div>
    <form method="post" action="/release/<?= (int)$rid ?>/mbid">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
      <input type="hidden" name="dismiss_candidates" value="1">
      <button class="button subtle small" type="submit"><?= e(t('None of these')) ?></button>
    </form>
  </div>
  <ul class="candidate-list">
    <?php foreach ($candidates as $c): ?>
    <li class="candidate candidate-with-cover">
      <?php $caa = 'https://coverartarchive.org/'; ?>
      <a class="candidate-cover" href="https://musicbrainz.org/release/<?= e($c['mbid']) ?>/cover-art" target="_blank" rel="noopener noreferrer" aria-label="<?= e(t('Cover art of this release on MusicBrainz')) ?>">
        <img alt="" loading="lazy" referrerpolicy="no-referrer" src="<?= e($caa . 'release/' . $c['mbid'] . '/front-250') ?>"
             data-cover-img<?= !empty($c['group_mbid']) ? ' data-cover-group="' . e($caa . 'release-group/' . $c['group_mbid'] . '/front-250') . '"' : '' ?>>
        <span class="candidate-cover-none" hidden><?= e(t('no cover')) ?></span>
      </a>
      <div class="candidate-main">
        <strong><a href="https://musicbrainz.org/release/<?= e($c['mbid']) ?>" target="_blank" rel="noopener noreferrer"><?= e($c['title']) ?></a><?= $c['artist_credit'] ? ' — ' . e($c['artist_credit']) : '' ?></strong>
        <span class="candidate-meta"><?= e(implode(' · ', array_filter([(string)$c['release_date'], (string)$c['country'], (string)$c['format'], (int)$c['track_count'] > 0 ? tn((int)$c['track_count'], '{n} track', '{n} tracks') : '', (string)$c['status'], (string)$c['group_type'], t('score {n}', ['n' => (int)$c['score']])]))) ?></span>
        <?= release_candidate_fit($c, (string)$originalName, $fitArtists ?? [], !empty($various), count($tracks ?? [])) ?>
        <span class="candidate-fit"><span class="fit fit-wait" data-cover-chip>… <?= e(t('cover art')) ?></span></span>
      </div>
      <form method="post" action="/release/<?= (int)$rid ?>/mbid">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><?= review_field() ?>
        <input type="hidden" name="mbid" value="<?= e($c['mbid']) ?>">
        <?php if (!empty($sameTitleOthers)): ?><input type="hidden" name="same_title" value="1" data-same-title><?php endif; ?>
        <?php if (!empty($sameTitleOthers) && release_credit_various((string)$c['artist_credit'])): ?><input type="hidden" name="merge_various" value="1" data-merge-various><?php endif; ?>
        <button class="button primary small" type="submit"><?= e(t('Use this')) ?></button>
      </form>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php if (!empty($sameTitleOthers)):
      $n = count($sameTitleOthers);
      $names = array_slice(array_values(array_unique(array_filter(array_column($sameTitleOthers, 'artist')))), 0, 4); ?>
  <label class="same-title-line">
    <input type="checkbox" checked data-same-title-toggle>
    <span><?= e(tn($n, 'Also use it for the other release titled “{title}”', 'Also use it for the {n} other releases titled “{title}”', ['title' => $originalName])) ?>
      <span class="muted">(<?= e(implode(', ', $names)) ?><?= $n > count($names) ? ', …' : '' ?>)</span></span>
  </label>
  <?php if (array_filter($candidates, static fn(array $c): bool => release_credit_various((string)$c['artist_credit']))): ?>
  <label class="same-title-line same-title-merge">
    <input type="checkbox" checked data-merge-various-toggle>
    <span><?= e(tn($n, '…and merge it into this release, marked as Various Artists', '…and merge them into this release, marked as Various Artists')) ?>
      <span class="muted"><?= e(t('(with a Various Artists match; each track keeps its artist, and every merge can be undone)')) ?></span></span>
  </label>
  <?php endif; ?>
  <script>
  /* The boxes say whether "Use this" also sets the MBID of the other releases with this title, and merges them (each button has
     its own form). Merging needs the first box. */
  (function () {
    var box = document.querySelector('[data-same-title-toggle]');
    var merge = document.querySelector('[data-merge-various-toggle]');
    if (!box) return;
    function sync() {
      if (merge) merge.disabled = !box.checked;
      document.querySelectorAll('[data-same-title]').forEach(function (i) { i.disabled = !box.checked; });
      document.querySelectorAll('[data-merge-various]').forEach(function (i) { i.disabled = !box.checked || (merge && !merge.checked); });
    }
    box.addEventListener('change', sync);
    if (merge) merge.addEventListener('change', sync);
    sync();
  })();
  </script>
  <?php endif; ?>
  <script>
  /* Covers of the MusicBrainz matches, straight from the Cover Art Archive (as the artwork window does): the release's own front
   * cover; without one, its release group's (another edition of the same album); without either, "no cover". The chip under the
   * match says which. */
  (function () {
    'use strict';
    function chip(img, state, text) {
      var c = img.closest('.candidate').querySelector('[data-cover-chip]');
      if (!c) return;
      c.className = 'fit fit-' + state;
      c.textContent = ({ ok: '✓', maybe: '≈', bad: '✗' })[state] + ' ' + text;
    }
    function loaded(img) {
      if (img.hasAttribute('data-cover-fallback')) chip(img, 'maybe', earlogT('cover from another edition'));
      else chip(img, 'ok', earlogT('cover art'));
    }
    function failed(img) {
      var group = img.getAttribute('data-cover-group');
      if (group && !img.hasAttribute('data-cover-fallback')) {
        img.setAttribute('data-cover-fallback', '');
        img.src = group;
        return;
      }
      img.hidden = true;
      img.parentNode.querySelector('.candidate-cover-none').hidden = false;
      img.parentNode.classList.add('is-empty');
      chip(img, 'bad', earlogT('no cover art'));
    }
    document.querySelectorAll('img[data-cover-img]').forEach(function (img) {
      img.addEventListener('load', function () { loaded(img); });
      img.addEventListener('error', function () { failed(img); });
      if (img.complete) { if (img.naturalWidth > 0) loaded(img); else if (img.currentSrc) failed(img); }
    });
  })();
  </script>
</section>
<?php endif; ?>
<?php if ($tabItems !== []) { $tabsLabel = t('Lists of the release'); require __DIR__ . '/partials/tabs.php'; } ?>
<?php if ($activeTab === 'tracks' || $activeTab === ''): ?>
<?php $pg = list_page(count($tracks), 'tracks'); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($tracks), '{n} Track', '{n} Tracks')) ?><?= list_range($pg) ?></h2>
      <?php if ($edit): ?><p><?= e(t("Tick tracks to change who they are by, or to move them to another release. The release's own artists are not affected.")) ?></p><?php endif; ?>
    </div>
    <?php if ($edit): ?>
    <div class="panel-actions entity-menu panel-menu" data-entity-menu>   <?php /* a button group; an "Actions" dropdown on small screens (app.js) */ ?>
      <button class="button small entity-menu-toggle" type="button" aria-expanded="false" data-entity-menu-toggle><?= e(t('Actions')) ?> <span aria-hidden="true">▾</span></button>
      <div class="entity-actions">
        <div class="button-group" role="group" aria-label="<?= e(t('Selected tracks')) ?>">
          <button type="button" class="button" data-tracks-artists-open disabled><?= e(t('Edit artists of selected tracks…')) ?></button>
          <button type="button" class="button" data-move-tracks-open disabled><?= e(t('Move selected tracks to another release…')) ?></button>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid">
    <div class="library-row library-header">
      <?php if ($edit): ?><div class="library-check"><input type="checkbox" data-track-all aria-label="<?= e(t('Select all tracks')) ?>"></div><?php endif; ?>
      <div class="library-name"><?= e(t('TRACK')) ?></div>
      <div class="library-plays"><?= plays_head() ?></div>
      <div class="library-date library-last"><?= e(t('LAST')) ?></div>
    </div>
    <?php foreach (list_slice($tracks, $pg) as $t): $tTid = !empty($t['track_id']) ? (int)$t['track_id'] : 0; ?>
    <div class="library-row">
      <?php if ($edit): ?>
      <div class="library-check">
        <?php if ($tTid > 0): ?>
        <input type="checkbox" data-track-select value="<?= $tTid ?>" data-artists="<?= e((string)json_encode(array_map(static fn(array $a): array => ['id' => $a['id'], 'name' => $a['name']], $t['artists']), JSON_UNESCAPED_UNICODE)) ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$t['track_name']])) ?>">
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="library-name"><strong><?= link_or_text(track_href($aid, $artist, $rid, $name, $tTid > 0 ? $tTid : null, $t['track_name']), (string)$t['track_name']) ?></strong><span><?php foreach (($t['links'] ?? $t['artists']) as $i => $ta): ?><?= $i > 0 ? ' &amp; ' : '' ?><?= artist_credit_links((int)$ta['id'], (string)$ta['name'], $ta['members'] ?? []) ?><?php endforeach; ?></span></div>
      <div class="library-plays"><?= plays_bar((int)$t['plays'], $trackMax) ?></div>
      <div class="library-date library-last"><?= played_date((int)$t['last_played']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php elseif ($activeTab === 'artists'): ?>
<?php if (!empty($various) && !empty($participants)): ?>
<?php $releaseView = list_view('release'); $participantMax = max_plays($participants); $pg = list_page(count($participants), 'artists'); ?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading">
    <div>
      <h2><?= e(tn(count($participants), '{n} Compilation artist', '{n} Compilation artists')) ?><?= list_range($pg) ?></h2>
      <p><?= e(t('This release is marked as Various Artists. Each artist below contributed at least one track.')) ?></p>
    </div>
    <?php require __DIR__ . '/partials/view-menu.php'; ?>
  </div>
  <div data-pg-body>
  <div class="library-grid release-grid<?= $releaseView === 'covers' ? ' is-covers' : '' ?>" data-release-grid>
    <div class="library-row library-header">
      <div class="library-art"></div>
      <div class="library-name"><?= e(t('ARTIST')) ?></div>
      <div class="library-mb"></div>
      <div class="library-plays"><?= plays_head() ?></div>
    </div>
    <?php foreach (list_slice($participants, $pg) as $p): $pid = !empty($p['artist_id']) ? (int)$p['artist_id'] : null; $pHref = artist_href($pid, (string)$p['name']);
      $pMb = !empty($p['mbid']) ? '<a href="https://musicbrainz.org/artist/' . e($p['mbid']) . '" target="_blank" rel="noopener noreferrer" class="mb-link" aria-label="' . e(t('View in MusicBrainz')) . '" data-tip="' . e(t('View in MusicBrainz')) . '">' . icon('musicbrainz') . '</a>' : ''; ?>
    <div class="library-row">
      <div class="library-art"><?= art_link($pHref, $p['picture'] ?? null) ?></div>
      <div class="library-name"><strong><?= link_or_text($pHref, (string)$p['name']) ?></strong><span><?= e(tn((int)$p['tracks'], '{n} track', '{n} tracks')) ?>
        <?php if ($pMb !== ''): ?><span class="mb-line"> · <?= $pMb ?></span>
        <?php elseif (!empty($p['last_error'])): ?> · <?= e($p['last_error']) ?>
        <?php else: ?> · <?= e(t('Not matched yet')) ?><?php endif; ?></span></div>
      <div class="library-mb"><?= $pMb ?></div>
      <div class="library-plays"><?= plays_bar((int)$p['plays'], $participantMax) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?= list_pager($pg) ?>
  </div>
</section>
<?php endif; ?>
<?php elseif ($activeTab === 'listens'): require __DIR__ . '/partials/entity-listens.php'; endif; ?>
<?php if ($edit): ?>
<script>
(function () {
  'use strict';
  var dlg = document.getElementById('trackArtistsModal');
  var btn = document.querySelector('[data-tracks-artists-open]');
  if (!dlg || !btn) return;
  // Read live: another page of the tracklist replaces the rows (pager.js, then a "pg:swapped" event).
  function boxes() { return Array.prototype.slice.call(document.querySelectorAll('[data-track-select]')); }
  function selected() { return boxes().filter(function (b) { return b.checked; }); }
  function refresh() {
    var n = selected().length, total = boxes().length, all = document.querySelector('[data-track-all]');
    btn.disabled = n === 0;
    btn.textContent = n === 0 ? earlogT('Edit artists of selected tracks\u2026') : earlogTn(n, 'Edit artists of {n} track\u2026', 'Edit artists of {n} tracks\u2026');
    if (all) { all.checked = n > 0 && n === total; all.indeterminate = n > 0 && n < total; }
  }
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;
    if (t.matches('[data-track-all]')) boxes().forEach(function (b) { b.checked = t.checked; });
    if (t.matches('[data-track-all], [data-track-select]')) refresh();
  });
  document.addEventListener('pg:swapped', refresh);
  btn.addEventListener('click', function () {
    var rows = selected();
    if (!rows.length) return;
    var lists = rows.map(function (b) { try { return JSON.parse(b.getAttribute('data-artists') || '[]'); } catch (e) { return []; } });
    var key = function (l) { return l.map(function (a) { return a.id; }).sort().join(','); };
    var same = lists.every(function (l) { return key(l) === key(lists[0]); });
    dlg.raOpen({
      artists: same ? lists[0] : [],
      trackIds: rows.map(function (b) { return b.value; }),
      note: same ? '' : earlogT('The selected tracks have different artists. Choose the artists to set (or to add) on every one of them.')
    });
  });
  refresh();
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/partials/move-tracks-modal.php'; ?>
