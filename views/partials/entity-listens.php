<?php
/**
 * The Listens tab of an artist, release or label page: its listens, newest first, 100 a page (list_page(), ?listens=N), as history
 * rows; an artist's credited listens carry a mark. The owner can tick them to delete or move them, as on a day page, and comes back
 * to this page of the list. Expects $elRows (App\Services\Timeline::listensOf()) and $elPg (list_page()).
 */
$pg = $elPg;
$elEdit = can_edit();
?>
<section class="panel"<?= list_panel_attrs($pg) ?>>
  <div class="panel-heading"><div><h2><?= e(tn($pg['total'], '{n} Listen', '{n} Listens')) ?><?= list_range($pg) ?></h2></div></div>
  <?php if ($elEdit): ?>
  <form method="post" action="/history/delete" data-delete-form>
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
  <?php endif; ?>
  <div data-pg-body>
    <?php if ($elEdit): ?><input type="hidden" name="back" value="<?= e((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) . ($pg['page'] > 1 ? '?listens=' . $pg['page'] : '')) ?>"><?php endif; ?>
    <div class="library-grid">
      <div class="library-row library-header">
        <?php if ($elEdit): ?><div class="library-check"><input type="checkbox" data-select-all aria-label="<?= e(t('Select all listens of this page')) ?>"></div><?php endif; ?>
        <div class="library-art"></div>
        <div class="library-name"><?= e(t('TRACK')) ?></div>
        <div class="library-date"><?= e(t('WHEN')) ?></div>
      </div>
      <?php $checkable = $elEdit; $timeFormat = 'M j, Y · H:i'; foreach ($elRows as $row): require __DIR__ . '/listen-row.php'; endforeach; $checkable = false; ?>
    </div>
    <?= list_pager($pg) ?>
  </div>
  <?php if ($elEdit): ?>
    <div class="listen-fabs">
      <button class="button move-fab" type="button" data-move-listens-open hidden><?= e(t('Move selected…')) ?></button>
      <button class="button danger delete-fab" type="submit" data-delete-selected hidden><?= e(t('Delete selected')) ?></button>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php if ($elEdit) require __DIR__ . '/move-listens-modal.php'; ?>
