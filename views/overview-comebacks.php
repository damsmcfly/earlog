<?php
/**
 * Comebacks: two tabs (like the tabs of the library), artists and releases (?kind=releases) played again after a year or more of silence. Each has three orders of rows (the
 * longest silences, the latest returns, and the raw gaps with no rule), shown one at a time with a note on how each is counted (assets/comebacks.js; ?order=latest, ?order=gaps). Rows are
 * drawn like the lifespans: a block for every month with listens, brighter the more it was played, and the silence as a dashed
 * line. Expects $sections: kind => Overviews::comebacks() (count, months, startYear, startMonth, longest, latest).
 */
$miniBar = 'controls';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
use App\Services\Overviews;

// The silence in years and months ("2 years 3 months"), or short for the right column ("2y 3m")
$cbLength = static function (string $from, string $to, bool $short = false): string {
    $d = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to));
    $parts = [];
    if ($d->y > 0) $parts[] = $short ? $d->y . 'y' : $d->y . ($d->y === 1 ? ' year' : ' years');
    if ($d->m > 0 || $d->y === 0) $parts[] = $short ? $d->m . 'm' : $d->m . ($d->m === 1 ? ' month' : ' months');
    return implode(' ', $parts);
};
// Back on the same date, whole years later: ", 20 years later to the day" ('' otherwise)
$cbToTheDay = static function (array $r): string {
    if (substr($r['last'], 5) !== substr($r['back'], 5)) return '';
    $y = (int)substr($r['back'], 0, 4) - (int)substr($r['last'], 0, 4);
    return ', ' . $y . ($y === 1 ? ' year' : ' years') . ' later to the day';
};
$cbDate = static fn(string $ymd): string => date('M j, Y', strtotime($ymd . ' 12:00'));
$cbWindow = intdiv(Overviews::COMEBACK_WINDOW, 30);
$cbSoFar = static fn(array $r): bool => strtotime($r['back'] . ' 12:00') > time() - Overviews::COMEBACK_WINDOW * 86400;
$cbAfter = static fn(array $r): string => number_format($r['after']) . ($r['after'] === 1 ? ' listen' : ' listens')
    . ($cbSoFar($r) ? ' so far' : ' in the next ' . $cbWindow . ' months');
// The name in a summary: bold, and "by the artist" for a release
$cbWho = static fn(array $r): string => '<strong>' . e($r['name']) . '</strong>' . ($r['sub'] !== null ? ' by ' . e($r['sub']) : '');
$cbTitles = [
    'artist' => ['Artists', 'artist', 'artists', 'order'],
    'release' => ['Releases', 'release', 'releases', 'release-order'],
    'track' => ['Tracks', 'track', 'tracks', 'track-order'],
];
?>
<?php
$cbActive = ['releases' => 'release', 'tracks' => 'track'][$_GET['kind'] ?? ''] ?? 'artist';
$tabItems = ['artists' => ['/comebacks.html', 'Artists'], 'releases' => ['/comebacks.html?kind=releases', 'Releases'], 'tracks' => ['/comebacks.html?kind=tracks', 'Tracks']];
$activeTab = $cbActive . 's';
$tabsLabel = 'Comebacks';
require __DIR__ . '/partials/tabs.php';
?>
<?php if (!$sections[$cbActive]['longest'] && !($sections[$cbActive]['gaps'] ?? [])): ?>
  <section class="panel"><div class="empty-small">No comebacks yet: nothing came back after a year or more without a listen.</div></section>
<?php else: ?>
<?php foreach ($sections as $kind => $sec): if ($kind !== $cbActive) continue;
  [$cbTitle, $one, $noun, $param] = $cbTitles[$kind];
  $months = $sec['months'];
  $cbYears = [];
  for ($i = 0; $i < $months; $i++) {
      if (($sec['startMonth'] - 1 + $i) % 12 === 0) {
          $cbYears[$i] = $sec['startYear'] + intdiv($sec['startMonth'] - 1 + $i, 12);
      }
  }
  $cbStride = max(1, (int)ceil(count($cbYears) / 12));
  $cbMonth = static function (int $i) use ($sec): string {
      $m = $sec['startMonth'] - 1 + $i;
      return date('M Y', gmmktime(12, 0, 0, $m % 12 + 1, 1, $sec['startYear'] + intdiv($m, 12)));
  };
?>
<section class="panel ls-panel cb-panel" data-comebacks data-param="<?= e($param) ?>">
  <div class="panel-heading">
    <div><h2>Back after the silence</h2><p><?= ucfirst(e($noun)) ?> you played again after a year or more; each block is a month, the dashed line is the silence</p></div>
    <div class="button-group" role="group" aria-label="Order of the <?= e($noun) ?>" data-mini-controls>
      <button class="button" type="button" data-cb-order="longest" aria-pressed="true">Longest silence</button>
      <button class="button" type="button" data-cb-order="latest" aria-pressed="false">Latest</button>
      <button class="button" type="button" data-cb-order="gaps" aria-pressed="false">Gaps</button>
    </div>
  </div>
  <?php if ($l = $sec['longest'][0] ?? null): ?>
  <blockquote class="ls-summary" data-cb-summary="longest">Your longest <?= e($one) ?> comeback: <?= $cbWho($l) ?>. Not a single listen for
    <?= e($cbLength($l['last'], $l['back'])) ?> after <?= e($cbDate($l['last'])) ?>, then back on <?= e($cbDate($l['back']) . $cbToTheDay($l)) ?>, with <?= e($cbAfter($l)) ?>.
    In all, <?= number_format($sec['count']) ?> <?= $sec['count'] === 1 ? e($one) : e($noun) ?> came back after a year or more.</blockquote>
  <?php endif; ?>
  <?php if ($l = $sec['latest'][0] ?? null): ?>
  <blockquote class="ls-summary" data-cb-summary="latest" hidden>Your latest <?= e($one) ?> comeback: <?= $cbWho($l) ?>, back on
    <?= e($cbDate($l['back'])) ?><?= $cbToTheDay($l) !== '' ? ', to the day,' : '' ?> after <?= e($cbLength($l['last'], $l['back'])) ?> without a listen, with <?= e($cbAfter($l)) ?>.</blockquote>
  <?php endif; ?>
  <?php if ($l = ($sec['gaps'] ?? [])[0] ?? null): ?>
  <blockquote class="ls-summary" data-cb-summary="gaps" hidden>Your longest <?= e($one) ?> gap: <?= $cbWho($l) ?>. Not a single listen between
    <?= e($cbDate($l['last'])) ?> and <?= e($cbDate($l['back'])) ?>: <?= e($cbLength($l['last'], $l['back'])) ?><?= $cbToTheDay($l) ?>.</blockquote>
  <?php endif; ?>
  <?php $cbMinRel = Overviews::COMEBACK_RELEASE_MIN; $cbRules = 'a silence of ' . Overviews::COMEBACK_GAP . ' days or more, with at least ' . Overviews::COMEBACK_BEFORE . ' listens before it (you knew the ' . $one . ') and '
      . Overviews::COMEBACK_AFTER . ' in the ' . Overviews::COMEBACK_WINDOW . ' days after the return (you really came back, not one track on shuffle)'
      . ($one === 'release' ? '. A short release needs fewer: as many listens on each side as the tracks of it you played, but at least ' . $cbMinRel : ''); ?>
  <?php if ($one === 'track') $cbRules = 'a silence of ' . Overviews::COMEBACK_GAP . ' days or more, with at least ' . Overviews::COMEBACK_TRACK . ' listens before it (you knew the track) and ' . Overviews::COMEBACK_TRACK . ' in the ' . Overviews::COMEBACK_WINDOW . ' days after the return (you really came back to it, not once on shuffle)'; ?>
  <p class="cb-how" data-cb-summary="longest"><strong>How it is counted:</strong> <?= e($cbRules) ?>. Each <?= e($one) ?> once, with its longest such silence, the longest first.</p>
  <p class="cb-how" data-cb-summary="latest" hidden><strong>How it is counted:</strong> the same comebacks as <em>Longest silence</em> (<?= e($cbRules) ?>), the most recent returns first.</p>
  <p class="cb-how" data-cb-summary="gaps" hidden><strong>How it is counted:</strong> the longest time between two listens of each <?= e($one) ?>, with no other rule: one listen on each side is enough. Each <?= e($one) ?> once, with its longest gap; the silence since the last listen does not count until it ends.</p>
  <div class="ls-chart cb-chart">
    <div class="ls-axis" aria-hidden="true">
      <?php $n = 0; foreach ($cbYears as $i => $y): if ($n++ % $cbStride !== 0) continue; ?>
      <span style="left:<?= round($i / $months * 100, 3) ?>%"><?= (int)$y ?></span>
      <?php endforeach; ?>
    </div>
    <div class="ls-lines" aria-hidden="true">
      <?php foreach ($cbYears as $i => $y): ?><i style="left:<?= round($i / $months * 100, 3) ?>%"></i><?php endforeach; ?>
    </div>
    <?php foreach (['longest' => $sec['longest'], 'latest' => $sec['latest'], 'gaps' => $sec['gaps'] ?? []] as $order => $rows): ?>
    <div class="ls-rows" data-cb-rows="<?= $order ?>"<?= $order === 'longest' ? '' : ' hidden' ?>>
      <?php foreach ($rows as $r): $len = $cbLength($r['last'], $r['back']); ?>
      <div class="ls-row cb-row">
        <div class="ls-name"<?= $r['sub'] !== null ? ' title="' . e($r['name'] . ' · ' . $r['sub'] . (!empty($r['release']) ? ' · ' . $r['release'] : '') . ' · back ' . substr($r['back'], 0, 4)) . '"' : '' ?>><span class="ls-art"><?= art_link($r['href'], $r['art'] ?? null) ?></span><span class="ls-title"><?= link_or_text($r['href'], $r['name']) ?><?= artist_badges($r['aid'] ?? null) ?></span><small<?= $r['sub'] !== null ? ' class="ls-sub"' : '' ?>><?= $r['sub'] !== null ? link_or_text($r['subHref'] ?? null, $r['sub']) : e('back ' . substr($r['back'], 0, 4)) ?><?= artist_badges($r['subAid'] ?? null) ?><?php if (!empty($r['release'])): ?> · <?= link_or_text($r['releaseHref'] ?? null, $r['release']) ?><?php endif; ?></small></div>
        <svg class="ls-track" viewBox="0 0 <?= (int)$months ?> 10" preserveAspectRatio="none" role="img" aria-label="<?= e($r['name'] . ': silent for ' . $len . ', from ' . $cbDate($r['last']) . ' to ' . $cbDate($r['back'])) ?>">
          <?php if ($r['gapTo'] - $r['gapFrom'] > 1): ?>
          <line class="cb-gap" x1="<?= (int)$r['gapFrom'] + 1 ?>" x2="<?= (int)$r['gapTo'] ?>" y1="5" y2="5" vector-effect="non-scaling-stroke"/>
          <?php endif; ?>
          <rect class="cb-gap-hit" x="<?= (int)$r['gapFrom'] + 1 ?>" y="0" width="<?= max(0, (int)$r['gapTo'] - (int)$r['gapFrom'] - 1) ?>" height="10" data-tip="Silent for <?= e($len) ?><?= $cbToTheDay($r) !== '' ? ', back to the day' : '' ?>" data-tip-extra="<?= e($cbDate($r['last']) . ' → ' . $cbDate($r['back'])) ?>"/>
          <?php foreach ($r['cells'] as $i => $c): ?><rect x="<?= (int)$i ?>" y="1" width="1" height="8" fill-opacity="<?= round(0.2 + 0.8 * ($c / $r['peak']) ** 0.7, 2) ?>"<?= $i === $r['gapTo'] ? ' class="cb-back"' : '' ?> data-tip="<?= e($cbMonth((int)$i)) ?>" data-n="<?= (int)$c ?>"/><?php endforeach; ?>
        </svg>
        <span class="ls-plays cb-len" title="<?= e($len) ?>"><?= e($cbLength($r['last'], $r['back'], true)) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<script src="<?= e(asset('comebacks.js')) ?>" defer></script>
<?php endif; ?>
