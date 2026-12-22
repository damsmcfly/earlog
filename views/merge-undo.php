<?php
/**
 * Undo a merge: what undoing it changes (a dry run of App\Services\MergeUndo, rolled back), and the button that does it.
 * Expects $preview (MergeUndo::run result), $ruleId and $back (where Cancel goes).
 */
$mg = $preview['merge'];
$noun = ['artist' => 'artist', 'release' => 'release', 'track' => 'track', 'label' => 'label'][$mg['kind']];
$n = (int)$preview['listens'];
$places = array_slice($preview['places'], 0, 12, true);
$swept = (int)$preview['tracks'] + (int)$preview['releases'] + (int)$preview['artists'];
$plural = static fn(int $v, string $one, string $many): string => number_format($v) . ' ' . ($v === 1 ? $one : $many);
?>
<div class="page-heading">
  <div>
    <p class="eyebrow">SETTINGS › MERGES</p>
    <h1>Undo merge</h1>
    <p class="muted">The <?= e($noun) ?> “<?= e($mg['source_label']) ?>” was merged into “<?= e($mg['target_label']) ?>”<?= $mg['created_at'] > 0 ? ' on ' . e(date('M j, Y', $mg['created_at'])) : '' ?>.</p>
  </div>
</div>

<section class="panel settings-panel undo-panel">
  <h2>What changes</h2>
  <ul class="undo-list">
    <?php if ($mg['kind'] === 'label'): ?>
    <li><strong>The releases of “<?= e($mg['source_label']) ?>” are listed under it again</strong>, no longer under “<?= e($mg['target_label']) ?>”. No listen moves: a label merge only changes which label your lists show.</li>
    <?php if ((int)$preview['restored'] > 0): ?>
    <li><?= $plural((int)$preview['restored'], 'label merged into', 'labels merged into') ?> “<?= e($mg['source_label']) ?>” before this merge <?= (int)$preview['restored'] === 1 ? 'goes' : 'go' ?> back to it.</li>
    <?php endif; ?>
    <?php elseif ($n > 0): ?>
    <li><strong><?= $plural($n, 'listen goes', 'listens go') ?> back to “<?= e($mg['source_label']) ?>”</strong>: those scrobbled as it, found by the names they were scrobbled with.
      <?php if ($places): ?>
      <ul class="undo-places">
        <?php foreach ($places as $place => $count): ?><li><?= e((string)$place) ?> <span class="muted">· <?= $plural((int)$count, 'listen', 'listens') ?></span></li><?php endforeach; ?>
        <?php if (count($preview['places']) > count($places)): ?><li class="muted">and <?= number_format(count($preview['places']) - count($places)) ?> more</li><?php endif; ?>
      </ul>
      <?php endif; ?>
    </li>
    <?php else: ?>
    <li><strong>No listen goes back.</strong> None of the listens of “<?= e($mg['target_label']) ?>” can be told apart as scrobbled as “<?= e($mg['source_label']) ?>”, so they all stay. Undoing still separates the two: links to “<?= e($mg['source_label']) ?>” open its own page again, and its new scrobbles stay on it.</li>
    <?php endif; ?>
    <?php if ($mg['kind'] !== 'label'): ?>
    <li><?= $plural((int)$preview['rules'], 'merge rule is', 'merge rules are') ?> removed<?= $mg['kind'] === 'artist' ? ' (the artist, and the releases and tracks the merge moved)' : ($mg['kind'] === 'release' ? ' (the release, and the tracks the merge moved)' : '') ?>, so later scrobbles of “<?= e($mg['source_label']) ?>” stay on it.</li>
    <?php if ((int)$preview['restored'] > 0): ?>
    <li><?= $plural((int)$preview['restored'], 'earlier merge points', 'earlier merges point') ?> to “<?= e($mg['source_label']) ?>” again, as before this merge.</li>
    <?php endif; ?>
    <?php if ($swept > 0): ?>
    <li><?= implode(', ', array_filter([
        (int)$preview['tracks'] > 0 ? $plural((int)$preview['tracks'], 'track', 'tracks') : '',
        (int)$preview['releases'] > 0 ? $plural((int)$preview['releases'], 'release', 'releases') : '',
        (int)$preview['artists'] > 0 ? $plural((int)$preview['artists'], 'artist', 'artists') : '',
      ])) ?> left without any use <?= $swept === 1 ? 'is' : 'are' ?> removed (made by the merge for “<?= e($mg['target_label']) ?>”).</li>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!$preview['logged'] && $mg['kind'] !== 'label'): ?>
    <li class="muted">This merge is older than undo: artist lists you edited and an MBID it may have copied onto “<?= e($mg['target_label']) ?>” stay as they are now.</li>
    <?php endif; ?>
  </ul>
  <form method="post" action="/merges/<?= (int)$ruleId ?>/undo">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div class="form-actions">
      <a class="button" href="<?= e($back) ?>">Cancel</a>
      <button class="button primary" type="submit">Undo merge</button>
    </div>
  </form>
</section>
