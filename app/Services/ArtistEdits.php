<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Edit artists moves the listens. A release or a track whose artists the user edited (Edit artists) counts its listens for the
 * artist it was given: listens.artist_id (and artist_name) follow the edit, so plays, charts, artist pages and exports count them
 * for that artist. The release and track rows are not touched (their cover, merges and pages stay), so "Reset to original" only
 * has to give the listens their track's own artist again.
 *
 * Which artist a listen gets, for one user:
 *  1. its track's list (user_track_artists), when it has one artist (two or more are saved as one credited artist, "A & B");
 *  2. otherwise its release's list (user_release_artists), when it has one artist and the release is not Various Artists;
 *  3. otherwise, when the release has no list and is not Various Artists: the release's own artist (releases.artist_id, as
 *     MusicBrainz credits it) when that is a combination ("A & B") the track's artist is a member of: scrobbled as A, counted
 *     for "A & B", as if the user had edited the release;
 *  4. otherwise the artist of its track (tracks.artist_id), as scrobbled.
 * A list of several separate artists (saved before edits moved listens, and not combined) moves nothing.
 */
final class ArtistEdits
{
    /** The artist an edit gives a listen of this track (on this release), or null when no edit applies (the track's own artist). */
    public static function artistFor(PDO $db, int $uid, int $trackId, ?int $releaseId): ?int
    {
        $q = $db->prepare('SELECT artist_id FROM user_track_artists WHERE user_id=? AND track_id=?');
        $q->execute([$uid, $trackId]);
        $list = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($list !== []) return count($list) === 1 ? $list[0] : null;   // the track's own list wins, even one that moves nothing
        if ($releaseId === null || Library::isVarious($db, $uid, $releaseId)) return null;
        $q = $db->prepare('SELECT artist_id FROM user_release_artists WHERE user_id=? AND release_id=?');
        $q->execute([$uid, $releaseId]);
        $list = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($list !== []) return count($list) === 1 ? $list[0] : null;
        $q = $db->prepare('SELECT r.artist_id, t.artist_id FROM releases r, tracks t WHERE r.id=? AND t.id=?');
        $q->execute([$releaseId, $trackId]);
        $row = $q->fetch(PDO::FETCH_NUM);
        $members = [];
        return $row ? self::releaseCredit($db, $uid, $row[0] !== null ? (int)$row[0] : null, $row[1] !== null ? (int)$row[1] : null, $members) : null;
    }

    /**
     * Rule 3 of the class: the release's own artist when it is a combination its track's artist is a member of, else null. A member
     * this user merged into another artist is that other artist.
     *
     * @param array<int,list<int>> $members combination => its members' artist ids, filled as they are read
     */
    private static function releaseCredit(PDO $db, int $uid, ?int $releaseArtist, ?int $trackArtist, array &$members): ?int
    {
        if ($releaseArtist === null || $trackArtist === null || $releaseArtist === $trackArtist) return null;
        if (!isset($members[$releaseArtist])) {
            $ids = [];
            $rows = ArtistCredits::isOff($db, $releaseArtist) ? [] : ArtistCredits::forArtist($db, $releaseArtist);
            if (count($rows) >= 2) {
                foreach ($rows as $r) {
                    $id = ArtistCredits::artistFor($db, (string)$r['name'], $r['mbid'] ?? null, $releaseArtist, !empty($r['locked']));
                    if ($id !== null) $ids[] = Library::alias($db, $uid, 'artist', $id);   // a member this user merged into another
                }
            }
            $members[$releaseArtist] = $ids;
        }
        return in_array($trackArtist, $members[$releaseArtist], true) ? $releaseArtist : null;
    }

    /**
     * Give listens the artist their edits ask for (see the class), and their track's own artist back when no edit applies any more.
     * With no scope: every listen of an edited release or track, or of a release credited to a combination (rule 3), and every
     * listen still under an edit's artist or a combination that nothing explains (moved off an edited release, for example). With
     * a scope: the listens of those releases and tracks only (after editing or resetting them). Run inside the caller's
     * transaction when there is one.
     *
     * @param list<int>|null $releaseIds
     * @param list<int>|null $trackIds
     * @return int listens changed
     */
    public static function sync(PDO $db, int $uid, ?array $releaseIds = null, ?array $trackIds = null): int
    {
        $trackLists = [];
        $q = $db->prepare('SELECT track_id, artist_id FROM user_track_artists WHERE user_id=?');
        $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $a]) $trackLists[(int)$t][] = (int)$a;
        $releaseLists = [];
        $q = $db->prepare('SELECT release_id, artist_id FROM user_release_artists WHERE user_id=?
                           AND release_id NOT IN (SELECT release_id FROM user_various_releases WHERE user_id=?)');
        $q->execute([$uid, $uid]);
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$r, $a]) $releaseLists[(int)$r][] = (int)$a;

        $various = Library::variousSet($db, $uid);

        $cols = 'SELECT l.id, l.track_id, l.release_id, l.artist_id, t.artist_id AS own, r.artist_id AS rel_artist
                 FROM listens l JOIN tracks t ON t.id = l.track_id LEFT JOIN releases r ON r.id = l.release_id WHERE l.user_id = ? AND ';
        $rows = [];
        $add = static function (string $where, array $ids) use ($db, $uid, $cols, &$rows): void {
            foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
                $q = $db->prepare($cols . $where . ' IN (' . implode(',', $chunk) . ')');   // integers only
                $q->execute([$uid]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
            }
        };
        if ($releaseIds === null && $trackIds === null) {
            $add('l.track_id', array_keys($trackLists));
            $add('l.release_id', array_keys($releaseLists));
            // Releases credited to a combination (rule 3), where a listen's track artist differs from the release's.
            $combos = array_map('intval', $db->query('SELECT DISTINCT artist_id FROM artist_credits')->fetchAll(PDO::FETCH_COLUMN));
            if ($combos !== []) {
                $add('l.artist_id IS NOT r.artist_id AND t.artist_id IS NOT r.artist_id AND r.artist_id', $combos);
            }
            // Listens an edit once moved that no edit explains any more: still under an artist of some edit (or a combination),
            // not their track's.
            $edited = array_fill_keys($combos, true);
            foreach ([$trackLists, $releaseLists] as $lists) foreach ($lists as $list) foreach ($list as $a) $edited[$a] = true;
            if ($edited !== []) {
                $add('l.artist_id IS NOT t.artist_id AND l.artist_id', array_keys($edited));
            }
        } else {
            if ($trackIds) $add('l.track_id', $trackIds);
            if ($releaseIds) $add('l.release_id', $releaseIds);
        }

        $moves = [];   // artist id => listen ids
        $members = [];
        foreach ($rows as $id => $r) {
            $tid = (int)$r['track_id'];
            $rid = $r['release_id'] !== null ? (int)$r['release_id'] : null;
            $want = null;
            if (isset($trackLists[$tid])) {
                if (count($trackLists[$tid]) === 1) $want = $trackLists[$tid][0];
            } elseif ($rid !== null && isset($releaseLists[$rid])) {
                if (count($releaseLists[$rid]) === 1) $want = $releaseLists[$rid][0];
            } elseif ($rid !== null && !isset($various[$rid])) {
                $want = self::releaseCredit($db, $uid, $r['rel_artist'] !== null ? (int)$r['rel_artist'] : null, $r['own'] !== null ? (int)$r['own'] : null, $members);
            }
            $want ??= $r['own'] !== null ? (int)$r['own'] : null;
            if ($want !== null && $want !== ($r['artist_id'] !== null ? (int)$r['artist_id'] : null)) $moves[$want][] = $id;
        }
        if ($moves === []) return 0;

        $name = $db->prepare('SELECT name FROM artists WHERE id=?');
        $changed = 0;
        foreach ($moves as $artistId => $ids) {
            $name->execute([$artistId]);
            $raw = $name->fetchColumn();
            if ($raw === false) continue;   // an artist that no longer exists: leave those listens alone
            $label = (string)UserNames::name($db, $uid, 'artist', $artistId, (string)$raw);
            foreach (array_chunk($ids, 500) as $chunk) {
                $u = $db->prepare('UPDATE listens SET artist_id=?, artist_name=? WHERE user_id=? AND id IN (' . implode(',', $chunk) . ')');
                $u->execute([$artistId, $label, $uid]);
                $changed += $u->rowCount();
            }
        }
        return $changed;
    }

    /**
     * The credited artists of an artist changed (ArtistCredits): the releases credited to it (rule 3) are synced for every account
     * that listened to them, since it may have become a combination, or stopped being one, or have other members.
     */
    public static function creditsChanged(PDO $db, int $artistId): void
    {
        $q = $db->prepare('SELECT id FROM releases WHERE artist_id = ?');
        $q->execute([$artistId]);
        $rids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($rids === []) return;
        $changed = 0;
        foreach (array_chunk($rids, 500) as $chunk) {
            foreach ($db->query('SELECT DISTINCT user_id FROM listens WHERE release_id IN (' . implode(',', $chunk) . ')')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                $changed += self::sync($db, (int)$uid, $chunk);
            }
        }
        if ($changed > 0) ResultCache::bump();   // the saved pages counted those listens for another artist
    }

    /**
     * Once, when edits started moving listens: the lists of two or more artists become one credited artist ("A & B", made with
     * Library::combinedArtist), then every listen is synced. A list whose credited artist cannot be made (its name is taken by an
     * artist with other credits) is kept as it is: its listens stay where they are. So is the list of a Various Artists release, which
     * no listen follows: combining it would only make an artist nothing uses.
     *
     * @return array{combined:int,kept:int,listens:int}
     */
    public static function convert(PDO $db, int $uid): array
    {
        $combined = 0;
        $kept = 0;
        $various = Library::variousSet($db, $uid);
        foreach (['release' => ['user_release_artists', 'release_id'], 'track' => ['user_track_artists', 'track_id']] as $kind => [$table, $col]) {
            $q = $db->prepare("SELECT {$col}, artist_id FROM {$table} WHERE user_id=? ORDER BY {$col}, position, artist_id");
            $q->execute([$uid]);
            $lists = [];
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$item, $a]) $lists[(int)$item][] = (int)$a;
            $del = $db->prepare("DELETE FROM {$table} WHERE user_id=? AND {$col}=?");
            $ins = $db->prepare("INSERT INTO {$table} (user_id, {$col}, artist_id, position) VALUES (?,?,?,0)");
            foreach ($lists as $item => $list) {
                if (count($list) < 2 || ($kind === 'release' && isset($various[$item]))) continue;
                try {
                    $one = Library::combinedArtist($db, $list, '');
                } catch (\InvalidArgumentException $e) {
                    $kept++;
                    continue;
                }
                $del->execute([$uid, $item]);
                $ins->execute([$uid, $item, $one]);
                $combined++;
            }
        }
        return ['combined' => $combined, 'kept' => $kept, 'listens' => self::sync($db, $uid)];
    }
}
