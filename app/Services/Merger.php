<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Merges two artists, releases ("releases") or tracks, per user.
 *
 * Merging B into A means: this user's children of B are reassigned to A (artist: releases, tracks and listens;
 * release: tracks and listens; track: listens) and B no longer shows up in this user's library. The merge is
 * remembered in merge_rules (see Library) so later scrobbles of B go to A too, and other accounts are untouched.
 * The denormalised names stored on listens (artist_name, release_name, track_name) follow the kept item,
 * because the history and stats pages group by them.
 */
final class Merger {
    public const KINDS = ['artist', 'release', 'track'];

    /** @return ?array{id:int,label:string,sub:string,artist_id:int} */
    public static function find(PDO $db, string $kind, int $id): ?array {
        if ($kind === 'artist') {
            $q = $db->prepare('SELECT id, name FROM artists WHERE id=?');
            $q->execute([$id]);
            $r = $q->fetch();
            return $r ? ['id' => (int)$r['id'], 'label' => (string)$r['name'], 'sub' => '', 'artist_id' => (int)$r['id']] : null;
        }
        if ($kind === 'release') {
            $q = $db->prepare('SELECT r.id, r.title, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id=r.artist_id WHERE r.id=?');
            $q->execute([$id]);
            $r = $q->fetch();
            return $r ? ['id' => (int)$r['id'], 'label' => (string)($r['title'] ?? 'Unknown release'), 'sub' => (string)($r['artist_name'] ?? ''), 'artist_id' => (int)($r['artist_id'] ?? 0)] : null;
        }
        if ($kind === 'track') {
            $q = $db->prepare('SELECT t.id, t.name, t.artist_id, a.name AS artist_name, r.title AS release_title FROM tracks t LEFT JOIN artists a ON a.id=t.artist_id LEFT JOIN releases r ON r.id=t.release_id WHERE t.id=?');
            $q->execute([$id]);
            $r = $q->fetch();
            return $r ? ['id' => (int)$r['id'], 'label' => (string)$r['name'], 'sub' => self::subline($r['artist_name'] ?? null, $r['release_title'] ?? null), 'artist_id' => (int)($r['artist_id'] ?? 0)] : null;
        }
        throw new InvalidArgumentException('Unknown kind.');
    }

    /** Whether this user has listened to the item (search and merge are limited to the user's own library). */
    /**
     * True when nothing uses this artist row, for any account: no listen, track or release, no credit, no edit, rename, default or
     * merge rule. Such a row is left over (a credited artist whose credits were removed or hidden): its MBID may go to another artist.
     */
    public static function artistUnused(PDO $db, int $id): bool {
        foreach (['listens', 'tracks', 'releases', 'artist_credits', 'user_track_artists', 'user_release_artists', 'user_artist_defaults', 'user_release_defaults'] as $table) {
            $q = $db->prepare('SELECT 1 FROM ' . $table . ' WHERE artist_id = ? LIMIT 1');
            $q->execute([$id]);
            if ($q->fetchColumn() !== false) return false;
        }
        $q = $db->prepare("SELECT 1 FROM merge_rules WHERE kind = 'artist' AND (source_id = ? OR target_id = ?) LIMIT 1");
        $q->execute([$id, $id]);
        if ($q->fetchColumn() !== false) return false;
        $q = $db->prepare("SELECT 1 FROM user_names WHERE kind = 'artist' AND entity_id = ? LIMIT 1");
        $q->execute([$id]);
        return $q->fetchColumn() === false;
    }

    /**
     * Make an artist MBID free for artist $aid. Another artist holding it gives it up when nothing uses it (artistUnused) or when it
     * was merged into $aid (a merge rule, for any account, leading to $aid): that row only stands for $aid now. Returns the id of
     * an artist that still holds it (a real duplicate: merge them), or null when $aid may take it.
     */
    public static function freeMbid(PDO $db, string $mbid, int $aid): ?int {
        $q = $db->prepare('SELECT id FROM artists WHERE mbid=? AND id<>? ORDER BY id');
        $q->execute([$mbid, $aid]);
        $holders = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        foreach ($holders as $holder) {
            if (self::artistUnused($db, $holder)) {
                $db->prepare('UPDATE artists SET mbid=NULL WHERE id=?')->execute([$holder]);
            } elseif (self::mergedInto($db, $holder, $aid)) {
                // '' = looked up, nothing: the workers do not search the merged-away row again.
                $db->prepare("UPDATE artists SET mbid='' WHERE id=?")->execute([$holder]);
            } else {
                return $holder;
            }
        }
        return null;
    }

    /** True when an artist merge rule (any account) leads from $source to $target, directly or through other merges. */
    public static function mergedInto(PDO $db, int $source, int $target): bool {
        $q = $db->prepare("SELECT target_id FROM merge_rules WHERE kind='artist' AND source_id=?");
        $seen = [];
        $todo = [$source];
        while ($todo !== [] && count($seen) < 50) {
            $id = array_pop($todo);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $q->execute([$id]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) {
                if ((int)$t === $target) return true;
                $todo[] = (int)$t;
            }
        }
        return false;
    }

    public static function inLibrary(PDO $db, int $uid, string $kind, int $id): bool {
        $col = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind] ?? null;
        if ($col === null) return false;
        $q = $db->prepare("SELECT 1 FROM listens WHERE user_id=? AND {$col}=? LIMIT 1");
        $q->execute([$uid, $id]);
        if ($q->fetchColumn()) return true;
        if ($kind !== 'artist') return false;
        // An artist this user credited by an edit (a credited artist made by hand) is theirs too, listens of its own or not.
        $q = $db->prepare('SELECT 1 FROM user_track_artists WHERE user_id=? AND artist_id=? UNION ALL SELECT 1 FROM user_release_artists WHERE user_id=? AND artist_id=? LIMIT 1');
        $q->execute([$uid, $id, $uid, $id]);
        if ($q->fetchColumn()) return true;
        // So is an artist heard only as part of a combination ("A & B") this user listened to.
        $q = $db->prepare('SELECT 1 FROM artists a WHERE a.id=? AND ' . self::memberOfHeard($uid));
        $q->execute([$id]);
        return (bool)$q->fetchColumn();
    }

    /**
     * SQL condition on artist alias "a": it is part of a combination ("A & B") the user has listens of, matched as on the artist
     * page (ArtistCredits::combinedFor, the same rule): by MBID, or by name when the artist or the credit has no MBID (a credit
     * without one counts only if it is not locked, unless the artist has none either).
     */
    private static function memberOfHeard(int $uid): string {
        $u = (int)$uid;
        return "EXISTS (SELECT 1 FROM artist_credits c WHERE c.artist_id<>a.id
                    AND ((COALESCE(a.mbid, '')<>'' AND c.mbid=a.mbid)
                         OR (c.name=a.name COLLATE NOCASE AND ((COALESCE(c.mbid, '')='' AND (c.locked=0 OR COALESCE(a.mbid, '')='')) OR COALESCE(a.mbid, '')='')))
                    AND EXISTS (SELECT 1 FROM listens l2 WHERE l2.artist_id=c.artist_id AND l2.user_id=$u))";
    }

    /**
     * The user's listens of the combinations ("A & B") an artist is part of (ArtistCredits::combinedFor): the credited plays its
     * page shows when it has no listens of its own (a listen whose track or release was credited to another artist by hand is on
     * that artist, so it is not counted).
     */
    private static function comboPlays(PDO $db, int $uid, int $artistId): int {
        $ids = array_map(static fn(array $c): int => (int)$c['id'], ArtistCredits::combinedFor($db, $artistId));
        if ($ids === []) return 0;
        $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id=? AND artist_id IN (' . implode(',', $ids) . ')');   // integers only
        $q->execute([$uid]);
        return (int)$q->fetchColumn();
    }

    /**
     * Per release, for the merge window's warning: the artists the user set on it by hand (Edit artists; '' when none, or when it is
     * Various Artists, whose list is ignored) and the artists it counts for (that list, else the release's own artist), each as one
     * text ("A, B"). A merge drops the merged release's list (the kept release keeps its own), so the window warns when it differs.
     *
     * @param list<int> $ids
     * @return array<int,array{edit:string,artists:string}>
     */
    public static function releaseEdits(PDO $db, int $uid, array $ids): array {
        $various = Library::variousSet($db, $uid);
        $out = [];
        $q = $db->prepare('SELECT 1 FROM user_release_artists WHERE user_id=? AND release_id=? LIMIT 1');
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $q->execute([$uid, $id]);
            $edited = $q->fetchColumn() !== false && !isset($various[$id]);
            $names = implode(', ', array_column(Library::releaseArtists($db, $uid, $id), 'name'));
            $out[$id] = ['edit' => $edited ? $names : '', 'artists' => $names];
        }
        return $out;
    }

    /** Canonical page URL of an item, or null if it no longer exists. */
    public static function url(PDO $db, string $kind, int $id, ?int $uid = null): ?string {
        if ($kind === 'label') {
            $l = Labels::find($db, $id);
            return $l === null ? null : \label_href($id, (string)$l['name']);
        }
        if ($kind === 'artist') {
            $q = $db->prepare('SELECT name FROM artists WHERE id=?');
            $q->execute([$id]);
            $n = $q->fetchColumn();
            return $n === false ? null : \purl('/artist/' . $id . slug_tail((string)$n));
        }
        if ($kind === 'release') {
            $q = $db->prepare('SELECT r.title, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id=r.artist_id WHERE r.id=?');
            $q->execute([$id]);
            $r = $q->fetch();
            if (!$r) return null;
            $prefix = $uid !== null && Library::isVarious($db, $uid, $id) ? '0-various-artists' : (int)($r['artist_id'] ?? 0) . slug_tail($r['artist_name'] ?? '');
            return \purl('/release/' . $prefix . '/' . $id . slug_tail($r['title'] ?? ''));
        }
        $q = $db->prepare('SELECT t.name, t.artist_id, t.release_id, a.name AS artist_name, r.title AS release_title FROM tracks t LEFT JOIN artists a ON a.id=t.artist_id LEFT JOIN releases r ON r.id=t.release_id WHERE t.id=?');
        $q->execute([$id]);
        $r = $q->fetch();
        return $r ? \purl('/track/' . (int)($r['artist_id'] ?? 0) . slug_tail($r['artist_name'] ?? '') . '/' . (int)($r['release_id'] ?? 0) . slug_tail($r['release_title'] ?? '') . '/' . $id . slug_tail($r['name'])) : null;
    }

    /**
     * Candidates to merge with the current item, from the user's own library.
     * With an empty query the search runs on the current item's own name, so close matches are shown straight away.
     * @return list<array{id:int,label:string,sub:string,plays:int,art:?string}>
     */
    public static function search(PDO $db, int $uid, string $kind, int $currentId, string $query, int $limit = 10): array {
        $cur = self::find($db, $kind, $currentId);
        if (!$cur) return [];
        $query = trim($query);
        $explicit = $query !== '';
        $term = $explicit ? $query : $cur['label'];

        // Names are matched as the user sees them: their own rename first, else the shared name.
        $u = (int)$uid;
        $col = ['artist' => 'COALESCE(un.name, a.name)', 'release' => 'COALESCE(un.name, r.title)', 'track' => 'COALESCE(un.name, t.name)'][$kind];
        [$cond, $params] = self::condition($col, $term, $explicit);
        // Before the 300 most played are kept, the names that contain the whole term come first: a same-named item with few plays
        // must not be cut off by many more played ones that only share a word ("Underground", "World" for "Underground World").
        $whole = "(instr(lower($col), lower(?)) > 0)";

        if ($kind === 'artist') {
            $sql = "SELECT a.id AS id, COALESCE(un.name, a.name) AS label, NULL AS artist_name, NULL AS release_title, a.id AS artist_id, COUNT(l.id) AS plays
                    FROM artists a JOIN listens l ON l.artist_id=a.id AND l.user_id=$u
                    LEFT JOIN user_names un ON un.user_id=$u AND un.kind='artist' AND un.entity_id=a.id
                    WHERE a.id<>? AND ($cond) GROUP BY a.id ORDER BY $whole DESC, plays DESC LIMIT 300";
        } elseif ($kind === 'release') {
            $sql = "SELECT r.id AS id, COALESCE(un.name, r.title, 'Unknown release') AS label, a.name AS artist_name, NULL AS release_title, COALESCE(r.artist_id,0) AS artist_id, COUNT(l.id) AS plays
                    FROM releases r JOIN listens l ON l.release_id=r.id AND l.user_id=$u LEFT JOIN artists a ON a.id=r.artist_id
                    LEFT JOIN user_names un ON un.user_id=$u AND un.kind='release' AND un.entity_id=r.id
                    WHERE r.id<>? AND ($cond) GROUP BY r.id ORDER BY $whole DESC, plays DESC LIMIT 300";
        } else {
            $sql = "SELECT t.id AS id, COALESCE(un.name, t.name) AS label, a.name AS artist_name, r.title AS release_title, COALESCE(t.artist_id,0) AS artist_id, COUNT(l.id) AS plays
                    FROM tracks t JOIN listens l ON l.track_id=t.id AND l.user_id=$u LEFT JOIN artists a ON a.id=t.artist_id LEFT JOIN releases r ON r.id=t.release_id
                    LEFT JOIN user_names un ON un.user_id=$u AND un.kind='track' AND un.entity_id=t.id
                    WHERE t.id<>? AND ($cond) GROUP BY t.id ORDER BY $whole DESC, plays DESC LIMIT 300";
        }
        $q = $db->prepare($sql);
        $q->execute(array_merge([$currentId], $params, [$term]));
        $rows = $q->fetchAll();
        if ($kind === 'artist') {
            // Artists this user credited by an edit that have no listens of their own (a credited artist made by hand) can be merged too.
            $have = array_flip(array_map(static fn(array $r): int => (int)$r['id'], $rows));
            $made = $db->prepare("SELECT a.id AS id, COALESCE(un.name, a.name) AS label, NULL AS artist_name, NULL AS release_title, a.id AS artist_id, 0 AS plays, 1 AS made
                FROM artists a LEFT JOIN user_names un ON un.user_id=$u AND un.kind='artist' AND un.entity_id=a.id
                WHERE a.id IN (SELECT artist_id FROM user_track_artists WHERE user_id=$u UNION SELECT artist_id FROM user_release_artists WHERE user_id=$u)
                  AND NOT EXISTS (SELECT 1 FROM listens l WHERE l.artist_id=a.id AND l.user_id=$u) AND a.id<>? AND ($cond) LIMIT 50");
            $made->execute(array_merge([$currentId], $params));
            foreach ($made->fetchAll() as $r) if (!isset($have[(int)$r['id']])) { $rows[] = $r; $have[(int)$r['id']] = true; }
            // Artists heard only as part of combinations ("A & B") the user listened to, with no listens of their own, can be merged
            // too: they have an artist page listing those plays (a duplicate of an artist, met only as a member, is found this way).
            // Members are matched as on the artist page (memberOfHeard()).
            $only = $db->prepare("SELECT a.id AS id, COALESCE(un.name, a.name) AS label, NULL AS artist_name, NULL AS release_title, a.id AS artist_id, 0 AS plays, 1 AS made
                FROM artists a LEFT JOIN user_names un ON un.user_id=$u AND un.kind='artist' AND un.entity_id=a.id
                WHERE a.id<>? AND ($cond)
                  AND NOT EXISTS (SELECT 1 FROM listens l WHERE l.artist_id=a.id AND l.user_id=$u)
                  AND NOT EXISTS (SELECT 1 FROM merge_rules m WHERE m.user_id=$u AND m.kind='artist' AND m.source_id=a.id)
                  AND " . self::memberOfHeard($uid) . "
                LIMIT 50");
            $only->execute(array_merge([$currentId], $params));
            foreach ($only->fetchAll() as $r) if (!isset($have[(int)$r['id']])) $rows[] = $r;
            // Only listens still credited to the artist count: an artist whose every listen was credited to other artists is left out.
            $away = self::creditedAway($db, $uid);
            $rows = array_values(array_filter(array_map(static function (array $row) use ($away): array {
                $row['plays'] = (int)$row['plays'] - ($away[(int)$row['id']] ?? 0);
                return $row;
            }, $rows), static fn(array $row): bool => $row['plays'] > 0 || !empty($row['made'])));
        }

        $want = self::norm($term);
        $labels = $kind === 'release' ? Library::releaseLabels($db, $uid) : [];
        $scored = [];
        foreach ($rows as $row) {
            $have = self::norm((string)$row['label']);
            $score = self::similarity($want, $have);
            if ($explicit && $want !== '' && str_contains($have, $want)) $score += 100;   // typed text found in the name: always first
            if ($kind !== 'artist' && $cur['artist_id'] > 0 && (int)$row['artist_id'] === $cur['artist_id']) $score += 5;   // same artist
            $scored[] = [
                'score' => $score,
                'item' => [
                    'id' => (int)$row['id'],
                    'label' => (string)$row['label'],
                    'sub' => $kind === 'artist' ? '' : ($kind === 'release' ? (isset($labels[(int)$row['id']]) ? $labels[(int)$row['id']]['label'] : (string)($row['artist_name'] ?? '')) : self::subline($row['artist_name'] ?? null, $row['release_title'] ?? null)),
                    'plays' => (int)$row['plays'],
                ],
            ];
        }
        usort($scored, static fn(array $x, array $y): int => $y['score'] <=> $x['score'] ?: $y['item']['plays'] <=> $x['item']['plays']);
        // Artwork is only looked up for the ten rows that are actually shown.
        $top = array_slice($scored, 0, $limit);
        // Artists that share a name are told apart by their MBID.
        $hints = $kind === 'artist' ? Library::artistHints($db, array_map(static fn(array $s): int => $s['item']['id'], $top)) : [];
        $relHints = $kind === 'release' ? Library::releaseHints($db, array_map(static fn(array $s): int => $s['item']['id'], $top)) : [];
        $edits = $kind === 'release' ? self::releaseEdits($db, $uid, array_map(static fn(array $s): int => $s['item']['id'], $top)) : [];   // the window's warning
        return array_map(static function (array $s) use ($db, $uid, $kind, $hints, $relHints, $edits): array {
            $item = $s['item'];
            if (isset($hints[$item['id']])) $item['sub'] = $hints[$item['id']];
            if (isset($relHints[$item['id']])) $item['sub'] = ($item['sub'] !== '' ? $item['sub'] . ' · ' : '') . $relHints[$item['id']];
            $item['art'] = self::artworkUrl($db, $uid, $kind, $item['id']);
            if (isset($edits[$item['id']])) $item += $edits[$item['id']];
            // An artist with no listens of its own shows the plays its page lists instead: those of the combinations it is part of.
            if ($kind === 'artist' && $item['plays'] === 0) $item['credited'] = self::comboPlays($db, $uid, $item['id']);
            $item['label'] = (string)UserNames::name($db, $uid, $kind, $item['id'], $item['label']);
            return $item;
        }, $top);
    }

    /**
     * Per artist, how many of the user's listens scrobbled under it are credited to other artists: listens of a track whose
     * artist list the user edited without that artist, or else of a release (not Various Artists) whose list they edited without it.
     * Read from the edited tracks and releases only, which are few, so no listen outside them is looked at.
     * @return array<int,int> artist id => listens
     */
    public static function creditedAway(PDO $db, int $uid): array {
        $u = (int)$uid;
        // Driven from the edits (CROSS JOIN keeps that order in SQLite): otherwise GROUP BY makes it scan every listen by artist.
        $queries = [
            "SELECT l.artist_id, COUNT(*) AS n FROM (SELECT DISTINCT track_id FROM user_track_artists WHERE user_id=$u) e
             CROSS JOIN listens l ON l.user_id=$u AND l.track_id=e.track_id
             WHERE NOT EXISTS (SELECT 1 FROM user_track_artists x WHERE x.user_id=$u AND x.track_id=l.track_id AND x.artist_id=l.artist_id)
             GROUP BY l.artist_id",
            "SELECT l.artist_id, COUNT(*) AS n FROM (SELECT DISTINCT release_id FROM user_release_artists WHERE user_id=$u) e
             CROSS JOIN listens l ON l.user_id=$u AND l.release_id=e.release_id
             WHERE l.release_id NOT IN (SELECT release_id FROM user_various_releases WHERE user_id=$u)
               AND COALESCE(l.track_id, 0) NOT IN (SELECT track_id FROM user_track_artists WHERE user_id=$u)
               AND NOT EXISTS (SELECT 1 FROM user_release_artists y WHERE y.user_id=$u AND y.release_id=l.release_id AND y.artist_id=l.artist_id)
             GROUP BY l.artist_id",
        ];
        $out = [];
        foreach ($queries as $sql) {
            foreach ($db->query($sql)->fetchAll() as $r) {
                if ($r['artist_id'] !== null) $out[(int)$r['artist_id']] = ($out[(int)$r['artist_id']] ?? 0) + (int)$r['n'];
            }
        }
        return $out;
    }

    /**
     * Artists nobody sees: every listen of theirs is credited to other artists (by track or release edits, for every account that
     * has some), or they have no listens at all, and no edit credits them. The metadata jobs leave them alone. Kept until a
     * change is made (or 10 minutes).
     * @return list<int>
     */
    public static function hiddenArtistIds(PDO $db): array {
        return ResultCache::remember($db, 0, 'hidden-artists', static function () use ($db): array {
            $credited = array_flip(array_map('intval', $db->query('SELECT artist_id FROM user_track_artists UNION SELECT artist_id FROM user_release_artists')->fetchAll(PDO::FETCH_COLUMN)));
            $hidden = [];
            foreach ($db->query('SELECT a.id FROM artists a WHERE NOT EXISTS (SELECT 1 FROM listens l WHERE l.artist_id = a.id)')->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if (!isset($credited[(int)$id])) $hidden[(int)$id] = true;
            }
            $away = [];
            foreach ($db->query('SELECT user_id FROM user_track_artists UNION SELECT user_id FROM user_release_artists')->fetchAll(PDO::FETCH_COLUMN) as $u) {
                $away[(int)$u] = self::creditedAway($db, (int)$u);
            }
            $q = $db->prepare('SELECT user_id, COUNT(*) FROM listens WHERE artist_id = ? GROUP BY user_id');
            foreach (array_unique(array_merge(...array_map('array_keys', array_values($away ?: [[]])))) as $aid) {
                if (isset($credited[$aid])) continue;
                $q->execute([$aid]);
                $all = true;
                foreach ($q->fetchAll(PDO::FETCH_NUM) as [$u, $n]) {
                    if (($away[(int)$u][$aid] ?? 0) < (int)$n) { $all = false; break; }
                }
                if ($all) $hidden[$aid] = true;
            }
            $ids = array_keys($hidden);
            sort($ids);
            return $ids;
        }, 600);
    }

    /** SQL condition: $column is not one of hiddenArtistIds() (an inline list of integers). */
    public static function notHiddenSql(PDO $db, string $column): string {
        $ids = self::hiddenArtistIds($db);
        return $ids === [] ? '1' : $column . ' NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    /** Cover URL of a release or track (the same cover the history and overview pages show), or null. Artists have no artwork here. */
    private static function artworkUrl(PDO $db, int $uid, string $kind, int $id): ?string {
        $rid = null;
        if ($kind === 'release') {
            $rid = $id;
        } elseif ($kind === 'track') {
            $q = $db->prepare('SELECT release_id FROM tracks WHERE id=?');
            $q->execute([$id]);
            $v = $q->fetchColumn();
            $rid = $v !== false && $v !== null ? (int)$v : null;
        }
        return $rid === null ? null : Library::artworkUrl($db, $uid, $rid);
    }

    /**
     * Merge $secondary into $primary for ONE user: that user's listens move to the kept item and a rule is stored
     * so later scrobbles follow. The shared rows themselves are not deleted, other accounts are not affected. All or nothing.
     */
    public static function merge(PDO $db, int $uid, string $kind, int $primary, int $secondary, bool $various = false): void {
        if ($primary === $secondary) throw new InvalidArgumentException('An item cannot be merged into itself.');
        if (!in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Unknown kind.');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $before = MergeUndo::before($db, $uid, $kind, $primary, $secondary);
            Library::$journal = [];
            match ($kind) {
                'artist' => self::mergeArtist($db, $uid, $primary, $secondary),
                'release' => self::mergeRelease($db, $uid, $primary, $secondary),
                'track' => self::mergeTrack($db, $uid, $primary, $secondary),
            };
            if ($kind === 'release') {
                // The kept release becomes Various Artists when asked, or when the merged one already was (it now holds
                // tracks of several artists). The merged release disappears, so its flag goes too.
                $secondaryVarious = Library::isVarious($db, $uid, $secondary);
                if ($various || $secondaryVarious) Library::setVarious($db, $uid, $primary, true);
                if ($secondaryVarious) Library::setVarious($db, $uid, $secondary, false);
                // The merged release is gone: its hand-made artist list goes with it (the kept release keeps its own).
                $db->prepare('DELETE FROM user_release_artists WHERE user_id = ? AND release_id = ?')->execute([$uid, $secondary]);
            }
            MergeUndo::record($db, $uid, $kind, $primary, $secondary, $before, Library::$journal);
            Library::$journal = null;
            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            UserNames::reapply($db, $uid);   // the merge copied shared names onto the listens: put this user's edits back
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            Library::$journal = null;
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
    }

    /**
     * Put tracks that are on no release onto an existing release, for ONE user. Each track keeps its own artist: the track is
     * found or created under the release with its own artist_id, this user's listens move to it, and a rule makes later
     * scrobbles of the same track land on the release too. The release's artists are not changed.
     *
     * @param list<int> $trackIds
     * @return array{tracks:int,artist_ids:list<int>} tracks assigned, and the artists of those tracks
     */
    public static function assignTracks(PDO $db, int $uid, array $trackIds, int $releaseId): array {
        $release = self::row($db, 'SELECT title FROM releases WHERE id=?', $releaseId, 'The release');
        $assigned = 0;
        $artists = [];

        $db->exec('BEGIN IMMEDIATE');
        try {
            $track = $db->prepare('SELECT name, artist_id, release_id FROM tracks WHERE id=?');
            $listen = $db->prepare('SELECT artist_id FROM listens WHERE user_id=? AND track_id=? AND release_id IS NULL LIMIT 1');
            $move = $db->prepare('UPDATE listens SET release_id=?, release_name=?, track_id=? WHERE user_id=? AND track_id=? AND release_id IS NULL');

            foreach (array_values(array_unique(array_map('intval', $trackIds))) as $tid) {
                if ($tid < 1) continue;
                $track->execute([$tid]);
                $t = $track->fetch();
                $listen->execute([$uid, $tid]);
                $l = $listen->fetch();
                if (!$t || !$l) continue;   // unknown track, or none of this user's listens of it is release-less

                $artistId = $t['artist_id'] !== null ? (int)$t['artist_id'] : ($l['artist_id'] !== null ? (int)$l['artist_id'] : null);
                if ($artistId === null) continue;

                $target = Library::track($db, (string)$t['name'], $artistId, $releaseId);
                $move->execute([$releaseId, (string)$release['title'], $target, $uid, $tid]);
                if ($t['release_id'] === null && $target !== $tid) {
                    Library::retarget($db, $uid, 'track', $tid, $target);   // later scrobbles of the release-less track follow
                }
                Library::carryOver($db, $uid, 'track', $tid, $target);
                $assigned++;
                $artists[$artistId] = true;
            }

            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            UserNames::reapply($db, $uid);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }

        return ['tracks' => $assigned, 'artist_ids' => array_keys($artists)];
    }

    /**
     * Move releases and tracks of one artist to another artist, for ONE user: the way to separate artists that share a name
     * (or to correct a wrong artist). Nothing shared is rewritten: the destination gets its own release / track rows, this user's
     * listens follow, and rules send later scrobbles of the same items there too. Other accounts are not affected.
     *
     * A release moves with all its tracks by $from. A release that other releases were merged into is refused (move its tracks).
     * A Various Artists release is refused too (its tracks have their own artists).
     *
     * @param list<int> $releaseIds
     * @param list<int> $trackIds
     * @return array{releases:int,tracks:int}
     */
    public static function moveToArtist(PDO $db, int $uid, int $from, int $to, array $releaseIds, array $trackIds): array {
        if ($from === $to) throw new InvalidArgumentException('Pick a different artist.');
        self::row($db, 'SELECT name FROM artists WHERE id=?', $from, 'The artist');
        $dest = self::row($db, 'SELECT name FROM artists WHERE id=?', $to, 'The destination artist');
        $destName = (string)$dest['name'];
        $releases = 0;
        $tracks = 0;

        $db->exec('BEGIN IMMEDIATE');
        try {
            $trackInfo = $db->prepare('SELECT name, release_id FROM tracks WHERE id=?');
            $relInfo = $db->prepare('SELECT title, mbid FROM releases WHERE id=?');
            $incoming = $db->prepare("SELECT 1 FROM merge_rules WHERE user_id=? AND kind='release' AND target_id=? LIMIT 1");
            $trackIdsOf = $db->prepare('SELECT DISTINCT track_id FROM listens WHERE user_id=? AND artist_id=? AND release_id=?');
            $moveListens = $db->prepare('UPDATE listens SET artist_id=?, artist_name=?, release_id=?, release_name=?, track_id=? WHERE user_id=? AND artist_id=? AND release_id=? AND track_id IS ?');
            $dropTrackEdit = $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND track_id=?');

            foreach (array_values(array_unique(array_map('intval', $releaseIds))) as $rid) {
                if ($rid < 1) continue;
                $relInfo->execute([$rid]);
                $r = $relInfo->fetch();
                $trackIdsOf->execute([$uid, $from, $rid]);
                $ofThisArtist = $trackIdsOf->fetchAll(PDO::FETCH_COLUMN);
                if (!$r || $ofThisArtist === []) continue;   // not a release of this artist in this user's library
                $title = (string)$r['title'];

                $incoming->execute([$uid, $rid]);
                if ($incoming->fetchColumn()) {
                    throw new RuntimeException('"' . $title . '" is a release you merged others into: move its tracks instead.');
                }
                if (Library::isVarious($db, $uid, $rid)) {
                    throw new RuntimeException('"' . $title . '" is a Various Artists release: its tracks have their own artists.');
                }

                $newRelease = Library::release($db, $title, $to);
                self::fillMbid($db, 'releases', $newRelease, $r['mbid'] ?? null);
                foreach ($ofThisArtist as $t) {
                    $t = $t !== null ? (int)$t : null;
                    $newTrack = null;
                    if ($t !== null) {
                        $trackInfo->execute([$t]);
                        $ti = $trackInfo->fetch();
                        $newTrack = $ti ? Library::track($db, (string)$ti['name'], $to, $newRelease) : $t;
                        $dropTrackEdit->execute([$uid, $t]);   // the move gives the track its artist: an edit of its artists no longer applies
                        if ($newTrack !== $t) { Library::retarget($db, $uid, 'track', $t, $newTrack); Library::carryOver($db, $uid, 'track', $t, $newTrack); }
                    }
                    $moveListens->execute([$to, $destName, $newRelease, $title, $newTrack, $uid, $from, $rid, $t]);
                }
                Library::addRule($db, $uid, 'release', $rid, $newRelease);   // later scrobbles of this release by $from follow
                $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND release_id=?')->execute([$uid, $rid]);   // as for its tracks
                Library::carryOver($db, $uid, 'release', $rid, $newRelease);
                Library::addRule($db, $uid, 'release_artist', $rid, $to);    // ... and keep the artist they were moved to
                $releases++;
            }

            $hasListens = $db->prepare('SELECT 1 FROM listens WHERE user_id=? AND artist_id=? AND track_id=? LIMIT 1');
            $moveTrack = $db->prepare('UPDATE listens SET artist_id=?, artist_name=?, track_id=? WHERE user_id=? AND artist_id=? AND track_id=?');
            foreach (array_values(array_unique(array_map('intval', $trackIds))) as $tid) {
                if ($tid < 1) continue;
                $hasListens->execute([$uid, $from, $tid]);   // gone already when its release was moved above
                $trackInfo->execute([$tid]);
                $ti = $trackInfo->fetch();
                if (!$ti || !$hasListens->fetchColumn()) continue;
                $newTrack = Library::track($db, (string)$ti['name'], $to, $ti['release_id'] !== null ? (int)$ti['release_id'] : null);
                $moveTrack->execute([$to, $destName, $newTrack, $uid, $from, $tid]);
                $dropTrackEdit->execute([$uid, $tid]);
                if ($newTrack !== $tid) { Library::retarget($db, $uid, 'track', $tid, $newTrack); Library::carryOver($db, $uid, 'track', $tid, $newTrack); }
                $tracks++;
            }

            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            UserNames::reapply($db, $uid);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }

        return ['releases' => $releases, 'tracks' => $tracks];
    }

    /**
     * Merge several artists, releases or tracks into one kept item in a single all-or-nothing operation: either every merge is
     * applied or none. Duplicates and the kept item itself are ignored. Each merge is recorded on its own, right after it runs, so
     * each can be undone on its own (its record lists only the rules it created). Releases: marks the kept release as Various
     * Artists when asked, or when any merged release already was one.
     *
     * @param list<int> $secondaries
     * @return int items merged
     */
    public static function mergeMany(PDO $db, int $uid, string $kind, int $primary, array $secondaries, bool $various = false): int {
        if (!in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Unknown kind.');
        $secondaries = array_values(array_unique(array_filter(array_map('intval', $secondaries), static fn(int $v): bool => $v > 0 && $v !== $primary)));
        if ($secondaries === []) throw new InvalidArgumentException('Nothing to merge.');

        $db->exec('BEGIN IMMEDIATE');
        try {
            $anyVarious = false;
            foreach ($secondaries as $secondary) {
                $before = MergeUndo::before($db, $uid, $kind, $primary, $secondary);
                Library::$journal = [];
                match ($kind) {
                    'artist' => self::mergeArtist($db, $uid, $primary, $secondary),
                    'release' => self::mergeRelease($db, $uid, $primary, $secondary),
                    'track' => self::mergeTrack($db, $uid, $primary, $secondary),
                };
                if ($kind === 'release') {
                    if (Library::isVarious($db, $uid, $secondary)) {
                        $anyVarious = true;
                        Library::setVarious($db, $uid, $secondary, false);
                    }
                    $db->prepare('DELETE FROM user_release_artists WHERE user_id = ? AND release_id = ?')->execute([$uid, $secondary]);
                }
                MergeUndo::record($db, $uid, $kind, $primary, $secondary, $before, Library::$journal);
            }
            if ($kind === 'release' && ($various || $anyVarious)) Library::setVarious($db, $uid, $primary, true);
            Library::$journal = null;
            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            UserNames::reapply($db, $uid);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            Library::$journal = null;
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }

        return count($secondaries);
    }

    /**
     * Move tracks from one release to another, for ONE user: the way to separate releases that share a title (or to put a track on
     * the right release). Each track keeps its own artist. The destination gets its own track rows, this user's listens follow, and
     * rules send later scrobbles of the same tracks there too. Nothing shared is rewritten; other accounts are not affected.
     *
     * @param list<int> $trackIds
     * @return int tracks moved
     */
    /**
     * The release a "new release" destination of a move means (moving tracks or listens): the release with that MBID, title and
     * artist when there is one (and this user did not merge it away), else a new row, whose cover is then fetched.
     * @return array{0:int, 1:bool} [release id, created]
     */
    public static function newDestination(PDO $db, int $uid, string $title, ?int $artistId, string $mbid): array {
        if ($mbid !== '') {
            $q = $db->prepare("SELECT id FROM releases r WHERE mbid=? AND title=? AND artist_id IS ? AND NOT EXISTS (SELECT 1 FROM merge_rules m WHERE m.user_id=? AND m.kind='release' AND m.source_id=r.id) ORDER BY id LIMIT 1");
            $q->execute([$mbid, $title, $artistId, $uid]);
            $found = $q->fetchColumn();
            $q->closeCursor();
            if ($found !== false) return [(int)$found, false];
        }
        $db->prepare('INSERT INTO releases (title, artist_id, mbid) VALUES (?,?,?)')->execute([$title, $artistId, $mbid !== '' ? $mbid : null]);
        $id = (int)$db->lastInsertId();
        if ($mbid !== '') $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)')->execute([$mbid]);   // fetch its cover
        return [$id, true];
    }

    public static function moveTracksToRelease(PDO $db, int $uid, array $trackIds, int $from, int $to): int {
        if ($from === $to) throw new InvalidArgumentException('Pick a different release.');
        self::row($db, 'SELECT title FROM releases WHERE id=?', $from, 'The release');
        $dest = self::row($db, 'SELECT title FROM releases WHERE id=?', $to, 'The destination release');
        $moved = 0;

        $db->exec('BEGIN IMMEDIATE');
        try {
            $info = $db->prepare('SELECT name, artist_id FROM tracks WHERE id=?');
            $has = $db->prepare('SELECT artist_id FROM listens WHERE user_id=? AND track_id=? AND release_id=? LIMIT 1');
            $move = $db->prepare('UPDATE listens SET release_id=?, release_name=?, track_id=? WHERE user_id=? AND track_id=? AND release_id=?');

            foreach (array_values(array_unique(array_map('intval', $trackIds))) as $tid) {
                if ($tid < 1) continue;
                $info->execute([$tid]);
                $t = $info->fetch();
                $has->execute([$uid, $tid, $from]);
                $l = $has->fetch();
                if (!$t || !$l) continue;   // not a track of this release in this user's library

                $artistId = $t['artist_id'] !== null ? (int)$t['artist_id'] : ($l['artist_id'] !== null ? (int)$l['artist_id'] : null);
                if ($artistId === null) continue;

                $target = Library::track($db, (string)$t['name'], $artistId, $to);
                $move->execute([$to, (string)$dest['title'], $target, $uid, $tid, $from]);
                if ($target !== $tid) { Library::retarget($db, $uid, 'track', $tid, $target); Library::carryOver($db, $uid, 'track', $tid, $target); }
                $moved++;
            }

            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            UserNames::reapply($db, $uid);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }

        return $moved;
    }

    private static function mergeArtist(PDO $db, int $uid, int $primary, int $secondary): void {
        $p = self::row($db, 'SELECT name, mbid FROM artists WHERE id=?', $primary, 'The primary artist');
        $s = self::row($db, 'SELECT name, mbid FROM artists WHERE id=?', $secondary, 'The artist to merge');

        // This user's releases and tracks under the merged artist are re-created (or found) under the kept artist.
        $pairs = $db->prepare('SELECT DISTINCT release_id, track_id FROM listens WHERE user_id=? AND artist_id=?');
        $pairs->execute([$uid, $secondary]);
        $relMap = []; $trackMap = [];
        $mapRelease = function (int $rid) use ($db, $uid, $primary, $secondary, &$relMap): int {
            if (isset($relMap[$rid])) return $relMap[$rid];
            $r = $db->prepare('SELECT title, mbid, artist_id FROM releases WHERE id=?');
            $r->execute([$rid]);
            $row = $r->fetch();
            $new = $rid;
            if ($row && $row['title'] !== null) {
                $new = Library::release($db, (string)$row['title'], $primary);
                if ($new !== $rid && ((int)$row['artist_id'] !== $secondary || Library::isVarious($db, $uid, $rid))) {
                    // Not the merged artist's own release (a Various Artists release, or one another artist's release was merged into):
                    // it stays whole where it is, and later scrobbles of it under the kept artist go there too.
                    $used = $db->prepare('SELECT 1 FROM listens WHERE user_id=? AND release_id=? LIMIT 1');
                    $used->execute([$uid, $new]);
                    if (!$used->fetchColumn() && Library::alias($db, $uid, 'release', $new) === $new) {
                        Library::addRule($db, $uid, 'release', $new, $rid);
                    }
                    $new = $rid;
                } elseif ($new !== $rid) {
                    self::fillMbid($db, 'releases', $new, $row['mbid'] ?? null);
                    Library::retarget($db, $uid, 'release', $rid, $new);
                    Library::carryOver($db, $uid, 'release', $rid, $new);   // the name and artists the user set on the release stay with it
                }
            }
            return $relMap[$rid] = $new;
        };
        $mapTrack = function (int $tid) use ($db, $uid, $primary, &$trackMap, $mapRelease): int {
            if (isset($trackMap[$tid])) return $trackMap[$tid];
            $t = $db->prepare('SELECT name, release_id FROM tracks WHERE id=?');
            $t->execute([$tid]);
            $row = $t->fetch();
            $new = $tid;
            if ($row) {
                $rel = $row['release_id'] !== null ? $mapRelease((int)$row['release_id']) : null;
                $new = Library::track($db, (string)$row['name'], $primary, $rel);
                if ($new !== $tid) { Library::retarget($db, $uid, 'track', $tid, $new); Library::carryOver($db, $uid, 'track', $tid, $new); }
            }
            return $trackMap[$tid] = $new;
        };

        $move = $db->prepare('UPDATE listens SET artist_id=?, artist_name=?, release_id=?, release_name=?, track_id=?
                              WHERE user_id=? AND artist_id=? AND release_id IS ? AND track_id IS ?');
        foreach ($pairs->fetchAll() as $pair) {
            $r = $pair['release_id'] !== null ? (int)$pair['release_id'] : null;
            $t = $pair['track_id'] !== null ? (int)$pair['track_id'] : null;
            $r2 = $r !== null ? $mapRelease($r) : null;
            $t2 = $t !== null ? $mapTrack($t) : null;
            $title = null;
            if ($r2 !== null) {
                $q = $db->prepare('SELECT title FROM releases WHERE id=?');
                $q->execute([$r2]);
                $title = $q->fetchColumn();
                $title = $title === false ? null : $title;
            }
            $move->execute([$primary, (string)$p['name'], $r2, $title, $t2, $uid, $secondary, $r, $t]);
        }
        self::fillMbid($db, 'artists', $primary, $s['mbid'] ?? null);
        Library::retarget($db, $uid, 'artist', $secondary, $primary);
        // Releases the user credited to the merged artist by hand are now credited to the kept one.
        $db->prepare('UPDATE OR IGNORE user_release_artists SET artist_id=? WHERE user_id=? AND artist_id=?')->execute([$primary, $uid, $secondary]);
        $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND artist_id=?')->execute([$uid, $secondary]);
        $db->prepare('UPDATE OR IGNORE user_track_artists SET artist_id=? WHERE user_id=? AND artist_id=?')->execute([$primary, $uid, $secondary]);
        $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND artist_id=?')->execute([$uid, $secondary]);
    }

    private static function mergeRelease(PDO $db, int $uid, int $primary, int $secondary): void {
        $p = self::row($db, 'SELECT title, mbid FROM releases WHERE id=?', $primary, 'The primary release');
        $s = self::row($db, 'SELECT title, mbid FROM releases WHERE id=?', $secondary, 'The release to merge');

        $pairs = $db->prepare('SELECT DISTINCT track_id, artist_id FROM listens WHERE user_id=? AND release_id=?');
        $pairs->execute([$uid, $secondary]);
        $move = $db->prepare('UPDATE listens SET release_id=?, release_name=?, track_id=? WHERE user_id=? AND release_id=? AND track_id IS ?');
        foreach ($pairs->fetchAll() as $pair) {
            $t = $pair['track_id'] !== null ? (int)$pair['track_id'] : null;
            $t2 = $t;
            if ($t !== null) {
                $q = $db->prepare('SELECT name, artist_id FROM tracks WHERE id=?');
                $q->execute([$t]);
                $row = $q->fetch();
                $artistId = $row && $row['artist_id'] !== null ? (int)$row['artist_id'] : ($pair['artist_id'] !== null ? (int)$pair['artist_id'] : null);
                if ($row && $artistId !== null) {
                    $t2 = Library::track($db, (string)$row['name'], $artistId, $primary);
                    if ($t2 !== $t) { Library::retarget($db, $uid, 'track', $t, $t2); Library::carryOver($db, $uid, 'track', $t, $t2); }
                }
            }
            $move->execute([$primary, $p['title'], $t2, $uid, $secondary, $t]);
        }
        self::fillMbid($db, 'releases', $primary, $s['mbid'] ?? null);
        Library::retarget($db, $uid, 'release', $secondary, $primary);
    }

    private static function mergeTrack(PDO $db, int $uid, int $primary, int $secondary): void {
        $p = self::row($db, 'SELECT t.name, t.artist_id, t.release_id, a.name AS artist_name, r.title AS release_title FROM tracks t LEFT JOIN artists a ON a.id=t.artist_id LEFT JOIN releases r ON r.id=t.release_id WHERE t.id=?', $primary, 'The primary track');
        self::row($db, 'SELECT name FROM tracks WHERE id=?', $secondary, 'The track to merge');
        // The listens become plain listens of the primary track, so they take its release (and artist, when it has one).
        $set = 'track_id=?, track_name=?, release_id=?, release_name=?';
        $args = [$primary, (string)$p['name'], $p['release_id'] !== null ? (int)$p['release_id'] : null, $p['release_title']];
        if ($p['artist_id'] !== null && $p['artist_name'] !== null) {
            $set .= ', artist_id=?, artist_name=?';
            array_push($args, (int)$p['artist_id'], (string)$p['artist_name']);
        }
        array_push($args, $uid, $secondary);
        $db->prepare("UPDATE listens SET $set WHERE user_id=? AND track_id=?")->execute($args);
        Library::retarget($db, $uid, 'track', $secondary, $primary);
    }

    /** Give the kept row the MBID of the merged one when it has none (the MBID is shared metadata, not a listen). */
    private static function fillMbid(PDO $db, string $table, int $id, mixed $mbid): void {
        if (!in_array($table, ['artists', 'releases'], true) || trim((string)$mbid) === '') return;
        $db->prepare("UPDATE {$table} SET mbid=? WHERE id=? AND (mbid IS NULL OR mbid='')")->execute([trim((string)$mbid), $id]);
    }

    private static function row(PDO $db, string $sql, int $id, string $what): array {
        $q = $db->prepare($sql);
        $q->execute([$id]);
        $r = $q->fetch();
        if (!$r) throw new RuntimeException($what . ' no longer exists.');
        return $r;
    }

    private static function subline(?string $artist, ?string $release): string {
        return implode(' · ', array_filter([(string)$artist, (string)$release], static fn(string $x): bool => $x !== ''));
    }

    /** @return array{0:string,1:list<string>} SQL condition on $col and its parameters */
    private static function condition(string $col, string $term, bool $explicit): array {
        // Invisible characters (zero-width spaces and joiners, word joiner, BOM) are ignored on both sides: some titles carry them
        // ("1927\u{200B}-\u{200B}1952"), and a typed "1927-1952" must still find them.
        foreach ([8203, 8204, 8205, 8288, 65279] as $cp) $col = "REPLACE($col, char($cp), '')";
        $term = self::visible($term);
        $like = static fn(string $s): string => '%' . addcslashes($s, '%_\\') . '%';
        $tokens = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($explicit) {
            $tokens = array_slice($tokens, 0, 12);   // every word typed counts (a pasted full title ends with what tells it apart, "Pt. III")
            return [implode(' AND ', array_fill(0, count($tokens), "$col LIKE ? ESCAPE '\\'")), array_map($like, $tokens)];
        }
        // Default list: names sharing a long word or the first letters with the current name (similarity ranking happens in PHP).
        usort($tokens, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $parts = []; $params = [];
        foreach (array_slice($tokens, 0, 2) as $tok) {
            if (strlen($tok) < 3) continue;
            $parts[] = "$col LIKE ? ESCAPE '\\'";
            $params[] = $like($tok);
        }
        $prefix = function_exists('mb_substr') ? mb_substr(trim($term), 0, 3, 'UTF-8') : substr(trim($term), 0, 3);
        $parts[] = "$col LIKE ? ESCAPE '\\'";
        $params[] = addcslashes($prefix, '%_\\') . '%';
        return [implode(' OR ', $parts), $params];
    }

    /** The text without invisible characters (zero-width spaces and joiners, word joiner, BOM). */
    private static function visible(string $s): string {
        return preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $s) ?? $s;
    }

    /** A name for comparing: visible characters, lower case, letters and digits only. Also used by Labels::mergeSearch(). */
    public static function norm(string $s): string {
        $s = self::visible($s);
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    public static function similarity(string $a, string $b): float {
        if ($a === '' || $b === '') return 0.0;
        if ($a === $b) return 100.0;
        similar_text($a, $b, $pct);
        $a2 = substr($a, 0, 200); $b2 = substr($b, 0, 200);
        $lev = 100.0 * (1 - levenshtein($a2, $b2) / max(strlen($a2), strlen($b2), 1));
        return max($pct, $lev);
    }
}
