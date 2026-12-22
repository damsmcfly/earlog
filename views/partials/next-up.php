<?php
/**
 * What comes next after an artist or a release (App\Services\NextUp::build() in $nextUp): the body of the page's window, served
 * alone by GET /artist/{id}/next or /release/{id}/next and loaded when the window is opened.
 */
use App\Services\NextUp;

$nextRelease = $nextUp['kind'] === 'release';
$nextNoun = $nextRelease ? 'release' : 'artist';
$nextTimes = static fn(int $n): string => number_format($n) . ($n === 1 ? ' time' : ' times');
$nextPct = static fn(float $v): string => (round($v * 100) < 1 ? '<1' : (string)round($v * 100)) . '% of the times';
?>
<p class="muted small-text next-sum">Each time the listening went on to another <?= $nextNoun ?> within <?= intdiv(NextUp::GAP, 60) ?> minutes<?= $nextRelease ? ', after ' . NextUp::RELEASE_MIN_TRACKS . ' different songs of this one or more (one song alone is shuffle or a playlist)' : '' ?>, that <?= $nextNoun ?> counts once;
  those that came next twice or more are listed. Another <?= $nextNoun ?> came next <?= $nextTimes((int)$nextUp['moves']) ?>; the listening stopped there <?= $nextTimes((int)$nextUp['ends']) ?>.</p>
<?php if (!$nextUp['items']): ?>
<div class="empty-small">No <?= $nextNoun ?> came right after this one twice yet.</div>
<?php else: $nextMax = (int)$nextUp['items'][0]['times']; ?>
<div class="library-grid">
  <div class="library-row library-header">
    <div class="library-rank">#</div>
    <div class="library-art"></div>
    <div class="library-name"><?= $nextRelease ? 'RELEASE' : 'ARTIST' ?></div>
    <div class="library-plays">TIMES</div>
  </div>
  <?php foreach ($nextUp['items'] as $i => $it): ?>
  <div class="library-row">
    <div class="library-rank"><?= $i + 1 ?></div>
    <div class="library-art"><?= art_link($it['href'], $it['art'] ?? null) ?></div>
    <div class="library-name"><strong><?= link_or_text($it['href'], $it['name']) ?><?= $nextRelease ? '' : artist_badges((int)$it['id']) ?></strong><span><?php if ($it['sub'] !== null): ?><?= link_or_text($it['subHref'], $it['sub']) ?> · <?php endif; ?><?= e($nextPct((float)$it['share'])) ?></span></div>
    <div class="library-plays"><?= plays_bar((int)$it['times'], $nextMax) ?></div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
