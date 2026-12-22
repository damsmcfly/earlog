<?php
/** Milestones panel (pixel grid and year to year). Expects $milestones (newest first) and $milestoneLabel. */
?>
<section class="panel" id="milestones">
  <div class="panel-heading"><div><h2>Milestones</h2><p>The listen that crossed every <?= e($milestoneLabel) ?></p></div></div>
  <?php if (!$milestones): ?>
    <div class="empty-small">No milestone reached yet.</div>
  <?php else: ?>
    <div class="ms-list">
      <?php foreach ($milestones as $m): ?>
        <div class="ms-row">
          <span class="ms-n"><?= number_format($m['n']) ?></span>
          <a class="ms-date" href="<?= e(purl('/' . $m['date'] . '.html')) ?>"<?= !empty($m['at']) ? ' title="' . e(play_moment((int)$m['at'])) . '"' : '' ?>><?= e($m['date']) ?></a>
          <div class="top-art"><?= art_link(track_href($m['artist_id'], $m['artist'], $m['release_id'], $m['release_name'], $m['track_id'], $m['track']), $m['art'] ?? null) ?></div>
          <div class="top-text">
            <strong><?= link_or_text(artist_href($m['artist_id'], $m['artist']), $m['artist']) ?></strong>
            <span><?= link_or_text(track_href($m['artist_id'], $m['artist'], $m['release_id'], $m['release_name'], $m['track_id'], $m['track']), $m['track']) ?></span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
