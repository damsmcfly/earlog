<?php
/**
 * Weird stats: a row of cards about the listening itself (the same on every tab), then three tabs (like the tabs of the library),
 * artists, releases (?kind=releases) and tracks (?kind=tracks), each with its cut-over point and lists of 10. Expects $general and
 * $kinds (App\Services\WeirdStats::build()).
 */
$miniBar = 'sections';   // the compact bar (app.js)
require __DIR__ . '/partials/timeline-head.php';
use App\Services\WeirdStats;

$wsActive = ['releases' => 'release', 'tracks' => 'track'][$_GET['kind'] ?? ''] ?? 'artist';
$one = $wsActive;
$noun = $one . 's';
$wsMonth = static fn(string $ym): string => date('F Y', (int)strtotime($ym . '-01 12:00'));
$wsDay = static fn(string $ymd): string => date('M j, Y', (int)strtotime($ymd . ' 12:00'));
$wsPlural = static fn(int $n, string $word): string => number_format($n) . ' ' . $word . ($n === 1 ? '' : 's');
// One ranked row: picture, name (and its artist), a third line, and the number on the right with its unit
$wsRow = static function (int $i, array $r, string $value, string $unit, string $extra = ''): string {
    $out = '<div class="binge-row"><span class="binge-rank">' . ($i + 1) . '</span>'
        . '<div class="top-art">' . art_link($r['href'] ?? null, $r['art'] ?? null) . '</div><div class="top-text">'
        . '<strong>' . link_or_text($r['href'] ?? null, (string)$r['name']) . artist_badges($r['aid'] ?? null) . '</strong>';
    if (($r['sub'] ?? null) !== null) $out .= '<span>' . link_or_text($r['subHref'] ?? null, (string)$r['sub']) . artist_badges($r['subAid'] ?? null) . '</span>';
    if ($extra !== '') $out .= '<span class="ws-extra">' . $extra . '</span>';
    return $out . '</div><div class="rp-side"><span class="rp-times">' . $value . '</span><span class="rp-long">' . e($unit) . '</span></div></div>';
};
$g = $general;
?>
<?php if ($g === null || $g['first'] === null): ?>
  <section class="panel"><div class="empty-small">No listens yet.</div></section>
<?php else: ?>
<div class="ws-cards">
  <a class="stat-card" href="<?= e(purl('/' . date('Y-m-d', $g['first']['ts']) . '.html')) ?>">
    <span>First listen</span>
    <strong><?= e(date('M j, Y', $g['first']['ts'])) ?></strong>
    <small class="ws-small"><?= e($g['first']['artist'] . ' – ' . $g['first']['track']) ?></small>
  </a>
  <div class="stat-card">
    <span>Days since the first listen</span>
    <strong><?= number_format($g['days']) ?></strong>
    <small class="ws-small"><?= number_format($g['activeDays']) ?> of them with listens</small>
  </div>
  <a class="stat-card" href="<?= e(purl('/eddington.html')) ?>">
    <span>Eddington number</span>
    <strong><?= number_format($g['eddington']) ?></strong>
    <small class="ws-small"><?= count_title((int)$g['eddington'], 'day', 'days') ?> with <?= count_title((int)$g['eddington'], 'listen', 'listens') ?> or more · see them</small>
  </a>
  <?php if ($g['year'] !== null): ?>
  <a class="stat-card" href="<?= e(purl('/' . $g['year'][0] . '.html')) ?>">
    <span>Most popular year</span>
    <strong><?= e($g['year'][0]) ?></strong>
    <small class="ws-small"><?= $wsPlural($g['year'][1], 'listen') ?></small>
  </a>
  <a class="stat-card" href="<?= e(purl('/' . $g['month'][0] . '.html')) ?>">
    <span>Most popular month</span>
    <strong><?= e(date('M Y', (int)strtotime($g['month'][0] . '-01 12:00'))) ?></strong>
    <small class="ws-small"><?= $wsPlural($g['month'][1], 'listen') ?></small>
  </a>
  <a class="stat-card" href="<?= e(purl('/' . $g['day'][0] . '.html')) ?>">
    <span>Most popular day</span>
    <strong><?= e($wsDay($g['day'][0])) ?></strong>
    <small class="ws-small"><?= $wsPlural($g['day'][1], 'listen') ?></small>
  </a>
  <?php endif; ?>
</div>
<?php
$tabItems = ['artists' => ['/weird-stats.html', 'Artists'], 'releases' => ['/weird-stats.html?kind=releases', 'Releases'], 'tracks' => ['/weird-stats.html?kind=tracks', 'Tracks']];
$activeTab = $noun;
$tabsLabel = 'Weird stats';
require __DIR__ . '/partials/tabs.php';
$k = $kinds[$wsActive];
?>
<section class="panel ws-cut">
  <div class="panel-heading">
    <div>
      <h2>Cut-over point <span class="ey-count"><?= number_format($k['cutOver']) ?></span></h2>
      <p><?= $wsPlural($k['cutOver'], $one) ?> with at least <?= $wsPlural($k['cutOver'], 'listen') ?> each, out of <?= number_format($k['count']) ?></p>
    </div>
    <?php if ($k['cutOver'] > 0): ?><a class="button subtle small" href="<?= e(purl('/cut-over.html') . ($wsActive !== 'artist' ? '?kind=' . $noun : '')) ?>">See the <?= e($noun) ?></a><?php endif; ?>
  </div>
</section>
<?php
$wsPanels = [];
$wsPanels[] = ['Most weeks', 'The ' . $noun . ' heard in the most different weeks (Monday to Sunday)', $k['weeks'],
    static fn(array $r): array => [number_format($r['value']), $r['value'] === 1 ? 'week' : 'weeks', '']];
$wsPanels[] = ['Biggest climbers', 'The biggest jumps in your all-time ranking in a single month (a first listen climbs from below all the ' . $noun . ' heard before)', $k['climbers'],
    static fn(array $r): array => [number_format($r['value']), 'places', '<a href="' . e(purl('/' . $r['month'] . '.html')) . '">' . e($wsMonth($r['month'])) . '</a> · #' . number_format($r['from']) . ' → #' . number_format($r['to'])]];
if ($wsActive !== 'track') {
    $wsPanels[] = ['Most different tracks', 'The ' . $noun . ' with the most different tracks played (one song on several releases counts once)', $k['tracks'],
        static fn(array $r): array => [number_format($r['value']), $r['value'] === 1 ? 'track' : 'tracks', $wsPlural($r['n'], 'listen')]];
    $wsPanels[] = ['One-hit wonders', 'The most played ' . $noun . ' with a single track played', $k['oneHit'],
        static fn(array $r): array => [number_format($r['value']), $r['value'] === 1 ? 'listen' : 'listens', 'only ' . link_or_text($r['songHref'] ?? null, $r['song'])]];
}
$wsPanels[] = ['Golden oldies', 'The oldest average listen date, of the ' . $noun . ' with ' . WeirdStats::OLDIES_MIN[$wsActive] . ' listens or more', $k['oldies'],
    static fn(array $r): array => [e(date('M Y', $r['value'])), 'average', $wsPlural($r['n'], 'listen')]];
?>
<div class="top-grid ws-grid">
  <?php foreach ($wsPanels as [$h2, $p, $rows, $fmt]): ?>
  <section class="panel">
    <div class="panel-heading"><div><h2><?= e($h2) ?></h2><p><?= e($p) ?></p></div></div>
    <?php if (!$rows): ?><div class="empty-small">Nothing yet.</div><?php endif; ?>
    <?php foreach ($rows as $i => $r): [$v, $unit, $extra] = $fmt($r); echo $wsRow($i, $r, $v, $unit, $extra); endforeach; ?>
  </section>
  <?php endforeach; ?>
  <section class="panel">
    <div class="panel-heading"><div><h2>New in a single month</h2><p>The months with the most <?= e($noun) ?> heard for the first time, with the 3 you played most of them since</p></div></div>
    <?php if (!$k['newMonths']): ?><div class="empty-small">Nothing yet.</div><?php endif; ?>
    <?php foreach ($k['newMonths'] as $i => $m): $lead = $m['names'][0] ?? null; ?>
    <div class="binge-row">
      <span class="binge-rank"><?= $i + 1 ?></span>
      <div class="top-art"><?= art_link($lead['href'] ?? null, $lead['art'] ?? null) ?></div>
      <div class="top-text">
        <strong><a href="<?= e(purl('/' . $m['month'] . '.html')) ?>"><?= e($wsMonth($m['month'])) ?></a></strong>
        <?php if ($m['names']): $links = array_map(static fn(array $r): string => link_or_text($r['href'] ?? null, (string)$r['name']), $m['names']); $last = array_pop($links); ?>
        <span class="ws-extra">Including <?= $links ? implode(', ', $links) . ' &amp; ' . $last : $last ?></span>
        <?php endif; ?>
      </div>
      <div class="rp-side"><span class="rp-times"><?= number_format($m['value']) ?></span><span class="rp-long">new <?= e($m['value'] === 1 ? $one : $noun) ?></span></div>
    </div>
    <?php endforeach; ?>
  </section>
</div>
<?php endif; ?>
