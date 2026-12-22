<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Artist badges shown next to artist names (artist page, top lists, history, Overview, My Library, day lists, Top, Discovery, Nerd corner):
 *
 *  ⬤ Every-Year Artist (EYA): at least one scrobble in every calendar year from the account's first scrobble ("registration") year
 *    through the current year. Needs at least two calendar years of history, otherwise every artist of this year would have it.
 *  ★ #1 artist: the most played artist of at least one year (same ranking and tie-break as the yearly passes behind
 *    "Top of each year": most plays, then lowest id). One badge however many years; the tooltip lists them.
 *
 * Counted on artist ids. Past years are computed in one pass and kept up to a day or until a person changes something (they do not
 * move with new scrobbles); the current year's part (which candidates were heard this year, and this year's #1) follows new
 * scrobbles. Everything is loaded lazily, once per request, on the first badge asked for.
 */
final class ArtistBadges
{
    private static ?PDO $db = null;
    private static int $uid = 0;
    /** @var ?array{eya:array<int,true>,tops:array<int,list<int>>,since:int} */
    private static ?array $data = null;

    public static function boot(PDO $db, int $uid): void
    {
        self::$db = $db;
        self::$uid = $uid;
        self::$data = null;
    }

    /** The badges of one artist as HTML (empty string when none). */
    public static function html(?int $artistId): string
    {
        if ($artistId === null || $artistId <= 0 || self::$db === null) {
            return '';
        }
        $d = self::load();
        $out = '';
        if (isset($d['eya'][$artistId])) {
            $tip = 'Every-Year Artist: listened to every year since ' . $d['since'];
            $out .= '<span class="eya-badge" role="img" aria-label="' . e($tip) . '" data-tip="' . e($tip) . '">⬤</span>';
        }
        if (isset($d['tops'][$artistId])) {
            $tip = '#1 artist in ' . self::years($d['tops'][$artistId]);
            $out .= '<span class="top1-badge" role="img" aria-label="' . e($tip) . '" data-tip="' . e($tip) . '">★</span>';
        }

        return $out === '' ? '' : '<span class="artist-badges">' . $out . '</span>';
    }

    /** "2019", "2019 & 2020", "2019, 2020 & 2022" */
    private static function years(array $years): string
    {
        sort($years);
        $last = array_pop($years);

        return $years === [] ? (string)$last : implode(', ', $years) . ' & ' . $last;
    }

    /** @return array{eya:array<int,true>,tops:array<int,list<int>>,since:int} */
    private static function load(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }
        $db = self::$db;
        $uid = self::$uid;
        $ranges = Timeline::allYearRanges($db, $uid);   // first scrobble's year .. this year, local time
        $current = (int)date('Y');
        $since = (int)array_key_first($ranges);
        $past = array_filter($ranges, static fn(int $y): bool => $y < $current, ARRAY_FILTER_USE_KEY);

        $old = $past === [] ? ['everyYear' => [], 'tops' => []]
            : ResultCache::remember($db, $uid, 'badges:past:v2:' . $current . ':' . md5((string)json_encode($past)), static fn() => self::computePast($db, $uid, $past), 86400);
        $now = ResultCache::remember($db, $uid, 'badges:current:v2:' . $current, static fn() => self::computeCurrent($db, $uid, $ranges[$current] ?? null, $old['everyYear']));

        $tops = [];
        foreach ($old['tops'] + ($now['top'] !== null ? [$current => $now['top']] : []) as $y => $artistId) {
            $tops[$artistId][] = (int)$y;
        }
        $eya = [];
        foreach ($now['eya'] as $artistId) {
            $eya[$artistId] = true;
        }

        return self::$data = ['eya' => $eya, 'tops' => $tops, 'since' => $since];
    }

    /**
     * One pass over the past years (covering index on user_id, artist_id, listened_at): the artists heard in every one of them,
     * and each year's most played artist.
     *
     * @param array<int,array{0:int,1:int}> $past year => [from, to), ascending
     * @return array{everyYear:list<int>,tops:array<int,int>}
     */
    private static function computePast(PDO $db, int $uid, array $past): array
    {
        $years = array_keys($past);
        $last = count($years) - 1;
        $case = '0';
        if ($last > 0) {
            $case = 'CASE';
            foreach ($years as $i => $y) {
                if ($i < $last) {
                    $case .= ' WHEN listened_at < ' . (int)$past[$y][1] . ' THEN ' . $i;
                }
            }
            $case .= ' ELSE ' . $last . ' END';
        }
        // "+listened_at" keeps SQLite off the (user_id, listened_at) index: reading the covering artist index is several times faster
        // than looking up every listen row. No lower bound: the past years start with the first scrobble.
        // The bound is written into the SQL, not bound: PDO binds as text, and "+listened_at" has no numeric affinity left to convert
        // it, so "+listened_at < '…'" compared a number with text and was always true (this year's listens were counted as last year's).
        $end = (int)$past[$years[$last]][1];
        $q = $db->prepare("SELECT artist_id, ({$case}) AS y, COUNT(*) FROM listens WHERE user_id = ? AND artist_id IS NOT NULL AND +listened_at < {$end} GROUP BY artist_id, y ORDER BY artist_id, y");
        $q->execute([$uid]);
        $seen = [];   // artist => number of years heard
        $best = [];   // year index => [artist, plays]
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $a = (int)$r[0];
            $y = (int)$r[1];
            $plays = (int)$r[2];
            $seen[$a] = ($seen[$a] ?? 0) + 1;
            if (!isset($best[$y]) || $plays > $best[$y][1]) {   // artists come in id order: the lowest id wins a tie
                $best[$y] = [$a, $plays];
            }
        }
        $everyYear = [];
        foreach ($seen as $a => $n) {
            if ($n === count($years)) {
                $everyYear[] = (int)$a;
            }
        }
        $tops = [];
        foreach ($best as $i => [$a]) {
            $tops[$years[$i]] = $a;
        }

        return ['everyYear' => $everyYear, 'tops' => $tops];
    }

    /**
     * This year: which artists heard in every past year were heard this year too (one index seek each), and this year's most played.
     *
     * @param ?array{0:int,1:int} $range this year's [from, to)
     * @param list<int> $everyYear artists heard in every past year
     * @return array{eya:list<int>,top:?int}
     */
    private static function computeCurrent(PDO $db, int $uid, ?array $range, array $everyYear): array
    {
        if ($range === null) {
            return ['eya' => [], 'top' => null];
        }
        $eya = [];
        $q = $db->prepare('SELECT 1 FROM listens WHERE user_id = ? AND artist_id = ? AND listened_at >= ? AND listened_at < ? LIMIT 1');
        foreach ($everyYear as $a) {
            $q->execute([$uid, $a, $range[0], $range[1]]);
            if ($q->fetchColumn() !== false) {
                $eya[] = $a;
            }
            $q->closeCursor();
        }
        $q = $db->prepare('SELECT artist_id FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? AND artist_id IS NOT NULL GROUP BY artist_id ORDER BY COUNT(*) DESC, artist_id LIMIT 1');
        $q->execute([$uid, $range[0], $range[1]]);
        $top = $q->fetchColumn();

        return ['eya' => $eya, 'top' => $top !== false ? (int)$top : null];
    }
}
