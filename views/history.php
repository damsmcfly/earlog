<div class="page-heading">
  <div>
    <p class="eyebrow"><?= e(your_t('YOUR LISTENS')) ?></p>
    <h1><?= e(t('Listening history')) ?></h1>
    <p class="muted">
      <?= e(tn($count, '{n} recorded listen', '{n} recorded listens')) ?>
    </p>
  </div>
  <div class="pagination">
    <div>
      <?php if ($pageNum > 1): ?>
        <a class="button subtle small" rel="prev" title="<?= e(t('Keyboard shortcut: Left arrow')) ?>" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum - 1]) ?>">
          <?= e(t('← Previous')) ?>
        </a>
      <?php endif; ?>

      <?php if ($pageNum * $perPage < $count): ?>
        <a class="button subtle small" rel="next" title="<?= e(t('Keyboard shortcut: Right arrow')) ?>" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum + 1]) ?>">
          <?= e(t('Next →')) ?>
        </a>
      <?php endif; ?>
    </div>
  </div>
</div>

<section class="panel">
  <?php if ($search !== ''): ?>
    <p class="muted small-text"><?= str_replace('{q}', e($search), e(t('Listens matching “{q}” (artist, track or release)'))) ?> · <a href="<?= e(purl('/history')) ?>?<?= e(http_build_query(['q' => $search])) ?>">&larr; <?= e(t('Artists, releases and tracks')) ?></a> · <a class="clear-link" href="<?= e(purl('/today.html')) ?>"><?= e(t('Clear')) ?></a></p>
  <?php endif; ?>

  <?php if (!$rows): ?>
    <div class="empty-state">
      <div class="empty-icon">◷</div>
      <strong><?= e(t('No matching listens')) ?></strong>
      <p><?= e(t('Try a different search, or start scrobbling from your music player.')) ?></p>
    </div>
  <?php else: ?>
    <?php $edit = can_edit();   // deleting and moving listens: for the owner only, not even in a visitor's page source ?>
    <?php if ($edit): ?>
    <form id="deleteForm" method="post" action="/history/delete" data-delete-form>
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="q" value="<?= e($search) ?>">
      <input type="hidden" name="page" value="<?= (int)$pageNum ?>">
    <?php endif; ?>
      <div class="library-grid">
        <div class="library-row library-header">
          <?php if ($edit): ?><div class="library-check"><input type="checkbox" data-select-all aria-label="<?= e(t('Select all listens on this page')) ?>"></div><?php endif; ?>
          <div class="library-art"></div>
          <div class="library-name"><?= e(t('TRACK')) ?></div>
          <div class="library-date"><?= e(t('WHEN')) ?></div>
        </div>
        <?php foreach ($rows as $row):
          $hAid = !empty($row['artist_id']) ? (int)$row['artist_id'] : null;
          $hRid = !empty($row['release_id']) ? (int)$row['release_id'] : null;
          $hTid = !empty($row['track_id']) ? (int)$row['track_id'] : null;
          $artistNames = implode(', ', array_column($row['artists'], 'name')); ?>
          <div class="library-row">
            <?php if ($edit): ?><div class="library-check"><input type="checkbox" name="listen_ids[]" value="<?= (int)$row['id'] ?>" data-artist-id="<?= (int)$hAid ?>" aria-label="<?= e(t('Select {name}', ['name' => (string)$row['track_name']])) ?>"></div><?php endif; ?>
            <?php $hHref = track_href($hAid, $row['artist_name'], $hRid, $row['release_name'] ?? '', $hTid, $row['track_name']); ?>
            <div class="library-art"><?= art_link($hHref, $row['artwork_url'] ?? null, '♫') ?></div>

            <div class="library-name">
              <strong><?= link_or_text($hHref, (string)$row['track_name']) ?></strong>
              <span title="<?= e($artistNames) ?>"><?php $raLast = count($row['artists']) - 1; foreach ($row['artists'] as $k => $ra): ?><?= $k > 0 ? ($k === $raLast ? ' &amp; ' : ', ') : '' ?><?= link_or_text(artist_href($ra['id'] > 0 ? (int)$ra['id'] : null, $ra['name']), (string)$ra['name']) ?><?= artist_badges($ra['id'] > 0 ? (int)$ra['id'] : null) ?><?php endforeach; ?><?php if ($row['release_name']): ?> · <?= link_or_text(release_href($hAid, $row['artist_name'], $hRid, $row['release_name']), $row['release_name']) ?><?php endif; ?></span>
            </div>

            <div class="library-date">
              <?= e(ldate('M j, Y · H:i', (int)$row['listened_at'])) ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php if ($edit): ?>
      <div class="listen-fabs">
        <button class="button move-fab" type="button" data-move-listens-open hidden><?= e(t('Move selected…')) ?></button>
        <button class="button danger delete-fab" type="submit" data-delete-selected hidden><?= e(t('Delete selected')) ?></button>
      </div>
    </form>
    <?php endif; ?>
    <?php require __DIR__ . '/partials/move-listens-modal.php'; ?>

    <div class="pagination">
      <span><?= e(tn($count, 'Page {page} · {n} result', 'Page {page} · {n} results', ['page' => $pageNum])) ?></span>
      <div>
        <?php if ($pageNum > 1): ?>
          <a class="button subtle small" rel="prev" title="<?= e(t('Keyboard shortcut: Left arrow')) ?>" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum - 1]) ?>">
            <?= e(t('← Previous')) ?>
          </a>
        <?php endif; ?>

        <?php if ($pageNum * $perPage < $count): ?>
          <a class="button subtle small" rel="next" title="<?= e(t('Keyboard shortcut: Right arrow')) ?>" href="<?= e(purl('/history')) ?>?<?= http_build_query(['q' => $search, 'type' => 'listens', 'page' => $pageNum + 1]) ?>">
            <?= e(t('Next →')) ?>
          </a>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</section>
