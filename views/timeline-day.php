<div class="timeline" data-day-keys>   <?php /* ← / →: previous / next day (app.js): a day has no pager */ ?>
<?php $miniBar = true; require __DIR__ . '/partials/timeline-head.php'; ?>

<section class="panel">
  <?php if (!$listens): ?>
    <div class="empty-state">
      <div class="empty-icon">◷</div>
      <strong><?= e(t('No listens on this day')) ?></strong>
      <p><?= e(t('Use the arrows to move to another day.')) ?></p>
    </div>
  <?php else: ?>
    <?php $edit = can_edit();   // deleting and moving listens: for the owner only, not even in a visitor's page source ?>
    <?php if ($edit): ?>
    <form method="post" action="/history/delete" data-delete-form>
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="back" value="<?= e($dayUrl) ?>">
    <?php endif; ?>
      <div class="library-grid">
        <div class="library-row library-header">
          <?php if ($edit): ?><div class="library-check"><input type="checkbox" data-select-all aria-label="<?= e(t('Select all listens of this day')) ?>"></div><?php endif; ?>
          <div class="library-art"></div>
          <div class="library-name"><?= e(t('TRACK')) ?></div>
          <div class="library-date"><?= e(t('TIME')) ?></div>
        </div>
        <?php $checkable = $edit; $timeFormat = 'H:i'; foreach ($listens as $row): require __DIR__ . '/partials/listen-row.php'; endforeach; ?>
      </div>
    <?php if ($edit): ?>
      <div class="listen-fabs">
        <button class="button move-fab" type="button" data-move-listens-open hidden><?= e(t('Move selected…')) ?></button>
        <button class="button danger delete-fab" type="submit" data-delete-selected hidden><?= e(t('Delete selected')) ?></button>
      </div>
    </form>
    <?php endif; ?>
    <?php require __DIR__ . '/partials/move-listens-modal.php'; ?>
  <?php endif; ?>
</section>
</div>
