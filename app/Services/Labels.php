<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Record labels, from MusicBrainz: a release lists its labels (one or several), and each label has its own page (/label/{id}) with
 * the artists and releases of your library it put out.
 *
 *  - labels: one row per label, told apart by its MusicBrainz id; a label MusicBrainz gives no id for is told apart by its name.
 *  - release_labels: which labels a MusicBrainz release lists, in its order. Keyed on the release MBID (as release_cache is), so
 *    every release of the library carrying that MBID shows them.
 *
 * Filled when a release's details are fetched (its cover job, Refresh); release_cache.labels keeps the same list as JSON.
 *
 * Merges are per account, like artist and release merges: a rule in merge_rules (kind 'label', source -> target) makes every list of
 * that account show the target wherever a release lists the source (Epitaph Europe -> Epitaph). The MusicBrainz data is untouched, so
 * Refresh keeps working and other accounts see both. A merged label's page leads to the kept one. Undo: Settings › Merges (MergeUndo).
 */
final class Labels
{
    /** Key of a label without an MBID: its name, lower case, spaces squeezed. */
    private static function nameKey(string $name): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $name)), 'UTF-8');
    }

    /** Creates the tables, and the first time, fills them from the labels already fetched (release_cache.labels). */
    public static function migrate(PDO $db): void
    {
        $have = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'release_labels'")->fetchColumn();
        $db->exec('CREATE TABLE IF NOT EXISTS labels (id INTEGER PRIMARY KEY, mbid TEXT, name TEXT NOT NULL, name_key TEXT NOT NULL,
                   logo_hash TEXT, logo_source TEXT, logo_url TEXT, logo_checked_at INTEGER, logo_attempts INTEGER NOT NULL DEFAULT 0, logo_error TEXT)');
        // The logo (App\Services\LabelLogos): logo_checked_at once the Label logos job looked on Wikidata (or a logo was picked by hand).
        $cols = array_column($db->query('PRAGMA table_info(labels)')->fetchAll(), 'name');
        foreach (['logo_hash TEXT', 'logo_source TEXT', 'logo_url TEXT', 'logo_checked_at INTEGER', 'logo_attempts INTEGER NOT NULL DEFAULT 0', 'logo_error TEXT'] as $def) {
            if (!in_array(strtok($def, ' '), $cols, true)) $db->exec('ALTER TABLE labels ADD COLUMN ' . $def);
        }
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_labels_mbid ON labels(mbid) WHERE mbid IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_labels_name_key ON labels(name_key) WHERE mbid IS NULL');
        $db->exec('CREATE TABLE IF NOT EXISTS release_labels (release_mbid TEXT NOT NULL, label_id INTEGER NOT NULL, position INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (release_mbid, label_id))');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_release_labels_label ON release_labels(label_id)');
        if ($have) return;
        $rows = $db->query("SELECT release_mbid, labels FROM release_cache WHERE labels IS NOT NULL AND labels <> '[]'")->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($rows === []) return;
        $db->beginTransaction();
        try {
            foreach ($rows as $mbid => $json) {
                $list = json_decode((string)$json, true);
                if (is_array($list)) self::save($db, (string)$mbid, $list);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** The id of a label, created on first sight. Its name follows what MusicBrainz says now. */
    private static function idFor(PDO $db, string $name, ?string $mbid): int
    {
        if ($mbid !== null) {
            $q = $db->prepare('SELECT id, name FROM labels WHERE mbid = ?');
            $q->execute([$mbid]);
            $row = $q->fetch();
            $q->closeCursor();
            if ($row) {
                if ((string)$row['name'] !== $name) $db->prepare('UPDATE labels SET name = ?, name_key = ? WHERE id = ?')->execute([$name, self::nameKey($name), (int)$row['id']]);
                return (int)$row['id'];
            }
            $db->prepare('INSERT INTO labels (mbid, name, name_key) VALUES (?, ?, ?)')->execute([$mbid, $name, self::nameKey($name)]);
            return (int)$db->lastInsertId();
        }
        $q = $db->prepare('SELECT id FROM labels WHERE mbid IS NULL AND name_key = ?');
        $q->execute([self::nameKey($name)]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        if ($id !== false) return (int)$id;
        $db->prepare('INSERT INTO labels (mbid, name, name_key) VALUES (NULL, ?, ?)')->execute([$name, self::nameKey($name)]);
        return (int)$db->lastInsertId();
    }

    /**
     * Keeps the labels of a MusicBrainz release, replacing what it listed before.
     * @param list<array{name:string,mbid:?string}> $labels
     */
    public static function save(PDO $db, string $releaseMbid, array $labels): void
    {
        $db->prepare('DELETE FROM release_labels WHERE release_mbid = ?')->execute([$releaseMbid]);
        $add = $db->prepare('INSERT OR IGNORE INTO release_labels (release_mbid, label_id, position) VALUES (?, ?, ?)');
        foreach (array_values($labels) as $i => $l) {
            $name = trim((string)($l['name'] ?? ''));
            if ($name === '') continue;
            $mbid = is_string($l['mbid'] ?? null) && preg_match('/^[a-f0-9-]{36}$/', $l['mbid']) ? $l['mbid'] : null;
            $add->execute([$releaseMbid, self::idFor($db, $name, $mbid), $i]);
        }
    }

    /**
     * The labels of a release, in MusicBrainz's order; with $uid, a label this account merged shows as the kept one (once).
     * @return list<array{id:int,name:string,mbid:?string}>
     */
    public static function forRelease(PDO $db, string $releaseMbid, ?int $uid = null): array
    {
        if ($releaseMbid === '') return [];
        $q = $db->prepare("SELECT COALESCE(t.id, l.id) AS id, COALESCE(t.name, l.name) AS name, CASE WHEN t.id IS NULL THEN l.mbid ELSE t.mbid END AS mbid
                           FROM release_labels rl JOIN labels l ON l.id = rl.label_id
                           LEFT JOIN merge_rules m ON m.user_id = ? AND m.kind = 'label' AND m.source_id = rl.label_id LEFT JOIN labels t ON t.id = m.target_id
                           WHERE rl.release_mbid = ? ORDER BY rl.position");
        $q->execute([$uid ?? 0, $releaseMbid]);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $out[(int)$r['id']] ??= ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'mbid' => $r['mbid'] !== null ? (string)$r['mbid'] : null];
        }
        return array_values($out);
    }

    /** The label this account shows instead of $id: the one it was merged into, else $id itself. */
    public static function alias(PDO $db, int $uid, int $id): int
    {
        $q = $db->prepare("SELECT target_id FROM merge_rules WHERE user_id = ? AND kind = 'label' AND source_id = ?");
        $q->execute([$uid, $id]);
        $t = $q->fetchColumn();
        return $t === false ? $id : (int)$t;
    }

    /** Whether a label has releases in this account's listens (itself, or a label merged into it). */
    public static function inLibrary(PDO $db, int $uid, int $id): bool
    {
        $q = $db->prepare('SELECT 1 FROM listens WHERE user_id = :u AND release_id IN (' . self::releaseIdsSql() . ') LIMIT 1');
        $q->execute([':u' => $uid, ':label' => $id]);
        return (bool)$q->fetchColumn();
    }

    /**
     * Merges label $secondary into $primary for this account: lists show $primary wherever a release lists $secondary, and labels
     * merged into $secondary before now go to $primary too (undo points them back: the record lists them).
     */
    public static function merge(PDO $db, int $uid, int $primary, int $secondary): void
    {
        if ($primary === $secondary) throw new \InvalidArgumentException('Pick a different label.');
        if (self::find($db, $primary) === null || self::find($db, $secondary) === null) throw new \InvalidArgumentException('That label no longer exists.');
        if (self::alias($db, $uid, $primary) !== $primary) throw new \InvalidArgumentException('The kept label was itself merged into another one.');
        if (self::alias($db, $uid, $secondary) !== $secondary) throw new \InvalidArgumentException('That label is already merged into another one.');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q = $db->prepare("SELECT id FROM merge_rules WHERE user_id = ? AND kind = 'label' AND target_id = ?");
            $q->execute([$uid, $secondary]);
            $reaimed = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            $db->prepare("UPDATE merge_rules SET target_id = ? WHERE user_id = ? AND kind = 'label' AND target_id = ?")->execute([$primary, $uid, $secondary]);
            $db->prepare("INSERT INTO merge_rules (user_id, kind, source_id, target_id) VALUES (?, 'label', ?, ?)")->execute([$uid, $secondary, $primary]);
            $db->prepare("INSERT OR REPLACE INTO merge_log (user_id, kind, source_id, target_id, created_at, data) VALUES (?, 'label', ?, ?, ?, ?)")
               ->execute([$uid, $secondary, $primary, time(), json_encode(['reaimed' => $reaimed])]);
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (\Throwable $ignored) {}
            throw $e;
        }
    }

    /**
     * The merge window's list (GET /merge/search?kind=label): the other labels of this account's library, the closest names first
     * (what was typed, else the name of the label on the page), then the most played.
     * @return list<array{id:int,label:string,sub:string,plays:int,art:?string}>
     */
    public static function mergeSearch(PDO $db, int $uid, int $currentId, string $query, int $limit = 10): array
    {
        $cur = self::find($db, $currentId);
        if ($cur === null) return [];
        $query = trim($query);
        $want = Merger::norm($query !== '' ? $query : $cur['name']);
        $q = $db->prepare('SELECT x.label_id, SUM(x.n) AS plays, COUNT(DISTINCT x.release_id) AS releases, l.name, l.logo_hash
                           FROM (' . self::playsSql() . ') x JOIN labels l ON l.id = x.label_id WHERE x.label_id <> CAST(:cur AS INTEGER) GROUP BY x.label_id');   // the mapped id has no type: compared as a number
        $q->execute([':u' => $uid, ':cur' => $currentId]);
        $scored = [];
        foreach ($q->fetchAll() as $r) {
            $have = Merger::norm((string)$r['name']);
            if ($query !== '' && !str_contains($have, $want) && Merger::similarity($want, $have) < 60) continue;
            $score = Merger::similarity($want, $have) + ($want !== '' && str_contains($have, $want) ? 100 : 0);
            $scored[] = ['score' => $score, 'row' => $r];
        }
        usort($scored, static fn(array $x, array $y): int => ($y['score'] <=> $x['score']) ?: ((int)$y['row']['plays'] <=> (int)$x['row']['plays']));
        return array_map(static function (array $s): array {
            $r = $s['row'];
            $n = (int)$r['releases'];
            $logo = (string)($r['logo_hash'] ?? '');
            return ['id' => (int)$r['label_id'], 'label' => (string)$r['name'], 'sub' => number_format($n) . ($n === 1 ? ' release' : ' releases'),
                    'plays' => (int)$r['plays'], 'art' => $logo !== '' ? LabelLogos::url((int)$r['label_id'], $logo) : null];
        }, array_slice($scored, 0, $limit));
    }

    /**
     * Changes whenever the label data the jobs write changes (labels of releases, new labels, logos checked or fetched, release MBIDs
     * set), none of which a POST reports: part of the cache key of the Labels pages. About 2 ms.
     */
    public static function dataVersion(PDO $db): string
    {
        return (string)$db->query("SELECT (SELECT COUNT(*) || ':' || COALESCE(MAX(rowid), 0) FROM release_labels) || ':'
            || (SELECT COUNT(*) || ':' || COALESCE(MAX(id), 0) || ':' || COUNT(logo_hash) || ':' || TOTAL(logo_checked_at) FROM labels) || ':'
            || (SELECT COUNT(mbid) FROM releases)")->fetchColumn();
    }

    /** @return ?array{id:int,name:string,mbid:?string,logo_hash:?string,logo_source:?string,logo_url:?string} */
    public static function find(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT id, name, mbid, logo_hash, logo_source, logo_url FROM labels WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch();
        return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'mbid' => $r['mbid'] !== null ? (string)$r['mbid'] : null,
                     'logo_hash' => $r['logo_hash'] !== null ? (string)$r['logo_hash'] : null, 'logo_source' => $r['logo_source'] !== null ? (string)$r['logo_source'] : null,
                     'logo_url' => $r['logo_url'] !== null ? (string)$r['logo_url'] : null] : null;
    }

    /**
     * Plays per release of the library (index only), joined to the labels their MusicBrainz release lists; a label this account merged
     * counts as the kept one, and a release listing both counts once.
     */
    private static function playsSql(bool $range = false): string
    {
        $when = $range ? ' AND listened_at >= :from AND listened_at < :to' : '';   // a period of My Library (binds :from and :to)

        return "SELECT DISTINCT COALESCE(m.target_id, rl.label_id) AS label_id, p.release_id, p.n, p.last
                FROM (SELECT release_id, COUNT(*) AS n, MAX(listened_at) AS last FROM listens INDEXED BY idx_listens_user_release
                    WHERE user_id = :u AND release_id IS NOT NULL{$when} GROUP BY release_id) p
                JOIN releases r ON r.id = p.release_id JOIN release_labels rl ON rl.release_mbid = r.mbid
                LEFT JOIN merge_rules m ON m.user_id = :u AND m.kind = 'label' AND m.source_id = rl.label_id";
    }

    /** How many labels have listens (the Overview card), or listens in a period (the API's info). */
    public static function count(PDO $db, int $uid, int $from = 0, int $to = 4102444800): int
    {
        $range = $from > 0 || $to < 4102444800;
        $q = $db->prepare('SELECT COUNT(DISTINCT label_id) FROM (' . self::playsSql($range) . ')');
        $q->execute([':u' => $uid] + ($range ? [':from' => $from, ':to' => $to] : []));
        return (int)$q->fetchColumn();
    }

    /**
     * My Library's Labels tab: the labels of the listens of [$from, $to), most played first or in another order of
     * Timeline::SORTS ($limit from $offset), each with its logo or the cover of its most played release, how many releases and
     * artists of the library it has, and its last play.
     * @return list<array{label_id:int,name:string,mbid:string,plays:int,last_played:int,releases:int,artists:int,artwork_url:?string,is_logo:bool}>
     */
    public static function library(PDO $db, int $uid, int $limit, int $offset, int $from = 0, int $to = 4102444800, string $sort = 'plays'): array
    {
        $order = ['plays' => 'plays DESC, l.name', 'fewest' => 'plays ASC, l.name', 'az' => 'sort_key(l.name) ASC, l.name', 'za' => 'sort_key(l.name) DESC, l.name',
            'recent' => 'last_played DESC, l.name', 'oldest' => 'last_played ASC, l.name'][$sort] ?? 'plays DESC, l.name';
        $range = $from > 0 || $to < 4102444800;
        $q = $db->prepare('SELECT x.label_id, SUM(x.n) AS plays, MAX(x.last) AS last_played, COUNT(DISTINCT x.release_id) AS releases, l.name, l.mbid, l.logo_hash
                           FROM (' . self::playsSql($range) . ') x JOIN labels l ON l.id = x.label_id
                           GROUP BY x.label_id ORDER BY ' . $order . ', x.label_id LIMIT :lim OFFSET :off');
        $q->bindValue(':u', $uid, PDO::PARAM_INT);
        if ($range) {
            $q->bindValue(':from', $from, PDO::PARAM_INT);
            $q->bindValue(':to', $to, PDO::PARAM_INT);
        }
        $q->bindValue(':lim', $limit, PDO::PARAM_INT);
        $q->bindValue(':off', $offset, PDO::PARAM_INT);
        $q->execute();
        $rows = $q->fetchAll();
        if ($rows === []) return [];
        $ids = implode(',', array_map(static fn(array $r): int => (int)$r['label_id'], $rows));
        // Per label: its most played release (for the cover when it has no logo) and how many artists the listens of the period were
        // scrobbled under.
        $top = []; $artists = [];
        $q = $db->prepare('SELECT label_id, release_id, n FROM (' . self::playsSql($range) . ') WHERE label_id IN (' . $ids . ') ORDER BY n DESC');
        $q->execute([':u' => $uid] + ($range ? [':from' => $from, ':to' => $to] : []));
        foreach ($q->fetchAll() as $r) $top[(int)$r['label_id']] ??= (int)$r['release_id'];
        // The artists of each release first (one read of the release index), then the labels: joining listens straight to the labels
        // made SQLite read every listen once per label of the page (3 s instead of 0.5).
        $q = $db->prepare("SELECT COALESCE(m.target_id, rl.label_id) AS lid, COUNT(DISTINCT p.artist_id) FROM (SELECT DISTINCT release_id, artist_id FROM listens INDEXED BY idx_listens_user_release
                               WHERE user_id = ? AND release_id IS NOT NULL" . ($range ? ' AND listened_at >= ? AND listened_at < ?' : '') . ") p
                           JOIN releases r ON r.id = p.release_id JOIN release_labels rl ON rl.release_mbid = r.mbid
                           LEFT JOIN merge_rules m ON m.user_id = ? AND m.kind = 'label' AND m.source_id = rl.label_id
                           WHERE COALESCE(m.target_id, rl.label_id) IN (" . $ids . ') GROUP BY lid');
        $q->execute($range ? [$uid, $from, $to, $uid] : [$uid, $uid]);
        $artists = array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['label_id'];
            $logo = (string)($r['logo_hash'] ?? '');
            $out[] = [
                'label_id' => $id, 'name' => (string)$r['name'], 'mbid' => (string)($r['mbid'] ?? ''),
                'plays' => (int)$r['plays'], 'last_played' => (int)$r['last_played'], 'releases' => (int)$r['releases'], 'artists' => (int)($artists[$id] ?? 0),
                'artwork_url' => $logo !== '' ? LabelLogos::url($id, $logo) : (isset($top[$id]) ? Library::artworkUrl($db, $uid, $top[$id]) : null),
                'is_logo' => $logo !== '',
            ];
        }
        return $out;
    }

    /** SQL list of the library's release ids on a label (every release whose MBID lists it, or a label this account merged into it). */
    public static function releaseIdsSql(): string
    {
        return "SELECT r.id FROM releases r JOIN release_labels rl ON rl.release_mbid = r.mbid
                WHERE rl.label_id = :label OR rl.label_id IN (SELECT source_id FROM merge_rules WHERE user_id = :u AND kind = 'label' AND target_id = :label)";
    }

    /**
     * What a label page shows: plays and first listen, the releases (most played first), the artists (by their plays on it) and the
     * tracks of those releases (most played first, as on an artist page).
     * @return array{plays:int,first:?int,releases:list<array>,artists:list<array>,tracks:list<array>}
     */
    public static function page(PDO $db, int $uid, int $labelId): array
    {
        $q = $db->prepare('SELECT l.release_id, COUNT(*) AS plays, MIN(l.listened_at) AS first, MAX(l.listened_at) AS last_played
                           FROM listens l WHERE l.user_id = :u AND l.release_id IN (' . self::releaseIdsSql() . ') GROUP BY l.release_id');
        $q->execute([':u' => $uid, ':label' => $labelId]);
        $byRelease = [];
        $plays = 0; $first = null;
        foreach ($q->fetchAll() as $r) {
            $byRelease[(int)$r['release_id']] = $r;
            $plays += (int)$r['plays'];
            $first = $first === null ? (int)$r['first'] : min($first, (int)$r['first']);
        }
        if ($byRelease === []) return ['plays' => 0, 'first' => null, 'releases' => [], 'artists' => [], 'tracks' => []];

        // Releases, with the artists they are credited to (Various Artists, or the artists you set, replace the scrobbled one).
        $ids = array_keys($byRelease);
        $rows = $db->query('SELECT r.id, r.title, r.mbid, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id WHERE r.id IN (' . implode(',', $ids) . ')')->fetchAll();
        $credited = Library::releaseLabels($db, $uid, $ids);
        $releases = [];
        foreach ($rows as $r) {
            $rid = (int)$r['id'];
            $artistId = $r['artist_id'] !== null ? (int)$r['artist_id'] : null;
            $artistName = $artistId !== null ? (string)UserNames::name($db, $uid, 'artist', $artistId, (string)$r['artist_name']) : '';
            if (isset($credited[$rid])) { $artistName = (string)$credited[$rid]['label']; $artistId = $credited[$rid]['artist_id']; }
            $releases[] = [
                'release_id' => $rid,
                'title' => (string)UserNames::name($db, $uid, 'release', $rid, (string)$r['title']),
                'mbid' => (string)($r['mbid'] ?? ''),
                'artist_id' => $artistId,
                'artist_name' => $artistName,
                'plays' => (int)$byRelease[$rid]['plays'],
                'last_played' => (int)$byRelease[$rid]['last_played'],
                'artwork_url' => Library::artworkUrl($db, $uid, $rid),
            ];
        }
        usort($releases, static fn(array $a, array $b): int => ($b['plays'] <=> $a['plays']) ?: strnatcasecmp($a['title'], $b['title']));

        // Artists: the ones the listens were scrobbled under, counted on this label's releases only.
        $q = $db->prepare('SELECT l.artist_id, a.name, a.mbid, COUNT(*) AS plays, MAX(l.listened_at) AS last_played, COUNT(DISTINCT l.release_id) AS releases
                           FROM listens l JOIN artists a ON a.id = l.artist_id
                           WHERE l.user_id = :u AND l.release_id IN (' . self::releaseIdsSql() . ')
                           GROUP BY l.artist_id ORDER BY plays DESC');
        $q->execute([':u' => $uid, ':label' => $labelId]);
        $artists = [];
        foreach ($q->fetchAll() as $r) {
            $aid = (int)$r['artist_id'];
            $name = (string)UserNames::name($db, $uid, 'artist', $aid, (string)$r['name']);
            $artists[] = [
                'artist_id' => $aid, 'name' => $name, 'mbid' => (string)($r['mbid'] ?? ''),
                'plays' => (int)$r['plays'], 'last_played' => (int)$r['last_played'], 'releases' => (int)$r['releases'],
                'artwork_url' => Timeline::artistCover($db, $uid, (string)$r['name'], 0, 4102444800, $aid),
            ];
        }
        // Tracks of those releases: their own artist (or the artists you set on the track), the release they are on and its cover.
        $q = $db->prepare('SELECT t.id AS track_id, t.name AS track_name, t.release_id, t.artist_id, a.name AS artist_name, COUNT(*) AS plays, MAX(l.listened_at) AS last_played
                           FROM listens l JOIN tracks t ON t.id = l.track_id LEFT JOIN artists a ON a.id = t.artist_id
                           WHERE l.user_id = :u AND l.release_id IN (' . self::releaseIdsSql() . ')
                           GROUP BY t.id');
        $q->execute([':u' => $uid, ':label' => $labelId]);
        $rows = $q->fetchAll();
        $trackArtists = Library::trackLabels($db, $uid, array_map(static fn(array $r): int => (int)$r['track_id'], $rows));
        $relById = array_column($releases, null, 'release_id');
        $tracks = [];
        foreach ($rows as $r) {
            $tid = (int)$r['track_id'];
            $rid = $r['release_id'] !== null ? (int)$r['release_id'] : null;
            $artistId = $r['artist_id'] !== null ? (int)$r['artist_id'] : null;
            $artistName = $artistId !== null ? (string)UserNames::name($db, $uid, 'artist', $artistId, (string)$r['artist_name']) : '';
            if (isset($trackArtists[$tid])) { $artistName = (string)$trackArtists[$tid]['label']; $artistId = $trackArtists[$tid]['artist_id']; }
            $rel = $rid !== null ? ($relById[$rid] ?? null) : null;
            $tracks[] = [
                'track_id' => $tid,
                'track_name' => (string)UserNames::name($db, $uid, 'track', $tid, (string)$r['track_name']),
                'artist_id' => $artistId, 'artist_name' => $artistName,
                'release_id' => $rid, 'release_title' => (string)($rel['title'] ?? ''),
                'release_artist_id' => $rel['artist_id'] ?? null, 'release_artist_name' => (string)($rel['artist_name'] ?? ''),
                'plays' => (int)$r['plays'], 'last_played' => (int)$r['last_played'],
                'artwork_url' => $rel['artwork_url'] ?? null,
            ];
        }
        usort($tracks, static fn(array $a, array $b): int => ($b['plays'] <=> $a['plays']) ?: strnatcasecmp($a['track_name'], $b['track_name']));
        return ['plays' => $plays, 'first' => $first, 'releases' => $releases, 'artists' => $artists, 'tracks' => $tracks];
    }
}
