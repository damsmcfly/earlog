<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * What comes next: after you played an artist (or a release), which artist (or release) you went on to. Read from the order of the
 * listens: each time its listens stop (the next listen is another one's), that next listen counts, once, if it came within GAP
 * seconds; later than that, the listening session had ended there. A release counts only when RELEASE_MIN_TRACKS different songs
 * of it were played in a row: one song alone is shuffle or a playlist, not the album played and then another one.
 */
final class NextUp
{
    /** A next listen later than this (seconds) is a new session, not what came next. */
    public const GAP = 1800;
    /** Items listed. */
    public const LIMIT = 10;
    /** Times an item must have come next to be listed: once is chance, twice is a habit. The link shows only when one has. */
    public const MIN_TIMES = 2;
    /** Different songs of a release played in a row for leaving it to count. */
    public const RELEASE_MIN_TRACKS = 2;

    private const KINDS = ['artist' => ['artist_id', 'idx_listens_user_artist_time'], 'release' => ['release_id', 'idx_listens_user_release']];

    /** Whether some artist (or release) came next after this one MIN_TIMES times or more (its page shows the link then). */
    public static function hasHabit(PDO $db, int $uid, string $kind, int $id): bool
    {
        $counts = self::transitions($db, $uid, $kind, $id)[2];

        return $counts !== [] && max($counts) >= self::MIN_TIMES;
    }

    /**
     * The artists (or releases) that came next MIN_TIMES times or more, LIMIT of them, each with its name, link, picture or cover
     * and, for a release, its artist (sub, subHref).
     *
     * @return array{kind:string,moves:int,ends:int,items:list<array<string,mixed>>}
     *   moves: times you went on to another one; ends: times the session ended there (nothing within GAP, or nothing since)
     */
    public static function build(PDO $db, int $uid, string $kind, int $id): array
    {
        [$moves, $ends, $counts] = self::transitions($db, $uid, $kind, $id);
        arsort($counts);
        $top = array_slice(array_filter($counts, static fn(int $t): bool => $t >= self::MIN_TIMES), 0, self::LIMIT, true);
        $names = Overviews::rowNames($db, $uid, $kind, array_keys($top), true);
        $items = [];
        foreach ($top as $next => $times) {
            if (isset($names[$next])) {
                $items[] = $names[$next] + ['id' => $next, 'times' => $times, 'share' => $times / $moves];
            }
        }

        return ['kind' => $kind, 'moves' => $moves, 'ends' => $ends, 'items' => $items];
    }

    /**
     * @return array{0:int,1:int,2:array<int,int>} times another one came next, times the session ended there, id => times it came next
     */
    private static function transitions(PDO $db, int $uid, string $kind, int $id): array
    {
        [$col, $hint] = self::KINDS[$kind];
        // each listen of the item, oldest first, with the listen right after it (by time, whatever it is)
        $q = $db->prepare("SELECT l.listened_at, l.track_id, (SELECT n.id FROM listens n INDEXED BY idx_listens_user_time WHERE n.user_id = l.user_id AND n.listened_at > l.listened_at
                                                              ORDER BY n.listened_at LIMIT 1) AS next_id
                           FROM listens l INDEXED BY {$hint} WHERE l.user_id = ? AND l.{$col} = ? ORDER BY l.listened_at");
        $q->execute([$uid, $id]);
        $rows = $q->fetchAll(PDO::FETCH_NUM);
        $nextIds = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)$r[2], $rows))));
        $next = [];   // listen id => [its artist or release id, time]
        foreach (array_chunk($nextIds, 500) as $chunk) {
            $n = $db->query("SELECT id, {$col}, listened_at FROM listens WHERE id IN (" . implode(',', $chunk) . ')');
            while (($r = $n->fetch(PDO::FETCH_NUM)) !== false) {
                $next[(int)$r[0]] = [$r[1] === null ? null : (int)$r[1], (int)$r[2]];
            }
        }

        $moves = 0;
        $ends = 0;
        $counts = [];
        $songs = [];   // the different tracks of the current run
        $minSongs = $kind === 'release' ? self::RELEASE_MIN_TRACKS : 1;
        foreach ($rows as [$at, $track, $nid]) {
            $songs[$track === null ? 'x' . $at : (int)$track] = true;
            $n = $nid !== null ? ($next[(int)$nid] ?? null) : null;
            if ($n !== null && $n[0] === $id) {
                continue;   // still this one: not the end of its run
            }
            $enough = count($songs) >= $minSongs;
            $songs = [];
            if (!$enough) {
                continue;   // a release left after one song: shuffle or a playlist, not counted
            }
            if ($n === null || $n[1] - (int)$at > self::GAP) {
                $ends++;
                continue;
            }
            if ($n[0] === null) {
                continue;
            }
            $moves++;
            $counts[$n[0]] = ($counts[$n[0]] ?? 0) + 1;
        }

        return [$moves, $ends, $counts];
    }
}
