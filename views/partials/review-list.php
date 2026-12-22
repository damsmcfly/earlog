<?php
/**
 * A review queue in Settings › Metadata (the To review tab of Releases or Artists): the releases or artists with several MusicBrainz
 * matches, most played first (skipped ones last), and "Start reviewing", which opens them one after the other. Expects $reviewKind
 * ('releases' or 'artists') and $reviewItems (ReviewQueue::items()).
 */
if (empty($reviewItems)) {
    echo '      <div class="empty-small">Nothing to review: every ' . ($reviewKind === 'releases' ? 'release' : 'artist') . ' the jobs looked up has its MBID or none was found. New matches to check appear here after a run (reload the page).</div>' . "\n";
    return;
}
$total = count($reviewItems);
$what = $reviewKind === 'releases' ? ($total === 1 ? 'release' : 'releases') : ($total === 1 ? 'artist' : 'artists');
?>
      <div class="review-start">
        <a class="button primary small" href="/review/<?= e($reviewKind) ?>">Start reviewing</a>
        <span class="muted small-text">Opens them one after the other, most played first: pick a match, “None of these” or Skip, and the next one opens.</span>
      </div>
      <details class="job-details" open>
        <summary><?= number_format($total) ?> <?= $what ?> with several MusicBrainz matches</summary>
        <ul class="job-list review-list">
          <?php foreach ($reviewItems as $it): ?>
          <li>
            <a href="<?= e($it['href'] . '?review=' . $reviewKind) ?>"><?= e($reviewKind === 'releases' && $it['artist_name'] !== '' ? $it['artist_name'] . ' - ' . $it['name'] : $it['name']) ?></a>
            <span class="muted"> · <?= number_format($it['plays']) ?> <?= $it['plays'] === 1 ? 'play' : 'plays' ?> · <?= number_format($it['matches']) ?> <?= $it['matches'] === 1 ? 'match' : 'matches' ?><?= $it['skipped'] ? ' · skipped' : '' ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </details>
