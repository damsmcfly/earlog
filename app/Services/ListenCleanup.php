<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Deleting listens, and cleaning up what is left without any use.
 *
 * Artists, releases and tracks are SHARED by all accounts (only listens, merges, edited names, credits... belong to one account), so
 * a row is only removed when nothing at all needs it any more:
 *   track    no listen of any account, no merge rule naming it, no other account's artist list for it;
 *   release  no track, no listen of any account, no merge rule, no custom artwork, no other account's artist list / Various Artists
 *            mark / default for it;
 *   artist   no listen, track or release of any account, no merge rule, not credited by hand on any release or track, and not one of
 *            the credited artists of a combined artist.
 * Checked in that order (a track goes first, so its release may then be empty, and so on). Anything still referenced is kept. The
 * foreign keys of the database are a second safety net: if a row were still referenced, the delete would fail and everything is
 * rolled back. Metadata caches (keyed by MBID) and cover files are never touched.
 */
final class ListenCleanup
{
    /**
     * @param list<int> $listenIds ids of listens of this user (others are ignored)
     * @return array{listens:int,tracks:int,releases:int,artists:int}
     */
    public static function delete(PDO $db, int $uid, array $listenIds): array
    {
        $result = ['listens' => 0, 'tracks' => 0, 'releases' => 0, 'artists' => 0];
        $listenIds = array_values(array_unique(array_filter(array_map('intval', $listenIds), static fn(int $v): bool => $v > 0)));
        if ($listenIds === []) {
            return $result;
        }

        $db->exec('BEGIN IMMEDIATE');
        try {
            // Only this user's listens: whatever the form sent, nobody can delete another account's data.
            $mine = [];
            foreach (array_chunk($listenIds, 400) as $chunk) {
                $q = $db->prepare('SELECT id, artist_id, release_id, track_id, listened_at, track_name, metadata_json FROM listens WHERE user_id = ? AND id IN (' . self::marks($chunk) . ')');
                $q->execute(array_merge([$uid], $chunk));
                foreach ($q->fetchAll() as $r) {
                    $mine[(int)$r['id']] = $r;
                }
            }
            if ($mine === []) {
                $db->exec('COMMIT');
                return $result;
            }

            $tracks = [];
            $releases = [];
            $artists = [];
            foreach ($mine as $r) {
                if ($r['track_id'] !== null) $tracks[(int)$r['track_id']] = true;
                if ($r['release_id'] !== null) $releases[(int)$r['release_id']] = true;
                if ($r['artist_id'] !== null) $artists[(int)$r['artist_id']] = true;
            }

            // Remembered (time and title only), so that importing an export that still has them does not bring them back.
            $gone = $db->prepare('INSERT INTO deleted_listens (user_id, listened_at, track_name, scrobbled_track_name, deleted_at) VALUES (?,?,?,?,?)');
            $now = time();
            foreach ($mine as $r) {
                $raw = json_decode((string)$r['metadata_json'], true);
                $scrobbled = is_array($raw) && is_string($raw['track_name'] ?? null) && $raw['track_name'] !== $r['track_name'] ? $raw['track_name'] : null;
                $gone->execute([$uid, (int)$r['listened_at'], (string)$r['track_name'], $scrobbled, $now]);
            }
            foreach (array_chunk(array_keys($mine), 400) as $chunk) {
                $db->prepare('DELETE FROM listens WHERE user_id = ? AND id IN (' . self::marks($chunk) . ')')->execute(array_merge([$uid], $chunk));
            }
            $result['listens'] = count($mine);
            $result = array_merge($result, self::sweep($db, $uid, array_keys($tracks), array_keys($releases), array_keys($artists)));

            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }

        return $result;
    }

    /**
     * Remove the given tracks, releases and artists that nothing uses any more (the rules above), in that order; a removed track can
     * leave its release and artist unused too. Runs inside the caller's transaction (listen deletes, undoing a merge).
     * @param list<int> $trackIds
     * @param list<int> $releaseIds
     * @param list<int> $artistIds
     * @return array{tracks:int,releases:int,artists:int}
     */
    public static function sweep(PDO $db, int $uid, array $trackIds, array $releaseIds, array $artistIds): array
    {
        $result = ['tracks' => 0, 'releases' => 0, 'artists' => 0];
        $tracks = array_fill_keys(array_map('intval', $trackIds), true);
        $releases = array_fill_keys(array_map('intval', $releaseIds), true);
        $artists = array_fill_keys(array_map('intval', $artistIds), true);
        // 1. tracks
        $trackInfo = $db->prepare('SELECT release_id, artist_id FROM tracks WHERE id = ?');
        foreach (array_keys($tracks) as $tid) {
            if (!self::trackUnused($db, $uid, $tid)) continue;
            $trackInfo->execute([$tid]);
            $t = $trackInfo->fetch();
            if (!$t) continue;
            if ($t['release_id'] !== null) $releases[(int)$t['release_id']] = true;
            if ($t['artist_id'] !== null) $artists[(int)$t['artist_id']] = true;
            self::remove($db, 'tracks', 'track', $tid);
            $result['tracks']++;
        }

        // 2. releases
        $releaseInfo = $db->prepare('SELECT artist_id FROM releases WHERE id = ?');
        foreach (array_keys($releases) as $rid) {
            if (!self::releaseUnused($db, $uid, $rid)) continue;
            $releaseInfo->execute([$rid]);
            $r = $releaseInfo->fetch();
            if (!$r) continue;
            if ($r['artist_id'] !== null) $artists[(int)$r['artist_id']] = true;
            self::remove($db, 'releases', 'release', $rid);
            $result['releases']++;
        }

        // 3. artists
        foreach (array_keys($artists) as $aid) {
            if (!self::artistUnused($db, $aid)) continue;
            self::remove($db, 'artists', 'artist', $aid);
            $result['artists']++;
        }

        return $result;
    }

    /** True when nobody (no account) has any listen of this release. */
    public static function releaseHasNoListens(PDO $db, int $id): bool
    {
        return !self::exists($db, 'SELECT 1 FROM listens WHERE release_id = ? LIMIT 1', [$id]);
    }

    /**
     * Delete a release nobody has listened to (an empty leftover), with its tracks that have no listens either, then its artist when
     * that is not used any more. Everything is checked with the same rules as after deleting listens; anything still referenced is kept.
     * Returns what was removed, or null when the release has listens (nothing is touched then).
     *
     * @return array{tracks:int,releases:int,artists:int}|null
     */
    public static function deleteEmptyRelease(PDO $db, int $uid, int $releaseId): ?array
    {
        if (!self::releaseHasNoListens($db, $releaseId)) return null;
        $result = ['tracks' => 0, 'releases' => 0, 'artists' => 0];
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q = $db->prepare('SELECT artist_id FROM releases WHERE id = ?');
            $q->execute([$releaseId]);
            $rel = $q->fetch();
            if (!$rel) { $db->exec('COMMIT'); return $result; }
            $artists = [];
            if ($rel['artist_id'] !== null) $artists[(int)$rel['artist_id']] = true;
            $q = $db->prepare('SELECT id, artist_id FROM tracks WHERE release_id = ?');
            $q->execute([$releaseId]);
            foreach ($q->fetchAll() as $t) {
                if (!self::trackUnused($db, $uid, (int)$t['id'])) continue;
                if ($t['artist_id'] !== null) $artists[(int)$t['artist_id']] = true;
                self::remove($db, 'tracks', 'track', (int)$t['id']);
                $result['tracks']++;
            }
            // Your own lists for this release go with it (they only matter for a release that exists).
            if (self::releaseUnused($db, $uid, $releaseId)) {
                $db->prepare('DELETE FROM user_release_artists WHERE user_id = ? AND release_id = ?')->execute([$uid, $releaseId]);
                $db->prepare('DELETE FROM user_various_releases WHERE user_id = ? AND release_id = ?')->execute([$uid, $releaseId]);
                $db->prepare('DELETE FROM user_release_defaults WHERE user_id = ? AND release_id = ?')->execute([$uid, $releaseId]);
                self::remove($db, 'releases', 'release', $releaseId);
                $result['releases']++;
                foreach (array_keys($artists) as $aid) {
                    if (!self::artistUnused($db, $aid)) continue;
                    self::remove($db, 'artists', 'artist', $aid);
                    $result['artists']++;
                }
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
        return $result;
    }

    /** Why a release cannot be deleted (empty list = it can). Used to tell the user what keeps it. */
    public static function releaseBlockers(PDO $db, int $uid, int $id): array
    {
        $out = [];
        $q = $db->prepare('SELECT id, name FROM tracks WHERE release_id = ? LIMIT 5');
        $q->execute([$id]);
        foreach ($q->fetchAll() as $t) {
            $n = $db->prepare('SELECT COUNT(*) FROM listens WHERE track_id = ?'); $n->execute([(int)$t['id']]);
            $out[] = 'track "' . $t['name'] . '" (#' . $t['id'] . ') still belongs to it' . ((int)$n->fetchColumn() > 0 ? ' and has listens on another release' : ' (kept: a merge rule or another account uses it)');
        }
        $q = $db->prepare("SELECT user_id, source_id, target_id FROM merge_rules WHERE kind = 'release' AND (source_id = ? OR target_id = ?)");
        $q->execute([$id, $id]);
        foreach ($q->fetchAll() as $r) $out[] = 'a merge rule of account ' . $r['user_id'] . ' links release #' . $r['source_id'] . ' to #' . $r['target_id'];
        if (self::exists($db, 'SELECT 1 FROM release_artwork WHERE release_id = ? LIMIT 1', [$id])) $out[] = 'it has custom artwork';
        if (self::exists($db, 'SELECT 1 FROM user_release_artists WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid])) $out[] = "another account's artist list uses it";
        if (self::exists($db, 'SELECT 1 FROM user_various_releases WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid])) $out[] = 'another account marked it Various Artists';
        if (self::exists($db, 'SELECT 1 FROM user_release_defaults WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid])) $out[] = "another account's default points to it";
        return $out;
    }

    private static function trackUnused(PDO $db, int $uid, int $id): bool
    {
        return !self::exists($db, 'SELECT 1 FROM listens WHERE track_id = ? LIMIT 1', [$id])
            && !self::exists($db, "SELECT 1 FROM merge_rules WHERE kind = 'track' AND (source_id = ? OR target_id = ?) LIMIT 1", [$id, $id])
            && !self::exists($db, 'SELECT 1 FROM user_track_artists WHERE track_id = ? AND user_id <> ? LIMIT 1', [$id, $uid]);
    }

    private static function releaseUnused(PDO $db, int $uid, int $id): bool
    {
        return !self::exists($db, 'SELECT 1 FROM tracks WHERE release_id = ? LIMIT 1', [$id])
            && !self::exists($db, 'SELECT 1 FROM listens WHERE release_id = ? LIMIT 1', [$id])
            && !self::exists($db, "SELECT 1 FROM merge_rules WHERE kind = 'release' AND (source_id = ? OR target_id = ?) LIMIT 1", [$id, $id])
            && !self::exists($db, 'SELECT 1 FROM release_artwork WHERE release_id = ? LIMIT 1', [$id])   // custom artwork is shared work: keep
            && !self::exists($db, 'SELECT 1 FROM user_release_artists WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid])
            && !self::exists($db, 'SELECT 1 FROM user_various_releases WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid])
            && !self::exists($db, 'SELECT 1 FROM user_release_defaults WHERE release_id = ? AND user_id <> ? LIMIT 1', [$id, $uid]);
    }

    private static function artistUnused(PDO $db, int $id): bool
    {
        return !self::exists($db, 'SELECT 1 FROM listens WHERE artist_id = ? LIMIT 1', [$id])
            && !self::exists($db, 'SELECT 1 FROM tracks WHERE artist_id = ? LIMIT 1', [$id])
            && !self::exists($db, 'SELECT 1 FROM releases WHERE artist_id = ? LIMIT 1', [$id])
            && !self::exists($db, "SELECT 1 FROM merge_rules WHERE (kind = 'artist' AND (source_id = ? OR target_id = ?)) OR (kind = 'release_artist' AND target_id = ?) LIMIT 1", [$id, $id, $id])
            && !self::exists($db, 'SELECT 1 FROM user_release_artists WHERE artist_id = ? LIMIT 1', [$id])
            && !self::exists($db, 'SELECT 1 FROM user_track_artists WHERE artist_id = ? LIMIT 1', [$id])
            && ArtistCredits::combinedFor($db, $id) === [];   // not a credited artist of a combined artist ("A & B")
    }

    /** Delete one row of a shared table, and the edited names that pointed at it (ids are never reused). Other links go by cascade. */
    private static function remove(PDO $db, string $table, string $kind, int $id): void
    {
        if (!in_array($table, ['tracks', 'releases', 'artists'], true)) {
            throw new \InvalidArgumentException('Unknown table.');
        }
        $db->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        $db->prepare('DELETE FROM user_names WHERE kind = ? AND entity_id = ?')->execute([$kind, $id]);
    }

    private static function exists(PDO $db, string $sql, array $args): bool
    {
        $q = $db->prepare($sql);
        $q->execute($args);

        return (bool)$q->fetchColumn();
    }

    /** @param list<int> $items */
    private static function marks(array $items): string
    {
        return implode(',', array_fill(0, count($items), '?'));
    }
}
