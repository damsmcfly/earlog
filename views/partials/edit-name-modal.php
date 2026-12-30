<?php
/**
 * Edit-name modal (artist, release and track pages). Expects:
 *   $editKind     'artist' | 'release' | 'track'
 *   $editPath     POST target, e.g. '/artist/12/name'
 *   $editCurrent  name shown to this user now
 *   $editOriginal name stored on the shared row
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
$editIsCustom = $editCurrent !== $editOriginal;
?>
<dialog id="editNameModal" class="merge-modal">
  <form method="post" action="<?= e($editPath) ?>" class="merge-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <h2 class="merge-title"><?= e(t((['artist' => 'Edit artist name', 'release' => 'Edit release name', 'track' => 'Edit track name'])[$editKind] ?? 'Edit name')) ?></h2>
    <p class="muted small-text"><?= e(t('This only changes how the name appears in your own library. Other accounts and the MusicBrainz data are not affected.')) ?></p>
    <input class="merge-search" name="name" value="<?= e($editCurrent) ?>" maxlength="255" required aria-label="<?= e(t('Name')) ?>">
    <?php if ($editIsCustom): ?>
      <p class="muted small-text"><?= e(t('Original name:')) ?> <strong><?= e($editOriginal) ?></strong></p>
    <?php endif; ?>
    <div class="merge-actions">
      <?php if ($editIsCustom): ?>
        <button class="button subtle" type="submit" name="reset" value="1" formnovalidate><?= e(t('Reset to original')) ?></button>
      <?php endif; ?>
      <button class="button primary" type="submit"><?= e(t('Save')) ?></button>
      <button class="button subtle" type="button" data-edit-cancel><?= e(t('Cancel')) ?></button>
    </div>
  </form>
</dialog>
<script>
(function () {
  var dlg = document.getElementById('editNameModal');
  if (!dlg) return;
  var input = dlg.querySelector('input[name=name]');
  document.querySelectorAll('[data-edit-open]').forEach(function (b) {
    b.addEventListener('click', function () { dlg.showModal(); input.focus(); input.select(); });
  });
  dlg.querySelector('[data-edit-cancel]').addEventListener('click', function () { dlg.close(); });
})();
</script>
