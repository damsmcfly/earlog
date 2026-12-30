<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Undoing a merge (Settings › Merges, and the "Merged into this" line of artist, release and track pages).
 *
 * A merge is a set of rules in merge_rules (source -> target) plus listens moved onto the kept item. Every listen keeps the names it
 * was scrobbled with (metadata_json), so undoing does not need to know what the merge moved: it removes the merge's rules, then routes
 * the listens of the kept item again exactly as a new scrobble would be routed (Library::resolve). Listens that now land on the merged
 * item go back to it; the others stay, and so do the listens the user moved to another release by hand (ListenMoves). The rules of
 * one merge are:
 *   artist   its rule, and the release and track rules from that artist's rows to the kept artist's rows (the merge moved them);
 *   release  its rule, and the track rules from that release's tracks to the kept release's tracks;
 *   track    its rule;
 *   label    its rule (Labels::merge): no listen moved, so undoing removes it and points the label merges it re-aimed back.
 * Merges made since undo exists also keep a record (merge_log) of what else they changed: rules they re-aimed (an earlier merge into
 * the merged item), an MBID copied onto the kept item, hand-made artist lists, the Various Artists mark. Undo puts those back too.
 * The record also lists the release and track rules the merge created; undo then removes exactly those, so an earlier merge between
 * rows of the same two artists stays. A merge recorded before that list existed falls back to finding them by the rows' owners.
 * Release and track rows left unused afterwards are removed (ListenCleanup::sweep). Everything runs in one transaction; a preview
 * runs the same and rolls back, so its numbers are exact.
 */
final class MergeUndo
{
    public const KINDS = ['artist', 'release', 'track', 'label'];

    /* ---------------------------------------------------------------- record (called by Merger) */

    /** State of what a merge may change besides listens and rules, read just before it runs. */
    public static function before(PDO $db, int $uid, string $kind, int $primary, int $secondary): array
    {
        $out = [];
        if ($kind === 'artist' || $kind === 'release') {
            // The rules the merge itself creates are those numbered after this one (record() lists them for undo).
            $q = $db->prepare('SELECT COALESCE(MAX(id), 0) FROM merge_rules');
            $q->execute();
            $out['rule_max'] = (int)$q->fetchColumn();
            $table = $kind === 'artist' ? 'artists' : 'releases';
            $q = $db->prepare("SELECT mbid FROM {$table} WHERE id=?");
            $q->execute([$primary]);
            $out['mbid'] = (string)($q->fetchColumn() ?: '');
        }
        if ($kind === 'artist') {
            $out['release_artists'] = self::rows($db, 'SELECT release_id, position FROM user_release_artists WHERE user_id=? AND artist_id=?', [$uid, $secondary]);
            $out['track_artists'] = self::rows($db, 'SELECT track_id, position FROM user_track_artists WHERE user_id=? AND artist_id=?', [$uid, $secondary]);
            $out['kept_releases'] = array_map('intval', self::col($db, 'SELECT release_id FROM user_release_artists WHERE user_id=? AND artist_id=?', [$uid, $primary]));
            $out['kept_tracks'] = array_map('intval', self::col($db, 'SELECT track_id FROM user_track_artists WHERE user_id=? AND artist_id=?', [$uid, $primary]));
        }
        if ($kind === 'release') {
            $out['various'] = [Library::isVarious($db, $uid, $primary), Library::isVarious($db, $uid, $secondary)];
            $out['artists'] = self::rows($db, 'SELECT artist_id, position FROM user_release_artists WHERE user_id=? AND release_id=?', [$uid, $secondary]);
        }
        return $out;
    }

    /**
     * Keep what the merge changed: the state before() read, what it is now, and the rules it re-aimed.
     * @param list<array{0:string,1:int,2:int,3:int}>|null $journal Library::$journal
     */
    public static function record(PDO $db, int $uid, string $kind, int $primary, int $secondary, array $before, ?array $journal): void
    {
        $data = ['retargeted' => $journal ?? []];
        if (isset($before['mbid']) && $before['mbid'] === '') {
            $table = $kind === 'artist' ? 'artists' : 'releases';
            $q = $db->prepare("SELECT mbid FROM {$table} WHERE id=?");
            $q->execute([$primary]);
            $now = (string)($q->fetchColumn() ?: '');
            if ($now !== '') $data['mbid_copied'] = $now;
        }
        foreach (['release_artists', 'track_artists', 'kept_releases', 'kept_tracks', 'artists'] as $k) {
            if (isset($before[$k])) $data[$k] = $before[$k];
        }
        if (isset($before['various'])) $data['various'] = $before['various'];
        if (isset($before['rule_max'])) {
            // The release and track rules this merge created: exactly the ones its undo removes (not earlier merges between the same items).
            $q = $db->prepare("SELECT id, kind, source_id, target_id FROM merge_rules WHERE user_id=? AND id>? AND kind IN ('release','track')");
            $q->execute([$uid, $before['rule_max']]);
            $data['created_rules'] = array_map(static fn(array $r): array => [(int)$r['id'], (string)$r['kind'], (int)$r['source_id'], (int)$r['target_id']], $q->fetchAll(PDO::FETCH_ASSOC));
        }
        $db->prepare('INSERT OR REPLACE INTO merge_log (user_id, kind, source_id, target_id, created_at, data) VALUES (?,?,?,?,?,?)')
           ->execute([$uid, $kind, $secondary, $primary, time(), json_encode($data)]);
    }

    /* ---------------------------------------------------------------- read */

    /** The merge behind a rule of this user: kind, source, target, labels, date, whether it has a record. Null if there is none. */
    public static function find(PDO $db, int $uid, int $ruleId): ?array
    {
        $q = $db->prepare("SELECT id, kind, source_id, target_id, created_at FROM merge_rules WHERE id=? AND user_id=? AND kind IN ('artist','release','track','label')");
        $q->execute([$ruleId, $uid]);
        $r = $q->fetch();
        if (!$r) return null;
        $kind = (string)$r['kind'];
        $s = (int)$r['source_id'];
        $t = (int)$r['target_id'];
        $l = $db->prepare('SELECT 1 FROM merge_log WHERE user_id=? AND kind=? AND source_id=? AND target_id=?');
        $l->execute([$uid, $kind, $s, $t]);
        return [
            'id' => (int)$r['id'], 'kind' => $kind, 'source' => $s, 'target' => $t, 'created_at' => (int)$r['created_at'],
            'source_label' => self::label($db, $uid, $kind, $s), 'target_label' => self::label($db, $uid, $kind, $t),
            'logged' => (bool)$l->fetchColumn(),
        ];
    }

    /** "Name", or "Title — Artist" for a release or a track. */
    public static function label(PDO $db, int $uid, string $kind, int $id): string
    {
        if ($kind === 'label') return Labels::find($db, $id)['name'] ?? ('#' . $id);
        if ($kind === 'artist') {
            $n = UserNames::original($db, 'artist', $id);
            return (string)UserNames::name($db, $uid, 'artist', $id, $n ?? ('#' . $id));
        }
        if ($kind === 'release') {
            $q = $db->prepare('SELECT title, artist_id FROM releases WHERE id=?');
            $q->execute([$id]);
            $r = $q->fetch();
            if (!$r) return '#' . $id;
            $by = Library::isVarious($db, $uid, $id) ? Library::VARIOUS_LABEL : self::label($db, $uid, 'artist', (int)$r['artist_id']);
            return UserNames::name($db, $uid, 'release', $id, (string)$r['title']) . ' — ' . $by;
        }
        $q = $db->prepare('SELECT name, artist_id, release_id FROM tracks WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch();
        if (!$r) return '#' . $id;
        return UserNames::name($db, $uid, 'track', $id, (string)$r['name']) . ' — ' . self::label($db, $uid, 'artist', (int)$r['artist_id']);
    }

    /**
     * Every merge of this user, newest first: one line per artist merge; release and track merges grouped by the item they went into.
     * Rules a bigger merge made (the releases and tracks an artist merge moved, the tracks a release merge moved) are not listed:
     * undoing that merge removes them.
     * @return array{artist:list<array<string,mixed>>,release:list<array<string,mixed>>,track:list<array<string,mixed>>,label:list<array<string,mixed>>}
     */
    public static function listing(PDO $db, int $uid): array
    {
        $names = UserNames::all($db, $uid);
        $various = Library::variousSet($db, $uid);
        $artistName = static fn(?int $id, ?string $n): string => $id !== null ? ($names['artist'][$id] ?? (string)$n) : (string)$n;

        $out = ['artist' => [], 'release' => [], 'track' => [], 'label' => []];
        $q = $db->prepare("SELECT m.id, m.source_id, m.target_id, m.created_at, a.name AS sn, b.name AS tn FROM merge_rules m
                           JOIN artists a ON a.id=m.source_id JOIN artists b ON b.id=m.target_id
                           WHERE m.user_id=? AND m.kind='artist' ORDER BY m.created_at DESC, m.id DESC");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $out['artist'][] = ['id' => (int)$r['id'], 'created_at' => (int)$r['created_at'],
                'source' => (int)$r['source_id'], 'source_label' => $artistName((int)$r['source_id'], $r['sn']), 'source_sub' => '',
                'target' => (int)$r['target_id'], 'target_label' => $artistName((int)$r['target_id'], $r['tn']), 'target_sub' => '',
                'target_href' => \artist_href((int)$r['target_id'], (string)$r['tn'])];
        }

        $q = $db->prepare("SELECT m.id, m.source_id, m.target_id, m.created_at, rs.title AS st, rt.title AS tt, rs.artist_id AS sa, rt.artist_id AS ta,
                                  sa.name AS san, ta.name AS tan
                           FROM merge_rules m JOIN releases rs ON rs.id=m.source_id JOIN releases rt ON rt.id=m.target_id
                           LEFT JOIN artists sa ON sa.id=rs.artist_id LEFT JOIN artists ta ON ta.id=rt.artist_id
                           WHERE m.user_id=? AND m.kind='release' AND " . self::notFromArtistMerge('rs', 'rt') . "
                           ORDER BY m.created_at DESC, m.id DESC");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $sid = (int)$r['source_id']; $tid = (int)$r['target_id'];
            $out['release'][] = ['id' => (int)$r['id'], 'created_at' => (int)$r['created_at'],
                'source' => $sid, 'source_label' => $names['release'][$sid] ?? (string)$r['st'],
                'source_sub' => isset($various[$sid]) ? Library::VARIOUS_LABEL : $artistName($r['sa'] !== null ? (int)$r['sa'] : null, $r['san']),
                'target' => $tid, 'target_label' => $names['release'][$tid] ?? (string)$r['tt'],
                'target_sub' => isset($various[$tid]) ? Library::VARIOUS_LABEL : $artistName($r['ta'] !== null ? (int)$r['ta'] : null, $r['tan']),
                'target_href' => isset($various[$tid]) ? \purl('/release/0-various-artists/' . $tid . \slug_tail((string)$r['tt']))
                    : \release_href($r['ta'] !== null ? (int)$r['ta'] : 0, (string)$r['tan'], $tid, (string)$r['tt'])];
        }

        $q = $db->prepare("SELECT m.id, m.source_id, m.target_id, m.created_at, ts.name AS sn, tt.name AS tn, ts.artist_id AS sa, tt.artist_id AS ta,
                                  sa.name AS san, ta.name AS tan, rs.title AS srt, rt.title AS trt, tt.release_id AS trid
                           FROM merge_rules m JOIN tracks ts ON ts.id=m.source_id JOIN tracks tt ON tt.id=m.target_id
                           LEFT JOIN artists sa ON sa.id=ts.artist_id LEFT JOIN artists ta ON ta.id=tt.artist_id
                           LEFT JOIN releases rs ON rs.id=ts.release_id LEFT JOIN releases rt ON rt.id=tt.release_id
                           WHERE m.user_id=? AND m.kind='track' AND " . self::notFromArtistMerge('ts', 'tt') . "
                             AND NOT EXISTS (SELECT 1 FROM merge_rules mr WHERE mr.user_id=m.user_id AND mr.kind='release' AND mr.source_id=ts.release_id AND mr.target_id=tt.release_id)
                           ORDER BY m.created_at DESC, m.id DESC");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $sid = (int)$r['source_id']; $tid = (int)$r['target_id'];
            $sub = static fn($a, $an, $rel): string => $artistName($a !== null ? (int)$a : null, $an) . ' · ' . ($rel !== null ? (string)$rel : 'no release');
            $out['track'][] = ['id' => (int)$r['id'], 'created_at' => (int)$r['created_at'],
                'source' => $sid, 'source_label' => $names['track'][$sid] ?? (string)$r['sn'], 'source_sub' => $sub($r['sa'], $r['san'], $r['srt']),
                'target' => $tid, 'target_label' => $names['track'][$tid] ?? (string)$r['tn'], 'target_sub' => $sub($r['ta'], $r['tan'], $r['trt']),
                'target_href' => \track_href($r['ta'] !== null ? (int)$r['ta'] : 0, (string)$r['tan'], $r['trid'] !== null ? (int)$r['trid'] : 0, (string)$r['trt'], $tid, (string)$r['tn'])];
        }

        $q = $db->prepare("SELECT m.id, m.source_id, m.target_id, m.created_at, a.name AS sn, b.name AS tn FROM merge_rules m
                           JOIN labels a ON a.id=m.source_id JOIN labels b ON b.id=m.target_id
                           WHERE m.user_id=? AND m.kind='label' ORDER BY m.created_at DESC, m.id DESC");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $out['label'][] = ['id' => (int)$r['id'], 'created_at' => (int)$r['created_at'],
                'source' => (int)$r['source_id'], 'source_label' => (string)$r['sn'], 'source_sub' => '',
                'target' => (int)$r['target_id'], 'target_label' => (string)$r['tn'], 'target_sub' => '',
                'target_href' => \label_href((int)$r['target_id'], (string)$r['tn'])];
        }
        return $out;
    }

    /**
     * The merges straight into this item (what its page lists under "Merged into this"), newest first: rule id => label of the
     * merged item. With $limit, only that many labels are built; 'total' says how many there are.
     * @return array{items:array<int,string>,total:int}
     */
    public static function into(PDO $db, int $uid, string $kind, int $id, ?int $limit = null): array
    {
        if ($kind === 'artist') {
            $sql = "SELECT m.id, m.source_id FROM merge_rules m JOIN artists a ON a.id=m.source_id WHERE m.user_id=? AND m.kind='artist' AND m.target_id=?";
        } elseif ($kind === 'release') {
            $sql = "SELECT m.id, m.source_id FROM merge_rules m JOIN releases rs ON rs.id=m.source_id JOIN releases rt ON rt.id=m.target_id
                    WHERE m.user_id=? AND m.kind='release' AND m.target_id=? AND " . self::notFromArtistMerge('rs', 'rt');
        } elseif ($kind === 'track') {
            $sql = "SELECT m.id, m.source_id FROM merge_rules m JOIN tracks ts ON ts.id=m.source_id JOIN tracks tt ON tt.id=m.target_id
                    WHERE m.user_id=? AND m.kind='track' AND m.target_id=? AND " . self::notFromArtistMerge('ts', 'tt') . "
                      AND NOT EXISTS (SELECT 1 FROM merge_rules mr WHERE mr.user_id=m.user_id AND mr.kind='release' AND mr.source_id=ts.release_id AND mr.target_id=tt.release_id)";
        } elseif ($kind === 'label') {
            $sql = "SELECT m.id, m.source_id FROM merge_rules m JOIN labels a ON a.id=m.source_id WHERE m.user_id=? AND m.kind='label' AND m.target_id=?";
        } else {
            return ['items' => [], 'total' => 0];
        }
        $q = $db->prepare($sql . ' ORDER BY m.created_at DESC, m.id DESC');
        $q->execute([$uid, $id]);
        $rows = $q->fetchAll();
        $out = [];
        foreach ($limit !== null ? array_slice($rows, 0, $limit) : $rows as $r) $out[(int)$r['id']] = self::label($db, $uid, $kind, (int)$r['source_id']);
        return ['items' => $out, 'total' => count($rows)];
    }

    /** The rule from this merged item, if any (the notice shown after a link to a merged item redirected): its id, or null. */
    public static function ruleFor(PDO $db, int $uid, string $kind, int $source): ?int
    {
        if (!in_array($kind, self::KINDS, true)) return null;
        $q = $db->prepare('SELECT id FROM merge_rules WHERE user_id=? AND kind=? AND source_id=?');
        $q->execute([$uid, $kind, $source]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /* ---------------------------------------------------------------- undo */

    /**
     * Undo (or, with $commit false, preview) the merge behind a rule.
     * @return array{listens:int,places:array<string,int>,rules:int,restored:int,tracks:int,releases:int,artists:int,logged:bool,merge:array<string,mixed>}
     */
    public static function run(PDO $db, int $uid, int $ruleId, bool $commit): array
    {
        $m = self::find($db, $uid, $ruleId);
        if ($m === null) throw new RuntimeException('That merge no longer exists.');
        $kind = $m['kind']; $s = $m['source']; $p = $m['target'];

        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = self::apply($db, $uid, $kind, $s, $p);
            ArtistEdits::sync($db, $uid);   // listens of edited releases and tracks keep the artist of the edit
            $result['merge'] = $m;
            $db->exec($commit ? 'COMMIT' : 'ROLLBACK');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
        UserNames::forget($uid);
        return $result;
    }

    /** A label merge: its rule goes, and the label merges it re-aimed onto the kept label point to the merged one again. */
    private static function applyLabel(PDO $db, int $uid, int $s, int $p, array $result): array
    {
        $q = $db->prepare("SELECT data FROM merge_log WHERE user_id=? AND kind='label' AND source_id=? AND target_id=?");
        $q->execute([$uid, $s, $p]);
        $log = $q->fetchColumn();
        $log = $log !== false ? (json_decode((string)$log, true) ?: []) : null;
        $del = $db->prepare("DELETE FROM merge_rules WHERE user_id=? AND kind='label' AND source_id=? AND target_id=?");
        $del->execute([$uid, $s, $p]);
        $result['rules'] = $del->rowCount();
        $back = $db->prepare("UPDATE merge_rules SET target_id=? WHERE user_id=? AND kind='label' AND id=? AND target_id=?");
        foreach ((array)($log['reaimed'] ?? []) as $rid) {
            $back->execute([$s, $uid, (int)$rid, $p]);
            $result['restored'] += $back->rowCount();
        }
        $db->prepare("DELETE FROM merge_log WHERE user_id=? AND kind='label' AND source_id=? AND target_id=?")->execute([$uid, $s, $p]);
        $result['logged'] = $log !== null;
        return $result;
    }

    private static function apply(PDO $db, int $uid, string $kind, int $s, int $p): array
    {
        $result = ['listens' => 0, 'places' => [], 'rules' => 0, 'restored' => 0, 'tracks' => 0, 'releases' => 0, 'artists' => 0, 'logged' => false];
        if ($kind === 'label') return self::applyLabel($db, $uid, $s, $p, $result);
        $sweepTracks = []; $sweepReleases = []; $sweepArtists = [];

        $q = $db->prepare('SELECT data FROM merge_log WHERE user_id=? AND kind=? AND source_id=? AND target_id=?');
        $q->execute([$uid, $kind, $s, $p]);
        $log = $q->fetchColumn();
        $log = $log !== false ? (json_decode((string)$log, true) ?: []) : null;

        // 1. The rules of this merge, and the rows they pointed at (left unused afterwards, they are removed).
        $rules = [];
        $rules[] = self::col($db, 'SELECT id FROM merge_rules WHERE user_id=? AND kind=? AND source_id=? AND target_id=?', [$uid, $kind, $s, $p]);
        if ($log !== null && isset($log['created_rules'])) {
            // Recorded: exactly the rules the merge created, those still as it left them.
            $still = $db->prepare('SELECT 1 FROM merge_rules WHERE user_id=? AND id=? AND kind=? AND source_id=? AND target_id=?');
            $rel = [];
            $ids = [];
            foreach ($log['created_rules'] as [$rid, $rk, $src, $dst]) {
                $still->execute([$uid, (int)$rid, (string)$rk, (int)$src, (int)$dst]);
                if (!$still->fetchColumn()) continue;
                $ids[] = (int)$rid;
                if ($rk === 'release') { $rel[] = ['id' => (int)$rid, 'source_id' => (int)$src, 'target_id' => (int)$dst]; $sweepReleases[] = (int)$dst; }
                else $sweepTracks[] = (int)$dst;
            }
            $rules[] = $ids;
            if ($kind === 'artist') {
                // The artists the user set on a release moved with it to the release re-created under the kept artist: they move back.
                $backList = $db->prepare('UPDATE user_release_artists SET release_id=? WHERE user_id=? AND release_id=?
                                          AND NOT EXISTS (SELECT 1 FROM user_release_artists x WHERE x.user_id=? AND x.release_id=?)');
                foreach ($rel as $r) $backList->execute([$r['source_id'], $uid, $r['target_id'], $uid, $r['source_id']]);
            }
        } elseif ($kind === 'artist') {   // a merge recorded before the rules it created were: found by the owners of the rows
            $rel = self::rows($db, "SELECT m.id, m.source_id, m.target_id FROM merge_rules m JOIN releases rs ON rs.id=m.source_id JOIN releases rt ON rt.id=m.target_id
                                    WHERE m.user_id=? AND m.kind='release' AND rs.artist_id=? AND rt.artist_id=?", [$uid, $s, $p]);
            $trk = self::rows($db, "SELECT m.id, m.target_id FROM merge_rules m JOIN tracks ts ON ts.id=m.source_id JOIN tracks tt ON tt.id=m.target_id
                                    WHERE m.user_id=? AND m.kind='track' AND ts.artist_id=? AND tt.artist_id=?", [$uid, $s, $p]);
            $rules[] = array_column($rel, 'id'); $rules[] = array_column($trk, 'id');
            // The artists the user set on a release moved with it to the release re-created under the kept artist: they move back.
            $backList = $db->prepare('UPDATE user_release_artists SET release_id=? WHERE user_id=? AND release_id=?
                                      AND NOT EXISTS (SELECT 1 FROM user_release_artists x WHERE x.user_id=? AND x.release_id=?)');
            foreach ($rel as $r) $backList->execute([(int)$r['source_id'], $uid, (int)$r['target_id'], $uid, (int)$r['source_id']]);
            $sweepReleases = array_merge($sweepReleases, array_column($rel, 'target_id'));
            $sweepTracks = array_merge($sweepTracks, array_column($trk, 'target_id'));
        } elseif ($kind === 'release') {
            $trk = self::rows($db, "SELECT m.id, m.target_id FROM merge_rules m JOIN tracks ts ON ts.id=m.source_id JOIN tracks tt ON tt.id=m.target_id
                                    WHERE m.user_id=? AND m.kind='track' AND ts.release_id=? AND tt.release_id=?", [$uid, $s, $p]);
            $rules[] = array_column($trk, 'id');
            $sweepTracks = array_merge($sweepTracks, array_column($trk, 'target_id'));
        }
        $ruleIds = array_values(array_unique(array_map('intval', array_merge(...$rules))));
        foreach (array_chunk($ruleIds, 400) as $chunk) {
            $db->prepare('DELETE FROM merge_rules WHERE user_id=? AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')->execute(array_merge([$uid], $chunk));
        }
        $result['rules'] = count($ruleIds);

        // 2. A recorded merge: point re-aimed rules back.
        if ($log !== null) {
            $result['logged'] = true;
            $back = $db->prepare('UPDATE merge_rules SET target_id=? WHERE user_id=? AND kind=? AND source_id=? AND target_id=?');
            foreach (($log['retargeted'] ?? []) as [$rk, $src, $old, $new]) {
                $back->execute([(int)$old, $uid, (string)$rk, (int)$src, (int)$new]);
                $result['restored'] += $back->rowCount();
            }
        }

        // 3. Route the kept item's listens again, as new scrobbles. Those that land on the merged item go back to it.
        $col = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        $only = null;   // a release or track is found by its exact title: other titles cannot come from it
        if ($kind !== 'artist') {
            // Its own title, and those of the items merged into it earlier (their rules point at it again after step 2).
            $only = [(string)UserNames::original($db, $kind, $s) => true];
            $into = $db->prepare('WITH RECURSIVE m(id) AS (SELECT source_id FROM merge_rules WHERE user_id=? AND kind=? AND target_id=? AND source_id<>target_id
                                  UNION SELECT r.source_id FROM merge_rules r JOIN m ON r.target_id=m.id WHERE r.user_id=? AND r.kind=? AND r.source_id<>r.target_id)
                                  SELECT id FROM m');
            $into->execute([$uid, $kind, $s, $uid, $kind]);
            foreach ($into->fetchAll(PDO::FETCH_COLUMN) as $src) $only[(string)UserNames::original($db, $kind, (int)$src)] = true;
        }
        // Listens the user moved to another release by hand (ListenMoves) stay where they were put.
        $q = $db->prepare("SELECT id, metadata_json, artist_id, release_id, track_id FROM listens WHERE user_id=? AND {$col}=? AND NOT " . ListenMoves::movedSql());
        $q->execute([$uid, $p]);
        $groups = [];
        foreach ($q->fetchAll() as $l) {
            $groups[(string)$l['metadata_json']][] = $l;
        }
        $owner = $db->prepare('SELECT artist_id FROM releases WHERE id=?');
        $update = $db->prepare('UPDATE listens SET artist_id=?, artist_name=?, release_id=?, release_name=?, track_id=?, track_name=? WHERE user_id=? AND id=?');
        foreach ($groups as $json => $listens) {
            $meta = json_decode($json, true);
            if (!is_array($meta)) continue;
            $artist = trim((string)($meta['artist_name'] ?? ''));
            $track = trim((string)($meta['track_name'] ?? ''));
            $release = isset($meta['release_name']) && trim((string)$meta['release_name']) !== '' ? (string)$meta['release_name'] : null;
            if ($artist === '' || $track === '') continue;
            if ($only !== null && !isset($only[(string)($kind === 'release' ? $release : $track)])) continue;

            $db->exec('SAVEPOINT undo_listen');
            $ids = Library::resolve($db, $uid, $artist, $track, $release, $meta);
            $back = match ($kind) {
                'artist' => $ids['track_artist_id'] === $s || ($ids['release_id'] !== null && (function () use ($owner, $ids, $s): bool {
                    $owner->execute([$ids['release_id']]);
                    return (int)$owner->fetchColumn() === $s;
                })()),
                'release' => $ids['release_id'] === $s,
                'track' => $ids['track_id'] === $s,
            };
            if (!$back) {
                $db->exec('ROLLBACK TO undo_listen');   // what resolve created for this listen is not kept
                $db->exec('RELEASE undo_listen');
                continue;
            }
            $db->exec('RELEASE undo_listen');
            $ids = UserNames::decorate($db, $uid, $ids);
            foreach ($listens as $l) {
                $update->execute([$ids['artist_id'], $ids['artist_name'], $ids['release_id'], $ids['release_name'], $ids['track_id'], $ids['track_name'], $uid, (int)$l['id']]);
                if ($l['track_id'] !== null) $sweepTracks[] = (int)$l['track_id'];
                if ($l['release_id'] !== null) $sweepReleases[] = (int)$l['release_id'];
                if ($l['artist_id'] !== null) $sweepArtists[] = (int)$l['artist_id'];
            }
            $result['listens'] += count($listens);
            $place = $kind === 'track' ? (string)$ids['track_name'] : ($ids['release_name'] !== null ? (string)$ids['release_name'] : (string)$ids['track_name'] . ' (no release)');
            $result['places'][$place] = ($result['places'][$place] ?? 0) + count($listens);
        }
        arsort($result['places']);

        // 4. A recorded merge: what else it changed.
        if ($log !== null) {
            if (!empty($log['mbid_copied']) && $kind !== 'track') {
                $table = $kind === 'artist' ? 'artists' : 'releases';
                $db->prepare("UPDATE {$table} SET mbid=NULL WHERE id=? AND mbid=?")->execute([$p, (string)$log['mbid_copied']]);
            }
            if ($kind === 'artist') {
                $keptR = array_flip(array_map('intval', $log['kept_releases'] ?? []));
                foreach (($log['release_artists'] ?? []) as $r) {
                    $rid = (int)$r['release_id'];
                    if (!isset($keptR[$rid])) $db->prepare('DELETE FROM user_release_artists WHERE user_id=? AND release_id=? AND artist_id=?')->execute([$uid, $rid, $p]);
                    $db->prepare('INSERT OR IGNORE INTO user_release_artists (user_id, release_id, artist_id, position) SELECT ?,?,?,? WHERE EXISTS (SELECT 1 FROM releases WHERE id=?)')
                       ->execute([$uid, $rid, $s, (int)$r['position'], $rid]);
                }
                $keptT = array_flip(array_map('intval', $log['kept_tracks'] ?? []));
                foreach (($log['track_artists'] ?? []) as $r) {
                    $tid = (int)$r['track_id'];
                    if (!isset($keptT[$tid])) $db->prepare('DELETE FROM user_track_artists WHERE user_id=? AND track_id=? AND artist_id=?')->execute([$uid, $tid, $p]);
                    $db->prepare('INSERT OR IGNORE INTO user_track_artists (user_id, track_id, artist_id, position) SELECT ?,?,?,? WHERE EXISTS (SELECT 1 FROM tracks WHERE id=?)')
                       ->execute([$uid, $tid, $s, (int)$r['position'], $tid]);
                }
            }
            if ($kind === 'release') {
                foreach (($log['artists'] ?? []) as $r) {
                    $db->prepare('INSERT OR IGNORE INTO user_release_artists (user_id, release_id, artist_id, position) SELECT ?,?,?,? WHERE EXISTS (SELECT 1 FROM artists WHERE id=?)')
                       ->execute([$uid, $s, (int)$r['artist_id'], (int)$r['position'], (int)$r['artist_id']]);
                }
                [$keptWas, $mergedWas] = array_map('boolval', $log['various'] ?? [false, false]);
                if ($mergedWas) Library::setVarious($db, $uid, $s, true);
                // The kept release loses the mark it got from this merge only when nothing else is merged into it any more.
                if (!$keptWas && self::into($db, $uid, 'release', $p, 0)['total'] === 0) Library::setVarious($db, $uid, $p, false);
            }
        }
        $db->prepare('DELETE FROM merge_log WHERE user_id=? AND kind=? AND source_id=?')->execute([$uid, $kind, $s]);
        $db->prepare('DELETE FROM merge_rules WHERE user_id=? AND source_id=target_id')->execute([$uid]);   // rules that lead nowhere

        // 5. Rows nothing uses any more (rows the merge created for the kept item, mostly).
        $swept = ListenCleanup::sweep($db, $uid, array_values(array_unique($sweepTracks)), array_values(array_unique($sweepReleases)), array_values(array_unique(array_diff($sweepArtists, [$s]))));
        return array_merge($result, $swept);
    }

    /* ---------------------------------------------------------------- helpers */

    /** SQL: the rule does not come from an artist merge (its source row's artist was merged into its target row's artist). */
    private static function notFromArtistMerge(string $src, string $dst): string
    {
        return "NOT EXISTS (SELECT 1 FROM merge_rules ma WHERE ma.user_id=m.user_id AND ma.kind='artist' AND ma.source_id={$src}.artist_id AND ma.target_id={$dst}.artist_id)";
    }

    private static function rows(PDO $db, string $sql, array $args): array
    {
        $q = $db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function col(PDO $db, string $sql, array $args): array
    {
        $q = $db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }
}
