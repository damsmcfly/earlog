<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Listens counted under the artists they are CREDITED to, as the artist column shows them (Library::withArtistLists): the track's
 * artists if the user edited them, else the release's (not for a Various Artists release), else the scrobbled artist; and a combined
 * artist ("A & B") with credited artists counts as each of them. Used by the discovery figures (Overview, Discovery page, the
 * discovery panel of the period pages), so an artist whose tracks were re-credited, or a combination, is never "discovered" itself.
 */
final class CreditedArtists
{
    /** @var array<int,list<int>> */
    private array $byTrack = [];
    /** @var array<int,list<int>> */
    private array $byRelease = [];
    /** @var array<int,list<int>> artist => tracks re-credited to it */
    private array $tracksOf = [];
    /** @var array<int,list<int>> artist => releases re-credited to it */
    private array $releasesOf = [];
    /** @var array<int,list<int>> */
    private array $members = [];

    private function __construct(private PDO $db, private int $uid)
    {
        $q = $db->prepare('SELECT track_id, artist_id FROM user_track_artists WHERE user_id = ? ORDER BY track_id, position');
        $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $a]) {
            $this->byTrack[(int)$t][] = (int)$a;
            $this->tracksOf[(int)$a][] = (int)$t;
        }
        $various = Library::variousSet($db, $uid);
        $q = $db->prepare('SELECT release_id, artist_id FROM user_release_artists WHERE user_id = ? ORDER BY release_id, position');
        $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$r, $a]) {
            if (!isset($various[(int)$r])) {
                $this->byRelease[(int)$r][] = (int)$a;
                $this->releasesOf[(int)$a][] = (int)$r;
            }
        }
    }

    public static function for(PDO $db, int $uid): self
    {
        static $memo = [];

        return $memo[$uid] ??= new self($db, $uid);
    }

    /** The credited artists of a listen (scrobbled artist, track, release). @return list<int> */
    public function of(int $artistId, int $trackId, int $releaseId): array
    {
        $out = [];
        foreach ($this->byTrack[$trackId] ?? $this->byRelease[$releaseId] ?? [$artistId] as $aid) {
            foreach ($this->membersOf($aid) as $m) {
                $out[$m] = $m;
            }
        }

        return array_values($out);
    }

    /** A combined artist's credited artists (those with an artist row, after this user's merges), else the artist itself. @return list<int> */
    private function membersOf(int $aid): array
    {
        if (isset($this->members[$aid])) {
            return $this->members[$aid];
        }
        $ids = [];
        if (!ArtistCredits::isOff($this->db, $aid)) {
            foreach (ArtistCredits::forArtist($this->db, $aid) as $c) {
                $id = ArtistCredits::artistFor($this->db, (string)$c['name'], $c['mbid'] ?? null, $aid, !empty($c['locked']));
                if ($id !== null) {
                    $id = Library::alias($this->db, $this->uid, 'artist', $id);   // a member this user merged into another artist
                    $ids[$id] = $id;
                }
            }
        }

        return $this->members[$aid] = $ids !== [] ? array_values($ids) : [$aid];
    }

    /**
     * Plays and first listen of every credited artist in [from, to).
     *
     * @return array<int,array{plays:int,first:int}>
     */
    public static function period(PDO $db, int $uid, int $from, int $to): array
    {
        $map = self::for($db, $uid);
        // Grouped by what decides the artists (a few thousand groups for a year).
        $q = $db->prepare('SELECT artist_id, track_id, release_id, COUNT(*), MIN(listened_at) FROM listens
                           WHERE user_id = ? AND listened_at >= ? AND listened_at < ? AND artist_id IS NOT NULL GROUP BY artist_id, track_id, release_id');
        $q->execute([$uid, $from, $to]);
        $stats = [];
        while (($g = $q->fetch(PDO::FETCH_NUM)) !== false) {
            foreach ($map->of((int)$g[0], (int)$g[1], (int)$g[2]) as $aid) {
                $st = $stats[$aid] ?? ['plays' => 0, 'first' => PHP_INT_MAX];
                $st['plays'] += (int)$g[3];
                $st['first'] = min($st['first'], (int)$g[4]);
                $stats[$aid] = $st;
            }
        }

        return $stats;
    }

    /**
     * period()'s plays only (artist id => plays), kept with the saved pages: what My Library and the search show as "+ N credited"
     * (these plays minus the artist's own). Every listen of the period is read, once until the data changes.
     *
     * @return array<int,int>
     */
    public static function playsCached(PDO $db, int $uid, int $from, int $to): array
    {
        return ResultCache::remember($db, $uid, 'credited1:' . $from . ':' . $to,
            static fn(): array => array_map(static fn(array $s): int => $s['plays'], self::period($db, $uid, $from, $to)), null, true);
    }

    /**
     * The artists of period() heard for the first time in it (no earlier listen credited to them: their own, a combination they are
     * part of, or a track or release re-credited to them), most played first (earliest first on a tie).
     *
     * @param array<int,array{plays:int,first:int}> $stats period()
     * @param array|null $firsts Timeline::firsts(), for the periods that have it: no query per artist
     * @return array<int,array{plays:int,first:int}>
     */
    public static function fresh(PDO $db, int $uid, int $from, array $stats, ?array $firsts = null): array
    {
        if ($from > 0 && $stats !== []) {
            $map = self::for($db, $uid);
            $combosOf = self::combosOf($db, array_keys($stats));
            $before = static function (string $col, array $ids) use ($db, $uid, $from, $firsts): bool {
                if ($ids === []) {
                    return false;
                }
                if ($firsts !== null) {   // Timeline::firsts(): the first listen of every id, already read
                    foreach ($ids as $id) {
                        if (($firsts[$col][(int)$id] ?? $from) < $from) {
                            return true;
                        }
                    }

                    return false;
                }
                $q = $db->prepare("SELECT 1 FROM listens WHERE user_id = ? AND {$col} IN (" . implode(',', array_fill(0, count($ids), '?')) . ') AND listened_at < ? LIMIT 1');
                $q->execute(array_merge([$uid], $ids, [$from]));

                return $q->fetchColumn() !== false;
            };
            foreach (array_keys($stats) as $aid) {
                if ($before('artist_id', array_merge([$aid], $combosOf[$aid] ?? [])) || $before('track_id', $map->tracksOf[$aid] ?? [])
                    || $before('release_id', $map->releasesOf[$aid] ?? [])) {
                    unset($stats[$aid]);
                }
            }
        }
        uasort($stats, static fn(array $a, array $b): int => ($b['plays'] <=> $a['plays']) ?: ($a['first'] <=> $b['first']));

        return $stats;
    }

    /**
     * The combinations each artist is part of (ArtistCredits::combinedFor()'s rule: same MBID, or same name, ASCII case folded like
     * NOCASE, when either side has no MBID), from one read of the credits table.
     *
     * @param list<int> $ids
     * @return array<int,list<int>>
     */
    private static function combosOf(PDO $db, array $ids): array
    {
        $mbid = static function ($v): string {
            $v = strtolower(trim((string)$v));

            return preg_match('/^[a-f0-9-]{36}$/', $v) === 1 ? $v : '';
        };
        $byName = $byMbid = [];
        foreach ($db->query('SELECT artist_id, name, mbid FROM artist_credits')->fetchAll(PDO::FETCH_NUM) as [$cid, $n, $mb]) {
            $byName[strtolower(trim((string)$n))][] = [(int)$cid, $mbid($mb)];
            if ($mbid($mb) !== '') {
                $byMbid[$mbid($mb)][] = (int)$cid;
            }
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $db->prepare('SELECT id, name, mbid FROM artists WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $n, $mb]) {
                $id = (int)$id;
                $myMbid = $mbid($mb);
                $combos = $myMbid !== '' ? ($byMbid[$myMbid] ?? []) : [];
                foreach ($byName[strtolower(trim((string)$n))] ?? [] as [$cid, $cMbid]) {
                    if ($cMbid === '' || $myMbid === '') {
                        $combos[] = $cid;
                    }
                }
                $combos = array_values(array_diff(array_unique($combos), [$id]));
                if ($combos !== []) {
                    $out[$id] = $combos;
                }
            }
        }

        return $out;
    }

    /**
     * Timeline::yearPass() for credited artists: for each year, how many credited artists were played, how many for the first time,
     * and the most played (new) one; 'all' = the whole history. One pass over the listens, kept until the data changes.
     *
     * @param array<int,array{0:int,1:int}> $ranges every year from the first listen's year on, ascending
     * @return array<int|string,array>
     */
    public static function yearPass(PDO $db, int $uid, array $ranges): array
    {
        static $memo = [];
        $key = $uid . ':' . md5(json_encode($ranges));

        return $memo[$key] ??= ResultCache::remember($db, $uid, 'yearpass-credited:' . md5(json_encode($ranges)), static function () use ($db, $uid, $ranges): array {
            ksort($ranges);
            $years = array_keys($ranges);
            $last = count($years) - 1;
            $case = 'CASE';
            foreach ($years as $i => $y) {
                if ($i < $last) {
                    $case .= ' WHEN listened_at < ' . (int)$ranges[$y][1] . ' THEN ' . $i;
                }
            }
            $case = $last === 0 ? '0' : $case . ' ELSE ' . $last . ' END';

            $map = self::for($db, $uid);
            $plays = [];   // artist => year index => plays
            $q = $db->prepare("SELECT artist_id, track_id, release_id, ({$case}) AS y, COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?
                               AND artist_id IS NOT NULL GROUP BY artist_id, track_id, release_id, y");
            $q->execute([$uid, (int)$ranges[$years[0]][0], (int)$ranges[$years[$last]][1]]);
            while (($g = $q->fetch(PDO::FETCH_NUM)) !== false) {
                foreach ($map->of((int)$g[0], (int)$g[1], (int)$g[2]) as $aid) {
                    $plays[$aid][(int)$g[3]] = ($plays[$aid][(int)$g[3]] ?? 0) + (int)$g[4];
                }
            }

            $out = [];
            foreach ($years as $y) {
                $out[$y] = ['total' => 0, 'fresh' => 0, 'plays' => 0, 'top' => null, 'topFresh' => null];
            }
            $best = null;
            ksort($plays);   // lowest id first on a tie, like the id passes
            foreach ($plays as $aid => $perYear) {
                $firstIndex = min(array_keys($perYear));
                $sum = 0;
                foreach ($perYear as $i => $n) {
                    $y = $years[$i];
                    $sum += $n;
                    $out[$y]['total']++;
                    $out[$y]['plays'] += $n;
                    if ($out[$y]['top'] === null || $n > $out[$y]['top']['plays']) {
                        $out[$y]['top'] = ['id' => $aid, 'plays' => $n];
                    }
                    if ($i === $firstIndex) {
                        $out[$y]['fresh']++;
                        if ($out[$y]['topFresh'] === null || $n > $out[$y]['topFresh']['plays']) {
                            $out[$y]['topFresh'] = ['id' => $aid, 'plays' => $n];
                        }
                    }
                }
                if ($best === null || $sum > $best['plays']) {
                    $best = ['id' => $aid, 'plays' => $sum];
                }
            }
            $out['all'] = ['total' => count($plays), 'top' => $best];

            return $out;
        });
    }

    /**
     * An artist as a discovery / top item: its name (as the user renamed it), page and picture (else the cover of its most played
     * release in the period). Null when the artist row is gone.
     *
     * @return ?array{aid:int,name:string,href:?string,art:?string,sub:null,subHref:null,plays:int}
     */
    public static function item(PDO $db, int $uid, int $aid, int $plays, int $from, int $to): ?array
    {
        $q = $db->prepare('SELECT name FROM artists WHERE id = ?');
        $q->execute([$aid]);
        $raw = $q->fetchColumn();
        if ($raw === false) {
            return null;
        }
        $name = (string)UserNames::name($db, $uid, 'artist', $aid, (string)$raw);

        return ['aid' => $aid, 'name' => $name, 'href' => artist_href($aid, $name), 'art' => Timeline::artistCover($db, $uid, (string)$raw, $from, $to, $aid),
                'sub' => null, 'subHref' => null, 'plays' => $plays];
    }
}
