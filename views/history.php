<div class="page-heading">
  <div>
    <p class="eyebrow"><?= e(your('YOUR LISTENS')) ?></p>
    <h1>Listening history</h1>
    <p class="muted">
      <?= number_format($count) ?> recorded listens
    </p>
  </div>
  <div class="pagination">
    <div>
      <?php if ($pageNum > 1): ?>
        <a class="button subtle small" rel="prev" title="Keyboard shortcut: Left arrow" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum - 1]) ?>">
          ← Previous
        </a>
      <?php endif; ?>

      <?php if ($pageNum * $perPage < $count): ?>
        <a class="button subtle small" rel="next" title="Keyboard shortcut: Right arrow" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum + 1]) ?>">
          Next →
        </a>
      <?php endif; ?>
    </div>
  </div>
</div>

<section class="panel">
  <?php if ($search !== ''): ?>
    <p class="muted small-text">Listens matching &ldquo;<?= e($search) ?>&rdquo; (artist, track or release) · <a href="<?= e(purl('/history')) ?>?<?= e(http_build_query(['q' => $search])) ?>">&larr; Artists, releases and tracks</a> · <a class="clear-link" href="<?= e(purl('/today.html')) ?>">Clear</a></p>
  <?php endif; ?>

  <?php if (!$rows): ?>
    <div class="empty-state">
      <div class="empty-icon">◷</div>
      <strong>No matching listens</strong>
      <p>Try a different search, or start scrobbling from your music player.</p>
    </div>
  <?php else: ?>
    <form id="deleteForm" method="post" action="/history/delete" data-delete-form>
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="q" value="<?= e($search) ?>">
      <input type="hidden" name="page" value="<?= (int)$pageNum ?>">
      <div class="library-grid">
        <div class="library-row library-header">
          <div class="library-check"><input type="checkbox" data-select-all aria-label="Select all listens on this page"></div>
          <div class="library-art"></div>
          <div class="library-name">TRACK</div>
          <div class="library-date">WHEN</div>
        </div>
        <?php foreach ($rows as $row):
          $hAid = !empty($row['artist_id']) ? (int)$row['artist_id'] : null;
          $hRid = !empty($row['release_id']) ? (int)$row['release_id'] : null;
          $hTid = !empty($row['track_id']) ? (int)$row['track_id'] : null;
          $artistNames = implode(', ', array_column($row['artists'], 'name')); ?>
          <div class="library-row">
            <div class="library-check"><input type="checkbox" name="listen_ids[]" value="<?= (int)$row['id'] ?>" data-artist-id="<?= (int)$hAid ?>" aria-label="Select <?= e($row['track_name']) ?>"></div>
            <?php $hHref = track_href($hAid, $row['artist_name'], $hRid, $row['release_name'] ?? '', $hTid, $row['track_name']); ?>
            <div class="library-art"><?= art_link($hHref, $row['artwork_url'] ?? null, '♫') ?></div>

            <div class="library-name">
              <strong><?= link_or_text($hHref, (string)$row['track_name']) ?></strong>
              <span title="<?= e($artistNames) ?>"><?php $raLast = count($row['artists']) - 1; foreach ($row['artists'] as $k => $ra): ?><?= $k > 0 ? ($k === $raLast ? ' &amp; ' : ', ') : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?= artist_badges($ra['id'] > 0 ? (int)$ra['id'] : null) ?><?php endforeach; ?><?php if ($row['release_name']): ?> · <?= link_or_text(release_href($hAid, $row['artist_name'], $hRid, $row['release_name']), $row['release_name']) ?><?php endif; ?></span>
            </div>

            <div class="library-date">
              <?= e(date('M j, Y · H:i', (int)$row['listened_at'])) ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="listen-fabs">
        <button class="button move-fab" type="button" data-move-listens-open hidden>Move selected…</button>
        <button class="button danger delete-fab" type="submit" data-delete-selected hidden>Delete selected</button>
      </div>
    </form>
    <?php require __DIR__ . '/partials/move-listens-modal.php'; ?>

    <div class="pagination">
      <span>Page <?= $pageNum ?> · <?= number_format($count) ?> results</span>
      <div>
        <?php if ($pageNum > 1): ?>
          <a class="button subtle small" rel="prev" title="Keyboard shortcut: Left arrow" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum - 1]) ?>">
            ← Previous
          </a>
        <?php endif; ?>

        <?php if ($pageNum * $perPage < $count): ?>
          <a class="button subtle small" rel="next" title="Keyboard shortcut: Right arrow" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum + 1]) ?>">
            Next →
          </a>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</section>
