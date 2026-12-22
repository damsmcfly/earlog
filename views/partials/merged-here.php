<?php
/**
 * Merges of an artist, release, track or label page, for its owner (merge_info() in helpers.php). Two parts, picked by $mergePart:
 *   'notice'  above the page: a link to a merged item led here (?merged_from=), with Undo;
 *   'line'    under the title: "Merged into this: A (Undo) · B (Undo) · and N more", the rest in Settings › Merges; a Various
 *             Artists release only links to its group there ("99 releases merged into this").
 * Expects $mergeInfo and $mergeKind ('artist', 'release', 'track' or 'label').
 */
$mi = $mergeInfo ?? null;
if (!$mi) return;
$noun = ['artist' => 'artist', 'release' => 'release', 'track' => 'track', 'label' => 'label'][$mergeKind ?? 'artist'] ?? 'item';
?>
<?php if (($mergePart ?? '') === 'notice' && $mi['from']): ?>
<div class="notice info merged-notice">“<?= e($mi['from']['label']) ?>” was merged into this <?= e($noun) ?>, so its link led here.
  <a href="/merges/<?= (int)$mi['from']['rule'] ?>/undo">Undo this merge…</a></div>
<?php elseif (($mergePart ?? '') === 'line' && !empty($mi['anchor']) && $mi['total'] > 0): ?>
<p class="muted merged-here"><a href="/settings#<?= e($mi['anchor']) ?>"><?= number_format($mi['total']) ?> <?= $mi['total'] === 1 ? 'release' : 'releases' ?> merged into this ›</a></p>
<?php elseif (($mergePart ?? '') === 'line' && $mi['here']): ?>
<p class="muted merged-here">Merged into this:
  <?php $i = 0; foreach ($mi['here'] as $ruleId => $label): ?><?= $i++ > 0 ? ' · ' : '' ?><span class="merged-item"><?= e($label) ?> <a class="merged-undo" href="/merges/<?= (int)$ruleId ?>/undo">Undo</a></span><?php endforeach; ?>
  <?php if ($mi['total'] > count($mi['here'])): ?> · <a href="/settings#merges">and <?= number_format($mi['total'] - count($mi['here'])) ?> more in Settings › Merges</a><?php endif; ?>
</p>
<?php endif; ?>
