<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Weird stats (Nerd corner, weird-stats.html): odd numbers about the whole history. A few about the listening itself (first listen,
 * days since, the Eddington number, the busiest year, month and day), then lists of 10 for artists, releases and tracks: the cut-over
 * point, the most weeks with a listen, the biggest climbers, the months with the most new ones, the most different tracks (artists and
 * releases), the "one-hit wonders" (artists and releases) and the golden oldies. All in local time. Built through Overviews::build(),
 * so kept in the result cache like the other whole-history pages.
 */
final class WeirdStats
{
    public const LIST = 10;
    /** Golden oldies: listens needed to count (artist, release, track). */
    public const OLDIES_MIN = ['artist' => 50, 'release' => 30, 'track' => 15];
    private const COL = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'];
    private const INDEX = ['artist' => 'idx_listens_user_artist_time', 'release' => 'idx_listens_user_release', 'track' => 'idx_listens_user_track_time'];

    /** @return array<string,mixed> */
    public static function build(PDO $db, int $uid): array
    {
        $b = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($b === null) {
            return ['general' => null, 'kinds' => []];
        }
        $off = LocalTime::offsetSql($b[0], $b[1] + 1);
        $kinds = [];
        foreach (['artist', 'release', 'track'] as $kind) {
            $kinds[$kind] = self::kind($db, $uid, $kind, $off);
            Profile::lap('weird stats: ' . $kind);
        }

        return ['general' => self::general($db, $uid), 'kinds' => $kinds];
    }

    /** The Eddington number: the most days E with at least E listens each. @param array<int,int> $perDay */
    public static function eddington(array $perDay): int
    {
        $counts = array_values($perDay);
        rsort($counts);
        $e = 0;
        foreach ($counts as $i => $c) {
            if ($c >= $i + 1) {
                $e = $i + 1;
            } else {
                break;
            }
        }

        return $e;
    }

    /**
     * The days behind the Eddington number: every day with at least that many listens, the busiest first, each with its most played
     * artist and the cover of its most played release.
     *
     * @return array{e:int,days:list<array<string,mixed>>}
     */
    public static function eddingtonDays(PDO $db, int $uid): array
    {
        $perDay = LocalTime::perLocalDay($db, $uid, 0, 4102444800);
        $e = self::eddington($perDay);
        $days = array_filter($perDay, static fn(int $n): bool => $e > 0 && $n >= $e);
        arsort($days);
        $topArtist = $db->prepare('SELECT artist_id, MIN(artist_name), COUNT(*) AS n FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? GROUP BY COALESCE(artist_id, artist_name) ORDER BY n DESC LIMIT 1');
        $topRelease = $db->prepare('SELECT release_id, COUNT(*) AS n FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? AND release_id IS NOT NULL GROUP BY release_id ORDER BY n DESC LIMIT 1');
        $out = [];
        foreach ($days as $d => $n) {
            $ymd = gmdate('Y-m-d', $d * 86400);
            $from = (int)strtotime($ymd . ' 00:00:00');
            $to = (int)strtotime($ymd . ' 00:00:00 +1 day');
            $topArtist->execute([$uid, $from, $to]);
            $a = $topArtist->fetch(PDO::FETCH_NUM) ?: null;
            $topArtist->closeCursor();
            $topRelease->execute([$uid, $from, $to]);
            $rid = $topRelease->fetchColumn();
            $topRelease->closeCursor();
            $aid = $a !== null && $a[0] !== null ? (int)$a[0] : null;
            $aname = $a !== null ? (string)($aid !== null ? UserNames::name($db, $uid, 'artist', $aid, (string)$a[1]) : $a[1]) : '';
            $out[] = ['ymd' => $ymd, 'n' => $n, 'artist' => $aname, 'artistHref' => $a !== null ? \artist_href($aid, $aname) : null, 'aid' => $aid,
                'artistPlays' => $a !== null ? (int)$a[2] : 0, 'art' => $rid !== false ? Library::artworkUrl($db, $uid, (int)$rid) : null];
        }

        return ['e' => $e, 'days' => $out];
    }

    /** The cut-over point: the most items X with at least X listens each. */
    public static function cutOver(PDO $db, int $uid, string $kind): int
    {
        $col = self::COL[$kind];
        $q = $db->prepare("SELECT COUNT(*) AS n FROM listens INDEXED BY " . self::INDEX[$kind] . " WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col} ORDER BY n DESC");
        $q->execute([$uid]);
        $x = 0;
        while (($n = $q->fetchColumn()) !== false) {
            if ((int)$n >= $x + 1) {
                $x++;
            } else {
                break;
            }
        }
        $q->closeCursor();

        return $x;
    }

    /** @return array<string,mixed> */
    private static function general(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT listened_at, artist_name, track_name, release_name, artist_id, release_id, track_id FROM listens WHERE user_id = ? ORDER BY listened_at, id LIMIT 1');
        $q->execute([$uid]);
        $first = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $q->closeCursor();
        $cards = self::days($db, $uid, 0, 4102444800);
        $firstTs = $first !== null ? (int)$first['listened_at'] : time();
        $days = (int)round((strtotime('today') - strtotime(date('Y-m-d', $firstTs))) / 86400);   // round: a day of 23 or 25 hours on the way
        $firstRow = null;
        if ($first !== null) {
            $tid = $first['track_id'] !== null ? (int)$first['track_id'] : null;
            $firstRow = ['ts' => $firstTs, 'track' => (string)$first['track_name'], 'artist' => (string)$first['artist_name'],
                'trackHref' => \track_href($first['artist_id'] !== null ? (int)$first['artist_id'] : null, (string)$first['artist_name'],
                    $first['release_id'] !== null ? (int)$first['release_id'] : null, (string)$first['release_name'], $tid, (string)$first['track_name']),
                'artistHref' => \artist_href($first['artist_id'] !== null ? (int)$first['artist_id'] : null, (string)$first['artist_name'])];
        }

        return ['first' => $firstRow, 'days' => $days] + $cards;
    }

    /**
     * The numbers of the cards drawn from the listens per local day, over a period (the API's info) or the whole history (the page):
     * the days with listens, the Eddington number, and the year, month and day with the most listens ([key, listens], the oldest
     * of a tie; null without listens).
     *
     * @return array{activeDays:int,eddington:int,year:?array{0:string,1:int},month:?array{0:string,1:int},day:?array{0:string,1:int}}
     */
    public static function days(PDO $db, int $uid, int $from, int $to): array
    {
        $perDay = LocalTime::perLocalDay($db, $uid, $from, $to);   // local day number => listens; kept for the whole history
        $years = $months = [];
        $bestDay = null;
        foreach ($perDay as $d => $n) {
            $ymd = gmdate('Y-m-d', $d * 86400);
            $years[substr($ymd, 0, 4)] = ($years[substr($ymd, 0, 4)] ?? 0) + $n;
            $months[substr($ymd, 0, 7)] = ($months[substr($ymd, 0, 7)] ?? 0) + $n;
            if ($bestDay === null || $n > $bestDay[1]) {
                $bestDay = [$ymd, $n];
            }
        }
        $best = static function (array $a): ?array {
            if ($a === []) {
                return null;
            }
            arsort($a);
            $k = (string)array_key_first($a);

            return [$k, (int)$a[$k]];
        };

        return ['activeDays' => count($perDay), 'eddington' => self::eddington($perDay), 'year' => $best($years), 'month' => $best($months), 'day' => $bestDay];
    }

    /** @return array<string,mixed> */
    private static function kind(PDO $db, int $uid, string $kind, string $off): array
    {
        $col = self::COL[$kind];
        $hint = self::INDEX[$kind];

        // Listens per item and local month, oldest month first: the climbers, the new ones of each month, the totals.
        $q = $db->prepare("SELECT strftime('%Y-%m', listened_at + ({$off}), 'unixepoch') AS m, {$col}, COUNT(*) FROM listens INDEXED BY {$hint}
                           WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY m, {$col} ORDER BY m");
        $q->execute([$uid]);
        $byMonth = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $byMonth[(string)$r[0]][(int)$r[1]] = (int)$r[2];
        }
        $q->closeCursor();
        [$climbers, $newMonths, $totals] = self::climb($byMonth);

        // Weeks (Monday to Sunday, local time) with at least one listen
        $q = $db->prepare("SELECT {$col}, COUNT(DISTINCT ((listened_at + ({$off})) / 86400 + 3) / 7) AS w FROM listens INDEXED BY {$hint}
                           WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col} ORDER BY w DESC, {$col} LIMIT " . self::LIST);
        $q->execute([$uid]);
        $weeks = array_map(static fn(array $r): array => ['id' => (int)$r[0], 'value' => (int)$r[1]], $q->fetchAll(PDO::FETCH_NUM));

        // Golden oldies: the oldest average listen date
        $min = self::OLDIES_MIN[$kind];
        $q = $db->prepare("SELECT {$col}, AVG(listened_at) AS a, COUNT(*) AS n FROM listens INDEXED BY {$hint}
                           WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col} HAVING n >= {$min} ORDER BY a, {$col} LIMIT " . self::LIST);
        $q->execute([$uid]);
        $oldies = array_map(static fn(array $r): array => ['id' => (int)$r[0], 'value' => (int)round((float)$r[1]), 'n' => (int)$r[2]], $q->fetchAll(PDO::FETCH_NUM));

        // Different tracks (by name, so one song on several releases counts once), and the most played with one track only
        $tracks = $oneHit = [];
        if ($kind !== 'track') {
            $q = $db->prepare("SELECT {$col}, COUNT(DISTINCT lower(track_name)) AS t, COUNT(*) AS n FROM listens INDEXED BY {$hint}
                               WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col} ORDER BY t DESC, n DESC LIMIT " . self::LIST);
            $q->execute([$uid]);
            $tracks = array_map(static fn(array $r): array => ['id' => (int)$r[0], 'value' => (int)$r[1], 'n' => (int)$r[2]], $q->fetchAll(PDO::FETCH_NUM));
            $q = $db->prepare("SELECT {$col}, COUNT(*) AS n, MIN(track_name), MIN(track_id) FROM listens INDEXED BY {$hint}
                               WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col} HAVING COUNT(DISTINCT lower(track_name)) = 1 ORDER BY n DESC, {$col} LIMIT " . self::LIST);
            $q->execute([$uid]);
            $oneHit = array_map(static fn(array $r): array => ['id' => (int)$r[0], 'value' => (int)$r[1], 'song' => (string)$r[2], 'songId' => $r[3] !== null ? (int)$r[3] : null], $q->fetchAll(PDO::FETCH_NUM));
        }

        $cut = 0;   // the cut-over point, from the totals
        $all = array_values($totals);
        rsort($all);
        foreach ($all as $i => $n) {
            if ($n >= $i + 1) {
                $cut = $i + 1;
            } else {
                break;
            }
        }

        // Names, links and pictures of every item listed, in one go
        $ids = array_merge(array_column($weeks, 'id'), array_column($oldies, 'id'), array_column($climbers, 'id'), array_column($tracks, 'id'), array_column($oneHit, 'id'));
        foreach ($newMonths as $m) {
            $ids = array_merge($ids, $m['ids']);
        }
        $ids = array_values(array_unique($ids));
        $names = $kind === 'track' ? Overviews::trackRows($db, $uid, $ids) : Overviews::rowNames($db, $uid, $kind, $ids, true);
        $named = static function (array $rows) use ($names): array {
            $out = [];
            foreach ($rows as $r) {
                if (isset($names[$r['id']])) {
                    $out[] = $names[$r['id']] + $r;
                }
            }

            return $out;
        };
        foreach ($newMonths as &$m) {
            $m['names'] = array_values(array_filter(array_map(static fn(int $id): ?array => $names[$id] ?? null, $m['ids'])));
        }
        unset($m);
        if ($kind !== 'track') {
            $songs = Overviews::trackRows($db, $uid, array_values(array_filter(array_column($oneHit, 'songId'))));
            foreach ($oneHit as &$r) {
                $r['songHref'] = $r['songId'] !== null ? ($songs[$r['songId']]['href'] ?? null) : null;
            }
            unset($r);
        }

        return ['cutOver' => $cut, 'count' => count($totals), 'weeks' => $named($weeks), 'climbers' => $named($climbers), 'newMonths' => $newMonths,
            'tracks' => $named($tracks), 'oneHit' => $named($oneHit), 'oldies' => $named($oldies)];
    }

    /**
     * The biggest climbers in the all-time ranking (by listens, ties sharing the rank), from the end of one month to the end of the
     * next: one climb per item, its biggest. An item heard for the first time climbs from below everything heard before. Counted with
     * a Fenwick tree over the listen counts, so each item-month costs a few steps. Also the months with the most new items (with
     * their 3 most played of all time), and each item's total.
     *
     * @param array<string,array<int,int>> $byMonth 'YYYY-MM' => item => listens, oldest month first
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>,2:array<int,int>}
     */
    private static function climb(array $byMonth): array
    {
        $size = 1;
        $totals = [];
        foreach ($byMonth as $items) {
            foreach ($items as $id => $n) {
                $totals[$id] = ($totals[$id] ?? 0) + $n;
            }
        }
        $size = max(1, $totals === [] ? 1 : max($totals)) + 1;
        $tree = array_fill(0, $size + 1, 0);
        $add = static function (int $i, int $v) use (&$tree, $size): void {
            for (; $i <= $size; $i += $i & -$i) {
                $tree[$i] += $v;
            }
        };
        $prefix = static function (int $i) use (&$tree): int {
            $s = 0;
            for (; $i > 0; $i -= $i & -$i) {
                $s += $tree[$i];
            }

            return $s;
        };
        $heard = 0;   // items with at least one listen so far
        $cum = [];
        $best = [];   // id => [climb, month, from, to]
        $new = [];    // month => new ids
        foreach ($byMonth as $ym => $items) {
            $before = [];
            foreach ($items as $id => $n) {
                $c = $cum[$id] ?? 0;
                $before[$id] = $c === 0 ? $heard + 1 : 1 + $heard - $prefix($c);   // 1 + items with more listens
            }
            foreach ($items as $id => $n) {
                $c = $cum[$id] ?? 0;
                if ($c === 0) {
                    $heard++;
                    $new[$ym][] = $id;
                } else {
                    $add($c, -1);
                }
                $cum[$id] = $c + $n;
                $add($c + $n, 1);
            }
            foreach ($items as $id => $n) {
                $after = 1 + $heard - $prefix($cum[$id]);
                $climb = $before[$id] - $after;
                if ($climb > 0 && (!isset($best[$id]) || $climb > $best[$id][0])) {
                    $best[$id] = [$climb, $ym, $before[$id], $after];
                }
            }
        }
        uasort($best, static fn(array $a, array $b): int => $b[0] <=> $a[0] ?: $a[3] <=> $b[3] ?: strcmp($a[1], $b[1]));   // a tie: the one that got higher
        $climbers = [];
        foreach (array_slice($best, 0, self::LIST, true) as $id => [$climb, $ym, $from, $to]) {
            $climbers[] = ['id' => (int)$id, 'value' => $climb, 'month' => $ym, 'from' => $from, 'to' => $to];
        }
        uasort($new, static fn(array $a, array $b): int => count($b) <=> count($a));
        $months = [];
        foreach (array_slice($new, 0, self::LIST, true) as $ym => $ids) {
            usort($ids, static fn(int $a, int $b): int => $totals[$b] <=> $totals[$a] ?: $a <=> $b);
            $months[] = ['month' => (string)$ym, 'value' => count($ids), 'ids' => array_slice($ids, 0, 3)];
        }

        return [$climbers, $months, $totals];
    }
}
