<?php
declare(strict_types=1);

namespace App\Services;

use App\I18n;
use DateTimeImmutable;
use PDO;

/**
 * Whole-history pages of the timeline: top.html, discovery.html, pixel-grid.html and year-to-year.html.
 *
 * Everything is computed from the listens table (there are no per-day files to go missing: a day without listens is simply a
 * day with 0 scrobbles). Days are cut in the server's PHP time zone, like the rest of the timeline.
 */
final class Overviews
{
    public const PAGES = ['top', 'discovery', 'pixel-grid', 'year-to-year', 'monthly-top', 'lifespans', 'binges', 'comebacks', 'on-repeat', 'listening-clock', 'curiosity', 'decades', 'fresh-or-old', 'every-year', 'weird-stats'];

    /** Binges listed per kind, and their length in days. */
    public const BINGES = 10;
    public const BINGE_DAYS = 7;

    /** Artists, and releases, on the Lifespans page. */
    public const LIFESPANS = 100;
    /**
     * Comebacks: rows per order; silence that counts (days); listens before it, and within COMEBACK_WINDOW days after it. A release
     * needs as many as the tracks of it you played (played through once), at least COMEBACK_RELEASE_MIN and at most those numbers.
     */
    public const COMEBACKS = 25;
    public const COMEBACK_RELEASE_MIN = 3;
    /** Comebacks: listens of a track needed on each side of the silence (a song is played fewer times than an artist). */
    public const COMEBACK_TRACK = 3;

    /**
     * On repeat: a run is the same track scrobbled REPEAT_MIN times or more in a row. It breaks after REPEAT_BREAK seconds without a
     * listen; a listen within REPEAT_DUP seconds of the one before is a double scrobble, not one more time. REPEATS runs listed.
     * A track played again and again comes back after about its own length each time: at least REPEAT_STEADY of the gaps between
     * the plays of a run must be within REPEAT_TOLERANCE (or REPEAT_TOLERANCE_S seconds) of their median. Different tracks that
     * share a name ("Untitled", ten tracks of a beat tape all called the same) come back after uneven gaps, and do not count.
     */
    public const REPEAT_MIN = 3;
    public const REPEAT_BREAK = 7200;
    public const REPEAT_DUP = 30;
    public const REPEATS = 24;
    public const REPEAT_STEADY = 0.6;
    public const REPEAT_TOLERANCE = 0.06;
    public const REPEAT_TOLERANCE_S = 6;
    public const COMEBACK_GAP = 365;
    public const COMEBACK_BEFORE = 10;
    public const COMEBACK_AFTER = 10;
    public const COMEBACK_WINDOW = 90;

    /**
     * Listening clock: the night is CLOCK_NIGHT (local hours, end left out), the morning CLOCK_MORNING. An artist needs CLOCK_ARTIST_MIN
     * listens (CLOCK_YEAR_ARTIST_MIN within one year) to be listed among the night (or morning) artists, CLOCK_ARTISTS of each.
     */
    public const CLOCK_NIGHT = [0, 6];
    public const CLOCK_MORNING = [6, 12];
    public const CLOCK_ARTIST_MIN = 100;
    public const CLOCK_YEAR_ARTIST_MIN = 30;
    public const CLOCK_ARTISTS = 12;
    /**
     * Curiosity meter: how many different artists in every CURIOSITY_BLOCK listens in a row (within a month, so busy months and quiet
     * ones compare fairly); a month needs CURIOSITY_LIST_MIN such blocks to be listed among the most curious or most loyal, CURIOSITY_MONTHS of each.
     */
    public const CURIOSITY_BLOCK = 100;
    public const CURIOSITY_LIST_MIN = 3;
    public const CURIOSITY_MONTHS = 8;

    /**
     * Release decades: years before DECADE_FIRST count together; DECADE_TOPS releases listed per decade. Fresh or old: a release counts
     * once FRESH_MIN_TRACKS of its tracks were played; FRESH_SKIP_DAYS, FRESH_LIST and FRESH_OLD_MIN as told at fresh(). FRESH_BUCKETS
     * are the age groups of a release when first played.
     */
    public const DECADE_FIRST = 1960;
    public const DECADE_TOPS = 3;
    public const FRESH_MIN_TRACKS = 2;
    public const FRESH_SKIP_DAYS = 90;
    public const FRESH_LIST = 10;
    public const FRESH_OLD_MIN = 5;
    public const FRESH_BUCKETS = ['Release week', 'First year', '1 to 5 years', '5 to 10 years', '10 to 20 years', '20 years or more'];

    /** A milestone every N scrobbles (EARLOG_MILESTONE, default 25 000). */
    public static function milestoneStep(): int
    {
        $step = (int)(\App\Config::env('MILESTONE') ?: 25000);

        return $step > 0 ? $step : 25000;
    }

    /** @return ?array{0:string,1:array<string,mixed>} [view, variables] */
    public static function build(PDO $db, int $uid, string $page): ?array
    {
        if (!in_array($page, self::PAGES, true)) {
            return null;
        }

        $now = time();
        $q = $db->prepare('SELECT MIN(listened_at) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        $first = (int)$q->fetchColumn();
        if ($first < 1 || $first > $now) {
            $first = $now;
        }
        $firstYear = (int)date('Y', $first);
        $curYear = (int)date('Y', $now);

        $base = ['level' => 'all', 'total' => 0, 'prevUrl' => null, 'nextUrl' => null];
        $crumbs = static fn(string $title): array => [['Years', \purl('/all-time.html')], [$title, null]];
        $nerd = static fn(string $title): array => [[I18n::text('Nerd corner'), \purl('/nerd-corner.html')], [$title, null]];   // the pages listed on nerd-corner.html
        // a page of the Nerd corner: its title (translated) as heading and last crumb
        $page2 = static fn(string $title): array => ['heading' => I18n::text($title), 'crumbs' => $nerd(I18n::text($title))];

        if ($page === 'top') {
            Profile::lap('first listen');
            $rows = self::top($db, $uid, $firstYear, $curYear);
            Profile::lap('top of each year');

            $title = \App\I18n::text('Top of each year');
            return ['overview-top', $base + ['heading' => $title, 'crumbs' => [[\App\I18n::text('Years'), \purl('/all-time.html')], [$title, null]], 'headSub' => \App\I18n::plural(count($rows), '{n} year', '{n} years'), 'nav' => 'top', 'rows' => $rows]];
        }

        if ($page === 'binges') {
            $binges = self::binges($db, $uid);
            Profile::lap('binges');

            return ['overview-binges', $base + $page2('Binges') + [
                'headSub' => I18n::text('The most played in {n} days', ['n' => self::BINGE_DAYS]), 'nav' => 'binges', 'binges' => $binges]];
        }

        if ($page === 'comebacks') {
            $sections = ['artist' => self::comebacks($db, $uid, 'artist'), 'release' => self::comebacks($db, $uid, 'release'), 'track' => self::comebacks($db, $uid, 'track')];
            Profile::lap('comebacks');

            return ['overview-comebacks', $base + $page2('Comebacks') + [
                'headSub' => I18n::text('{artists}, {releases} and {tracks} back after a year or more', ['artists' => I18n::plural($sections['artist']['count'], '{n} artist', '{n} artists'),
                    'releases' => I18n::plural($sections['release']['count'], '{n} release', '{n} releases'), 'tracks' => I18n::plural($sections['track']['count'], '{n} track', '{n} tracks')]),
                'nav' => 'comebacks', 'sections' => $sections]];
        }

        if ($page === 'on-repeat') {
            $rep = self::onRepeat($db, $uid);
            Profile::lap('on repeat');

            return ['overview-on-repeat', $base + $rep + $page2('On repeat') + [
                'headSub' => I18n::plural(count($rep['runs']), '{n} run of {min} or more in a row', '{n} runs of {min} or more in a row', ['min' => self::REPEAT_MIN]), 'nav' => 'repeat',
                'first' => $first]];
        }

        if ($page === 'listening-clock') {
            $clock = self::clock($db, $uid);
            Profile::lap('listening clock');

            return ['overview-listening-clock', $base + $clock + $page2('Listening clock') + [
                'headSub' => I18n::text('By day of the week and hour'), 'nav' => 'clock']];
        }

        if ($page === 'curiosity') {
            $cur = self::curiosity($db, $uid);
            Profile::lap('curiosity');

            return ['overview-curiosity', $base + $cur + $page2('Curiosity meter') + [
                'headSub' => I18n::text('Artists in every {n} listens', ['n' => self::CURIOSITY_BLOCK]), 'nav' => 'curiosity']];
        }

        if ($page === 'decades') {
            $dec = self::decades($db, $uid);
            Profile::lap('decades');

            return ['overview-decades', $base + $dec + $page2('Release decades') + [
                'headSub' => I18n::text('When the music first came out'), 'nav' => 'decades']];
        }

        if ($page === 'fresh-or-old') {
            $fr = self::fresh($db, $uid);
            Profile::lap('fresh or old');

            return ['overview-fresh-or-old', $base + $fr + $page2('Fresh or old') + [
                'headSub' => I18n::text('How old the releases were when first played'), 'nav' => 'fresh']];
        }

        if ($page === 'weird-stats') {
            return ['overview-weird-stats', $base + WeirdStats::build($db, $uid) + $page2('Weird stats') + [
                'headSub' => I18n::text('Odd numbers about the whole history'), 'nav' => 'weird']];
        }

        if ($page === 'every-year') {
            $sections = ['artist' => self::everyYear($db, $uid, 'artist'), 'release' => self::everyYear($db, $uid, 'release'), 'track' => self::everyYear($db, $uid, 'track')];
            Profile::lap('every year');
            $full = static fn(array $sec): int => count(array_filter($sec['items'], static fn(array $r): bool => $r['missed'] === []));

            return ['overview-every-year', $base + $page2('Every year') + [
                'headSub' => I18n::text('{artists}, {releases} and {tracks} heard every year since {year}', ['artists' => I18n::plural($full($sections['artist']), '{n} artist', '{n} artists'),
                    'releases' => I18n::plural($full($sections['release']), '{n} release', '{n} releases'), 'tracks' => I18n::plural($full($sections['track']), '{n} track', '{n} tracks'), 'year' => $firstYear]),
                'nav' => 'every-year', 'sections' => $sections]];
        }

        if ($page === 'lifespans') {
            $sections = ['artist' => self::lifespans($db, $uid, 'artist'), 'release' => self::lifespans($db, $uid, 'release')];
            Profile::lap('lifespans');

            return ['overview-lifespans', $base + $page2('Lifespans') + [
                'headSub' => I18n::text('{artists} and {releases}', ['artists' => I18n::plural(count($sections['artist']['items']), '{n} artist', '{n} artists'), 'releases' => I18n::plural(count($sections['release']['items']), '{n} release', '{n} releases')]),
                'nav' => 'lifespans', 'sections' => $sections]];
        }

        if ($page === 'monthly-top') {
            $years = self::monthlyTop($db, $uid);
            Profile::lap('top artist of each month');

            return ['overview-monthly-top', $base + $page2('Artist of the month') + [
                'headSub' => I18n::plural(array_sum(array_map(static fn(array $r): int => count(array_filter($r['months'])), $years)), '{n} month', '{n} months'),
                'nav' => 'monthly', 'years' => $years]];
        }

        if ($page === 'discovery') {
            Profile::lap('first listen');
            $years = self::discoveryYears($db, $uid, $firstYear, $curYear);
            Profile::lap('discovery of each year');

            $title = \App\I18n::text('Discovery of each year');
            return ['overview-discovery', $base + ['heading' => $title, 'crumbs' => [[\App\I18n::text('Years'), \purl('/all-time.html')], [$title, null]], 'headSub' => \App\I18n::plural(count($years), '{n} year', '{n} years'), 'nav' => 'discovery', 'years' => $years]];
        }

        Profile::lap('first listen');
        $daily = self::dailyCounts($db, $uid);
        Profile::lap('scrobbles per day');
        $step = self::milestoneStep();
        $milestones = self::milestones($db, $uid, $step, $daily);
        Profile::lap('milestones');
        $milestoneByDay = [];
        foreach ($milestones as $m) {
            $milestoneByDay[$m['date']] ??= $m;
        }
        $thresholds = self::thresholds($daily);
        Profile::lap('milestone days + thresholds');
        $firstDay = new DateTimeImmutable(date('Y-m-d', $first) . ' 00:00:00');
        $today = new DateTimeImmutable(date('Y-m-d', $now) . ' 00:00:00');

        $shared = [
            'milestones' => $milestones,
            'milestoneLabel' => $step % 1000 === 0 ? I18n::text('{n}k', ['n' => $step / 1000]) : I18n::number($step),
            'scrobbles' => array_sum($daily),
        ];

        if ($page === 'pixel-grid') {
            $grid = self::pixelGrid($firstDay, $today, $daily, $thresholds, $milestoneByDay);

            return ['overview-pixel-grid', $base + $shared + $grid + [
                'heading' => I18n::text('Pixel grid'), 'crumbs' => $nerd(I18n::text('Pixel grid')), 'nav' => 'pixel',
                'headSub' => I18n::plural($grid['days'], '{n} day', '{n} days') . ' · ' . I18n::plural((int)$shared['scrobbles'], '{n} listen', '{n} listens'),
            ]];
        }

        $rows = self::yearToYear($firstDay, $today, $firstYear, $curYear, $daily, $thresholds, $milestoneByDay);
        $monthNames = array_map(static fn(int $m): string => I18n::date('M', gmmktime(12, 0, 0, $m, 15, 2024)), range(1, 12));
        $monthLabels = [];
        $col = 0;
        foreach (self::MONTH_DAYS as $i => $days) {
            $monthLabels[] = ['col' => $col, 'text' => $monthNames[$i]];
            $col += $days;
        }

        return ['overview-year-to-year', $base + $shared + [
            'heading' => I18n::text('Year to year'), 'crumbs' => $nerd(I18n::text('Year to year')), 'nav' => 'y2y',
            'headSub' => I18n::plural(self::dayCount($firstDay, $today), '{n} day', '{n} days') . ' · ' . I18n::plural((int)$shared['scrobbles'], '{n} listen', '{n} listens'),
            'rows' => $rows, 'monthLabels' => $monthLabels,
        ]];
    }

    /* ------------------------------------------------------------------ binges */

    /**
     * For every artist, release and track, the BINGE_DAYS days in a row (local calendar days) with the most listens; the BINGES
     * biggest of each kind, one per item, with their listens per day. Counted per item and local day in SQL, then a sliding window
     * over each item's active days.
     *
     * @return array<string,list<array<string,mixed>>> kind => binges, biggest first
     */
    private static function binges(PDO $db, int $uid): array
    {
        $out = ['artist' => [], 'release' => [], 'track' => []];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $span = self::BINGE_DAYS;
        $labels = Library::releaseLabels($db, $uid);
        $trackLabels = Library::trackLabels($db, $uid);
        $index = ['artist' => 'idx_listens_user_artist_time', 'release' => 'idx_listens_user_release', 'track' => 'idx_listens_user_track_time'];

        foreach (['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'] as $kind => $idCol) {
            $q = $db->prepare("SELECT {$idCol}, (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM listens INDEXED BY {$index[$kind]}
                               WHERE user_id = ? AND {$idCol} IS NOT NULL GROUP BY {$idCol}, d ORDER BY {$idCol}, d");
            $q->execute([$uid]);
            $best = [];   // id => [plays, first day]
            $id = null;
            $days = [];
            $counts = [];
            $flush = static function () use (&$id, &$days, &$counts, &$best, $span): void {
                if ($id === null) {
                    return;
                }
                $sum = 0;
                $i = 0;
                $top = [0, 0];
                foreach ($days as $j => $d) {
                    $sum += $counts[$j];
                    while ($d - $days[$i] >= $span) {
                        $sum -= $counts[$i];
                        $i++;
                    }
                    if ($sum > $top[0]) {
                        $top = [$sum, $days[$i]];
                    }
                }
                $best[$id] = $top;
            };
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                if ((int)$r[0] !== $id) {
                    $flush();
                    $id = (int)$r[0];
                    $days = [];
                    $counts = [];
                }
                $days[] = (int)$r[1];
                $counts[] = (int)$r[2];
            }
            $flush();
            uasort($best, static fn(array $x, array $y): int => $y[0] <=> $x[0] ?: $x[1] <=> $y[1]);

            foreach (array_slice($best, 0, self::BINGES, true) as $itemId => [$plays, $day]) {
                // the window in timestamps: from the local midnight of its first day to the one after its last
                $from = (int)strtotime(gmdate('Y-m-d', $day * 86400) . ' 00:00:00');
                $to = (int)strtotime(gmdate('Y-m-d', ($day + $span) * 86400) . ' 00:00:00');
                $r = Timeline::itemRow($db, $uid, $kind, (int)$itemId, $from, $to, $plays);
                if ($r === null) {
                    continue;
                }
                $item = self::displayItem($db, $uid, $kind, $r, $from, $to, $labels, $trackLabels);
                $perDay = array_fill(0, $span, 0);
                $d = $db->prepare("SELECT (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM listens WHERE user_id = ? AND {$idCol} = ? AND listened_at >= ? AND listened_at < ? GROUP BY d");
                $d->execute([$uid, (int)$itemId, $from, $to]);
                foreach ($d->fetchAll(PDO::FETCH_NUM) as [$dd, $c]) {
                    $k = (int)$dd - $day;
                    if ($k >= 0 && $k < $span) {
                        $perDay[$k] += (int)$c;
                    }
                }
                $out[$kind][] = $item + [
                    'from' => gmdate('Y-m-d', $day * 86400), 'to' => gmdate('Y-m-d', ($day + $span - 1) * 86400),
                    'perDay' => $perDay,
                ];
            }
        }

        return $out;
    }

    /**
     * An artist, release or track of Timeline::itemRow() as the lists show it: name, link, picture, and the artist under a release or
     * track (with the artist list edited by hand, when there is one).
     *
     * @param array<string,mixed> $r
     * @return array{name:string,href:?string,art:?string,sub:?string,subHref:?string,plays:int}
     */
    private static function displayItem(PDO $db, int $uid, string $kind, array $r, int $from, int $to, array $labels, array $trackLabels): array
    {
        $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
        $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
        $tid = !empty($r['track_id']) ? (int)$r['track_id'] : null;
        $by = (string)$r['artist_name'];
        if ($kind === 'artist') {
            $name = (string)UserNames::name($db, $uid, 'artist', $aid, (string)$r['name']);
            $art = $aid !== null ? ArtistImages::url($db, (string)$r['name'], $aid) : null;

            return ['aid' => $aid, 'name' => $name, 'href' => \artist_href($aid, $name), 'art' => $art ?? Timeline::artistCover($db, $uid, (string)$r['name'], $from, $to, $aid),
                'sub' => null, 'subHref' => null, 'plays' => (int)$r['plays']];
        }
        if ($kind === 'release' && $rid !== null && isset($labels[$rid])) {
            $aid = $labels[$rid]['artist_id'];
            $by = $labels[$rid]['label'];
        }
        if ($kind === 'track' && $tid !== null && isset($trackLabels[$tid])) {
            $aid = $trackLabels[$tid]['artist_id'];
            $by = $trackLabels[$tid]['label'];
        }
        $href = $kind === 'release'
            ? \release_href($aid, $by, $rid, (string)$r['name'])
            : \track_href($aid, $by, $rid, (string)($r['release_name'] ?? ''), $tid, (string)$r['name']);

        return ['name' => (string)$r['name'], 'href' => $href, 'art' => $rid !== null ? Library::artworkUrl($db, $uid, $rid) : null,
            'sub' => $by, 'subHref' => \artist_href($aid, $by), 'subAid' => $aid, 'plays' => (int)$r['plays']];
    }

    /* ------------------------------------------------------------------ listening clock */

    /**
     * Listens by day of the week (Monday first) and hour (local time): for the whole history and for each year. And the artists
     * played most at night, and in the morning, for the whole history and for each year ('all' or the year => night/morning): with
     * CLOCK_ARTIST_MIN listens or more (CLOCK_YEAR_ARTIST_MIN in a year), the highest share of their listens in that
     * part of the day first.
     *
     * @return array{grids:array<string,list<list<int>>>,lists:array<string,array<string,list<array<string,mixed>>>>,nightShare:float,morningShare:float}
     */
    private static function clock(PDO $db, int $uid): array
    {
        $empty = array_fill(0, 7, array_fill(0, 24, 0));
        $out = ['grids' => ['all' => $empty], 'lists' => ['all' => ['night' => [], 'morning' => []]], 'nightShare' => 0.0, 'morningShare' => 0.0];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        // grouped by local hour (the time zone worked out once per listen), then cut in years, days and hours here
        $q = $db->prepare("SELECT (listened_at + ({$off})) / 3600 AS hh, COUNT(*) FROM listens WHERE user_id = ? GROUP BY hh");
        $q->execute([$uid]);
        $years = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $n = (int)$r[1];
            [$y, $w, $h] = array_map('intval', explode(' ', gmdate('Y w G', (int)$r[0] * 3600)));
            $d = ($w + 6) % 7;   // Monday first
            $years[$y] ??= $empty;
            $years[$y][$d][$h] += $n;
            $out['grids']['all'][$d][$h] += $n;
        }
        ksort($years);
        foreach ($years as $y => $g) {
            $out['grids'][(string)$y] = $g;
            $out['lists'][(string)$y] = ['night' => [], 'morning' => []];
        }

        $total = 0;
        $parts = ['night' => 0, 'morning' => 0];
        foreach ($out['grids']['all'] as $row) {
            foreach ($row as $h => $n) {
                $total += $n;
                if ($h >= self::CLOCK_NIGHT[0] && $h < self::CLOCK_NIGHT[1]) $parts['night'] += $n;
                if ($h >= self::CLOCK_MORNING[0] && $h < self::CLOCK_MORNING[1]) $parts['morning'] += $n;
            }
        }
        if ($total === 0) {
            return $out;
        }
        $out['nightShare'] = $parts['night'] / $total;
        $out['morningShare'] = $parts['morning'] / $total;

        // listens of each artist by local hour, added up for the whole history and for each year
        $q = $db->prepare("SELECT artist_id, (listened_at + ({$off})) / 3600 AS hh, COUNT(*) FROM listens INDEXED BY idx_listens_user_artist_time
                           WHERE user_id = ? AND artist_id IS NOT NULL GROUP BY artist_id, hh");
        $q->execute([$uid]);
        $per = ['all' => []];   // 'all' or year => artist id => [artist id, listens, at night, in the morning]
        $yearOf = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            [$aid, $hh, $n] = array_map('intval', $r);
            $day = intdiv($hh, 24);
            $y = $yearOf[$day] ??= gmdate('Y', $day * 86400);
            $h = $hh % 24;
            $night = $h >= self::CLOCK_NIGHT[0] && $h < self::CLOCK_NIGHT[1] ? $n : 0;
            $morning = $h >= self::CLOCK_MORNING[0] && $h < self::CLOCK_MORNING[1] ? $n : 0;
            foreach (['all', $y] as $key) {
                $per[$key][$aid] ??= [$aid, 0, 0, 0];
                $per[$key][$aid][1] += $n;
                $per[$key][$aid][2] += $night;
                $per[$key][$aid][3] += $morning;
            }
        }
        $picks = [];
        $ids = [];
        foreach ($per as $key => $artists) {
            $min = $key === 'all' ? self::CLOCK_ARTIST_MIN : self::CLOCK_YEAR_ARTIST_MIN;
            $rows = array_values(array_filter($artists, static fn(array $p): bool => $p[1] >= $min));
            foreach (['night' => 2, 'morning' => 3] as $part => $col) {
                usort($rows, static fn(array $x, array $y): int => $y[$col] / $y[1] <=> $x[$col] / $x[1] ?: $y[$col] <=> $x[$col]);
                $picks[$key][$part] = array_map(static fn(array $p): array => [$p[0], $p[1], $p[$col]],
                    array_values(array_filter(array_slice($rows, 0, self::CLOCK_ARTISTS), static fn(array $p): bool => $p[$col] > 0)));
                foreach ($picks[$key][$part] as $p) {
                    $ids[$p[0]] = true;
                }
            }
        }
        $names = self::rowNames($db, $uid, 'artist', array_keys($ids), true);
        foreach ($picks as $key => $parts) {
            foreach ($parts as $part => $list) {
                foreach ($list as [$aid, $plays, $hits]) {
                    if (isset($names[$aid])) {
                        $out['lists'][(string)$key][$part][] = $names[$aid] + ['plays' => $plays, 'hits' => $hits, 'share' => $hits / $plays];
                    }
                }
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ curiosity meter */

    /**
     * For each month (local time): how many different artists in every CURIOSITY_BLOCK listens in a row, on average (the listens of
     * a month cut in blocks; what is left over at the end of a month, less than a block, is left out; a month without one full block
     * has no score). With its listens, the artists played for the first time ever that month and its 3 most played artists (with a
     * picture for the first one, in the listed months). Also the
     * CURIOSITY_MONTHS most curious months and most loyal ones (with CURIOSITY_LIST_MIN blocks or more), and the average of all blocks.
     *
     * @return array{months:list<array<string,mixed>>,curious:list<array<string,mixed>>,loyal:list<array<string,mixed>>,average:float,years:array<int,float>}
     */
    private static function curiosity(PDO $db, int $uid): array
    {
        $out = ['months' => [], 'curious' => [], 'loyal' => [], 'average' => 0.0, 'years' => []];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $q = $db->prepare("SELECT artist_id, strftime('%Y-%m', listened_at + ({$off}), 'unixepoch') FROM listens INDEXED BY idx_listens_user_time
                           WHERE user_id = ? ORDER BY listened_at, id");
        $q->execute([$uid]);
        $seen = [];   // artist id => true, once heard
        $months = [];
        $ym = null;
        $block = [];
        $inBlock = 0;
        $m = null;
        $close = static function () use (&$ym, &$m, &$months): void {
            if ($ym === null) {
                return;
            }
            arsort($m['plays']);
            $m['tops'] = array_slice($m['plays'], 0, 3, true);   // the 3 most played: artist id => listens
            unset($m['tops'][0]);
            $m['artists'] = count($m['plays']);
            unset($m['plays']);
            $months[$ym] = $m;
        };
        $allBlocks = 0;
        $allSum = 0;
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $aid = $r[0] === null ? 0 : (int)$r[0];
            if ($r[1] !== $ym) {
                $close();
                $ym = (string)$r[1];
                $m = ['listens' => 0, 'blocks' => [], 'new' => 0, 'plays' => []];
                $block = [];
                $inBlock = 0;
            }
            $m['listens']++;
            $m['plays'][$aid] = ($m['plays'][$aid] ?? 0) + 1;
            if ($aid !== 0 && !isset($seen[$aid])) {
                $seen[$aid] = true;
                $m['new']++;
            }
            $block[$aid] = true;
            if (++$inBlock === self::CURIOSITY_BLOCK) {
                $m['blocks'][] = count($block);
                $allSum += count($block);
                $allBlocks++;
                $block = [];
                $inBlock = 0;
            }
        }
        $close();
        if ($months === []) {
            return $out;
        }
        $out['average'] = $allBlocks > 0 ? $allSum / $allBlocks : 0.0;

        // every month from the first to this one, those without a score included (a gap in the chart)
        $names = self::rowNames($db, $uid, 'artist', array_keys(array_replace(...array_column($months, 'tops'))));
        [$count, $y0, $m0] = self::monthAxis((int)$b[0]);
        $byYear = [];
        for ($i = 0; $i < $count; $i++) {
            $y = $y0 + intdiv($m0 - 1 + $i, 12);
            $key = sprintf('%04d-%02d', $y, ($m0 - 1 + $i) % 12 + 1);
            $mo = $months[$key] ?? null;
            $row = ['ym' => $key, 'score' => null, 'blocks' => 0, 'listens' => 0, 'artists' => 0, 'new' => 0, 'tops' => []];
            if ($mo !== null) {
                $row = ['ym' => $key, 'score' => $mo['blocks'] ? array_sum($mo['blocks']) / count($mo['blocks']) : null, 'blocks' => count($mo['blocks']),
                    'listens' => $mo['listens'], 'artists' => $mo['artists'], 'new' => $mo['new'],
                    'tops' => []];
                foreach ($mo['tops'] as $aid => $n) {
                    if (isset($names[$aid])) {
                        $row['tops'][] = $names[$aid] + ['id' => $aid, 'share' => $n / $mo['listens']];
                    }
                }
                foreach ($mo['blocks'] as $v) {
                    $byYear[$y][] = $v;
                }
            }
            $out['months'][] = $row;
        }
        foreach ($byYear as $y => $v) {
            $out['years'][$y] = array_sum($v) / count($v);
        }

        $listed = array_values(array_filter($out['months'], static fn(array $r): bool => $r['blocks'] >= self::CURIOSITY_LIST_MIN));
        usort($listed, static fn(array $x, array $y): int => $y['score'] <=> $x['score'] ?: $x['ym'] <=> $y['ym']);
        $out['curious'] = array_slice($listed, 0, self::CURIOSITY_MONTHS);
        $out['loyal'] = array_slice(array_reverse($listed), 0, self::CURIOSITY_MONTHS);
        foreach (['curious', 'loyal'] as $part) {   // a picture for the most played artist of each listed month
            foreach ($out[$part] as &$row) {
                if ($row['tops'] !== []) {
                    $row['tops'][0]['art'] = self::artistArt($db, $uid, $row['tops'][0]['id'], $row['tops'][0]['name']);
                }
            }
            unset($row);
        }

        return $out;
    }

    /* ------------------------------------------------------------------ release decades, fresh or old */

    /**
     * The original release date of every release that has one (the first release of its release group, fetched with the release's
     * details), as release id => [year, unix time, precision 'day'|'month'|'year']. Compilations and DJ mixes are left out: their date says
     * nothing about when the music on them came out. A date given as a year only is placed on July 1, a month only on its 15th.
     *
     * @return array<int,array{0:int,1:int,2:string}>
     */
    private static function originalDates(PDO $db): array
    {
        $out = [];
        $maxYear = (int)date('Y') + 1;
        $q = $db->query("SELECT r.id, rg.first_date, rg.secondary_types FROM releases r
                         JOIN release_cache rc ON rc.release_mbid = r.mbid
                         JOIN release_groups rg ON rg.mbid = rc.release_group_mbid
                         WHERE rg.first_date IS NOT NULL AND rg.first_date <> ''");
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$rid, $date, $types]) {
            if ($types !== null && preg_match('/Compilation|DJ-mix/i', (string)$types)) {
                continue;
            }
            if (!preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?/', (string)$date, $d) || (int)$d[1] < 1900 || (int)$d[1] > $maxYear) {
                continue;
            }
            $y = (int)$d[1];
            $mo = isset($d[2]) && $d[2] !== '' ? (int)$d[2] : 0;
            $day = isset($d[3]) && $d[3] !== '' ? (int)$d[3] : 0;
            $precision = $day > 0 ? 'day' : ($mo > 0 ? 'month' : 'year');
            $ts = mktime(12, 0, 0, $mo > 0 ? $mo : 7, $day > 0 ? $day : ($mo > 0 ? 15 : 1), $y);
            $out[(int)$rid] = [$y, $ts, $precision];
        }

        return $out;
    }

    /** The decade a release year counts in: DECADE_FIRST - 10 stands for every year before DECADE_FIRST. */
    public static function decadeOf(int $year): int
    {
        return max(self::DECADE_FIRST - 10, intdiv($year, 10) * 10);
    }

    public static function decadeLabel(int $decade): string
    {
        return $decade < self::DECADE_FIRST ? I18n::text('Before {year}', ['year' => self::DECADE_FIRST]) : I18n::text('{decade}s', ['decade' => $decade]);
    }

    /**
     * Listens by the decade (and year) their release first came out: per decade the listens, releases and most played releases; per year
     * of listening the listens of each decade and the average age of the music; per release year the listens.
     *
     * @return array<string,mixed>
     */
    private static function decades(PDO $db, int $uid): array
    {
        $out = ['listens' => 0, 'dated' => 0, 'decades' => [], 'years' => [], 'releaseYears' => [], 'avgAge' => null, 'median' => null];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        $dates = self::originalDates($db);
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $q = $db->prepare("SELECT release_id, CAST(strftime('%Y', listened_at + ({$off}), 'unixepoch') AS INTEGER), COUNT(*) FROM listens INDEXED BY idx_listens_user_release
                           WHERE user_id = ? GROUP BY release_id, 2");
        $q->execute([$uid]);
        $perRelease = [];   // decade => release id => listens
        $years = [];        // listening year => ['total' => n, 'dated' => n, 'decades' => [decade => n], 'age' => sum of ages]
        $ageSum = 0;
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$rid, $y, $n]) {
            $y = (int)$y;
            $n = (int)$n;
            $years[$y] ??= ['total' => 0, 'dated' => 0, 'decades' => [], 'age' => 0];
            $years[$y]['total'] += $n;
            $out['listens'] += $n;
            $date = $rid !== null ? ($dates[(int)$rid] ?? null) : null;
            if ($date === null) {
                continue;
            }
            $dec = self::decadeOf($date[0]);
            $age = max(0, $y - $date[0]);
            $years[$y]['dated'] += $n;
            $years[$y]['decades'][$dec] = ($years[$y]['decades'][$dec] ?? 0) + $n;
            $years[$y]['age'] += $age * $n;
            $perRelease[$dec][(int)$rid] = ($perRelease[$dec][(int)$rid] ?? 0) + $n;
            $out['releaseYears'][$date[0]] = ($out['releaseYears'][$date[0]] ?? 0) + $n;
            $out['dated'] += $n;
            $ageSum += $age * $n;
        }
        if ($out['dated'] === 0) {
            return $out;
        }
        ksort($years);
        ksort($out['releaseYears']);
        $out['avgAge'] = $ageSum / $out['dated'];
        $half = $out['dated'] / 2;
        $run = 0;
        foreach ($out['releaseYears'] as $ry => $n) {
            $run += $n;
            if ($run >= $half) {
                $out['median'] = $ry;
                break;
            }
        }
        foreach ($years as $y => $row) {
            ksort($row['decades']);
            $out['years'][$y] = ['total' => $row['total'], 'dated' => $row['dated'], 'decades' => $row['decades'],
                'avgAge' => $row['dated'] > 0 ? $row['age'] / $row['dated'] : null];
        }

        ksort($perRelease);
        $tops = [];
        foreach ($perRelease as $dec => $rels) {
            arsort($rels);
            $tops[$dec] = array_slice($rels, 0, self::DECADE_TOPS, true);
            $out['decades'][$dec] = ['decade' => $dec, 'listens' => array_sum($rels), 'releases' => count($rels), 'tops' => []];
        }
        $names = self::rowNames($db, $uid, 'release', array_keys(array_replace(...array_values($tops))), true);
        foreach ($tops as $dec => $rels) {
            foreach ($rels as $rid => $n) {
                if (isset($names[$rid])) {
                    $out['decades'][$dec]['tops'][] = $names[$rid] + ['id' => $rid, 'listens' => $n, 'year' => $dates[$rid][0]];
                }
            }
        }

        return $out;
    }

    /** The age group of a release when first played (FRESH_BUCKETS), and the gap in words. @return array{0:int,1:string} */
    public static function freshBucket(int $first, array $date): array
    {
        [$year, $ts, $precision] = $date;
        $firstYear = (int)date('Y', $first);
        $days = (int)floor(($first - $ts) / 86400);
        if ($precision === 'day' && $days <= 7) {
            $words = $days < 0 ? 'before release' : ($days === 0 ? 'on release day' : ($days === 1 ? 'the day after' : $days . ' days after'));   // in English: the page reads it (overview-fresh-or-old.php)
            return [0, $words];
        }
        if ($precision !== 'day' && $firstYear <= $year) {
            return [1, 'the same year'];
        }
        if ($days < 60) {
            return [1, $days . ' days after'];
        }
        $years = $days / 365.25;
        $bucket = $years < 1 ? 1 : ($years < 5 ? 2 : ($years < 10 ? 3 : ($years < 20 ? 4 : 5)));
        if ($years < 2) {
            $months = (int)round($days / 30.44);
            return [$bucket, $months . ' months after'];
        }
        return [$bucket, (int)floor($years) . ' years after'];
    }

    /**
     * How old each release was when first played: releases with FRESH_MIN_TRACKS different tracks played or more, by age group
     * (FRESH_BUCKETS), overall and by year of the first listen; the most played releases found in their release week, and the oldest
     * finds (played FRESH_OLD_MIN times or more). Releases first played in the first FRESH_SKIP_DAYS days of the history and older than
     * it are left out: they may have been found long before the history starts.
     *
     * @return array<string,mixed>
     */
    private static function fresh(PDO $db, int $uid): array
    {
        $out = ['counted' => 0, 'skipped' => 0, 'buckets' => array_fill(0, count(self::FRESH_BUCKETS), 0), 'years' => [], 'fresh' => [], 'old' => [], 'medianYears' => null];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        $dates = self::originalDates($db);
        $start = (int)$b[0];
        $q = $db->prepare('SELECT release_id, MIN(listened_at), COUNT(*), COUNT(DISTINCT track_id) FROM listens INDEXED BY idx_listens_user_release
                           WHERE user_id = ? AND release_id IS NOT NULL GROUP BY release_id');
        $q->execute([$uid]);
        $found = [];   // release id => [first listen, listens, bucket, words, age in days]
        $ages = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$rid, $first, $n, $tracks]) {
            $rid = (int)$rid;
            if (!isset($dates[$rid]) || (int)$tracks < self::FRESH_MIN_TRACKS) {
                continue;
            }
            $first = (int)$first;
            $date = $dates[$rid];
            if ($first < $start + self::FRESH_SKIP_DAYS * 86400 && $date[1] < $start) {
                $out['skipped']++;
                continue;
            }
            [$bucket, $words] = self::freshBucket($first, $date);
            $age = ($first - $date[1]) / 86400;
            $found[$rid] = [$first, (int)$n, $bucket, $words, $age];
            $ages[] = max(0, $age);
            $out['buckets'][$bucket]++;
            $y = (int)date('Y', $first);
            $out['years'][$y] ??= array_fill(0, count(self::FRESH_BUCKETS), 0);
            $out['years'][$y][$bucket]++;
        }
        $out['counted'] = count($found);
        if ($found === []) {
            return $out;
        }
        ksort($out['years']);
        sort($ages);
        $out['medianYears'] = $ages[intdiv(count($ages), 2)] / 365.25;

        $fresh = array_filter($found, static fn(array $f): bool => $f[2] === 0);
        uasort($fresh, static fn(array $x, array $y): int => $y[1] <=> $x[1] ?: $x[0] <=> $y[0]);
        $old = array_filter($found, static fn(array $f): bool => $f[1] >= self::FRESH_OLD_MIN);
        uasort($old, static fn(array $x, array $y): int => $y[4] <=> $x[4] ?: $y[1] <=> $x[1]);
        foreach (['fresh' => array_slice($fresh, 0, self::FRESH_LIST, true), 'old' => array_slice($old, 0, self::FRESH_LIST, true)] as $part => $list) {
            $names = self::rowNames($db, $uid, 'release', array_keys($list), true);
            foreach ($list as $rid => [$first, $n, $bucket, $words]) {
                if (isset($names[$rid])) {
                    $out[$part][] = $names[$rid] + ['id' => $rid, 'first' => $first, 'listens' => $n, 'gap' => $words, 'age' => $found[$rid][4],
                        'released' => $dates[$rid][2] === 'day' ? I18n::date('j F Y', $dates[$rid][1]) : ($dates[$rid][2] === 'month' ? I18n::date('F Y', $dates[$rid][1]) : (string)$dates[$rid][0])];
                }
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ on repeat */

    /**
     * Every run of one track played REPEAT_MIN times or more in a row at a steady pace (see the constants), oldest first, for the chart; and the longest
     * run of each track, REPEATS of them, longest first, for the list (with the track's name, link, cover and artist).
     *
     * @return array{runs:list<array{n:int,from:int,to:int,track:string,artist:string}>,top:list<array<string,mixed>>}
     */
    private static function onRepeat(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT id, track_id, listened_at FROM listens INDEXED BY idx_listens_user_time WHERE user_id = ? ORDER BY listened_at, id');
        $q->execute([$uid]);
        $runs = [];   // [track id, times, first listen id, first time, last time]
        $cur = null;
        $plays = [];   // times of the plays of the current run (double scrobbles left out)
        $startId = 0;
        $last = 0;
        $end = static function () use (&$cur, &$plays, &$startId, &$runs): void {
            if ($cur !== null && count($plays) >= self::REPEAT_MIN && self::steady($plays)) {
                $runs[] = [$cur, count($plays), $startId, $plays[0], $plays[count($plays) - 1]];
            }
        };
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $tid = $r[1] === null ? null : (int)$r[1];
            $t = (int)$r[2];
            if ($tid !== null && $tid === $cur && $t - $last <= self::REPEAT_BREAK) {
                if ($t - $last >= self::REPEAT_DUP) {
                    $plays[] = $t;
                }
                $last = $t;
                continue;
            }
            $end();
            [$cur, $plays, $startId, $last] = [$tid, [$t], (int)$r[0], $t];
        }
        $end();
        if ($runs === []) {
            return ['runs' => [], 'top' => []];
        }

        // names of the chart's dots: as scrobbled at the start of the run
        $names = [];
        foreach (array_chunk(array_column($runs, 2), 400) as $chunk) {
            $nq = $db->prepare('SELECT id, artist_id, release_id, track_id, artist_name, track_name AS name, release_name FROM listens WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $nq->execute($chunk);
            foreach ($nq->fetchAll() as $row) {
                $names[(int)$row['id']] = $row;
            }
        }
        $out = ['runs' => [], 'top' => []];
        foreach ($runs as [$tid, $times, $sid, $a, $b]) {
            $out['runs'][] = ['n' => $times, 'from' => $a, 'to' => $b, 'track' => (string)($names[$sid]['name'] ?? ''), 'artist' => (string)($names[$sid]['artist_name'] ?? '')];
        }

        $best = [];   // track id => its longest run (the first one, on a tie)
        foreach ($runs as $run) {
            if (!isset($best[$run[0]]) || $run[1] > $best[$run[0]][1]) {
                $best[$run[0]] = $run;
            }
        }
        usort($best, static fn(array $x, array $y): int => $y[1] <=> $x[1] ?: $x[3] <=> $y[3]);
        $labels = Library::releaseLabels($db, $uid);
        $trackLabels = Library::trackLabels($db, $uid);
        foreach (array_slice($best, 0, self::REPEATS) as [$tid, $times, $sid, $a, $b]) {
            if (!isset($names[$sid])) {
                continue;
            }
            $row = $names[$sid] + ['plays' => $times];
            $row['name'] = (string)UserNames::name($db, $uid, 'track', $tid, (string)$row['name']);
            $out['top'][] = self::displayItem($db, $uid, 'track', $row, $a, $b + 1, $labels, $trackLabels) + ['from' => $a, 'to' => $b];
        }

        return $out;
    }

    /**
     * Whether the plays of a run come back at a steady pace, as one track played again and again does (see REPEAT_STEADY).
     *
     * @param list<int> $plays times, oldest first (at least two)
     */
    private static function steady(array $plays): bool
    {
        $gaps = [];
        for ($i = 1, $n = count($plays); $i < $n; $i++) {
            $gaps[] = $plays[$i] - $plays[$i - 1];
        }
        $sorted = $gaps;
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)];
        $tolerance = max(self::REPEAT_TOLERANCE_S, self::REPEAT_TOLERANCE * $median);
        $even = count(array_filter($gaps, static fn(int $g): bool => abs($g - $median) <= $tolerance));

        return $even >= self::REPEAT_STEADY * count($gaps);
    }

    /* ------------------------------------------------------------------ comebacks */

    /**
     * Artists (or releases) played again after a silence of COMEBACK_GAP days or more: at least COMEBACK_BEFORE listens before it
     * and COMEBACK_AFTER within COMEBACK_WINDOW days of the return (a real return, not one track on shuffle). A short release needs
     * fewer: as many listens on each side as the tracks of it you played, but at least COMEBACK_RELEASE_MIN. Each item once, with
     * its longest such silence. Two orders of COMEBACKS rows: the longest silences, and the latest returns. Each row has its listens
     * per month, for the same chart as the lifespans (local time; months counted from the first month of the whole history).
     * A third order, the gaps: the longest time between two listens of each item, with none of these rules.
     *
     * @return array{count:int,months:int,startYear:int,startMonth:int,longest:list<array<string,mixed>>,latest:list<array<string,mixed>>,gaps:list<array<string,mixed>>}
     */
    private static function comebacks(PDO $db, int $uid, string $kind): array
    {
        $out = ['count' => 0, 'months' => 0, 'startYear' => (int)date('Y'), 'startMonth' => 1, 'longest' => [], 'latest' => [], 'gaps' => []];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $out;
        }
        [$idCol, $hint] = self::KIND_INDEX[$kind];
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $trackNeed = $kind === 'track' ? self::COMEBACK_TRACK : null;
        $q = $db->prepare("SELECT {$idCol}, (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM listens INDEXED BY {$hint}
                           WHERE user_id = ? AND {$idCol} IS NOT NULL GROUP BY {$idCol}, d ORDER BY {$idCol}, d");
        // what a release needs on each side: played through once (the tracks of it you played), between the minimum and the rule of artists
        $need = [];
        if ($kind === 'release') {
            $t = $db->prepare('SELECT release_id, COUNT(DISTINCT track_id) FROM listens INDEXED BY idx_listens_user_release WHERE user_id = ? AND release_id IS NOT NULL GROUP BY release_id');
            $t->execute([$uid]);
            foreach ($t->fetchAll(PDO::FETCH_NUM) as [$rid, $n]) {
                $need[(int)$rid] = max(self::COMEBACK_RELEASE_MIN, (int)$n);
            }
        }
        $q->execute([$uid]);
        $found = [];   // id => [silence in days, last day before, day back, listens before, listens in the window after, listens in all]
        $gaps = [];    // the same, for the longest gap of each item, with no rule
        $id = null;
        $days = [];
        $counts = [];
        $flush = static function () use (&$id, &$days, &$counts, &$found, &$gaps, $need, $trackNeed): void {
            if ($id === null) {
                return;
            }
            $minBefore = min(self::COMEBACK_BEFORE, $need[$id] ?? $trackNeed ?? PHP_INT_MAX);
            $minAfter = min(self::COMEBACK_AFTER, $need[$id] ?? $trackNeed ?? PHP_INT_MAX);
            $n = count($days);
            $before = 0;
            $best = null;
            $raw = null;
            for ($i = 1; $i < $n; $i++) {
                $before += $counts[$i - 1];
                $gap = $days[$i] - $days[$i - 1];
                if ($raw === null || $gap > $raw[0]) {
                    $raw = [$gap, $days[$i - 1], $days[$i], $before, $i];
                }
                if ($gap < self::COMEBACK_GAP || $before < $minBefore || ($best !== null && $gap <= $best[0])) {
                    continue;
                }
                $after = 0;
                for ($j = $i; $j < $n && $days[$j] - $days[$i] < self::COMEBACK_WINDOW; $j++) {
                    $after += $counts[$j];
                }
                if ($after >= $minAfter) {
                    $best = [$gap, $days[$i - 1], $days[$i], $before, $after];
                }
            }
            if ($best !== null) {
                $found[$id] = [...$best, array_sum($counts)];
            }
            if ($raw !== null) {
                $after = 0;
                for ($j = $raw[4]; $j < $n && $days[$j] - $days[$raw[4]] < self::COMEBACK_WINDOW; $j++) {
                    $after += $counts[$j];
                }
                $gaps[$id] = [$raw[0], $raw[1], $raw[2], $raw[3], $after, array_sum($counts)];
            }
        };
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            if ((int)$r[0] !== $id) {
                $flush();
                $id = (int)$r[0];
                $days = [];
                $counts = [];
            }
            $days[] = (int)$r[1];
            $counts[] = (int)$r[2];
        }
        $flush();
        $out['count'] = count($found);
        if ($found === [] && $gaps === []) {
            return $out;
        }

        $longest = $found;
        uasort($longest, static fn(array $x, array $y): int => $y[0] <=> $x[0] ?: $y[2] <=> $x[2]);
        $latest = $found;
        uasort($latest, static fn(array $x, array $y): int => $y[2] <=> $x[2] ?: $y[0] <=> $x[0]);
        $longest = array_slice($longest, 0, self::COMEBACKS, true);
        $latest = array_slice($latest, 0, self::COMEBACKS, true);
        uasort($gaps, static fn(array $x, array $y): int => $y[0] <=> $x[0] ?: $y[2] <=> $x[2]);
        $gaps = array_slice($gaps, 0, self::COMEBACKS, true);

        [$months, $y0, $m0, $index] = self::monthAxis($b[0]);
        $ids = array_keys($longest + $latest + $gaps);
        $cells = self::monthCells($db, $uid, $kind, $ids, $off, $index, $months);
        $names = $kind === 'track' ? self::trackRows($db, $uid, $ids) : self::rowNames($db, $uid, $kind, $ids, true);
        foreach (['longest' => $longest, 'latest' => $latest, 'gaps' => $gaps] as $key => $list) {
            foreach ($list as $itemId => [$gap, $lastDay, $backDay, $before, $after, $total]) {
                if (!isset($cells[$itemId], $names[$itemId])) {
                    continue;
                }
                $last = gmdate('Y-m-d', $lastDay * 86400);
                $back = gmdate('Y-m-d', $backDay * 86400);
                $out[$key][] = $names[$itemId] + ['gap' => $gap, 'last' => $last, 'back' => $back, 'before' => $before, 'after' => $after,
                    'total' => $total, 'gapFrom' => $index(substr($last, 0, 7)), 'gapTo' => $index(substr($back, 0, 7)),
                    'cells' => $cells[$itemId], 'peak' => max($cells[$itemId])];
            }
        }

        return ['months' => $months, 'startYear' => $y0, 'startMonth' => $m0] + $out;
    }

    /** The id column of each kind, and the index that reads it in order. */
    private const KIND_INDEX = ['artist' => ['artist_id', 'idx_listens_user_artist_time'], 'release' => ['release_id', 'idx_listens_user_release'], 'track' => ['track_id', 'idx_listens_user_track_time']];

    /**
     * The month axis of the charts: number of months from the first month of the history to this one, that first year and month,
     * and 'YYYY-MM' => month index.
     *
     * @return array{0:int,1:int,2:int,3:callable(string):int}
     */
    private static function monthAxis(int $first): array
    {
        [$y0, $m0] = [(int)date('Y', $first), (int)date('n', $first)];
        $now = time();
        $months = ((int)date('Y', $now) - $y0) * 12 + (int)date('n', $now) - $m0 + 1;

        return [$months, $y0, $m0, static fn(string $ym): int => ((int)substr($ym, 0, 4) - $y0) * 12 + (int)substr($ym, 5, 2) - $m0];
    }

    /**
     * Listens per month (local time) of the given artists or releases: id => [month index => listens], months counted by $index from
     * the first month of the history, those outside 0..$months-1 left out.
     *
     * @param list<int> $ids
     * @param callable(string):int $index 'YYYY-MM' => month index
     * @return array<int,array<int,int>>
     */
    private static function monthCells(PDO $db, int $uid, string $kind, array $ids, string $off, callable $index, int $months): array
    {
        if ($ids === []) {
            return [];
        }
        [$idCol, $hint] = self::KIND_INDEX[$kind];
        $q = $db->prepare("SELECT {$idCol}, strftime('%Y-%m', listened_at + ({$off}), 'unixepoch') AS m, COUNT(*)
                           FROM listens INDEXED BY {$hint} WHERE user_id = ? AND {$idCol} IN (" . implode(',', array_map('intval', $ids)) . ")
                           GROUP BY {$idCol}, m");
        $q->execute([$uid]);
        $cells = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $i = $index((string)$r[1]);
            if ($i >= 0 && $i < $months) {
                $cells[(int)$r[0]][$i] = (int)$r[2];
            }
        }
        foreach ($cells as &$c) {
            ksort($c);
        }
        unset($c);

        return $cells;
    }

    /**
     * What a chart row shows of each artist or release: id => name and link, and for a release its artist (or the artist list made by
     * hand, or Various Artists) as sub and subHref. With $art, its picture too (see artistArt(); a release: its cover).
     *
     * @param list<int> $ids
     * @return array<int,array{name:string,href:?string,sub:?string,subHref:?string,art?:?string}>
     */
    /**
     * An artist's picture: its own (as on its page), else the cover of its most played release that has one. By artist id, from the index.
     */
    public static function artistArt(PDO $db, int $uid, int $aid, string $name): ?string
    {
        $own = ArtistImages::url($db, $name, $aid);
        if ($own !== null) {
            return $own;
        }
        $q = $db->prepare('SELECT release_id FROM listens INDEXED BY idx_listens_user_artist_time WHERE user_id = ? AND artist_id = ? AND release_id IS NOT NULL
                           GROUP BY release_id ORDER BY COUNT(*) DESC LIMIT 3');
        $q->execute([$uid, $aid]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            $cover = Library::artworkUrl($db, $uid, (int)$rid);
            if ($cover !== null) {
                return $cover;
            }
        }

        return null;
    }

    public static function rowNames(PDO $db, int $uid, string $kind, array $ids, bool $art = false): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $out = [];
        if ($kind === 'artist') {
            foreach ($db->query("SELECT id, name FROM artists WHERE id IN ({$in})")->fetchAll(PDO::FETCH_NUM) as [$aid, $stored]) {
                $name = (string)UserNames::name($db, $uid, 'artist', (int)$aid, (string)$stored);
                $out[(int)$aid] = ['aid' => (int)$aid, 'name' => $name, 'href' => \artist_href((int)$aid, $name), 'sub' => null, 'subHref' => null];
                if ($art) {
                    $out[(int)$aid]['art'] = self::artistArt($db, $uid, (int)$aid, (string)$stored);
                }
            }

            return $out;
        }
        $labels = Library::releaseLabels($db, $uid, array_map('intval', $ids));
        foreach ($db->query("SELECT r.id, r.title, r.artist_id, a.name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id WHERE r.id IN ({$in})")->fetchAll(PDO::FETCH_NUM) as [$rid, $title, $aid, $aname]) {
            $rid = (int)$rid;
            $aid = $aid !== null ? (int)$aid : null;
            $by = $aid !== null ? (string)UserNames::name($db, $uid, 'artist', $aid, (string)$aname) : (string)$aname;
            if (isset($labels[$rid])) {
                $aid = $labels[$rid]['artist_id'];
                $by = $labels[$rid]['label'];
            }
            $title = (string)UserNames::name($db, $uid, 'release', $rid, (string)$title);
            $out[$rid] = ['name' => $title, 'href' => \release_href($aid, $by, $rid, $title), 'sub' => $by !== '' ? $by : null, 'subHref' => \artist_href($aid, $by), 'subAid' => $aid];
            if ($art) {
                $out[$rid]['art'] = Library::artworkUrl($db, $uid, $rid);
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ lifespans */

    /**
     * The most played artists (or releases), each with its first and last listen and its listens per month (local time), for a chart
     * of one row each: a line from the first to the last listen, a block for every month with listens, brighter the more it was played
     * (against that row's own busiest month). Months are counted from the first month of the whole history.
     *
     * @return array{months:int,startYear:int,startMonth:int,items:list<array<string,mixed>>}
     */
    private static function lifespans(PDO $db, int $uid, string $kind): array
    {
        $empty = ['months' => 0, 'startYear' => (int)date('Y'), 'startMonth' => 1, 'items' => []];
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return $empty;
        }
        $top = [];   // id => plays, most played first
        if ($kind === 'artist') {
            foreach (array_slice(ArtistRace::candidates($db, $uid), 0, self::LIFESPANS) as $a) {
                $top[(int)$a['id']] = (int)$a['plays'];
            }
        } else {
            foreach (Timeline::topRows($db, $uid, 0, 4102444800, 'release', self::LIFESPANS + 20) as $r) {
                if (!empty($r['release_id']) && count($top) < self::LIFESPANS) {
                    $top[(int)$r['release_id']] = (int)$r['plays'];
                }
            }
        }
        if ($top === []) {
            return $empty;
        }
        [$months, $y0, $m0, $index] = self::monthAxis($b[0]);
        [$idCol, $hint] = self::KIND_INDEX[$kind];
        $ids = array_keys($top);
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $cells = self::monthCells($db, $uid, $kind, $ids, $off, $index, $months);
        $q = $db->prepare("SELECT {$idCol}, MIN(listened_at), MAX(listened_at) FROM listens INDEXED BY {$hint}
                           WHERE user_id = ? AND {$idCol} IN (" . implode(',', array_map('intval', $ids)) . ") GROUP BY {$idCol}");
        $q->execute([$uid]);
        $ends = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $lo, $hi]) {
            $ends[(int)$id] = [(int)$lo, (int)$hi];
        }
        $names = self::rowNames($db, $uid, $kind, $ids, true);

        $items = [];
        $rank = 0;
        foreach ($top as $id => $plays) {
            $rank++;
            if (!isset($cells[$id], $ends[$id], $names[$id])) {
                continue;
            }
            [$first, $last] = $ends[$id];
            $peak = max($cells[$id]);
            $items[] = $names[$id] + [
                'id' => $id, 'plays' => $plays, 'rank' => $rank, 'first' => $first, 'last' => $last,
                'from' => $index(date('Y-m', $first)), 'to' => $index(date('Y-m', $last)),
                'cells' => $cells[$id], 'peak' => $peak, 'peakMonth' => (int)array_search($peak, $cells[$id], true),
                'active' => count($cells[$id]),
            ];
        }

        return ['months' => $months, 'startYear' => $y0, 'startMonth' => $m0, 'items' => $items];
    }

    /* ------------------------------------------------------------------ every year */

    /** At most this many years without a listen, for a row on the Every year page ("almost every year"). */
    public const EVERY_YEAR_MISSES = 3;

    /**
     * The artists (releases, tracks) heard in every calendar year (local time) from the first listen's year through this one, then those
     * that missed only 1 to EVERY_YEAR_MISSES of those years. Each with its listens per year; fewest missed years first, then the
     * most played. One pass over the covering index (as the Every-Year Artist badge). Needs two years of history or more.
     *
     * @return array{years:list<int>,items:list<array<string,mixed>>}
     */
    private static function everyYear(PDO $db, int $uid, string $kind): array
    {
        $ranges = Timeline::allYearRanges($db, $uid);
        $years = array_keys($ranges);
        $n = count($years);
        if ($n < 2) {
            return ['years' => $years, 'items' => []];
        }
        $case = 'CASE';
        foreach ($years as $i => $y) {
            if ($i < $n - 1) {
                $case .= ' WHEN listened_at < ' . (int)$ranges[$y][1] . ' THEN ' . $i;
            }
        }
        $case .= ' ELSE ' . ($n - 1) . ' END';
        [$idCol, $hint] = self::KIND_INDEX[$kind];
        $end = (int)$ranges[$years[$n - 1]][1];
        // "+listened_at" (no numeric bound bound as text: see ArtistBadges::computePast) reads the covering index only
        $q = $db->prepare("SELECT {$idCol}, ({$case}) AS y, COUNT(*) FROM listens INDEXED BY {$hint} WHERE user_id = ? AND {$idCol} IS NOT NULL AND +listened_at < {$end} GROUP BY {$idCol}, y");
        $q->execute([$uid]);
        $per = [];   // id => [year index => plays]
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $per[(int)$r[0]][(int)$r[1]] = (int)$r[2];
        }
        $q->closeCursor();
        $per = array_filter($per, static fn(array $c): bool => count($c) >= $n - self::EVERY_YEAR_MISSES);
        if ($per === []) {
            return ['years' => $years, 'items' => []];
        }
        $names = $kind === 'track' ? self::trackRows($db, $uid, array_keys($per)) : self::rowNames($db, $uid, $kind, array_keys($per), true);
        $items = [];
        foreach ($per as $id => $c) {
            if (!isset($names[$id])) {
                continue;
            }
            $plays = array_fill(0, $n, 0);
            foreach ($c as $i => $v) {
                $plays[$i] = $v;
            }
            $missed = [];
            foreach ($plays as $i => $v) {
                if ($v === 0) {
                    $missed[] = $years[$i];
                }
            }
            $items[] = $names[$id] + ['id' => $id, 'plays' => $plays, 'total' => array_sum($plays), 'peak' => max($plays), 'missed' => $missed];
        }
        usort($items, static fn(array $a, array $b): int => [count($a['missed']), $b['total'], $a['id']] <=> [count($b['missed']), $a['total'], $b['id']]);

        return ['years' => $years, 'items' => $items];
    }

    /**
     * Name, link, cover and artist of tracks, as the lists show them (the names edited by hand, the artist list edited by hand).
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public static function trackRows(PDO $db, int $uid, array $ids): array
    {
        $in = implode(',', array_map('intval', $ids));
        $labels = [];   // only for releases
        $trackLabels = Library::trackLabels($db, $uid, array_map('intval', $ids));
        $out = [];
        $rows = $db->query("SELECT t.id, t.name, t.artist_id, a.name, t.release_id, r.title FROM tracks t LEFT JOIN artists a ON a.id = t.artist_id
                            LEFT JOIN releases r ON r.id = t.release_id WHERE t.id IN ({$in})")->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as [$tid, $name, $aid, $aname, $rid, $rtitle]) {
            $tid = (int)$tid;
            $aid = $aid !== null ? (int)$aid : null;
            $rid = $rid !== null ? (int)$rid : null;
            $row = ['name' => (string)UserNames::name($db, $uid, 'track', $tid, (string)$name), 'track_id' => $tid, 'artist_id' => $aid, 'release_id' => $rid,
                'artist_name' => $aid !== null ? (string)UserNames::name($db, $uid, 'artist', $aid, (string)$aname) : (string)$aname,
                'release_name' => $rid !== null ? (string)UserNames::name($db, $uid, 'release', $rid, (string)$rtitle) : '', 'plays' => 0];
            $out[$tid] = self::displayItem($db, $uid, 'track', $row, 0, 0, $labels, $trackLabels) + ['rid' => $rid];
            unset($out[$tid]['plays']);   // the page's own 'plays' are per year
        }
        // the release of each track, named and linked as in the lists (an edited name, Various Artists)
        $releases = self::rowNames($db, $uid, 'release', array_values(array_unique(array_filter(array_column($out, 'rid')))));
        foreach ($out as &$t) {
            $t['release'] = $t['rid'] !== null ? ($releases[$t['rid']]['name'] ?? null) : null;
            $t['releaseHref'] = $t['rid'] !== null ? ($releases[$t['rid']]['href'] ?? null) : null;
            unset($t['rid']);
        }
        unset($t);

        return $out;
    }

    /* ------------------------------------------------------------------ top artist of each month */

    /**
     * The most played artist of every month (local time), newest year first, twelve cells per year (null: no listens that month, or
     * not yet). Counted in one pass: listens per month and artist. A tie goes to the artist reached first in that pass.
     *
     * @return list<array{year:int,months:list<?array<string,mixed>>}>
     */
    private static function monthlyTop(PDO $db, int $uid): array
    {
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return [];
        }
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $q = $db->prepare("SELECT strftime('%Y-%m', listened_at + ({$off}), 'unixepoch') AS m, artist_id, COUNT(*) AS c FROM listens
                           WHERE user_id = ? AND artist_id IS NOT NULL GROUP BY m, artist_id");
        $q->execute([$uid]);
        $best = [];
        $totals = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            [$m, $aid, $c] = [(string)$r[0], (int)$r[1], (int)$r[2]];
            $totals[$m] = ($totals[$m] ?? 0) + $c;
            if (!isset($best[$m]) || $c > $best[$m][1]) {
                $best[$m] = [$aid, $c];
            }
        }
        if ($best === []) {
            return [];
        }
        $ids = array_values(array_unique(array_column($best, 0)));
        $names = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $n = $db->prepare('SELECT id, name FROM artists WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $n->execute($chunk);
            $names += array_map('strval', $n->fetchAll(PDO::FETCH_KEY_PAIR));
        }

        $out = [];
        ksort($best);
        $firstYear = (int)substr((string)array_key_first($best), 0, 4);
        $lastYear = (int)date('Y');
        for ($y = $lastYear; $y >= $firstYear; $y--) {
            $months = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $key = sprintf('%04d-%02d', $y, $mo);
                if (!isset($best[$key])) {
                    $months[] = null;
                    continue;
                }
                [$aid, $plays] = $best[$key];
                $original = $names[$aid] ?? '';
                $name = (string)UserNames::name($db, $uid, 'artist', $aid, $original);
                $from = (int)strtotime($key . '-01 00:00:00');
                $to = (int)strtotime($key . '-01 00:00:00 +1 month');
                $months[] = [
                    'key' => $key, 'label' => I18n::date('F Y', $from), 'short' => I18n::date('M', $from),
                    'aid' => $aid, 'name' => $name, 'href' => \artist_href($aid, $name),
                    'art' => ArtistImages::url($db, $original, $aid) ?? Timeline::artistCover($db, $uid, $original, $from, $to, $aid),
                    'plays' => $plays, 'total' => $totals[$key],
                ];
            }
            if (array_filter($months) !== []) {
                $out[] = ['year' => $y, 'months' => $months];
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ top of each year */

    /** @return list<array{year:int,artist:array,release:?array,track:?array}> newest year first; years without listens are left out */
    private static function top(PDO $db, int $uid, int $firstYear, int $curYear): array
    {
        $labels = Library::releaseLabels($db, $uid);
        $trackLabels = Library::trackLabels($db, $uid);

        $ranges = [];
        for ($y = $firstYear; $y <= $curYear; $y++) {
            $ranges[$y] = self::yearRange($y);
        }
        $pass = [];
        foreach (['artist', 'release', 'track'] as $kind) {
            $pass[$kind] = Timeline::yearPass($db, $uid, $kind, $ranges);   // one pass per kind for all years
        }

        // One item as a row: name, link, picture, its artist (releases and tracks) and listens; null when it cannot be read back.
        $show = static function (string $kind, int $id, int $plays, int $from, int $to) use ($db, $uid, $labels, $trackLabels): ?array {
            $r = Timeline::itemRow($db, $uid, $kind, $id, $from, $to, $plays);
            if (!$r) {
                return null;
            }
            if ($kind === 'artist') {
                return ['aid' => !empty($r['artist_id']) ? (int)$r['artist_id'] : null, 'name' => (string)$r['name'], 'href' => artist_href(!empty($r['artist_id']) ? (int)$r['artist_id'] : null, (string)$r['name']),
                    'art' => Timeline::artistCover($db, $uid, (string)$r['name'], $from, $to, !empty($r['artist_id']) ? (int)$r['artist_id'] : null), 'sub' => null, 'subHref' => null, 'plays' => (int)$r['plays']];
            }
            $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
            $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
            $by = (string)$r['artist_name'];
            if ($kind === 'release') {
                if ($rid !== null && isset($labels[$rid])) {
                    $aid = $labels[$rid]['artist_id'];
                    $by = $labels[$rid]['label'];
                }
                $href = release_href($aid, $by, $rid, (string)$r['name']);
            } else {
                $tid = !empty($r['track_id']) ? (int)$r['track_id'] : null;
                if ($tid !== null && isset($trackLabels[$tid])) {   // the user edited this track's artists
                    $aid = $trackLabels[$tid]['artist_id'];
                    $by = $trackLabels[$tid]['label'];
                }
                $href = track_href($aid, $by, $rid, (string)($r['release_name'] ?? ''), $tid, (string)$r['name']);
            }

            return ['name' => (string)$r['name'], 'href' => $href, 'art' => $rid !== null ? Library::artworkUrl($db, $uid, $rid) : null,
                'sub' => $by, 'subHref' => artist_href($aid, $by), 'subAid' => $aid, 'plays' => (int)$r['plays']];
        };
        $countQ = $db->prepare('SELECT COUNT(*) FROM listens INDEXED BY idx_listens_user_time WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');

        $rows = [];
        for ($y = $curYear; $y >= $firstYear; $y--) {
            [$from, $to] = $ranges[$y];
            $tops = [];
            foreach (['artist', 'release', 'track'] as $kind) {
                $tops[$kind] = [];
                foreach ($pass[$kind][$y]['top3'] ?? [] as $p) {
                    $item = $show($kind, (int)$p['id'], (int)$p['plays'], $from, $to);
                    if ($item !== null) {
                        $tops[$kind][] = $item;
                    }
                }
            }
            if ($tops['artist'] === []) {
                continue;   // no listens that year
            }
            $countQ->execute([$uid, $from, $to]);
            // the #1s (the "At a glance" view), the 3 most played of each kind and the year's listens (the "Detailed" view)
            $rows[] = ['year' => $y, 'soFar' => $y === $curYear, 'listens' => (int)$countQ->fetchColumn(),
                'artist' => $tops['artist'][0], 'release' => $tops['release'][0] ?? null, 'track' => $tops['track'][0] ?? null, 'tops' => $tops];
        }

        return $rows;
    }

    /* ------------------------------------------------------------------ discovery of each year */

    /**
     * The Discovery block of every year, newest first. The oldest year is left out when there are several: nothing came before it,
     * so everything in it is "new" (always 100 %).
     *
     * @return list<array{year:int,soFar:bool,discovery:array}>
     */
    private static function discoveryYears(PDO $db, int $uid, int $firstYear, int $curYear): array
    {
        $list = range($curYear, $firstYear);
        if (count($list) > 1) {
            array_pop($list);
        }

        $ranges = [];
        for ($y = $firstYear; $y <= $curYear; $y++) {
            $ranges[$y] = self::yearRange($y);
        }
        $all = Timeline::discoveryByYears($db, $uid, $ranges, $list);   // one pass per kind for all years

        $years = [];
        foreach ($list as $y) {
            $d = $all[$y];
            if ($d['artist']['total'] === 0 && $d['release']['total'] === 0 && $d['track']['total'] === 0) {
                continue;
            }
            $years[] = ['year' => $y, 'soFar' => $y === $curYear, 'discovery' => $d];
        }

        return $years;
    }

    /* ------------------------------------------------------------------ pixel grid and year to year */

    private const MONTH_DAYS = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];   // a leap year: Feb 29 has a column of its own

    /** @return array<string,int> 'Y-m-d' => scrobbles, in the server's time zone (15-minute buckets never straddle a day) */
    public static function dailyCounts(PDO $db, int $uid): array
    {
        // Grouped by local day in SQL (see LocalTime): about one row per day with listens instead of one per 15 minutes.
        $days = [];
        foreach (LocalTime::perLocalDay($db, $uid, 0, 4102444800) as $dayNumber => $c) {
            $days[gmdate('Y-m-d', (int)$dayNumber * 86400)] = $c;
        }

        return $days;
    }

    /**
     * Shade limits by percentile of the user's own ACTIVE days (not a fixed scale): scrobble counts are right-skewed, so ranking
     * against your own history keeps all five shades meaningful.
     *
     * @return list<int> the counts at which shades 2, 3, 4 and 5 start
     */
    public static function thresholds(array $daily): array
    {
        $active = array_values(array_filter($daily, static fn(int $n): bool => $n > 0));
        sort($active);
        $n = count($active);
        if ($n === 0) {
            return [PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX];
        }
        $t = [];
        for ($k = 1; $k <= 4; $k++) {
            $t[] = $active[(int)floor($n * $k / 5)];
        }

        return $t;
    }

    /** 0 = no scrobbles, 1 (lightest active day) to 5 (busiest fifth). */
    public static function shade(int $n, array $thresholds): int
    {
        if ($n <= 0) {
            return 0;
        }
        $shade = 1;
        foreach ($thresholds as $limit) {
            if ($n >= $limit) {
                $shade++;
            }
        }

        return $shade;
    }

    /**
     * The scrobble that crossed every multiple of $step (the exact track: listens ordered by time, the Nth one), newest first.
     *
     * @return list<array{n:int,date:string,artist:string,track:string,artist_id:?int,release_id:?int,release_name:string,track_id:?int,art:?string}>
     */
    public static function milestones(PDO $db, int $uid, int $step, array $daily): array
    {
        // The daily counts (already computed, oldest day first) say on which day the n-th listen happened; only that day's few listens
        // are then looked at, with an index seek, to find it. No numbering over the whole history.
        $rows = [];
        $total = (int)array_sum($daily);
        $get = $db->prepare('SELECT listened_at, artist_id, artist_name, release_id, release_name, track_id, track_name FROM listens
                             WHERE user_id = ? AND listened_at >= ? AND listened_at < ? ORDER BY listened_at, id LIMIT 1 OFFSET ?');
        $next = $step;
        $before = 0;
        foreach ($daily as $date => $c) {
            while ($next <= $total && $next <= $before + $c) {
                $dayStart = new DateTimeImmutable($date . ' 00:00:00');
                $get->execute([$uid, $dayStart->getTimestamp(), $dayStart->modify('+1 day')->getTimestamp(), $next - $before - 1]);
                $r = $get->fetch();
                if ($r) {
                    $rows[] = ['n' => $next] + $r;
                }
                $next += $step;
            }
            $before += $c;
        }
        $rows = array_reverse($rows);   // newest milestone first

        $out = [];
        foreach ($rows as $r) {
            $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
            $out[] = [
                'n' => (int)$r['n'], 'date' => date('Y-m-d', (int)$r['listened_at']), 'at' => (int)$r['listened_at'],
                'artist' => (string)$r['artist_name'], 'track' => (string)$r['track_name'],
                'artist_id' => !empty($r['artist_id']) ? (int)$r['artist_id'] : null, 'release_id' => $rid,
                'release_name' => (string)($r['release_name'] ?? ''), 'track_id' => !empty($r['track_id']) ? (int)$r['track_id'] : null,
                'art' => $rid !== null ? Library::artworkUrl($db, $uid, $rid) : null,
            ];
        }

        return $out;
    }

    private static function dayCount(DateTimeImmutable $firstDay, DateTimeImmutable $today): int
    {
        return (int)$firstDay->diff($today)->days + 1;
    }

    /**
     * One square per calendar day from the first listen to today, in Monday-first weeks (column-major: week after week,
     * Monday to Sunday). Every date is walked, so a day without listens is a visible 0, never a hole.
     *
     * @return array{cells:list<?array>,weeks:int,days:int,yearLabels:list<array>,monthLabels:list<array>}
     */
    private static function pixelGrid(DateTimeImmutable $firstDay, DateTimeImmutable $today, array $daily, array $thresholds, array $milestoneByDay): array
    {
        $cursor = $firstDay->modify('-' . ((int)$firstDay->format('N') - 1) . ' days');   // the Monday of the first week
        $cells = [];
        $yearLabels = [];
        $monthLabels = [];
        $seenYear = [];
        $days = 0;

        for ($week = 0; ; $week++) {
            if ($cursor > $today) {
                break;
            }
            for ($dow = 0; $dow < 7; $dow++) {
                if ($cursor < $firstDay || $cursor > $today) {
                    $cells[] = null;
                } else {
                    $key = $cursor->format('Y-m-d');
                    $n = $daily[$key] ?? 0;
                    $days++;
                    if ($cursor->format('j') === '1') {
                        $monthLabels[] = ['col' => $week, 'text' => $cursor->format('m')];
                    }
                    $year = (int)$cursor->format('Y');
                    if (!isset($seenYear[$year])) {
                        $seenYear[$year] = true;
                        $yearLabels[] = ['col' => $week, 'text' => (string)$year];
                    }
                    $cells[] = ['date' => $key, 'n' => $n, 'shade' => self::shade($n, $thresholds), 'label' => I18n::date('M j, Y', $cursor->getTimestamp()), 'ms' => $milestoneByDay[$key] ?? null];
                }
                $cursor = $cursor->modify('+1 day');
            }
        }

        return ['cells' => $cells, 'weeks' => $week, 'days' => $days, 'yearLabels' => $yearLabels, 'monthLabels' => $monthLabels];
    }

    /**
     * One row per year (newest first), 366 slots per row placed by calendar date: Feb 29 has its own slot, so every month starts at
     * the same position in every row. Slots before the first listen, after today (or Feb 29 of a common year) are null.
     *
     * @return list<array{year:int,cells:list<?array>}>
     */
    private static function yearToYear(DateTimeImmutable $firstDay, DateTimeImmutable $today, int $firstYear, int $curYear, array $daily, array $thresholds, array $milestoneByDay): array
    {
        $firstKey = $firstDay->format('Y-m-d');
        $todayKey = $today->format('Y-m-d');

        $rows = [];
        for ($y = $curYear; $y >= $firstYear; $y--) {
            $cells = [];
            foreach (self::MONTH_DAYS as $i => $monthDays) {
                $m = $i + 1;
                for ($d = 1; $d <= $monthDays; $d++) {
                    if (!checkdate($m, $d, $y)) {
                        $cells[] = null;
                        continue;
                    }
                    $key = sprintf('%04d-%02d-%02d', $y, $m, $d);
                    if ($key < $firstKey || $key > $todayKey) {
                        $cells[] = null;
                        continue;
                    }
                    $n = $daily[$key] ?? 0;
                    $cells[] = ['date' => $key, 'n' => $n, 'shade' => self::shade($n, $thresholds), 'label' => I18n::date('M j, Y', mktime(12, 0, 0, $m, $d, $y)), 'ms' => $milestoneByDay[$key] ?? null];
                }
            }
            $rows[] = ['year' => $y, 'cells' => $cells];
        }

        return $rows;
    }

    /** @return array{0:int,1:int} */
    private static function yearRange(int $year): array
    {
        $start = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));

        return [$start->getTimestamp(), $start->modify('+1 year')->getTimestamp()];
    }
}
