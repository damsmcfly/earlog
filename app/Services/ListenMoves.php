<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Moving single listens to another release (the "Move" button of day pages and listen searches), and undoing such a move
 * (Settings › Merges).
 *
 * Moving whole tracks (Merger::moveTracksToRelease) changes where a track belongs, for its past and future listens. Moving listens
 * fixes past listens only: the same song can belong to either release (an album and a compilation, a single and its album), so no
 * rule is added and later scrobbles go where they always went. Each listen joins the track of the same name and artist on the
 * chosen release (created when needed) and keeps its artist.
 *
 * A move is recorded (listen_moves, listen_move_items: where each listen was before), so it can be undone, and so undoing a merge
 * (MergeUndo, which routes listens again from the names they were scrobbled with) leaves these listens where the user put them.
 * Undoing puts each listen back on its former track and release, following the merges made since; a listen moved again by a later
 * move is left to that one.
 */
final class ListenMoves
{
    public const MAX = 500;

    /** SQL condition: the listen (alias $alias) was moved by hand and that move is still in place. */
    public static function movedSql(string $alias = 'listens'): string
    {
        return "EXISTS (SELECT 1 FROM listen_move_items lmi JOIN listen_moves lm ON lm.id = lmi.move_id WHERE lmi.listen_id = {$alias}.id AND lm.user_id = {$alias}.user_id)";
    }

    /**
     * Move this user's listens to release $to. Listens already on it are left alone.
     * @param list<int> $listenIds
     * @return array{moved:int, move_id:int|null}
     */
    public static function move(PDO $db, int $uid, array $listenIds, int $to): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $listenIds), static fn(int $v): bool => $v > 0)));
        if ($ids === []) throw new InvalidArgumentException('Select at least one listen.');
        if (count($ids) > self::MAX) throw new InvalidArgumentException('Select at most ' . self::MAX . ' listens at a time.');
        $q = $db->prepare('SELECT title FROM releases WHERE id=?');
        $q->execute([$to]);
        $title = $q->fetchColumn();
        $q->closeCursor();
        if ($title === false || $title === null) throw new RuntimeException('The destination release was not found.');

        $db->exec('BEGIN IMMEDIATE');
        try {
            $sel = $db->prepare('SELECT l.id, l.artist_id, l.release_id, l.release_name, l.track_id, l.track_name, t.name AS tname, t.artist_id AS tartist
                                 FROM listens l LEFT JOIN tracks t ON t.id = l.track_id
                                 WHERE l.user_id = ? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $sel->execute(array_merge([$uid], $ids));
            $rows = $sel->fetchAll();
            $moveId = null;
            $moved = 0;
            $item = $db->prepare('INSERT INTO listen_move_items (move_id, listen_id, release_id, release_title, track_id) VALUES (?,?,?,?,?)');
            $upd = $db->prepare('UPDATE listens SET release_id=?, release_name=?, track_id=? WHERE id=? AND user_id=?');
            $oldTitle = $db->prepare('SELECT title FROM releases WHERE id=?');
            foreach ($rows as $l) {
                if ($l['release_id'] !== null && (int)$l['release_id'] === $to) continue;
                $artist = $l['tartist'] !== null ? (int)$l['tartist'] : ($l['artist_id'] !== null ? (int)$l['artist_id'] : null);
                if ($artist === null) continue;
                $name = $l['tname'] !== null ? (string)$l['tname'] : (string)$l['track_name'];
                if ($moveId === null) {
                    $db->prepare('INSERT INTO listen_moves (user_id, release_id, created_at) VALUES (?,?,?)')->execute([$uid, $to, time()]);
                    $moveId = (int)$db->lastInsertId();
                }
                $was = null;
                if ($l['release_id'] !== null) {
                    $oldTitle->execute([(int)$l['release_id']]);
                    $was = $oldTitle->fetchColumn();
                    $oldTitle->closeCursor();
                }
                $item->execute([$moveId, (int)$l['id'], $l['release_id'] !== null ? (int)$l['release_id'] : null, $was !== false ? $was : null, $l['track_id'] !== null ? (int)$l['track_id'] : null]);
                $target = Library::track($db, $name, $artist, $to);
                $upd->execute([$to, (string)$title, $target, (int)$l['id'], $uid]);
                $moved++;
            }
            if ($moved > 0) {
                ArtistEdits::sync($db, $uid);   // a listen moved off (or onto) an edited release takes the artist of its new place
                UserNames::reapply($db, $uid);
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
        return ['moved' => $moved, 'move_id' => $moveId];
    }

    /** A move of this user, or null. @return array{id:int, release_id:int, created_at:int}|null */
    public static function find(PDO $db, int $uid, int $moveId): ?array
    {
        $q = $db->prepare('SELECT id, release_id, created_at FROM listen_moves WHERE id=? AND user_id=?');
        $q->execute([$moveId, $uid]);
        $r = $q->fetch();
        return $r ? ['id' => (int)$r['id'], 'release_id' => (int)$r['release_id'], 'created_at' => (int)$r['created_at']] : null;
    }

    /**
     * Undo a move: its listens go back to the track and release they were on (or where those were merged since). Listens moved again
     * by a later move stay where that one put them. Rows nothing uses any more are removed.
     * @return array{listens:int, release:string}
     */
    public static function undo(PDO $db, int $uid, int $moveId): array
    {
        $move = self::find($db, $uid, $moveId);
        if ($move === null) throw new RuntimeException('That move no longer exists (already undone?).');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q = $db->prepare('SELECT i.listen_id, i.release_id, i.release_title, i.track_id, l.track_id AS now_track, l.artist_id, l.track_name, t.name AS tname, t.artist_id AS tartist
                               FROM listen_move_items i JOIN listens l ON l.id = i.listen_id AND l.user_id = ?
                               LEFT JOIN tracks t ON t.id = l.track_id
                               WHERE i.move_id = ? AND NOT EXISTS (SELECT 1 FROM listen_move_items j WHERE j.listen_id = i.listen_id AND j.move_id > i.move_id)');
            $q->execute([$uid, $moveId]);
            $rows = $q->fetchAll();
            $trackRow = $db->prepare('SELECT release_id FROM tracks WHERE id=?');
            $relTitle = $db->prepare('SELECT title FROM releases WHERE id=?');
            $upd = $db->prepare('UPDATE listens SET release_id=?, release_name=?, track_id=? WHERE id=? AND user_id=?');
            $sweepTracks = []; $sweepReleases = [$move['release_id']];
            $back = 0;
            foreach ($rows as $r) {
                $artist = $r['tartist'] !== null ? (int)$r['tartist'] : ($r['artist_id'] !== null ? (int)$r['artist_id'] : null);
                $name = $r['tname'] !== null ? (string)$r['tname'] : (string)$r['track_name'];
                $track = null; $release = null;
                if ($r['track_id'] !== null) {
                    $t = Library::alias($db, $uid, 'track', (int)$r['track_id']);
                    $trackRow->execute([$t]);
                    $tr = $trackRow->fetch();
                    $trackRow->closeCursor();
                    if ($tr) { $track = $t; $release = $tr['release_id'] !== null ? (int)$tr['release_id'] : null; }
                }
                if ($track === null) {
                    // The former track is gone: find or create it again, on the former release (or the one it was merged into).
                    if ($artist === null) continue;
                    if ($r['release_id'] !== null) {
                        $relTitle->execute([(int)$r['release_id']]);
                        $exists = $relTitle->fetchColumn() !== false;
                        $relTitle->closeCursor();
                        $release = $exists ? Library::alias($db, $uid, 'release', (int)$r['release_id'])
                            : ($r['release_title'] !== null ? Library::alias($db, $uid, 'release', Library::release($db, (string)$r['release_title'], $artist, $uid)) : null);
                    }
                    $track = Library::track($db, $name, $artist, $release);
                }
                $title = null;
                if ($release !== null) {
                    $relTitle->execute([$release]);
                    $title = $relTitle->fetchColumn();
                    $relTitle->closeCursor();
                    if ($title === false) $title = null;
                }
                $upd->execute([$release, $title, $track, (int)$r['listen_id'], $uid]);
                if ($r['now_track'] !== null && (int)$r['now_track'] !== $track) $sweepTracks[] = (int)$r['now_track'];
                $back++;
            }
            $db->prepare('DELETE FROM listen_moves WHERE id=? AND user_id=?')->execute([$moveId, $uid]);
            if ($back > 0) {
                ArtistEdits::sync($db, $uid);
                UserNames::reapply($db, $uid);
            }
            ListenCleanup::sweep($db, $uid, array_values(array_unique($sweepTracks)), $sweepReleases, []);
            $relTitle->execute([$move['release_id']]);
            $dest = $relTitle->fetchColumn();
            $relTitle->closeCursor();
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
        return ['listens' => $back, 'release' => $dest !== false ? (string)$dest : ''];
    }

    /**
     * This user's moves, newest first, for Settings › Merges: how many listens each still holds, where they went, where they came from.
     * Moves whose listens were all deleted or moved again are dropped.
     * @return list<array{id:int, created_at:int, listens:int, target_label:string, target_sub:string, target_href:?string, from:list<string>}>
     */
    public static function listing(PDO $db, int $uid): array
    {
        $names = UserNames::all($db, $uid);
        $q = $db->prepare('SELECT m.id, m.created_at, m.release_id, r.title, r.artist_id, a.name AS artist_name,
                                  (SELECT COUNT(*) FROM listen_move_items i JOIN listens l ON l.id = i.listen_id WHERE i.move_id = m.id
                                      AND NOT EXISTS (SELECT 1 FROM listen_move_items j WHERE j.listen_id = i.listen_id AND j.move_id > i.move_id)) AS n
                           FROM listen_moves m LEFT JOIN releases r ON r.id = m.release_id LEFT JOIN artists a ON a.id = r.artist_id
                           WHERE m.user_id = ? ORDER BY m.created_at DESC, m.id DESC');
        $q->execute([$uid]);
        $from = $db->prepare('SELECT DISTINCT i.release_title FROM listen_move_items i WHERE i.move_id = ? AND i.release_title IS NOT NULL LIMIT 4');
        $out = [];
        $empty = [];
        foreach ($q->fetchAll() as $r) {
            if ((int)$r['n'] === 0) { $empty[] = (int)$r['id']; continue; }
            $from->execute([(int)$r['id']]);
            $rid = (int)$r['release_id'];
            $artistId = $r['artist_id'] !== null ? (int)$r['artist_id'] : null;
            $out[] = ['id' => (int)$r['id'], 'created_at' => (int)$r['created_at'], 'listens' => (int)$r['n'],
                'target_label' => $names['release'][$rid] ?? (string)($r['title'] ?? ''),
                'target_sub' => $artistId !== null ? ($names['artist'][$artistId] ?? (string)$r['artist_name']) : '',
                'target_href' => Merger::url($db, 'release', $rid, $uid),
                'from' => array_map('strval', $from->fetchAll(PDO::FETCH_COLUMN))];
        }
        if ($empty !== []) {
            $db->prepare('DELETE FROM listen_moves WHERE user_id = ? AND id IN (' . implode(',', array_fill(0, count($empty), '?')) . ')')->execute(array_merge([$uid], $empty));
        }
        return $out;
    }
}
