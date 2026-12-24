<?php
/**
 * Artist race: pick up to $maxShown of the most played artists ($candidates: id, name, plays, most played first) and see their running
 * totals against each other. The chart is drawn by assets/race.js from $seriesUrl (?ids=…); the choice and the mode are kept in the
 * address (?a=1,2,3&mode=relative), so a race can be bookmarked or shared.
 */
?>
<nav class="crumbs" aria-label="Breadcrumb"><a href="<?= e(purl('/nerd-corner.html')) ?>">Nerd corner</a><span class="crumb-sep">›</span><span aria-current="page">Artist race</span></nav>
<div class="period-head race-head" data-mini-bar="title">
  <div class="period-title">
    <h1>Artist race</h1>
    <span class="muted">The most played artists, their listens added up over time</span>
  </div>
</div>
<?php if (!$candidates): ?>
<section class="panel"><div class="empty-small">No listens yet.</div></section>
<?php else: ?>
<div class="race" data-race data-url="<?= e($seriesUrl) ?>" data-max="<?= (int)$maxShown ?>">
  <section class="panel race-pick">
    <div class="panel-heading"><div><h2>Artists</h2><p>Pick up to <?= (int)$maxShown ?>; the <?= count($candidates) ?> most played</p></div>
      <button class="button subtle" type="button" data-race-reset title="Back to the 5 most played artists">Reset</button></div>
    <input class="race-search" type="search" placeholder="Search" aria-label="Search the artists" data-race-search>
    <div class="race-chips" data-race-chips>
      <?php foreach ($candidates as $i => $c): ?>
      <button class="race-chip" type="button" data-id="<?= (int)$c['id'] ?>" data-rank="<?= $i + 1 ?>" aria-pressed="false" title="<?= e(count_title((int)$c['plays'], 'listen', 'listens')) ?>"><?= e($c['name']) ?><?= artist_badges((int)$c['id']) ?></button>
      <?php endforeach; ?>
    </div>
    <p class="race-note muted" data-race-note hidden></p>
  </section>
  <section class="panel race-chart-panel">
    <div class="race-toolbar">
      <div class="button-group" role="group" aria-label="Time axis">
        <button class="button" type="button" data-race-mode="absolute" aria-pressed="true" title="Every artist on the calendar">Absolute</button>
        <button class="button" type="button" data-race-mode="relative" aria-pressed="false" title="Every artist from its own first listen">Relative</button>
      </div>
      <span class="race-status muted" data-race-status></span>
    </div>
    <div class="race-chart" data-race-chart></div>
    <p class="race-help muted" data-race-help></p>
  </section>
</div>
<script src="<?= e(asset('race.js')) ?>" defer></script>
<?php endif; ?>
