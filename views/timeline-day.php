<div class="timeline" data-day-keys>   <?php /* ← / →: previous / next day (app.js): a day has no pager */ ?>
<?php $miniBar = true; require __DIR__ . '/partials/timeline-head.php'; ?>

<section class="panel">
  <?php if (!$listens): ?>
    <div class="empty-state">
      <div class="empty-icon">◷</div>
      <strong>No listens on this day</strong>
      <p>Use the arrows to move to another day.</p>
    </div>
  <?php else: ?>
    <form method="post" action="/history/delete" data-delete-form>
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="back" value="<?= e($dayUrl) ?>">
      <div class="library-grid">
        <div class="library-row library-header">
          <div class="library-check"><input type="checkbox" data-select-all aria-label="Select all listens of this day"></div>
          <div class="library-art"></div>
          <div class="library-name">TRACK</div>
          <div class="library-date">TIME</div>
        </div>
        <?php $checkable = true; $timeFormat = 'H:i'; foreach ($listens as $row): require __DIR__ . '/partials/listen-row.php'; endforeach; ?>
      </div>
      <div class="listen-fabs">
        <button class="button move-fab" type="button" data-move-listens-open hidden>Move selected…</button>
        <button class="button danger delete-fab" type="submit" data-delete-selected hidden>Delete selected</button>
      </div>
    </form>
    <?php require __DIR__ . '/partials/move-listens-modal.php'; ?>
  <?php endif; ?>
</section>
</div>
