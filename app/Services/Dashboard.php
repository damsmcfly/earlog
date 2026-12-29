<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use PDO;

/**
 * The Overview's blocks besides the totals and recent listens: top artists and discoveries of a chosen period, "on this day" in
 * previous years, a 12-month heatmap and a few derived figures (this month, streaks, average, next milestone).
 * Everything is read in the server's time zone, like the timeline pages.
 */
final class Dashboard
{
    private const FAR_FUTURE = 4102444800;   // 2100-01-01

    /** Period choices of the Top artists / Recent discoveries dropdowns: key => label. 'custom' takes a from / to date. */
    public const PERIODS = [
        'this-week' => 'This week', 'last-week' => 'Last week', 'this-month' => 'This month', 'last-month' => 'Last month',
        'this-year' => 'This year', 'last-year' => 'Last year', 'all' => 'All time', 'custom' => 'Custom range…',
    ];

    /** PERIODS in the language of the page. @return array<string,string> */
    public static function periods(): array
    {
        return array_map(static fn(string $label): string => \App\I18n::text($label), self::PERIODS);
    }

    /**
     * A period key (see PERIODS) as a [from, to) range. Custom ranges take two Y-m-d dates, both included (swapped when reversed);
     * an unknown key or a bad date gives $fallback.
     *
     * @return array{key:string,from:int,to:int,label:string,fromDate:string,toDate:string}
     */
    public static function period(mixed $key, mixed $fromDate = null, mixed $toDate = null, string $fallback = 'this-month'): array
    {
        // Straight from the query string: anything but a string (?top[]=…) counts as missing.
        $key = is_string($key) ? $key : '';
        $fromDate = is_string($fromDate) ? $fromDate : null;
        $toDate = is_string($toDate) ? $toDate : null;
        $today = new DateTimeImmutable('today');
        $monday = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
        $month = $today->modify('first day of this month');
        $year = new DateTimeImmutable($today->format('Y') . '-01-01');
        $d = static fn(DateTimeImmutable $x, string $f): string => \App\I18n::date($f, $x->getTimestamp());
        $week = static fn(DateTimeImmutable $x): string => \App\I18n::text('Week of {date}', ['date' => $d($x, 'M j')]);
        switch ($key) {
            case 'this-week':  [$s, $e] = [$monday, $monday->modify('+7 days')]; $label = $week($s); break;
            case 'last-week':  [$s, $e] = [$monday->modify('-7 days'), $monday]; $label = $week($s); break;
            case 'this-month': [$s, $e] = [$month, $month->modify('+1 month')]; $label = $d($s, 'F Y'); break;
            case 'last-month': [$s, $e] = [$month->modify('-1 month'), $month]; $label = $d($s, 'F Y'); break;
            case 'this-year':  [$s, $e] = [$year, $year->modify('+1 year')]; $label = $s->format('Y'); break;
            case 'last-year':  [$s, $e] = [$year->modify('-1 year'), $year]; $label = $s->format('Y'); break;
            case 'all':
                return ['key' => 'all', 'from' => 0, 'to' => self::FAR_FUTURE, 'label' => \App\I18n::text('All time'), 'fromDate' => '', 'toDate' => ''];
            case 'custom':
                $a = self::date($fromDate);
                $b = self::date($toDate);
                if ($a === null || $b === null) {
                    return self::period($fallback);
                }
                if ($b < $a) {
                    [$a, $b] = [$b, $a];
                }
                $s = $a;
                $e = $b->modify('+1 day');
                $label = ($a->format('Y') === $b->format('Y') ? $d($a, 'M j') : $d($a, 'M j, Y')) . ' – ' . $d($b, 'M j, Y');
                break;
            default:
                return self::period($fallback);
        }

        return ['key' => $key, 'from' => $s->getTimestamp(), 'to' => $e->getTimestamp(), 'label' => $label,
                'fromDate' => $s->format('Y-m-d'), 'toDate' => $e->modify('-1 day')->format('Y-m-d')];
    }

    private static function date(?string $v): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v);

        return $d !== false && $d->format('Y-m-d') === $v ? $d : null;
    }

    /**
     * The eight most played artists of the period, the first one with its picture for the big square.
     *
     * @return list<array{aid:?int,name:string,href:?string,art:?string,plays:int,pct:float}>
     */
    public static function topArtists(PDO $db, int $uid, int $from, int $to): array
    {
        $out = [];
        foreach (Timeline::topRows($db, $uid, $from, $to, 'artist', 8) as $r) {
            $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
            $out[] = ['aid' => $aid, 'name' => (string)$r['name'], 'href' => artist_href($aid, (string)$r['name']),
                      'art' => Timeline::artistCover($db, $uid, (string)$r['name'], $from, $to, $aid), 'plays' => (int)$r['plays'], 'pct' => 0.0];
        }
        $max = $out[0]['plays'] ?? 0;
        foreach ($out as &$o) {
            $o['pct'] = $max > 0 ? $o['plays'] / $max * 100 : 0.0;
        }
        unset($o);

        return $out;
    }

    /**
     * Artists heard for the first time in the period, most played first, counted under the artists the listens are credited to
     * (see CreditedArtists: re-credited tracks and releases, combined artists split into their credited artists).
     *
     * @return array{total:int,items:list<array{aid:int,name:string,href:?string,art:?string,plays:int,first:int}>}
     */
    public static function discoveries(PDO $db, int $uid, int $from, int $to, int $limit = 9): array
    {
        $fresh = CreditedArtists::fresh($db, $uid, $from, CreditedArtists::period($db, $uid, $from, $to));
        $items = [];
        foreach ($fresh as $aid => $st) {
            $it = CreditedArtists::item($db, $uid, (int)$aid, $st['plays'], $from, $to);
            if ($it !== null) {
                $items[] = $it + ['first' => $st['first']];
            }
            if (count($items) >= $limit) {
                break;
            }
        }

        return ['total' => count($fresh), 'items' => $items];
    }

    /**
     * Today's date in every previous year since the first listen, newest first: scrobbles of the day and its most played artist,
     * release and track. Years without listens that day are left out (the view says so when none is left).
     *
     * @return array{years:int,days:list<array{year:int,date:string,href:string,plays:int,artist:?array,release:?array,track:?array}>}
     */
    public static function onThisDay(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT MIN(listened_at) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        $first = (int)$q->fetchColumn();
        $today = new DateTimeImmutable('today');
        $curYear = (int)$today->format('Y');
        $firstYear = $first > 0 ? (int)date('Y', $first) : $curYear;
        $md = $today->format('m-d');

        $days = [];
        for ($y = $curYear - 1; $y >= $firstYear; $y--) {
            if ($md === '02-29' && !checkdate(2, 29, $y)) {
                continue;
            }
            $s = new DateTimeImmutable($y . '-' . $md . ' 00:00:00');
            $from = $s->getTimestamp();
            $to = $s->modify('+1 day')->getTimestamp();
            $c = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');
            $c->execute([$uid, $from, $to]);
            $plays = (int)$c->fetchColumn();
            if ($plays === 0) {
                continue;
            }
            $one = static fn(string $kind): ?array => Timeline::topRows($db, $uid, $from, $to, $kind, 1)[0] ?? null;
            $a = $one('artist');
            $r = $one('release');
            $t = $one('track');
            $days[] = [
                'year' => $y, 'date' => $s->format('Y-m-d'), 'href' => \purl('/' . $s->format('Y-m-d') . '.html'), 'plays' => $plays,
                'artist' => $a ? ['name' => (string)$a['name'], 'href' => artist_href(self::id($a['artist_id']), (string)$a['name']),
                                  'art' => Timeline::artistCover($db, $uid, (string)$a['name'], $from, $to, self::id($a['artist_id'])), 'plays' => (int)$a['plays']] : null,
                'release' => $r ? ['name' => (string)$r['name'], 'sub' => (string)$r['artist_name'], 'subHref' => artist_href(self::id($r['artist_id']), (string)$r['artist_name']),
                                   'href' => release_href(self::id($r['artist_id']), (string)$r['artist_name'], self::id($r['release_id']), (string)$r['name']),
                                   'art' => Library::artworkUrl($db, $uid, self::id($r['release_id']), json_decode((string)$r['metadata_json'], true) ?: []), 'plays' => (int)$r['plays']] : null,
                'track' => $t ? ['name' => (string)$t['name'], 'sub' => (string)$t['artist_name'], 'subHref' => artist_href(self::id($t['artist_id']), (string)$t['artist_name']),
                                 'href' => track_href(self::id($t['artist_id']), (string)$t['artist_name'], self::id($t['release_id']), (string)$t['release_name'], self::id($t['track_id']), (string)$t['name']),
                                 'art' => Library::artworkUrl($db, $uid, self::id($t['release_id']), json_decode((string)$t['metadata_json'], true) ?: []), 'plays' => (int)$t['plays']] : null,
            ];
        }

        return ['years' => max(0, $curYear - $firstYear), 'days' => $days];
    }

    private static function id($v): ?int
    {
        return !empty($v) ? (int)$v : null;
    }

    /**
     * The last 53 weeks as day squares (Monday-first columns, today in the last one), shaded like the pixel grid, plus the
     * derived figures of the stat strip. Both come from the per-day counts the pixel grid already caches.
     *
     * @return array{heatmap:array{cells:list<?array>,weeks:int,monthLabels:list<array>,total:int},stats:array}
     */
    public static function days(PDO $db, int $uid): array
    {
        $daily = Overviews::dailyCounts($db, $uid);
        $thresholds = Overviews::thresholds($daily);
        $milestoneByDay = [];
        foreach (Overviews::milestones($db, $uid, Overviews::milestoneStep(), $daily) as $m) {
            $milestoneByDay[$m['date']] ??= $m;
        }
        $today = new DateTimeImmutable('today');
        $todayKey = $today->format('Y-m-d');

        // Heatmap: from the Monday 52 weeks before this week's Monday to today.
        $start = $today->modify('-' . ((int)$today->format('N') - 1) . ' days')->modify('-52 weeks');
        $cells = [];
        $monthLabels = [];
        $sum = 0;
        $active = 0;
        $busiest = null;
        $months = [];
        $reached = [];
        $cursor = $start;
        for ($week = 0; $cursor <= $today; $week++) {
            for ($dow = 0; $dow < 7; $dow++) {
                if ($cursor > $today) {
                    $cells[] = null;
                } else {
                    $key = $cursor->format('Y-m-d');
                    $n = $daily[$key] ?? 0;
                    $sum += $n;
                    if ($n > 0) {
                        $active++;
                        if ($busiest === null || $n > $busiest['n']) {
                            $busiest = ['date' => $key, 'n' => $n];
                        }
                        $ym = $cursor->format('Y-m');
                        $months[$ym] = ($months[$ym] ?? 0) + $n;
                    }
                    if (isset($milestoneByDay[$key])) {
                        $reached[] = $milestoneByDay[$key];
                    }
                    if ($cursor->format('j') === '1') {
                        $monthLabels[] = ['col' => $week, 'text' => \App\I18n::date('M', $cursor->getTimestamp())];
                    }
                    $cells[] = ['date' => $key, 'n' => $n, 'shade' => Overviews::shade($n, $thresholds), 'label' => \App\I18n::date('D, M j, Y', $cursor->getTimestamp()), 'ms' => $milestoneByDay[$key] ?? null];
                }
                $cursor = $cursor->modify('+1 day');
            }
        }

        arsort($months);
        $bestMonth = array_key_first($months);
        $step = Overviews::milestoneStep();

        return ['heatmap' => ['cells' => $cells, 'weeks' => $week, 'monthLabels' => $monthLabels, 'total' => $sum,
                              'days' => count(array_filter($cells)), 'active' => $active, 'busiest' => $busiest,
                              'bestMonth' => $bestMonth !== null ? ['ym' => $bestMonth, 'n' => $months[$bestMonth]] : null,
                              'milestones' => array_reverse($reached),   // newest first
                              'milestoneLabel' => $step % 1000 === 0 ? ($step / 1000) . 'k' : number_format($step)],
                'stats' => self::stats($daily, $today, $todayKey)];
    }

    /** @param array<string,int> $daily 'Y-m-d' => scrobbles, oldest first */
    private static function stats(array $daily, DateTimeImmutable $today, string $todayKey): array
    {
        $total = (int)array_sum($daily);
        $thisMonth = $today->format('Y-m');
        $lastMonthStart = $today->modify('first day of last month');
        $lastMonth = $lastMonthStart->format('Y-m');
        $sameDayLastMonth = $lastMonth . '-' . str_pad((string)min((int)$today->format('j'), (int)$lastMonthStart->format('t')), 2, '0', STR_PAD_LEFT);
        $month = $prev = $prevToDate = $last30 = 0;
        $since30 = $today->modify('-29 days')->format('Y-m-d');
        $busiest = null;
        $longest = $run = 0;
        $longestEnd = null;
        $prevDay = null;
        foreach ($daily as $key => $n) {
            if ($n <= 0) {
                continue;
            }
            $ym = substr($key, 0, 7);
            if ($ym === $thisMonth) {
                $month += $n;
            } elseif ($ym === $lastMonth) {
                $prev += $n;
                if ($key <= $sameDayLastMonth) {
                    $prevToDate += $n;
                }
            }
            if ($key >= $since30 && $key <= $todayKey) {
                $last30 += $n;
            }
            if ($busiest === null || $n > $busiest[1]) {
                $busiest = [$key, $n];
            }
            $dayNo = intdiv((int)strtotime($key . ' 00:00:00 UTC'), 86400);
            $run = ($prevDay !== null && $dayNo === $prevDay + 1) ? $run + 1 : 1;
            $prevDay = $dayNo;
            if ($run >= $longest) {
                $longest = $run;
                $longestEnd = $key;
            }
        }

        // Current streak: days with listens up to today (or up to yesterday, while today can still join it).
        $streak = 0;
        $d = ($daily[$todayKey] ?? 0) > 0 ? $today : $today->modify('-1 day');
        $streakTo = $d->format('Y-m-d');
        while (($daily[$d->format('Y-m-d')] ?? 0) > 0) {
            $streak++;
            $d = $d->modify('-1 day');
        }
        $streakFrom = $d->modify('+1 day')->format('Y-m-d');

        $firstKey = array_key_first($daily);
        $spanDays = $firstKey !== null ? (int)(new DateTimeImmutable($firstKey))->diff($today)->days + 1 : 0;

        $step = Overviews::milestoneStep();
        $next = (intdiv($total, $step) + 1) * $step;
        $pace = $last30 / 30;
        $eta = $pace > 0 ? (int)ceil(($next - $total) / $pace) : null;

        return [
            'month' => $month, 'monthKey' => $today->format('Y-m'), 'prevMonth' => $prev, 'prevToDate' => $prevToDate,
            'streak' => $streak, 'streakFrom' => $streak > 0 ? $streakFrom : null, 'streakTo' => $streak > 0 ? $streakTo : null, 'longest' => $longest,
            'longestFrom' => $longestEnd !== null ? (new DateTimeImmutable($longestEnd))->modify('-' . ($longest - 1) . ' days')->format('Y-m-d') : null,
            'longestTo' => $longestEnd,
            'avg' => $spanDays > 0 ? $total / $spanDays : 0.0, 'busiest' => $busiest,
            'next' => $next, 'remaining' => $next - $total, 'eta' => $eta,
            'etaDate' => $eta !== null ? \App\I18n::date('M j, Y', $today->modify('+' . $eta . ' days')->getTimestamp()) : null,
        ];
    }
}
