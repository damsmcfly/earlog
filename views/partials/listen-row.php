<?php
/** One listen as a history row. Expects $row, $timeFormat and optionally $checkable (a checkbox for the delete form around it;
 *  $row['id'] needed). $row['credited']: on an artist page, a listen that counts there through a credit (Timeline::listensOf()). */
$lAid = !empty($row['artist_id']) ? (int)$row['artist_id'] : null;
$lRid = !empty($row['release_id']) ? (int)$row['release_id'] : null;
$lTid = !empty($row['track_id']) ? (int)$row['track_id'] : null;
$lTrackHref = track_href($lAid, $row['artist_name'], $lRid, $row['release_name'] ?? '', $lTid, $row['track_name']);
?>
<div class="library-row">
  <?php if (!empty($checkable)): ?><div class="library-check"><input type="checkbox" name="listen_ids[]" value="<?= (int)$row['id'] ?>" data-artist-id="<?= (int)$lAid ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$row['track_name']])) ?>"></div><?php endif; ?>
  <div class="library-art"><?= art_link($lTrackHref, $row['artwork_url'] ?? null, '♫') ?></div>
  <div class="library-name">
    <strong><?= link_or_text($lTrackHref, (string)$row['track_name']) ?></strong>
    <span><?php $lArtists = $row['artists'] ?? [['id' => (int)$lAid, 'name' => (string)$row['artist_name']]]; $lLast = count($lArtists) - 1;
      foreach ($lArtists as $k => $ra): ?><?= $k > 0 ? ($k === $lLast ? ' &amp; ' : ', ') : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?= artist_badges($ra['id'] > 0 ? (int)$ra['id'] : null) ?><?php endforeach; ?><?php if ($row['release_name']): ?> · <?= link_or_text(release_href($lAid, $row['artist_name'], $lRid, $row['release_name']), $row['release_name']) ?><?php endif; ?><?php if (!empty($row['credited'])): ?> <span class="listen-credited" title="<?= e(t('Listens of tracks or releases you credited to this artist, scrobbled under another artist')) ?>"><?= e(t('Credited')) ?></span><?php endif; ?></span>
  </div>
  <div class="library-date"><?= e(ldate($timeFormat, (int)$row['listened_at'])) ?></div>
</div>
