<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Resolves what a scrobble refers to (artist, release, track) and applies each user's merge rules.
 *
 * Artists, releases and tracks are shared rows created from scrobble names and are never rewritten by a merge.
 * A merge is stored per user in merge_rules (source_id -> target_id), so other accounts are unaffected and
 * later scrobbles of the merged item keep going to the kept one instead of recreating it.
 */
final class Library {
    /**
     * artist_id is the artist the listen counts for: the edited one (ArtistEdits) when the user edited the artists of the track or
     * release, else track_artist_id, the artist of the track (as scrobbled, after this user's merges and moves).
     * @return array{artist_id:int,release_id:?int,track_id:int,track_artist_id:int,track_artist_name:string,artist_name:string,release_name:?string,track_name:string}
     */
    public static function resolve(PDO $db, int $uid, string $artist, string $track, ?string $release, array $meta = []): array {
        $artistMbid = self::singleArtistMbid($meta);
        // A name the library already has in another case ("SMUV" for "smuv") takes the library's spelling, so one artist,
        // release or track is not split by how a scrobbler capitalised it. Edits and merges still match names exactly.
        $artist = self::librarySpelling($db, 'SELECT name FROM artists WHERE name=? COLLATE NOCASE ORDER BY name=? DESC, id LIMIT 1', [$artist], $artist);
        $srcArtist = self::artist($db, $artist, $uid, $artistMbid);
        $artistLabel = $artist;
        if ($artistMbid !== '') {
            // Found through its MBID: use the row's own spelling, so one artist is not listed under two spellings.
            $artistLabel = self::value($db, 'artists', 'name', $srcArtist) ?? $artist;
        }
        $aid = self::alias($db, $uid, 'artist', $srcArtist);

        $title = ($release !== null && trim($release) !== '') ? $release : null;
        $srcRelease = null; $rid = null;
        if ($title !== null) {
            $title = $release = self::librarySpelling($db, 'SELECT title FROM releases WHERE artist_id=? AND title=? COLLATE NOCASE ORDER BY title=? DESC, id LIMIT 1', [$srcArtist, $title], $title);
            $firstSighting = self::findRelease($db, $title, $srcArtist) === null;
            $srcRelease = self::release($db, $title, $srcArtist, $uid, self::metaMbid($meta));
            $rid = self::alias($db, $uid, 'release', $srcRelease);
            if ($rid === $srcRelease) {
                // A compilation this user marked as Various Artists: the track joins it and keeps its own artist.
                $various = self::variousTarget($db, $uid, $title, $meta, $firstSighting, $srcRelease);
                if ($various !== null) {
                    self::addRule($db, $uid, 'release', $srcRelease, $various);
                    $rid = $various;
                }
            }
            if ($rid !== $srcRelease) {
                // A release this user moved to another artist (Move selected... on an artist page): its scrobbles keep that artist.
                $q = $db->prepare("SELECT target_id FROM merge_rules WHERE user_id=? AND kind='release_artist' AND source_id=?");
                $q->execute([$uid, $srcRelease]);
                $movedTo = $q->fetchColumn();
                if ($movedTo !== false) $aid = (int)$movedTo;
            }
            if ($aid !== $srcArtist && $rid === $srcRelease) {
                // A new release of an artist you merged: it follows its artist.
                $rid = self::release($db, $title, $aid);
                self::addRule($db, $uid, 'release', $srcRelease, $rid);
            }
        }

        $track = self::librarySpelling($db, 'SELECT name FROM tracks WHERE artist_id=? AND release_id IS ? AND name=? COLLATE NOCASE ORDER BY name=? DESC, id LIMIT 1', [$srcArtist, $srcRelease, $track], $track);
        $srcTrack = self::track($db, $track, $srcArtist, $srcRelease);
        $tid = self::alias($db, $uid, 'track', $srcTrack);
        if ($tid === $srcTrack && ($aid !== $srcArtist || $rid !== $srcRelease)) {
            $tid = self::track($db, $track, $aid, $rid);
            self::addRule($db, $uid, 'track', $srcTrack, $tid);
        }
        if ($tid !== $srcTrack) {
            // The track was merged into another one: the listen takes that track's artist and release.
            $q = $db->prepare('SELECT artist_id, release_id FROM tracks WHERE id=?');
            $q->execute([$tid]);
            $t = $q->fetch();
            if ($t) {
                if ($t['artist_id'] !== null) $aid = (int)$t['artist_id'];
                $rid = $t['release_id'] !== null ? (int)$t['release_id'] : null;
            }
        }
        // A track or release whose artists this user edited: the listen counts for the artist of the edit (see ArtistEdits). Its
        // track and release stay the scrobbled ones.
        $trackArtist = $aid;
        $trackArtistName = $aid !== $srcArtist ? self::value($db, 'artists', 'name', $aid) ?? $artist : $artistLabel;
        $aid = ArtistEdits::artistFor($db, $uid, $tid, $rid) ?? $aid;

        return [
            'artist_id' => $aid,
            'release_id' => $rid,
            'track_id' => $tid,
            'track_artist_id' => $trackArtist,
            'track_artist_name' => $trackArtistName,
            'artist_name' => $aid !== $trackArtist ? self::value($db, 'artists', 'name', $aid) ?? $artist : $trackArtistName,
            'release_name' => $rid !== $srcRelease ? ($rid === null ? null : self::value($db, 'releases', 'title', $rid)) : $release,
            'track_name' => $tid !== $srcTrack ? self::value($db, 'tracks', 'name', $tid) ?? $track : $track,
        ];
    }

    /**
     * Store the MBIDs the scrobbler itself sent (no API call): the release MBID on the release, and the artist MBID on the
     * artist when the scrobble names exactly one. Existing MBIDs are never overwritten.
     * @param array{artist_id:int,release_id:?int,track_artist_id?:int,track_artist_name?:string} $ids result of resolve()
     * @param array<string,mixed> $meta track_metadata of the scrobble
     */
    public static function applyScrobbleMbids(PDO $db, array $ids, array $meta): void {
        $nodes = [$meta];
        if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $nodes[] = $meta['additional_info'];

        $release = self::metaMbid($meta);
        if ($release !== '' && $ids['release_id'] !== null && !self::deadReleaseMbid($db, $release)) {
            $db->prepare("UPDATE releases SET mbid=? WHERE id=? AND (mbid IS NULL OR mbid='') AND mbid_locked=0")->execute([$release, $ids['release_id']]);
        }

        $artistMbids = [];
        foreach ($nodes as $n) {
            if (isset($n['artist_mbids']) && is_array($n['artist_mbids'])) {
                foreach ($n['artist_mbids'] as $v) {
                    $m = self::validMbid($v);
                    if ($m !== '') $artistMbids[$m] = true;
                }
                break;
            }
        }
        // The MBIDs name the artist as scrobbled (the track's), not the one an edit gave the listen.
        $artistId = $ids['track_artist_id'] ?? $ids['artist_id'];
        $artistName = $ids['track_artist_name'] ?? $ids['artist_name'];
        if (count($artistMbids) === 1) {
            // never stamp an MBID on a second artist: an MBID names one artist
            $u = $db->prepare("UPDATE artists SET mbid=?, last_error=NULL WHERE id=? AND (mbid IS NULL OR mbid='') AND mbid_locked=0 AND NOT EXISTS (SELECT 1 FROM artists o WHERE o.mbid=? AND o.id<>?)");
            $u->execute([array_key_first($artistMbids), $artistId, array_key_first($artistMbids), $artistId]);
            if ($u->rowCount() > 0) $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$artistId]);
        }
        elseif (count($artistMbids) >= 2) {
            // "A & B" with one MBID per artist: the credited artists are known without asking MusicBrainz.
            ArtistCredits::fromScrobble($db, $artistId, $artistName, array_map('strval', array_keys($artistMbids)));
        }
    }

    /** The release MBID most of this release's listens were scrobbled with (any account), or ''. Free: no API call. */
    public static function scrobbledReleaseMbid(PDO $db, int $releaseId): string {
        if (self::releaseLocked($db, $releaseId)) return '';   // the user deleted this release's MBID
        $q = $db->prepare('SELECT metadata_json FROM listens WHERE release_id=? ORDER BY id DESC LIMIT 20');
        $q->execute([$releaseId]);
        $counts = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $m = self::metaMbid(json_decode((string)$json, true) ?: []);
            if ($m !== '' && !self::deadReleaseMbid($db, $m)) $counts[$m] = ($counts[$m] ?? 0) + 1;
        }
        if (!$counts) return '';
        arsort($counts);
        return (string)array_key_first($counts);
    }

    /** @var array<string,bool> deadReleaseMbid()'s answers in this request */
    private static array $deadMbids = [];

    /** Whether MusicBrainz said it has no release with this MBID (dropReleaseMbid()): a scrobble that carries it is read without it. */
    public static function deadReleaseMbid(PDO $db, string $mbid): bool {
        $mbid = strtolower(trim($mbid));
        if ($mbid === '') return false;
        if (!array_key_exists($mbid, self::$deadMbids)) {
            $q = $db->prepare('SELECT 1 FROM dead_release_mbids WHERE mbid=?');
            $q->execute([$mbid]);
            self::$deadMbids[$mbid] = $q->fetchColumn() !== false;
            $q->closeCursor();
        }
        return self::$deadMbids[$mbid];
    }

    /**
     * MusicBrainz has no release with this MBID (HTTP 404: deleted, or never there): it is kept as dead, so that scrobbles carrying
     * it do not bring it back, and taken off the releases that have it, which are looked up again by their title and artist, as a
     * release scrobbled without an MBID. Its failed fetch goes too. A release whose MBID the user deleted keeps its lock.
     * @return int the releases it was taken off
     */
    public static function dropReleaseMbid(PDO $db, string $mbid): int {
        $mbid = strtolower(trim($mbid));
        if ($mbid === '') return 0;
        $db->prepare('INSERT OR IGNORE INTO dead_release_mbids (mbid, found_at) VALUES (?, ?)')->execute([$mbid, time()]);
        self::$deadMbids[$mbid] = true;
        $q = $db->prepare('SELECT id FROM releases WHERE mbid=? AND mbid_locked=0');
        $q->execute([$mbid]);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            $db->prepare('UPDATE releases SET mbid=NULL, looked_up_at=NULL, last_error=NULL WHERE id=?')->execute([$id]);
            $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$id]);
        }
        $db->prepare('DELETE FROM metadata_jobs WHERE release_mbid=?')->execute([$mbid]);
        return count($ids);
    }

    /** Cover for a track that is playing right now: looked up by names (nothing is created), then by the scrobbled MBID. */
    public static function artworkUrlForNames(PDO $db, int $uid, string $artist, ?string $release, array $meta = []): ?string {
        $rid = null;
        $title = ($release !== null && trim($release) !== '') ? $release : null;
        if ($title !== null) {
            $aid = self::artistIdForName($db, $uid, $artist);
            if ($aid !== null) {
                $q = $db->prepare('SELECT id FROM releases WHERE title=? AND artist_id=? ORDER BY id LIMIT 1');
                $q->execute([$title, (int)$aid]);
                $r = $q->fetchColumn();
                if ($r !== false) $rid = (int)$r;
            }
        }
        $url = self::artworkUrl($db, $uid, $rid, $meta);
        if ($url !== null || $title === null) {
            return $url;
        }

        // The release is not in the library and the scrobble has no usable MBID: use the answer of an earlier MusicBrainz search.
        $q = $db->prepare('SELECT mbid FROM release_lookup_cache WHERE artist_key=? AND title_key=?');
        $q->execute([self::lookupKey($artist), self::lookupKey($title)]);
        $mbid = self::validMbid($q->fetchColumn());

        return ($mbid !== '' && self::hasArtwork($db, $mbid)) ? self::coverUrl($db, $mbid) : null;
    }

    /** Artist names as one list: "A", "A & B", "A, B & C". */
    public static function joinNames(array $names): string {
        $names = array_values(array_map('strval', $names));
        if (count($names) < 3) return implode(' & ', $names);
        return implode(', ', array_slice($names, 0, -1)) . ' & ' . $names[count($names) - 1];
    }

    /**
     * The joining words of credited artists made in the app, as joinNames() writes them: ", " between the first ones, " & " before
     * the last, nothing after it.
     * @param list<array<string,mixed>> $parts
     * @return list<array<string,mixed>>
     */
    public static function listJoins(array $parts): array {
        $parts = array_values($parts);
        $n = count($parts);
        foreach ($parts as $i => $p) $parts[$i]['join'] = $i === $n - 1 ? '' : ($i === $n - 2 ? ' & ' : ', ');
        return $parts;
    }

    /** Normalised key for matching an artist or release name across scrobbles. */
    public static function lookupKey(string $value): string
    {
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /** The release MBID carried by a scrobble's metadata, or ''. */
    public static function releaseMbidFrom(array $meta): string
    {
        return self::metaMbid($meta);
    }

    /* ------------------------------------------------------------------ artists that share a name */

    /**
     * The artist row a scrobble belongs to. Artists may share a name (each has its own row, MBID, releases and tracks), so:
     *   1. an artist MBID carried by the scrobble picks the row that has that MBID;
     *   2. otherwise the name picks the user's chosen row for that name (user_artist_defaults), else the oldest row with that name;
     *   3. a name that no row has yet creates a row.
     * A scrobble never splits an artist by itself: an MBID that no row has is just stored on the row the name picks.
     */
    public static function artist(PDO $db, string $name, int $uid = 0, string $mbid = ''): int {
        if ($mbid !== '') {
            $q = $db->prepare('SELECT id FROM artists WHERE mbid=? ORDER BY id LIMIT 1');
            $q->execute([$mbid]);
            $id = $q->fetchColumn();
            if ($id !== false) return (int)$id;
        }
        $id = self::artistIdForName($db, $uid, $name);
        if ($id !== null) return $id;
        $db->prepare('INSERT INTO artists (name) VALUES (?)')->execute([$name]);
        return (int)$db->lastInsertId();
    }

    /** The artist a name-only scrobble goes to for this user (their chosen default, else the oldest artist with that name), or null. */
    public static function artistIdForName(PDO $db, int $uid, string $name): ?int {
        if ($uid > 0) {
            $q = $db->prepare('SELECT d.artist_id FROM user_artist_defaults d JOIN artists a ON a.id = d.artist_id WHERE d.user_id=? AND d.name=?');
            $q->execute([$uid, $name]);
            $id = $q->fetchColumn();
            if ($id !== false) return (int)$id;
        }
        $q = $db->prepare('SELECT id FROM artists WHERE name=? ORDER BY id LIMIT 1');
        $q->execute([$name]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /** For artists that share their name with another one: how to tell them apart ("MB 1a2b3c4d" or "no MBID"). id => hint */
    public static function artistHints(PDO $db, array $artistIds): array {
        $artistIds = array_values(array_unique(array_filter(array_map('intval', $artistIds), static fn(int $v): bool => $v > 0)));
        if ($artistIds === []) return [];
        $q = $db->prepare('SELECT a.id, a.mbid, (SELECT COUNT(*) FROM artists b WHERE b.name = a.name) AS same FROM artists a WHERE a.id IN (' . implode(',', array_fill(0, count($artistIds), '?')) . ')');
        $q->execute($artistIds);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            if ((int)$r['same'] > 1) {
                $m = self::validMbid($r['mbid'] ?? '');
                $out[(int)$r['id']] = $m !== '' ? 'MB ' . substr($m, 0, 8) : 'no MBID';
            }
        }
        return $out;
    }

    /** The one artist MBID a scrobble carries (artist_mbids), or ''. */
    private static function singleArtistMbid(array $meta): string {
        $nodes = [$meta];
        if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $nodes[] = $meta['additional_info'];
        foreach ($nodes as $n) {
            if (isset($n['artist_mbids']) && is_array($n['artist_mbids'])) {
                $found = [];
                foreach ($n['artist_mbids'] as $v) {
                    $m = self::validMbid($v);
                    if ($m !== '') $found[$m] = true;
                }
                return count($found) === 1 ? (string)array_key_first($found) : '';
            }
        }
        return '';
    }

    /** A release whose MBID the user deleted by hand: scrobbles and lookups must not put one back (see index.php, /release/{id}/mbid). */
    private static function releaseLocked(PDO $db, int $releaseId): bool {
        static $memo = [];
        if (!array_key_exists($releaseId, $memo)) {
            $q = $db->prepare('SELECT mbid_locked FROM releases WHERE id=?');
            $q->execute([$releaseId]);
            $memo[$releaseId] = (int)$q->fetchColumn() === 1;
        }
        return $memo[$releaseId];
    }

    /**
     * The release row a scrobble belongs to. Releases may share a title (two different "Nervosas" by "Nervosas"): each has its own row,
     * MBID and tracks. A release MBID carried by the scrobble picks the row (of that title and artist) that has it; otherwise the row the
     * user chose for that title (user_release_defaults), else the oldest. A scrobble never splits a release by itself.
     */
    public static function release(PDO $db, string $title, int $artistId, int $uid = 0, string $mbid = ''): int {
        $id = self::releaseIdFor($db, $uid, $title, $artistId, $mbid);
        if ($id !== null) return $id;
        $db->prepare('INSERT INTO releases (title, artist_id) VALUES (?,?)')->execute([$title, $artistId]);
        return (int)$db->lastInsertId();
    }

    /** Which existing release row a title + artist (+ MBID) goes to for this user, or null when there is none yet. */
    public static function releaseIdFor(PDO $db, int $uid, string $title, int $artistId, string $mbid = ''): ?int {
        if ($mbid !== '') {
            $q = $db->prepare('SELECT id FROM releases WHERE title=? AND artist_id=? AND mbid=? ORDER BY id LIMIT 1');
            $q->execute([$title, $artistId, $mbid]);
            $id = $q->fetchColumn();
            if ($id !== false) return (int)$id;
        }
        if ($uid > 0) {
            $q = $db->prepare('SELECT d.release_id FROM user_release_defaults d JOIN releases r ON r.id = d.release_id WHERE d.user_id=? AND d.artist_id=? AND d.title=?');
            $q->execute([$uid, $artistId, $title]);
            $id = $q->fetchColumn();
            if ($id !== false) return (int)$id;
        }
        $q = $db->prepare('SELECT id FROM releases WHERE title=? AND artist_id=? ORDER BY id LIMIT 1');
        $q->execute([$title, $artistId]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /** For releases that share title and artist with another release: how to tell them apart ("MB 1a2b3c4d · #12", "no MBID · #13"). */
    public static function releaseHints(PDO $db, array $releaseIds): array {
        $releaseIds = array_values(array_unique(array_filter(array_map('intval', $releaseIds), static fn(int $v): bool => $v > 0)));
        if ($releaseIds === []) return [];
        $q = $db->prepare('SELECT r.id, r.mbid, (SELECT COUNT(*) FROM releases b WHERE b.title = r.title AND b.artist_id IS r.artist_id) AS same FROM releases r WHERE r.id IN (' . implode(',', array_fill(0, count($releaseIds), '?')) . ')');
        $q->execute($releaseIds);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            if ((int)$r['same'] > 1) {
                $m = self::validMbid($r['mbid'] ?? '');
                $out[(int)$r['id']] = ($m !== '' ? 'MB ' . substr($m, 0, 8) : \App\I18n::text('no MBID')) . ' · #' . (int)$r['id'];
            }
        }
        return $out;
    }

    public static function track(PDO $db, string $name, int $artistId, ?int $releaseId): int {
        $q = $db->prepare('SELECT id FROM tracks WHERE name=? AND artist_id=? AND ' . ($releaseId !== null ? 'release_id=?' : 'release_id IS NULL'));
        $q->execute($releaseId !== null ? [$name, $artistId, $releaseId] : [$name, $artistId]);
        $id = $q->fetchColumn();
        if ($id !== false) return (int)$id;
        $db->prepare('INSERT INTO tracks (name, artist_id, release_id) VALUES (?,?,?)')->execute([$name, $artistId, $releaseId]);
        return (int)$db->lastInsertId();
    }

    /** Follow this user's merge rules from $id to the item it was merged into (or $id itself). */
    public static function alias(PDO $db, int $uid, string $kind, int $id): int {
        $q = $db->prepare('SELECT target_id FROM merge_rules WHERE user_id=? AND kind=? AND source_id=?');
        for ($hops = 0; $hops < 10; $hops++) {
            $q->execute([$uid, $kind, $id]);
            $target = $q->fetchColumn();
            if ($target === false || (int)$target === $id) return $id;
            $id = (int)$target;
        }
        return $id;
    }

    public static function addRule(PDO $db, int $uid, string $kind, int $source, int $target): void {
        if ($source === $target) return;
        $db->prepare('INSERT INTO merge_rules (user_id, kind, source_id, target_id) VALUES (?,?,?,?)
                      ON CONFLICT(user_id, kind, source_id) DO UPDATE SET target_id=excluded.target_id')
           ->execute([$uid, $kind, $source, $target]);
    }

    /**
     * While a merge runs (Merger::merge), the rules retarget() re-aims: [kind, source, old target, new target]. Undoing the merge
     * points them back (MergeUndo). Null when no merge is being recorded.
     * @var list<array{0:string,1:int,2:int,3:int}>|null
     */
    public static ?array $journal = null;

    /** $from was merged into $to: add that rule and re-aim every rule that pointed at $from. */
    public static function retarget(PDO $db, int $uid, string $kind, int $from, int $to): void {
        if ($from === $to) return;
        if (self::$journal !== null) {
            $q = $db->prepare('SELECT source_id FROM merge_rules WHERE user_id=? AND kind=? AND target_id=?');
            $q->execute([$uid, $kind, $from]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $src) self::$journal[] = [$kind, (int)$src, $from, $to];
        }
        $db->prepare('UPDATE merge_rules SET target_id=? WHERE user_id=? AND kind=? AND target_id=?')->execute([$to, $uid, $kind, $from]);
        self::addRule($db, $uid, $kind, $from, $to);
        if ($kind === 'track') self::moveTrackArtists($db, $uid, $from, $to);   // keep the user's artist list of a merged track
    }

    /**
     * Cover for a listen. It follows the RELEASE the listen belongs to (after merges), not the MBID the scrobbler happened to send,
     * so every listen of a merged release shows the same artwork. The listen's own MBID ($meta) is only a fallback.
     * @param array<string,mixed> $meta decoded metadata_json of the listen (optional)
     */
    public static function artworkUrl(PDO $db, int $uid, ?int $releaseId, array $meta = []): ?string {
        static $byRelease = [];
        $mbid = null;
        $locked = false;
        if ($releaseId !== null && $releaseId > 0) {
            $rid = self::alias($db, $uid, 'release', $releaseId);
            $locked = self::releaseLocked($db, $rid);   // a listen still pointing at a merged-away release

            // Artwork added by hand always wins over the MusicBrainz cover (also the merged-away release's own, if the kept one has none).
            $custom = self::customArtworkUrl($db, $rid);
            if ($custom === null && $rid !== $releaseId) {
                $custom = self::customArtworkUrl($db, $releaseId);
            }
            if ($custom !== null) {
                return $custom;
            }

            $key = $uid . ':' . $rid;
            if (!array_key_exists($key, $byRelease)) $byRelease[$key] = self::releaseArtworkMbid($db, $uid, $rid);
            $mbid = $byRelease[$key];
        }
        if ($mbid === null && !$locked) {
            $own = self::metaMbid($meta);
            if ($own !== '' && self::hasArtwork($db, $own)) $mbid = $own;
        }
        return $mbid === null ? null : self::coverUrl($db, $mbid);
    }

    /**
     * Address of a downloaded cover, with its version (?v=, from when it was fetched): a cover fetched again gets a new address, so
     * browsers may keep each one for a year without asking again (see the /artwork/ route).
     */
    private static function coverUrl(PDO $db, string $mbid): string {
        self::hasArtwork($db, $mbid);
        return '/artwork/' . $mbid . '?v=' . self::$coverVersions[$mbid];
    }

    /** The version of a cover in its address: when its release was fetched, in base 36. */
    public static function coverVersion(mixed $fetchedAt): string {
        return base_convert((string)(int)$fetchedAt, 10, 36);
    }

    /** URL of the artwork added by hand for a release, or null. */
    private static function customArtworkUrl(PDO $db, int $releaseId): ?string
    {
        static $memo = [];

        if (!array_key_exists($releaseId, $memo)) {
            $q = $db->prepare('SELECT hash FROM release_artwork WHERE release_id = ?');
            $q->execute([$releaseId]);
            $hash = $q->fetchColumn();
            $memo[$releaseId] = $hash === false ? null : Artwork::url($releaseId, (string)$hash);
        }

        return $memo[$releaseId];
    }

    /** The MBID whose cached cover represents a release: its own MBID first, then the most common one among its listens. */
    private static function releaseArtworkMbid(PDO $db, int $uid, int $rid): ?string {
        $q = $db->prepare('SELECT mbid FROM releases WHERE id=?');
        $q->execute([$rid]);
        $own = self::validMbid($q->fetchColumn());
        if ($own !== '' && self::hasArtwork($db, $own)) return $own;
        if ($own === '' && self::releaseLocked($db, $rid)) return null;

        $q = $db->prepare('SELECT metadata_json FROM listens WHERE user_id=? AND release_id=? ORDER BY listened_at DESC LIMIT 40');
        $q->execute([$uid, $rid]);
        $counts = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $m = self::metaMbid(json_decode((string)$json, true) ?: []);
            if ($m !== '') $counts[$m] = ($counts[$m] ?? 0) + 1;
        }
        arsort($counts);
        foreach (array_keys($counts) as $m) {
            if (self::hasArtwork($db, (string)$m)) return (string)$m;
        }
        return null;
    }

    /** Whether this artist can be picked by this user: they listened to it, or they credited it on a release or track by hand. */
    public static function artistUsable(PDO $db, int $uid, int $artistId): bool {
        $q = $db->prepare('SELECT 1 FROM listens WHERE user_id=? AND artist_id=? LIMIT 1');
        $q->execute([$uid, $artistId]);
        if ($q->fetchColumn()) return true;
        $q = $db->prepare('SELECT 1 FROM user_release_artists WHERE user_id=? AND artist_id=? UNION SELECT 1 FROM user_track_artists WHERE user_id=? AND artist_id=? LIMIT 1');
        $q->execute([$uid, $artistId, $uid, $artistId]);
        return (bool)$q->fetchColumn();
    }

    /**
     * An artist chosen by name and optional MBID in the artists modal (it may not be in the database yet):
     *   with an MBID: the artist that has it; else the one unlabeled artist of that name (it gets the MBID); else a NEW artist;
     *   without an MBID: the artist the name picks (the user's default, else the oldest), or a new one.
     */
    public static function artistFromEntry(PDO $db, int $uid, string $name, string $mbid): int {
        if ($mbid === '') return self::artist($db, $name, $uid, '');
        $q = $db->prepare('SELECT id FROM artists WHERE mbid=? ORDER BY id LIMIT 1');
        $q->execute([$mbid]);
        $id = $q->fetchColumn();
        if ($id !== false) return (int)$id;

        $q = $db->prepare('SELECT id, mbid, mbid_locked FROM artists WHERE name=? ORDER BY id');
        $q->execute([$name]);
        $same = $q->fetchAll();
        if (count($same) === 1 && trim((string)$same[0]['mbid']) === '' && (int)$same[0]['mbid_locked'] === 0) {
            $db->prepare('UPDATE artists SET mbid=?, last_error=NULL WHERE id=?')->execute([$mbid, (int)$same[0]['id']]);
            return (int)$same[0]['id'];
        }
        $db->prepare('INSERT INTO artists (name, mbid) VALUES (?, ?)')->execute([$name, $mbid]);
        return (int)$db->lastInsertId();
    }

    /* ------------------------------------------------------------------ artist column of listens */

    /**
     * Adds 'artists' to listen rows (keys artist_id, artist_name, release_id, track_id): every artist to show in the artist column.
     * The artists of the track if the user edited them, else those of the release if the user edited them (not for a Various Artists
     * release, whose tracks have their own artists), else the artist the listen was scrobbled with.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function withArtistLists(PDO $db, int $uid, array $rows): array {
        $tids = [];
        $rids = [];
        foreach ($rows as $r) {
            if (!empty($r['track_id'])) $tids[(int)$r['track_id']] = true;
            if (!empty($r['release_id'])) $rids[(int)$r['release_id']] = true;
        }
        $byTrack = self::explicitLists($db, $uid, 'user_track_artists', 'track_id', array_keys($tids));
        $byRelease = self::explicitLists($db, $uid, 'user_release_artists', 'release_id', array_keys($rids));
        $various = $byRelease !== [] ? self::variousSet($db, $uid) : [];

        foreach ($rows as &$r) {
            $tid = !empty($r['track_id']) ? (int)$r['track_id'] : 0;
            $rid = !empty($r['release_id']) ? (int)$r['release_id'] : 0;
            if ($tid > 0 && isset($byTrack[$tid])) {
                $list = $byTrack[$tid];
            } elseif ($rid > 0 && isset($byRelease[$rid]) && !isset($various[$rid])) {
                $list = $byRelease[$rid];
            } else {
                $list = [['id' => !empty($r['artist_id']) ? (int)$r['artist_id'] : 0, 'name' => (string)($r['artist_name'] ?? '')]];
            }
            $r['artists'] = $list;
        }
        unset($r);

        return $rows;
    }

    /** @return array<int,list<array{id:int,name:string}>> the user's hand-made artist lists, by track id or release id */
    private static function explicitLists(PDO $db, int $uid, string $table, string $column, array $ids): array {
        if ($ids === [] || !in_array([$table, $column], [['user_track_artists', 'track_id'], ['user_release_artists', 'release_id']], true)) return [];
        $q = $db->prepare("SELECT u.{$column} AS k, a.id, a.name FROM {$table} u JOIN artists a ON a.id=u.artist_id WHERE u.user_id=? AND u.{$column} IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY u.{$column}, u.position, a.id");
        $q->execute(array_merge([$uid], array_map('intval', $ids)));
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $out[(int)$r['k']][] = ['id' => (int)$r['id'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['id'], (string)$r['name'])];
        }
        return $out;
    }

    /**
     * One credited artist ("A & B") made of existing artists, independently of any import: the artists themselves, their pages and their
     * other releases are not touched. An artist of that exact name is reused (it gets these credits when it has none); otherwise a new
     * artist is created. Its credits are the given artists (names and MBIDs), so the combination also shows on each of their pages
     * ("Credited releases").
     *
     * @param list<int> $memberIds in order
     * @throws \InvalidArgumentException when the name is unusable or already taken by an artist with other credits
     */
    public static function combinedArtist(PDO $db, array $memberIds, string $name): int {
        $ids = [];
        foreach ($memberIds as $v) {
            $v = (int)$v;
            if ($v > 0 && !in_array($v, $ids, true)) $ids[] = $v;
        }
        if (count($ids) < 2) throw new \InvalidArgumentException('A credited artist combines at least two artists.');

        $q = $db->prepare('SELECT id, name, mbid FROM artists WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute($ids);
        $rows = [];
        foreach ($q->fetchAll() as $r) $rows[(int)$r['id']] = $r;
        $parts = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) throw new \InvalidArgumentException('One of the artists does not exist any more.');
            $m = self::validMbid($rows[$id]['mbid'] ?? '');
            $parts[] = ['name' => (string)$rows[$id]['name'], 'join' => ' & ', 'mbid' => $m !== '' ? $m : null];
        }
        $parts = self::listJoins($parts);   // "A, B & C"

        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') $name = self::joinNames(array_column($parts, 'name'));
        if (mb_strlen($name, 'UTF-8') > 255) throw new \InvalidArgumentException('The name is too long (255 characters at most).');
        foreach ($parts as $p) {
            if (self::lookupKey($p['name']) === self::lookupKey($name)) {
                // A member would credit itself. Its real name may differ from the one shown (a rename only changes the label).
                throw new \InvalidArgumentException('One of the chosen artists is itself named "' . $p['name'] . '" (artist #' . $ids[array_search($p, $parts, true)]
                    . '), so the credited artist cannot take that name. Choose another name for it.');
            }
        }

        // Case aside ("Wun Two" / "wun two"): the same name and the same members is the same credited artist, often the one scrobbled.
        $q = $db->prepare('SELECT id FROM artists WHERE name=? COLLATE NOCASE ORDER BY name=? DESC, id');
        $q->execute([$name, $name]);
        $same = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        $want = array_map(static fn(array $p): string => self::lookupKey($p['name']), $parts);
        sort($want);
        foreach ($same as $cid) {
            $credits = ArtistCredits::forArtist($db, $cid);
            if ($credits === []) {
                ArtistCredits::saveManual($db, $cid, $parts);   // an artist of that name without credits yet (maybe scrobbled that way)
                return $cid;
            }
            $have = array_map(static fn(array $c): string => self::lookupKey((string)$c['name']), $credits);
            sort($have);
            if ($have === $want) return $cid;
        }
        if ($same !== []) {
            throw new \InvalidArgumentException('An artist named "' . $name . '" already exists with other credited artists. Choose another name.');
        }

        $db->prepare("INSERT INTO artists (name, mbid) VALUES (?, '')")->execute([$name]);   // '' = nothing to look up: it is a combination
        $id = (int)$db->lastInsertId();
        ArtistCredits::saveManual($db, $id, $parts);
        return $id;
    }

    /* ------------------------------------------------------------------ track artists (per user) */

    /**
     * The artists of tracks in this user's library: an explicit list (user_track_artists) when the user edited it, otherwise the
     * track's own artist. The list labels the track and decides on whose artist page it appears; it is independent of the
     * artists of the release and never changes tracks.artist_id. Its listens count for its artist (ArtistEdits sets listens.artist_id).
     *
     * @param list<int> $trackIds
     * @return array<int,list<array{id:int,name:string}>> track id => artists in order
     */
    public static function trackArtists(PDO $db, int $uid, array $trackIds): array {
        $trackIds = array_values(array_unique(array_filter(array_map('intval', $trackIds), static fn(int $v): bool => $v > 0)));
        if ($trackIds === []) return [];

        $in = implode(',', array_fill(0, count($trackIds), '?'));
        $q = $db->prepare("SELECT u.track_id, a.id, a.name FROM user_track_artists u JOIN artists a ON a.id=u.artist_id WHERE u.user_id=? AND u.track_id IN ({$in}) ORDER BY u.track_id, u.position, a.id");
        $q->execute(array_merge([$uid], $trackIds));
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $out[(int)$r['track_id']][] = ['id' => (int)$r['id'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['id'], (string)$r['name'])];
        }

        $rest = array_values(array_diff($trackIds, array_keys($out)));
        if ($rest !== []) {
            $in = implode(',', array_fill(0, count($rest), '?'));
            $q = $db->prepare("SELECT t.id AS tid, a.id, a.name FROM tracks t JOIN artists a ON a.id=t.artist_id WHERE t.id IN ({$in})");
            $q->execute($rest);
            foreach ($q->fetchAll() as $r) {
                $out[(int)$r['tid']] = [['id' => (int)$r['id'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['id'], (string)$r['name'])]];
            }
        }
        return $out;
    }

    /** @return list<int> the explicit artist list of a track, or [] when it uses its own artist */
    public static function explicitTrackArtistIds(PDO $db, int $uid, int $trackId): array {
        $q = $db->prepare('SELECT artist_id FROM user_track_artists WHERE user_id=? AND track_id=? ORDER BY position, artist_id');
        $q->execute([$uid, $trackId]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Set ('set') or extend ('add') the artists of tracks, for this user. A list equal to a track's own artist is stored as
     * "default" (no rows). The release of the track and its artists are not touched.
     *
     * @param list<int> $trackIds
     * @param list<int> $artistIds
     * @return int tracks changed
     */
    public static function setTrackArtists(PDO $db, int $uid, array $trackIds, array $artistIds, string $mode = 'set'): int {
        $chosen = [];
        foreach ($artistIds as $v) {
            $v = (int)$v;
            if ($v > 0 && !in_array($v, $chosen, true)) $chosen[] = $v;
        }
        $trackIds = array_values(array_unique(array_filter(array_map('intval', $trackIds), static fn(int $v): bool => $v > 0)));
        if ($chosen === [] || $trackIds === []) return 0;

        $current = $mode === 'add' ? self::trackArtists($db, $uid, $trackIds) : [];
        $own = $db->prepare('SELECT artist_id FROM tracks WHERE id=?');
        $del = $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND track_id=?');
        $ins = $db->prepare('INSERT INTO user_track_artists (user_id, track_id, artist_id, position) VALUES (?,?,?,?)');

        $changed = 0;
        $db->beginTransaction();
        try {
            foreach ($trackIds as $tid) {
                $own->execute([$tid]);
                $o = $own->fetchColumn();
                if ($o === false) continue;   // unknown track
                $o = $o === null ? 0 : (int)$o;

                $ids = $chosen;
                if ($mode === 'add') {
                    $ids = array_column($current[$tid] ?? [], 'id');
                    foreach ($chosen as $c) if (!in_array($c, $ids, true)) $ids[] = $c;
                }
                $del->execute([$uid, $tid]);
                if ($ids !== [$o]) {
                    foreach ($ids as $position => $artistId) $ins->execute([$uid, $tid, $artistId, $position]);
                }
                $changed++;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $changed;
    }

    /** @param list<int> $trackIds */
    public static function resetTrackArtists(PDO $db, int $uid, array $trackIds): void {
        $del = $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND track_id=?');
        foreach ($trackIds as $tid) $del->execute([$uid, (int)$tid]);
    }

    /**
     * Tracks whose artists the user edited: what to print instead of the track's own artist ("A & B"; artist_id is set only for a
     * single artist, so it can be linked). Tracks with their default artist are not in the result.
     *
     * @param list<int>|null $only restrict to these track ids
     * @return array<int,array{label:string,artist_id:?int}>
     */
    public static function trackLabels(PDO $db, int $uid, ?array $only = null): array {
        if ($only === []) return [];
        $filter = '';
        $args = [$uid];
        if ($only !== null) {
            $filter = ' AND u.track_id IN (' . implode(',', array_fill(0, count($only), '?')) . ')';
            $args = array_merge($args, array_map('intval', $only));
        }
        $q = $db->prepare("SELECT u.track_id, a.id AS aid, a.name FROM user_track_artists u JOIN artists a ON a.id=u.artist_id WHERE u.user_id=?{$filter} ORDER BY u.track_id, u.position, a.id");
        $q->execute($args);
        $by = [];
        foreach ($q->fetchAll() as $r) {
            $by[(int)$r['track_id']][] = ['id' => (int)$r['aid'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['aid'], (string)$r['name'])];
        }
        $labels = [];
        foreach ($by as $tid => $list) {
            $labels[$tid] = ['label' => self::joinNames(array_column($list, 'name')), 'artist_id' => count($list) === 1 ? $list[0]['id'] : null];
        }
        return $labels;
    }

    /** A merged track takes over the artist list of the one it is merged into, unless that one has a list of its own. */
    private static function moveTrackArtists(PDO $db, int $uid, int $from, int $to): void {
        $q = $db->prepare('SELECT COUNT(*) FROM user_track_artists WHERE user_id=? AND track_id=?');
        $q->execute([$uid, $to]);
        if ((int)$q->fetchColumn() === 0) {
            $db->prepare('UPDATE user_track_artists SET track_id=? WHERE user_id=? AND track_id=?')->execute([$to, $uid, $from]);
        } else {
            $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND track_id=?')->execute([$uid, $from]);
        }
    }

    /**
     * A release or track re-created under another id by an artist merge or a move (it is the same item, now filed elsewhere) keeps what
     * the user set on it: its name, and for a release its artist list (a track's list is moved by retarget). What the new row already
     * has wins. Not for a merge of two items: there the kept one keeps its own.
     */
    public static function carryOver(PDO $db, int $uid, string $kind, int $from, int $to): void {
        if ($from === $to) return;
        $db->prepare('INSERT OR IGNORE INTO user_names (user_id, kind, entity_id, name) SELECT user_id, kind, ?, name FROM user_names WHERE user_id=? AND kind=? AND entity_id=?')
           ->execute([$to, $uid, $kind, $from]);
        UserNames::forget($uid);
        if ($kind === 'release') self::moveReleaseArtists($db, $uid, $from, $to);
    }

    /** The release re-created under another artist takes over the user's artist list of the old one, unless it has a list of its own. */
    public static function moveReleaseArtists(PDO $db, int $uid, int $from, int $to): void {
        $q = $db->prepare('SELECT COUNT(*) FROM user_release_artists WHERE user_id=? AND release_id=?');
        $q->execute([$uid, $to]);
        if ((int)$q->fetchColumn() === 0) {
            $db->prepare('UPDATE user_release_artists SET release_id=? WHERE user_id=? AND release_id=?')->execute([$to, $uid, $from]);
        } else {
            $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND release_id=?')->execute([$uid, $from]);
        }
    }

    /* ------------------------------------------------------------------ release artists (per user) */

    /**
     * The artists a release is credited to in this user's library. By default that is the release's own artist (releases.artist_id);
     * the user can replace it with an explicit list (user_release_artists). The list labels the release and fills discographies, and
     * its listens count for its artist (ArtistEdits sets listens.artist_id); tracks.artist_id is never touched. A Various Artists
     * release ignores it.
     *
     * @return list<int> the explicit list in order, or [] when the release uses its default artist
     */
    public static function explicitArtistIds(PDO $db, int $uid, int $releaseId): array {
        $q = $db->prepare('SELECT artist_id FROM user_release_artists WHERE user_id=? AND release_id=? ORDER BY position, artist_id');
        $q->execute([$uid, $releaseId]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array{id:int,name:string,mbid:string}> the release's artists for this user (names with the user's own edits) */
    public static function releaseArtists(PDO $db, int $uid, int $releaseId): array {
        $q = $db->prepare('SELECT a.id, a.name, a.mbid FROM user_release_artists u JOIN artists a ON a.id=u.artist_id WHERE u.user_id=? AND u.release_id=? ORDER BY u.position, a.id');
        $q->execute([$uid, $releaseId]);
        $rows = $q->fetchAll();
        if ($rows === []) {
            $q = $db->prepare('SELECT a.id, a.name, a.mbid FROM releases r JOIN artists a ON a.id=r.artist_id WHERE r.id=?');
            $q->execute([$releaseId]);
            $rows = $q->fetchAll();
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['id'], (string)$r['name']), 'mbid' => (string)($r['mbid'] ?? '')];
        }
        return $out;
    }

    /**
     * Replace the release's artists. A list equal to the release's own artist is stored as "default" (no rows), unless tracks of
     * the release were scrobbled under another artist (MusicBrainz credits "A & B", the scrobbles say A): then it is an edit, so
     * that its listens count for that artist too (ArtistEdits).
     */
    public static function setReleaseArtists(PDO $db, int $uid, int $releaseId, array $artistIds): void {
        $ids = [];
        foreach ($artistIds as $v) {
            $v = (int)$v;
            if ($v > 0 && !in_array($v, $ids, true)) $ids[] = $v;
        }
        $q = $db->prepare('SELECT artist_id FROM releases WHERE id=?');
        $q->execute([$releaseId]);
        $own = $q->fetchColumn();
        $own = ($own === false || $own === null) ? 0 : (int)$own;

        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND release_id=?')->execute([$uid, $releaseId]);
            $store = $ids !== [$own];
            if (!$store) {
                $other = $db->prepare('SELECT 1 FROM listens l JOIN tracks t ON t.id = l.track_id WHERE l.user_id=? AND l.release_id=? AND t.artist_id IS NOT ? LIMIT 1');
                $other->execute([$uid, $releaseId, $own]);
                $store = $other->fetchColumn() !== false;
            }
            if ($store) {
                $ins = $db->prepare('INSERT INTO user_release_artists (user_id, release_id, artist_id, position) VALUES (?,?,?,?)');
                foreach ($ids as $position => $artistId) $ins->execute([$uid, $releaseId, $artistId, $position]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function resetReleaseArtists(PDO $db, int $uid, int $releaseId): void {
        $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND release_id=?')->execute([$uid, $releaseId]);
    }

    /**
     * What to print instead of the release's own artist, for releases whose credit differs from it: "Various Artists", or the
     * names of a hand-made artist list ("A & B"; artist_id is set only when the list has one artist, so it can be linked).
     * Various Artists wins over a list. Releases that use their default artist are not in the result.
     *
     * @param list<int>|null $only restrict to these release ids
     * @return array<int,array{label:string,artist_id:?int}>
     */
    public static function releaseLabels(PDO $db, int $uid, ?array $only = null): array {
        if ($only === []) return [];
        $filter = '';
        $args = [$uid];
        if ($only !== null) {
            $filter = ' AND u.release_id IN (' . implode(',', array_fill(0, count($only), '?')) . ')';
            $args = array_merge($args, array_map('intval', $only));
        }
        $q = $db->prepare("SELECT u.release_id, a.id AS aid, a.name FROM user_release_artists u JOIN artists a ON a.id=u.artist_id WHERE u.user_id=?{$filter} ORDER BY u.release_id, u.position, a.id");
        $q->execute($args);
        $byRelease = [];
        foreach ($q->fetchAll() as $r) {
            $byRelease[(int)$r['release_id']][] = ['id' => (int)$r['aid'], 'name' => (string)UserNames::name($db, $uid, 'artist', (int)$r['aid'], (string)$r['name'])];
        }
        $labels = [];
        foreach ($byRelease as $rid => $list) {
            $labels[$rid] = ['label' => self::joinNames(array_column($list, 'name')), 'artist_id' => count($list) === 1 ? $list[0]['id'] : null];
        }
        foreach (array_keys(self::variousSet($db, $uid)) as $rid) {
            if ($only === null || in_array($rid, $only, true)) $labels[$rid] = ['label' => self::VARIOUS_LABEL, 'artist_id' => null];
        }
        return $labels;
    }

    /** Releases of the user's library matching the typed words; the releases of $artistId come first. For the assign picker. */
    public static function searchReleases(PDO $db, int $uid, string $query, ?int $artistId = null): array {
        $cond = '';
        $params = [$artistId ?? 0, $uid];
        foreach (array_slice(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $token) {
            $cond .= " AND l.release_name LIKE ? ESCAPE '\\'";
            $params[] = '%' . addcslashes($token, '%_\\') . '%';
        }
        $q = $db->prepare("SELECT l.release_id AS id, MAX(l.release_name) AS label, COUNT(*) AS plays, SUM(CASE WHEN l.artist_id = ? THEN 1 ELSE 0 END) AS mine
                           FROM listens l WHERE l.user_id = ? AND l.release_id IS NOT NULL{$cond}
                           GROUP BY l.release_id ORDER BY mine DESC, plays DESC, label LIMIT 12");
        $q->execute($params);
        $rows = $q->fetchAll();
        if ($rows === []) return [];

        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $labels = self::releaseLabels($db, $uid, $ids);
        $hints = self::releaseHints($db, $ids);   // releases that share a title are told apart by MBID
        $p = $db->prepare('SELECT r.id AS rid, a.id AS aid, a.name FROM releases r LEFT JOIN artists a ON a.id=r.artist_id WHERE r.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $p->execute($ids);
        $own = [];
        foreach ($p->fetchAll() as $r) {
            $own[(int)$r['rid']] = $r['aid'] === null ? '' : (string)UserNames::name($db, $uid, 'artist', (int)$r['aid'], (string)$r['name']);
        }

        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $sub = $labels[$id]['label'] ?? ($own[$id] ?? '');
            if (isset($hints[$id])) $sub = ($sub !== '' ? $sub . ' · ' : '') . $hints[$id];
            $out[] = ['id' => $id, 'label' => (string)$r['label'], 'sub' => $sub, 'plays' => (int)$r['plays'], 'art' => self::artworkUrl($db, $uid, $id)];
        }
        return $out;
    }

    /** Artists of the user's library matching the typed words (a combined credit shows who it combines). For the edit-artists picker. */
    public static function searchArtists(PDO $db, int $uid, string $query): array {
        $cond = '';
        $params = [$uid];
        foreach (array_slice(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $token) {
            $cond .= " AND l.artist_name LIKE ? ESCAPE '\\'";
            $params[] = '%' . addcslashes($token, '%_\\') . '%';
        }
        $q = $db->prepare("SELECT l.artist_id AS id, MAX(l.artist_name) AS name, COUNT(*) AS plays FROM listens l
                           WHERE l.user_id = ? AND l.artist_id IS NOT NULL{$cond} GROUP BY l.artist_id ORDER BY plays DESC, name LIMIT 10");
        $q->execute($params);
        $rows = $q->fetchAll();

        // Artists created by hand (no listens of their own yet) that this user credited on a release or a track.
        $have = [];
        foreach ($rows as $r) $have[(int)$r['id']] = true;
        $condMade = '';
        $paramsMade = [$uid, $uid];
        foreach (array_slice(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $token) {
            $condMade .= " AND a.name LIKE ? ESCAPE '\\'";
            $paramsMade[] = '%' . addcslashes($token, '%_\\') . '%';
        }
        $made = $db->prepare('SELECT a.id, a.name FROM artists a WHERE a.id IN (SELECT artist_id FROM user_release_artists WHERE user_id=? UNION SELECT artist_id FROM user_track_artists WHERE user_id=?)' . $condMade . ' ORDER BY a.name LIMIT 10');
        $made->execute($paramsMade);
        foreach ($made->fetchAll() as $r) {
            if (!isset($have[(int)$r['id']])) $rows[] = ['id' => $r['id'], 'name' => $r['name'], 'plays' => 0];
        }
        if ($rows === []) return [];

        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $c = $db->prepare('SELECT artist_id, name FROM artist_credits WHERE artist_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY artist_id, position');
        $c->execute($ids);
        $credits = [];
        foreach ($c->fetchAll() as $r) $credits[(int)$r['artist_id']][] = (string)$r['name'];

        $hints = self::artistHints($db, $ids);   // artists that share a name are told apart by MBID
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $sub = implode(' + ', $credits[$id] ?? []);
            if (isset($hints[$id])) $sub = ($sub !== '' ? $sub . ' · ' : '') . $hints[$id];
            $out[] = ['id' => $id, 'name' => (string)$r['name'], 'sub' => $sub, 'plays' => (int)$r['plays']];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ Various Artists releases */

    /** Shown instead of an artist name for a release the user marked as Various Artists. */
    public const VARIOUS_LABEL = 'Various Artists';

    /**
     * The flag is per user (like merges), so the shared `releases` rows are never touched and other accounts that listened to the
     * same row keep seeing it under its artist. Tracks of a Various Artists release keep their own artist (tracks.artist_id and
     * listens.artist_id are not changed).
     */
    public static function isVarious(PDO $db, int $uid, int $releaseId): bool {
        $q = $db->prepare('SELECT 1 FROM user_various_releases WHERE user_id=? AND release_id=?');
        $q->execute([$uid, $releaseId]);
        return (bool)$q->fetchColumn();
    }

    /** @return array<int,true> release ids this user marked as Various Artists */
    /**
     * WHERE clause of the listen search (listening history ?q=), with its parameters. A listen matches by track, by release, or by
     * artist as the history shows it: the artists credited to its track, else to its release (unless Various Artists), else the
     * artist it was scrobbled under; credited artists by the user's own name for them. The few edited tracks and releases are read
     * first, so each listen is tested against fixed id lists (no lookup per listen), and every column read is in idx_listens_search.
     * @return array{0:string,1:list<mixed>}
     */
    public static function searchCondition(PDO $db, int $uid, string $search): array {
        $u = (int)$uid;
        // Invisible characters (zero-width spaces...) are ignored: the listens' names have none (see Database), a pasted term may.
        $search = self::visible($search);
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $ids = static function (string $sql, array $args = []) use ($db): string {
            $q = $db->prepare($sql);
            $q->execute($args);
            $list = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            return $list === [] ? '0' : implode(',', $list);
        };
        $notVarious = "NOT IN (SELECT release_id FROM user_various_releases WHERE user_id=$u)";
        $named = "COALESCE((SELECT n.name FROM user_names n WHERE n.user_id=$u AND n.kind='artist' AND n.entity_id=a.id), a.name) LIKE ? ESCAPE '\\'";
        $editedTracks = $ids("SELECT DISTINCT track_id FROM user_track_artists WHERE user_id=$u");
        $editedReleases = $ids("SELECT DISTINCT release_id FROM user_release_artists WHERE user_id=$u AND release_id $notVarious");
        $tracks = $ids("SELECT DISTINCT x.track_id FROM user_track_artists x JOIN artists a ON a.id=x.artist_id WHERE x.user_id=$u AND $named", [$like]);
        $releases = $ids("SELECT DISTINCT y.release_id FROM user_release_artists y JOIN artists a ON a.id=y.artist_id WHERE y.user_id=$u AND y.release_id $notVarious AND $named", [$like]);
        $where = "user_id = ? AND (track_name LIKE ? ESCAPE '\\' OR release_name LIKE ? ESCAPE '\\'
            OR track_id IN ($tracks)
            OR (release_id IN ($releases) AND COALESCE(track_id, 0) NOT IN ($editedTracks))
            OR (artist_name LIKE ? ESCAPE '\\' AND COALESCE(track_id, 0) NOT IN ($editedTracks) AND COALESCE(release_id, 0) NOT IN ($editedReleases)))";
        return [$where, [$u, $like, $like, $like]];
    }
    /** The text without invisible characters: zero-width spaces and joiners, word joiner, BOM. */
    public static function visible(string $s): string {
        return preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $s) ?? $s;
    }

    public static function variousSet(PDO $db, int $uid): array {
        $q = $db->prepare('SELECT release_id FROM user_various_releases WHERE user_id=?');
        $q->execute([$uid]);
        $set = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $set[(int)$id] = true;
        return $set;
    }

    public static function setVarious(PDO $db, int $uid, int $releaseId, bool $on): void {
        if ($on) {
            $db->prepare('INSERT OR IGNORE INTO user_various_releases (user_id, release_id) VALUES (?,?)')->execute([$uid, $releaseId]);
        } else {
            $db->prepare('DELETE FROM user_various_releases WHERE user_id=? AND release_id=?')->execute([$uid, $releaseId]);
        }
    }

    private static function findRelease(PDO $db, string $title, int $artistId): ?int {
        $q = $db->prepare('SELECT id FROM releases WHERE title=? AND artist_id=?');
        $q->execute([$title, $artistId]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * The user's Various Artists release a scrobble belongs to, or null. Matched by the release MBID the scrobble carries (always
     * safe: an MBID names exactly one release), or by exact title when this artist is seen with that title for the first time
     * (so an artist's own release that happens to share a title with a compilation is never pulled in).
     */
    private static function variousTarget(PDO $db, int $uid, string $title, array $meta, bool $firstSighting, int $own): ?int {
        $find = static function (string $sql, string $value) use ($db, $uid): ?int {
            $q = $db->prepare($sql);
            $q->execute([$uid, $value]);
            $id = $q->fetchColumn();
            return $id === false ? null : self::alias($db, $uid, 'release', (int)$id);
        };
        $mbid = self::metaMbid($meta);
        $id = null;
        if ($mbid !== '') {
            $id = $find('SELECT r.id FROM user_various_releases v JOIN releases r ON r.id=v.release_id WHERE v.user_id=? AND r.mbid=? ORDER BY r.id LIMIT 1', $mbid);
        }
        if ($id === null && $firstSighting) {
            $id = $find('SELECT r.id FROM user_various_releases v JOIN releases r ON r.id=v.release_id WHERE v.user_id=? AND r.title=? ORDER BY r.id LIMIT 1', $title);
        }
        return ($id !== null && $id !== $own) ? $id : null;
    }

    private static function metaMbid(array $meta): string {
        $candidates = [$meta];
        if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $candidates[] = $meta['additional_info'];
        foreach ($candidates as $c) {
            foreach (['release_mbid', 'release_mbid_id'] as $key) {
                if (isset($c[$key]) && is_string($c[$key]) && self::validMbid($c[$key]) !== '') return self::validMbid($c[$key]);
            }
        }
        return '';
    }

    private static function validMbid(mixed $value): string {
        $m = strtolower(trim((string)$value));
        return preg_match('/^[a-f0-9-]{36}$/', $m) ? $m : '';
    }

    /** @var array<string,string|false> each cover asked for: its version (coverVersion()), false when it has none */
    private static array $coverVersions = [];

    private static function hasArtwork(PDO $db, string $mbid): bool {
        if (!array_key_exists($mbid, self::$coverVersions)) {
            $q = $db->prepare("SELECT fetched_at FROM release_cache WHERE release_mbid=? AND artwork_file IS NOT NULL AND artwork_file <> ''");
            $q->execute([$mbid]);
            $row = $q->fetch(PDO::FETCH_NUM);
            self::$coverVersions[$mbid] = $row === false ? false : self::coverVersion($row[0]);
        }
        return self::$coverVersions[$mbid] !== false;
    }

    /** The spelling a row already has for a name that matches it but for case (ASCII), else the name as given. $params ends with the name. */
    private static function librarySpelling(PDO $db, string $sql, array $params, string $name): string {
        $q = $db->prepare($sql);
        $q->execute([...$params, $name]);
        $v = $q->fetchColumn();
        return is_string($v) && $v !== '' ? $v : $name;
    }

    private static function value(PDO $db, string $table, string $col, int $id): ?string {
        if (!in_array($table . '.' . $col, ['artists.name', 'releases.title', 'tracks.name'], true)) return null;
        $q = $db->prepare("SELECT {$col} FROM {$table} WHERE id=?");
        $q->execute([$id]);
        $v = $q->fetchColumn();
        return $v === false || $v === null ? null : (string)$v;
    }
}
