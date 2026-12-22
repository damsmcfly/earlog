<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * All-time rank and first listen of an artist, release or track, for the headers of their pages. The rank is the one of the
 * My Library lists (Timeline::topRows: counted on ids, items scrobbled without an id grouped by name); equal play counts share it.
 */
final class Ranks
{
    private const COLS = ['artist' => ['artist_id', 'artist_name'], 'release' => ['release_id', 'release_name'], 'track' => ['track_id', 'track_name']];

    /** 1 = most played; null without plays. */
    public static function rank(PDO $db, int $uid, string $kind, int $plays): ?int
    {
        if ($plays < 1 || !isset(self::COLS[$kind])) {
            return null;
        }
        $counts = self::counts($db, $uid, $kind);
        // Descending list: binary search for the number of items played MORE than this one.
        $lo = 0;
        $hi = count($counts);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($counts[$mid] > $plays) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo + 1;
    }

    /** The time of the item's first listen, or null. */
    public static function firstHeard(PDO $db, int $uid, string $kind, int $id): ?int
    {
        if (!isset(self::COLS[$kind])) {
            return null;
        }
        $q = $db->prepare('SELECT MIN(listened_at) FROM listens WHERE user_id = ? AND ' . self::COLS[$kind][0] . ' = ?');
        $q->execute([$uid, $id]);
        $t = $q->fetchColumn();

        return $t !== null && $t !== false ? (int)$t : null;
    }

    /**
     * Play counts of every item of the kind, most played first. One grouped pass over an index; kept up to an hour while scrobbles
     * arrive (the page's own play count is always live, only the others' may be an hour old).
     *
     * @return list<int>
     */
    private static function counts(PDO $db, int $uid, string $kind): array
    {
        return ResultCache::remember($db, $uid, 'rank-counts2:' . $kind, static function () use ($db, $uid, $kind): array {
            [$idCol, $nameCol] = self::COLS[$kind];
            $q = $db->prepare("SELECT COUNT(*) FROM listens WHERE user_id = ? AND {$idCol} IS NOT NULL GROUP BY {$idCol}");
            $q->execute([$uid]);
            $counts = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            // Items without an id, grouped by name: only when there are some (an index seek tells; the grouping itself is slow).
            $q = $db->prepare("SELECT 1 FROM listens WHERE user_id = ? AND {$idCol} IS NULL LIMIT 1");
            $q->execute([$uid]);
            if ($q->fetchColumn() !== false) {
                $extra = $kind === 'release' ? " AND release_name IS NOT NULL AND release_name <> ''" : '';
                $q = $db->prepare("SELECT COUNT(*) FROM listens WHERE user_id = ? AND {$idCol} IS NULL{$extra} GROUP BY {$nameCol}");
                $q->execute([$uid]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) {
                    $counts[] = (int)$c;
                }
            }
            rsort($counts);

            return $counts;
        }, 3600);
    }
}
