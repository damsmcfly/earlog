<?php
/**
 * Period picker of an Overview block (Top artists, Recent discoveries): a button opening a stacked button group, like the Actions
 * menu of the artist and release pages. Expects $ovBlock ('top' | 'disc'), $ovPeriod (see Dashboard::period()) and $ovChoices
 * (key => label). Every choice is a submit button of a GET form to the Overview, so it works without JavaScript; with it, the
 * block's body is replaced in place (see the script in dashboard.php). "Custom range…" shows two date fields.
 */
$isCustom = $ovPeriod['key'] === 'custom';
?>
<form class="ov-period" method="get" action="<?= e(purl('/')) ?>" data-ov-period="<?= e($ovBlock) ?>" data-current="<?= e($ovPeriod['key']) ?>">
  <div class="ov-menu" data-ov-menu>
    <button class="button small ov-menu-toggle" type="button" aria-haspopup="true" aria-expanded="false" data-ov-menu-toggle><span data-ov-current><?= e($ovChoices[$ovPeriod['key']] ?? $ovPeriod['label']) ?></span> <span aria-hidden="true">▾</span></button>
    <div class="ov-menu-list">
      <div class="button-group" role="group" aria-label="Period">
        <?php foreach ($ovChoices as $k => $label): ?>
          <button class="button<?= $k === $ovPeriod['key'] ? ' is-current' : '' ?>" type="submit" name="<?= e($ovBlock) ?>" value="<?= e($k) ?>" data-ov-choice="<?= e($k) ?>"><?= e($label) ?></button>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <span class="ov-custom"<?= $isCustom ? '' : ' hidden' ?> data-ov-custom>
    <input class="field-input" type="date" name="<?= e($ovBlock) ?>_from" value="<?= e($ovPeriod['fromDate']) ?>" aria-label="From" data-ov-from>
    <span class="muted">to</span>
    <input class="field-input" type="date" name="<?= e($ovBlock) ?>_to" value="<?= e($ovPeriod['toDate']) ?>" aria-label="To" data-ov-to>
  </span>
</form>
