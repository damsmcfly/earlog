<?php
/** The "Recently played" list of the Overview (also returned by /recent for the automatic refresh). Expects $recent (see dashboard_recent()). */
?>
<?php if (!$recent): ?>
  <div class="empty-state">
    <div class="empty-icon">♫</div>
    <strong>No listens yet</strong>
    <p>Connect a ListenBrainz-compatible client using your API token in Settings.</p>
    <a class="button primary" href="/settings">Set up scrobbling</a>
  </div>
<?php else: ?>
  <div class="track-list">
    <?php foreach ($recent as $i => $row):
      $dAid = !empty($row['artist_id']) ? (int)$row['artist_id'] : null;
      $dRid = !empty($row['release_id']) ? (int)$row['release_id'] : null;
      $dTid = !empty($row['track_id']) ? (int)$row['track_id'] : null; ?>
      <div class="track-row">
        <?php $dHref = track_href($dAid, $row['artist_name'], $dRid, $row['release_name'] ?? '', $dTid, $row['track_name']); ?>
        <div class="track-art"><?= art_link($dHref, $row['artwork_url'] ?? null, (string)($i + 1)) ?></div>
        <div class="track-info">
          <strong><?= link_or_text($dHref, (string)$row['track_name']) ?></strong>
          <span><?php $raLast = count($row['artists']) - 1; foreach ($row['artists'] as $k => $ra): ?><?= $k > 0 ? ($k === $raLast ? ' &amp; ' : ', ') : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?= artist_badges($ra['id'] > 0 ? (int)$ra['id'] : null) ?><?php endforeach; ?><?= $row['release_name'] ? ' · ' . link_or_text(release_href($dAid, $row['artist_name'], $dRid, $row['release_name']), $row['release_name']) : '' ?></span>
        </div>
        <time><?= e(date('M j, H:i', (int)$row['listened_at'])) ?></time>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
