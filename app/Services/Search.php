<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * The top-bar search, split by kind: the artists, releases and tracks whose name (as the user renamed it) contains the term, each
 * with its plays and last play, most played first. Only items with listens of this user are listed; an artist without listens of
 * its own is listed when it is credited on a combined artist that has some (its credited plays).
 */
final class Search
{
    public const KINDS = ['artists', 'releases', 'tracks'];

    /** LIKE pattern of a term: invisible characters ignored (as in the listen search), wildcards escaped. */
    private static function like(string $term): string
    {
        return '%' . addcslashes(Library::visible($term), '%_\\') . '%';
    }

    /** SQL of the ids of one kind whose name, or the user's own name for it, contains the term. */
    private static function matching(string $table, string $kind, string $nameCol, int $uid): string
    {
        return "SELECT x.id FROM {$table} x LEFT JOIN user_names n ON n.user_id = {$uid} AND n.kind = '{$kind}' AND n.entity_id = x.id
                WHERE COALESCE(n.name, x.{$nameCol}) LIKE ? ESCAPE '\\'";
    }

    /**
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    public static function find(PDO $db, int $uid, string $kind, string $term, int $limit, int $offset = 0): array
    {
        return match ($kind) {
            'artists' => self::artists($db, $uid, $term, $limit, $offset),
            'releases' => self::releases($db, $uid, $term, $limit, $offset),
            default => self::tracks($db, $uid, $term, $limit, $offset),
        };
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    private static function artists(PDO $db, int $uid, string $term, int $limit, int $offset): array
    {
        $like = self::like($term);
        $q = $db->prepare('SELECT artist_id AS id, COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens
                           WHERE user_id = ? AND artist_id IN (' . self::matching('artists', 'artist', 'name', $uid) . ') GROUP BY artist_id');
        $q->execute([$uid, $like]);
        $found = [];
        foreach ($q->fetchAll() as $r) {
            $found[(int)$r['id']] = ['id' => (int)$r['id'], 'plays' => (int)$r['plays'], 'credited' => 0, 'last_played' => (int)$r['last_played']];
        }
        // Credited artists without listens of their own ("Agallah" of "D&D Cypher All Stars ft. Agallah, ..."): their credited plays.
        $q = $db->prepare('SELECT x.id FROM (' . self::matching('artists', 'artist', 'name', $uid) . ') x LIMIT 300');
        $q->execute([$like]);
        foreach (array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            if (isset($found[$id])) continue;
            $combined = array_map(static fn(array $c): int => (int)$c['id'], ArtistCredits::combinedFor($db, $id));
            if ($combined === []) continue;
            $in = implode(',', $combined);
            $c = $db->prepare("SELECT COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE user_id = ? AND artist_id IN ($in)");
            $c->execute([$uid]);
            $r = $c->fetch();
            if ((int)$r['plays'] > 0) {
                $found[$id] = ['id' => $id, 'plays' => 0, 'credited' => (int)$r['plays'], 'last_played' => (int)$r['last_played']];
            }
        }
        usort($found, static fn(array $a, array $b): int => (($b['plays'] + $b['credited']) <=> ($a['plays'] + $a['credited'])) ?: ($a['id'] <=> $b['id']));
        $total = count($found);
        $rows = [];
        $n = $db->prepare('SELECT name, mbid FROM artists WHERE id = ?');
        foreach (array_slice($found, $offset, $limit) as $f) {
            $n->execute([$f['id']]);
            $a = $n->fetch() ?: [];
            $original = (string)($a['name'] ?? '');
            $f['mbid'] = (string)($a['mbid'] ?? '');
            $n->closeCursor();
            $f['artist_id'] = $f['id'];
            $f['name'] = (string)UserNames::name($db, $uid, 'artist', $f['id'], $original);
            $f['artwork_url'] = Timeline::artistCover($db, $uid, $original, 0, 4102444800, (int)$f['id']);
            $rows[] = $f;
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    private static function releases(PDO $db, int $uid, string $term, int $limit, int $offset): array
    {
        $like = self::like($term);
        $sql = 'FROM listens WHERE user_id = ? AND release_id IN (' . self::matching('releases', 'release', 'title', $uid) . ')';
        $q = $db->prepare("SELECT COUNT(DISTINCT release_id) $sql");
        $q->execute([$uid, $like]);
        $total = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT release_id AS id, COUNT(*) AS plays, MAX(listened_at) AS last_played $sql GROUP BY release_id ORDER BY plays DESC, release_id LIMIT ? OFFSET ?");
        $q->execute([$uid, $like, $limit, $offset]);
        $rows = $q->fetchAll();
        $labels = Library::releaseLabels($db, $uid, array_map(static fn(array $r): int => (int)$r['id'], $rows));
        $info = $db->prepare('SELECT r.title, r.mbid, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id WHERE r.id = ?');
        foreach ($rows as &$r) {
            $id = (int)$r['id'];
            $info->execute([$id]);
            $i = $info->fetch() ?: [];
            $info->closeCursor();
            $r['release_id'] = $id;
            $r['name'] = (string)UserNames::name($db, $uid, 'release', $id, (string)($i['title'] ?? ''));
            $r['mbid'] = (string)($i['mbid'] ?? '');
            $r['artist_id'] = !empty($i['artist_id']) ? (int)$i['artist_id'] : null;
            $r['artist_name'] = $r['artist_id'] !== null ? (string)UserNames::name($db, $uid, 'artist', $r['artist_id'], (string)$i['artist_name']) : '';
            if (isset($labels[$id])) {   // Various Artists, or artists edited by hand
                $r['artist_label'] = $labels[$id]['label'];
                $r['label_artist_id'] = $labels[$id]['artist_id'];
            }
            $r['artwork_url'] = Library::artworkUrl($db, $uid, $id);
            $r['plays'] = (int)$r['plays'];
            $r['last_played'] = (int)$r['last_played'];
        }
        unset($r);

        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    private static function tracks(PDO $db, int $uid, string $term, int $limit, int $offset): array
    {
        $like = self::like($term);
        $sql = 'FROM listens WHERE user_id = ? AND track_id IN (' . self::matching('tracks', 'track', 'name', $uid) . ')';
        $q = $db->prepare("SELECT COUNT(DISTINCT track_id) $sql");
        $q->execute([$uid, $like]);
        $total = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT track_id AS id, COUNT(*) AS plays, MAX(listened_at) AS last_played $sql GROUP BY track_id ORDER BY plays DESC, track_id LIMIT ? OFFSET ?");
        $q->execute([$uid, $like, $limit, $offset]);
        $rows = $q->fetchAll();
        $labels = Library::trackLabels($db, $uid, array_map(static fn(array $r): int => (int)$r['id'], $rows));
        $info = $db->prepare('SELECT t.name, t.artist_id, t.release_id, a.name AS artist_name, r.title AS release_title
                              FROM tracks t LEFT JOIN artists a ON a.id = t.artist_id LEFT JOIN releases r ON r.id = t.release_id WHERE t.id = ?');
        foreach ($rows as &$r) {
            $id = (int)$r['id'];
            $info->execute([$id]);
            $i = $info->fetch() ?: [];
            $info->closeCursor();
            $r['track_id'] = $id;
            $r['name'] = (string)UserNames::name($db, $uid, 'track', $id, (string)($i['name'] ?? ''));
            $r['artist_id'] = !empty($i['artist_id']) ? (int)$i['artist_id'] : null;
            $r['artist_name'] = $r['artist_id'] !== null ? (string)UserNames::name($db, $uid, 'artist', $r['artist_id'], (string)$i['artist_name']) : '';
            $r['release_id'] = !empty($i['release_id']) ? (int)$i['release_id'] : null;
            $r['release_name'] = $r['release_id'] !== null ? (string)UserNames::name($db, $uid, 'release', $r['release_id'], (string)$i['release_title']) : '';
            if (isset($labels[$id])) {   // artists edited by hand
                $r['artist_label'] = $labels[$id]['label'];
                $r['label_artist_id'] = $labels[$id]['artist_id'];
            }
            $r['artwork_url'] = $r['release_id'] !== null ? Library::artworkUrl($db, $uid, $r['release_id']) : null;
            $r['plays'] = (int)$r['plays'];
            $r['last_played'] = (int)$r['last_played'];
        }
        unset($r);

        return ['rows' => $rows, 'total' => $total];
    }
}
