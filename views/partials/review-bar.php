<?php
/** The bar of a review run (Settings › Metadata › Start reviewing) on a release or artist page. Expects $review (ReviewQueue::state()). */
if (empty($review)) return;
$what = $review['kind'] === 'releases' ? 'release' : 'artist';
?>
<div class="review-bar" role="region" aria-label="Review">
  <div class="review-bar-text">
    <strong>Reviewing <?= e($review['kind']) ?></strong>
    <?php if ($review['pos'] !== null): ?>
    <span><?= number_format($review['pos']) ?> of <?= number_format($review['total']) ?> · most played first · pick a match or “None of these”, and the next <?= e($what) ?> opens</span>
    <?php else: ?>
    <span>This <?= e($what) ?> is done · <?= number_format($review['total']) ?> left</span>
    <?php endif; ?>
  </div>
  <div class="review-bar-actions">
    <?php if ($review['pos'] !== null): ?>
    <form method="post" action="/review/<?= e($review['kind']) ?>/<?= (int)$review['id'] ?>/skip">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <button class="button" type="submit" data-tip="Leave it for later: it goes to the end of the queue">Skip</button>
    </form>
    <?php elseif ($review['next'] !== null): ?>
    <a class="button primary" href="<?= e($review['next']) ?>">Next <?= e($what) ?></a>
    <?php endif; ?>
    <a class="button subtle" href="/settings#metadata-<?= e($review['kind']) ?>-review">Stop reviewing</a>
  </div>
</div>
