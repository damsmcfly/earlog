<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * The releases and artists waiting for a reviewer: no MBID yet, and several MusicBrainz matches to pick from.
 *
 * Ordered for the reviewer: the account's most played first (the effort goes where it shows), items it skipped last (oldest skip
 * first, so they come back around). Items merged into another for this account are left out: their pages redirect.
 */
final class ReviewQueue
{
    public const KINDS = ['releases', 'artists'];

    /** @return list<array{id:int, name:string, artist_id:int, artist_name:string, plays:int, matches:int, best:int, skipped:bool, href:string}> */
    public static function items(PDO $db, int $uid, string $kind, ?int $limit = null): array
    {
        $sql = $kind === 'releases'
            ? "SELECT r.id, r.title AS name, COALESCE(r.artist_id, 0) AS artist_id, COALESCE(a.name, '') AS artist_name,
                      (SELECT COUNT(*) FROM listens l WHERE l.user_id = :u AND l.release_id = r.id) AS plays,
                      (SELECT COUNT(*) FROM release_candidates c WHERE c.release_id = r.id) AS matches,
                      (SELECT MAX(score) FROM release_candidates c WHERE c.release_id = r.id) AS best,
                      s.skipped_at
                 FROM releases r
                 LEFT JOIN artists a ON a.id = r.artist_id
                 LEFT JOIN review_skips s ON s.user_id = :u AND s.kind = 'releases' AND s.item_id = r.id
                WHERE (r.mbid IS NULL OR r.mbid = '')
                  AND EXISTS (SELECT 1 FROM release_candidates c WHERE c.release_id = r.id)
                  AND NOT EXISTS (SELECT 1 FROM merge_rules m WHERE m.user_id = :u AND m.kind = 'release' AND m.source_id = r.id)"
            : "SELECT a.id, a.name, a.id AS artist_id, a.name AS artist_name,
                      (SELECT COUNT(*) FROM listens l WHERE l.user_id = :u AND l.artist_id = a.id) AS plays,
                      (SELECT COUNT(*) FROM artist_candidates c WHERE c.artist_id = a.id)
                        + (SELECT COUNT(*) FROM artist_credit_candidates cc WHERE cc.artist_id = a.id) AS matches,
                      MAX(COALESCE((SELECT MAX(score) FROM artist_candidates c WHERE c.artist_id = a.id), 0),
                          COALESCE((SELECT MAX(score) FROM artist_credit_candidates cc WHERE cc.artist_id = a.id), 0)) AS best,
                      s.skipped_at
                 FROM artists a
                 LEFT JOIN review_skips s ON s.user_id = :u AND s.kind = 'artists' AND s.item_id = a.id
                WHERE (a.mbid IS NULL OR a.mbid = '')
                  AND " . Merger::notHiddenSql($db, 'a.id') . "
                  AND (EXISTS (SELECT 1 FROM artist_candidates c WHERE c.artist_id = a.id)
                       OR EXISTS (SELECT 1 FROM artist_credit_candidates cc WHERE cc.artist_id = a.id))
                  AND NOT EXISTS (SELECT 1 FROM merge_rules m WHERE m.user_id = :u AND m.kind = 'artist' AND m.source_id = a.id)";
        $sql .= ' ORDER BY s.skipped_at IS NOT NULL, s.skipped_at, plays DESC, 1 DESC' . ($limit !== null ? ' LIMIT ' . max(1, $limit) : '');
        $q = $db->prepare($sql);
        $q->execute([':u' => $uid]);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $row = [
                'id' => (int)$r['id'], 'name' => (string)$r['name'], 'artist_id' => (int)$r['artist_id'], 'artist_name' => (string)$r['artist_name'],
                'plays' => (int)$r['plays'], 'matches' => (int)$r['matches'], 'best' => (int)$r['best'], 'skipped' => $r['skipped_at'] !== null,
            ];
            $row['href'] = self::href($kind, $row);
            $out[] = $row;
        }

        return $out;
    }

    public static function count(PDO $db, int $uid, string $kind): int
    {
        return count(self::items($db, $uid, $kind));
    }

    /** The page of the next item to review (with review mode on), or null when nothing is left. $skipId: never this one. */
    public static function next(PDO $db, int $uid, string $kind, ?int $skipId = null): ?string
    {
        foreach (self::items($db, $uid, $kind) as $row) {
            if ($row['id'] !== $skipId) return $row['href'] . '?review=' . $kind;
        }

        return null;
    }

    /**
     * Where a page stands in the queue, for the review bar: its place (null once it no longer needs review), the total and the
     * next item's page.
     * @return array{kind:string, id:int, pos:?int, total:int, next:?string}
     */
    public static function state(PDO $db, int $uid, string $kind, int $id): array
    {
        $items = self::items($db, $uid, $kind);
        $pos = null; $next = null;
        foreach ($items as $i => $row) {
            if ($row['id'] === $id) $pos = $i + 1;
            elseif ($next === null) $next = $row['href'] . '?review=' . $kind;
        }

        return ['kind' => $kind, 'id' => $id, 'pos' => $pos, 'total' => count($items), 'next' => $next];
    }

    /** Puts an item at the end of the queue (until it is resolved, or skipped again later). */
    public static function skip(PDO $db, int $uid, string $kind, int $id): void
    {
        $db->prepare('INSERT INTO review_skips (user_id, kind, item_id, skipped_at) VALUES (?, ?, ?, ?)
                      ON CONFLICT(user_id, kind, item_id) DO UPDATE SET skipped_at = excluded.skipped_at')
           ->execute([$uid, $kind, $id, time()]);
    }

    /** @param array{id:int, name:string, artist_id:int, artist_name:string} $row */
    private static function href(string $kind, array $row): string
    {
        return $kind === 'releases'
            ? (string)release_href($row['artist_id'], $row['artist_name'], $row['id'], $row['name'])
            : (string)artist_href($row['id'], $row['name']);
    }
}
