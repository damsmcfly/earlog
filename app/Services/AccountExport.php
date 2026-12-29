<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Exports a whole account, for another Earlog server (AccountImport reads it back): a ZIP with
 *   earlog.json            what the file is (format, version, account, counts)
 *   account.json               the account's own data: profile visibility and theme, merge rules and their undo records, name edits,
 *                              artist lists set by hand, Various Artists marks, chosen same-name artists and releases, deleted listens,
 *                              skipped review items, past imports
 *   library/artists.jsonl      the artists, releases and tracks all of that refers to, with their export id (this server's id), the
 *   library/releases.jsonl     names, MBIDs and lookup state that the other server matches or creates them from, the credits of
 *   library/tracks.jsonl       combined artists, the lookup candidates (review queues) and the custom covers
 *   library/covers.jsonl       cover and release data cached for the releases' MBIDs (with the pictures only)
 *   library/artist-pictures.jsonl  artist pictures from Deezer (with the pictures only)
 *   listens/YYYY/M.jsonl       every listen as stored: time, names shown, the scrobble as received (metadata_json, unchanged) and
 *                              the export ids of its artist, release and track
 *   pictures/...               custom covers and pictures added by hand (always); downloaded covers and Deezer pictures (optional)
 * Ids are this server's: AccountImport maps each one to the matching or new row of the other server.
 */
final class AccountExport
{
    public const VERSION = 1;
    private const BATCH = 2000;
    private const ARTIST_COLUMNS = ['name', 'mbid', 'last_error', 'mbid_locked', 'credits_manual', 'credits_off', 'deep_looked_up_at'];
    private const RELEASE_COLUMNS = ['title', 'artist_id', 'mbid', 'last_error', 'looked_up_at', 'mbid_locked', 'deep_looked_up_at'];

    /**
     * Write a new whole-account export of $uid (its previous one is deleted).
     *
     * @param bool $pictures include the downloaded covers and Deezer artist pictures (custom ones are always included)
     * @param null|callable(int):void $progress called with the number of listens written, every 20,000
     * @return array{path:string,name:string,kind:string,created_at:int,listens:int,pictures:bool,size:int}
     */
    public static function run(PDO $db, int $uid, bool $pictures = true, ?callable $progress = null): array
    {
        $file = HistoryExport::start($db, $uid);
        $now = $file['now'];
        $name = 'earlog-account_' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $file['username']) . '_' . date('Y-m-d_His', $now) . '.zip';

        $zip = new ZipWriter($file['part']);
        try {
            $account = self::account($db, $uid);
            [$artists, $releases, $tracks] = self::library($db, $uid, $account);
            $counts = ['artists' => count($artists), 'releases' => count($releases), 'tracks' => count($tracks)];

            // Artists: their rows, credits, lookup candidates, and the picture added by hand.
            $custom = self::galleryPictures($db, $uid, array_flip(array_map('intval', array_keys($artists))));
            $pictureFiles = [];
            $zip->begin('library/artists.jsonl', $now);
            $extra = [
                'credits' => self::rowsBy($db, 'artist_credits', 'artist_id', array_keys($artists)),
                'candidates' => self::rowsBy($db, 'artist_candidates', 'artist_id', array_keys($artists)),
                'credit_candidates' => self::rowsBy($db, 'artist_credit_candidates', 'artist_id', array_keys($artists)),
                'release_check' => self::rowsBy($db, 'artist_release_checks', 'artist_id', array_keys($artists)),
            ];
            foreach ($artists as $id => $a) {
                $line = ['id' => $id] + $a;
                foreach ($extra as $k => $rows) {
                    if (isset($rows[$id])) {
                        $line[$k] = $k === 'release_check' ? $rows[$id][0] : $rows[$id];
                    }
                }
                if (isset($custom[$id])) {   // the gallery: pictures added by hand ("mine": added by this account) and this account's pick
                    $line += $custom[$id];
                    foreach ($custom[$id]['pictures'] ?? [] as $p) {
                        $pictureFiles[] = ['pictures/artists/gallery/' . $p['file'] . '.jpg', \App\Shards::file(ArtistImages::directory() . '/gallery', $p['file'] . '.jpg')];
                        $pictureFiles[] = ['pictures/artists/gallery/' . $p['file'] . '-250.jpg', \App\Shards::file(ArtistImages::directory() . '/gallery', $p['file'] . '-250.jpg')];
                    }
                }
                $zip->add(self::json($line) . "\n");
            }

            // Releases: rows, candidates, custom cover.
            $zip->begin('library/releases.jsonl', $now);
            $candidates = self::rowsBy($db, 'release_candidates', 'release_id', array_keys($releases));
            $artwork = self::rowsBy($db, 'release_artwork', 'release_id', array_keys($releases));
            $counts['custom_covers'] = 0;
            foreach ($releases as $id => $r) {
                $line = ['id' => $id] + $r;
                if (isset($candidates[$id])) {
                    $line['candidates'] = $candidates[$id];
                }
                if (isset($artwork[$id])) {
                    $art = $artwork[$id][0];
                    $art['mine'] = (int)($art['user_id'] ?? 0) === $uid;
                    unset($art['user_id']);
                    $line['artwork'] = $art;
                    foreach ([true, false] as $full) {
                        $path = Artwork::path($id, (string)$art['hash'], $full);
                        $pictureFiles[] = ['pictures/custom-covers/' . basename($path), $path];
                    }
                    $counts['custom_covers']++;
                }
                $zip->add(self::json($line) . "\n");
            }

            $zip->begin('library/tracks.jsonl', $now);
            foreach ($tracks as $id => $t) {
                $zip->add(self::json(['id' => $id] + $t) . "\n");
            }

            // Downloaded covers (release data cached by MBID) and Deezer pictures: only when asked for.
            $counts['covers'] = 0;
            $counts['artist_pictures'] = count($custom);
            if ($pictures) {
                $mbids = [];
                foreach ($releases as $r) {
                    if (is_string($r['mbid']) && $r['mbid'] !== '') {
                        $mbids[strtolower($r['mbid'])] = true;
                    }
                }
                $zip->begin('library/covers.jsonl', $now);
                foreach (array_chunk(array_keys($mbids), 500) as $chunk) {
                    $q = $db->prepare('SELECT * FROM release_cache WHERE release_mbid IN (' . self::marks($chunk) . ')');
                    $q->execute($chunk);
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $art = is_string($c['artwork_file']) ? basename($c['artwork_file']) : '';
                        if ($art !== '' && ($artPath = \App\Shards::find(self::coverDir(), $art)) !== null) {
                            $pictureFiles[] = ['pictures/covers/' . $art, $artPath];
                            $counts['covers']++;
                        }   // a row naming a file that is not there is skipped by the import (its cover is downloaded again)
                        $zip->add(self::json($c) . "\n");
                    }
                }
                $zip->begin('library/artist-pictures.jsonl', $now);
                $seen = [];
                foreach ($artists as $a) {
                    $key = ArtistImages::key((string)$a['name']);
                    $meta = \App\Shards::file(ArtistImages::directory() . '/meta', $key . '.json');
                    if (isset($seen[$key]) || !is_file($meta)) {
                        continue;
                    }
                    $seen[$key] = true;
                    $m = json_decode((string)@file_get_contents($meta), true);
                    if (!is_array($m)) {
                        continue;
                    }
                    $zip->add(self::json(['key' => $key, 'meta' => $m]) . "\n");
                    if (($m['status'] ?? '') === 'ok' && ArtistImages::imagePathForKey($key, true) !== null) {
                        $pictureFiles[] = ['pictures/artists/' . $key . '.jpg', \App\Shards::file(ArtistImages::directory(), $key . '.jpg')];
                        $pictureFiles[] = ['pictures/artists/' . $key . '-250.jpg', \App\Shards::file(ArtistImages::directory(), $key . '-250.jpg')];
                        $counts['artist_pictures']++;
                    }
                }
            }

            // Listens, oldest first, as stored.
            $count = 0;
            $page = $db->prepare('SELECT id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id
                FROM listens WHERE user_id = ? AND listened_at >= ? AND NOT (listened_at = ? AND id <= ?) ORDER BY listened_at, id LIMIT ' . self::BATCH);
            $month = '';
            $buffer = '';
            [$lastTs, $lastId] = [PHP_INT_MIN, 0];
            do {
                $page->execute([$uid, $lastTs === PHP_INT_MIN ? PHP_INT_MIN : $lastTs, $lastTs, $lastId]);
                $rows = $page->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $m = gmdate('Y/n', (int)$r['listened_at']);
                    if ($m !== $month) {
                        $zip->add($buffer);
                        $buffer = '';
                        $zip->begin('listens/' . $m . '.jsonl', $now);
                        $month = $m;
                    }
                    $buffer .= self::json([
                        'id' => (int)$r['id'], 'listened_at' => (int)$r['listened_at'],
                        'artist_name' => $r['artist_name'], 'track_name' => $r['track_name'], 'release_name' => $r['release_name'],
                        'artist' => self::intOrNull($r['artist_id']), 'release' => self::intOrNull($r['release_id']), 'track' => self::intOrNull($r['track_id']),
                        'metadata_json' => $r['metadata_json'],
                    ]) . "\n";
                    if (strlen($buffer) > 1048576) {
                        $zip->add($buffer);
                        $buffer = '';
                    }
                    $count++;
                    if ($progress && $count % 20000 === 0) {
                        $progress($count);
                    }
                }
                if ($rows !== []) {
                    $last = end($rows);
                    [$lastTs, $lastId] = [(int)$last['listened_at'], (int)$last['id']];
                }
            } while (count($rows) === self::BATCH);
            $zip->add($buffer);

            $zip->begin('account.json', $now);
            $zip->add(self::json($account));

            // Pictures, as they are (already compressed).
            $seenFiles = [];
            foreach ($pictureFiles as [$entry, $path]) {
                if (isset($seenFiles[$entry]) || !is_file($path)) {
                    continue;
                }
                $seenFiles[$entry] = true;
                $zip->begin($entry, (int)@filemtime($path) ?: $now, true);
                $zip->add((string)file_get_contents($path));
            }

            $zip->begin('earlog.json', $now);
            $zip->add((string)json_encode([
                'format' => 'earlog-account',
                'version' => self::VERSION,
                'username' => $file['username'],
                'exported_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'exported_by' => 'Earlog',
                'pictures' => $pictures,
                'listens' => $count,
                'counts' => $counts + [
                    'merge_rules' => count($account['merge_rules']), 'merge_log' => count($account['merge_log']), 'user_names' => count($account['user_names']),
                    'release_artists' => count($account['release_artists']), 'track_artists' => count($account['track_artists']),
                    'various' => count($account['various']), 'deleted_listens' => count($account['deleted_listens']),
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $zip->close();
        } catch (Throwable $e) {
            @unlink($file['part']);
            throw $e;
        }

        return HistoryExport::finish($uid, 'earlog', $file, $name, $count, $pictures);
    }

    /** The account's own rows (ids are this server's; library() exports every artist, release and track they name). */
    private static function account(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT public, theme FROM users WHERE id = ?');
        $q->execute([$uid]);
        $u = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $all = static function (string $sql) use ($db, $uid): array {
            $q = $db->prepare($sql);
            $q->execute([$uid]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        };

        return [
            'settings' => ['public' => (int)($u['public'] ?? 1), 'theme' => (string)($u['theme'] ?? '')],
            'merge_rules' => $all('SELECT id, kind, source_id, target_id, created_at FROM merge_rules WHERE user_id = ? ORDER BY id'),
            'merge_log' => array_map(static function (array $r): array {
                $r['data'] = json_decode((string)$r['data'], true) ?: [];
                return $r;
            }, $all('SELECT kind, source_id, target_id, created_at, data FROM merge_log WHERE user_id = ?')),
            'user_names' => $all('SELECT kind, entity_id, name, updated_at FROM user_names WHERE user_id = ?'),
            'various' => $all('SELECT release_id, created_at FROM user_various_releases WHERE user_id = ?'),
            'release_artists' => $all('SELECT release_id, artist_id, position FROM user_release_artists WHERE user_id = ?'),
            'track_artists' => $all('SELECT track_id, artist_id, position FROM user_track_artists WHERE user_id = ?'),
            'artist_defaults' => $all('SELECT name, artist_id FROM user_artist_defaults WHERE user_id = ?'),
            'release_defaults' => $all('SELECT artist_id, title, release_id FROM user_release_defaults WHERE user_id = ?'),
            'review_skips' => $all('SELECT kind, item_id, skipped_at FROM review_skips WHERE user_id = ?'),
            'deleted_listens' => $all('SELECT listened_at, track_name, scrobbled_track_name, deleted_at FROM deleted_listens WHERE user_id = ? ORDER BY listened_at'),
            'history_imports' => $all('SELECT source, files, imported, duplicates, ignored, created_at FROM history_imports WHERE user_id = ? ORDER BY id'),
        ];
    }

    /**
     * Every artist, release and track the listens and the account's rows name, with what they point to (a track's artist and release,
     * a release's artist). @return array{0:array<int,array>,1:array<int,array>,2:array<int,array>} id => row, for artists, releases, tracks
     */
    private static function library(PDO $db, int $uid, array $account): array
    {
        $want = ['artist' => [], 'release' => [], 'track' => []];
        foreach (['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'] as $kind => $col) {
            $q = $db->prepare("SELECT DISTINCT {$col} FROM listens WHERE user_id = ? AND {$col} IS NOT NULL");
            $q->execute([$uid]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $want[$kind][(int)$id] = true;
            }
        }
        foreach (self::references($account) as [$kind, $id]) {
            $want[$kind][$id] = true;
        }

        $tracks = self::rows($db, 'tracks', ['name', 'artist_id', 'release_id'], array_keys($want['track']));
        foreach ($tracks as $t) {
            if ($t['artist_id'] !== null) $want['artist'][(int)$t['artist_id']] = true;
            if ($t['release_id'] !== null) $want['release'][(int)$t['release_id']] = true;
        }
        $releases = self::rows($db, 'releases', self::RELEASE_COLUMNS, array_keys($want['release']));
        foreach ($releases as $r) {
            if ($r['artist_id'] !== null) $want['artist'][(int)$r['artist_id']] = true;
        }
        $artists = self::rows($db, 'artists', self::ARTIST_COLUMNS, array_keys($want['artist']));

        // Point to the export ids, renamed for the file: a track's "artist" and "release", a release's "artist".
        foreach ($tracks as &$t) {
            $t = ['name' => $t['name'], 'artist' => self::intOrNull($t['artist_id']), 'release' => self::intOrNull($t['release_id'])];
        }
        unset($t);
        foreach ($releases as &$r) {
            $r['artist'] = self::intOrNull($r['artist_id']);
            unset($r['artist_id']);
        }
        unset($r);
        ksort($artists);
        ksort($releases);
        ksort($tracks);

        return [$artists, $releases, $tracks];
    }

    /**
     * The artists, releases and tracks the account's rows refer to. AccountImport::remap() reads the same places.
     * @return list<array{0:string,1:int}> [kind, id]
     */
    public static function references(array $account): array
    {
        $out = [];
        $ruleKinds = ['artist' => ['artist', 'artist'], 'release' => ['release', 'release'], 'track' => ['track', 'track'], 'release_artist' => ['release', 'artist']];
        foreach ($account['merge_rules'] ?? [] as $r) {
            [$s, $t] = $ruleKinds[$r['kind']] ?? [null, null];
            if ($s !== null) {
                $out[] = [$s, (int)$r['source_id']];
                $out[] = [$t, (int)$r['target_id']];
            }
        }
        foreach ($account['merge_log'] ?? [] as $l) {
            if (isset($ruleKinds[$l['kind']])) {
                $out[] = [$l['kind'], (int)$l['source_id']];
                $out[] = [$l['kind'], (int)$l['target_id']];
            }
            $d = $l['data'];
            foreach ($d['retargeted'] ?? [] as $x) {
                [$s, $t] = $ruleKinds[$x[0] ?? ''] ?? [null, null];
                if ($s !== null) {
                    $out[] = [$s, (int)$x[1]];
                    $out[] = [$t, (int)$x[2]];
                    $out[] = [$t, (int)$x[3]];
                }
            }
            foreach ($d['created_rules'] ?? [] as $x) {
                [$s, $t] = $ruleKinds[$x[1] ?? ''] ?? [null, null];
                if ($s !== null) {
                    $out[] = [$s, (int)$x[2]];
                    $out[] = [$t, (int)$x[3]];
                }
            }
            foreach ($d['release_artists'] ?? [] as $x) $out[] = ['release', (int)$x['release_id']];
            foreach ($d['track_artists'] ?? [] as $x) $out[] = ['track', (int)$x['track_id']];
            foreach ($d['kept_releases'] ?? [] as $x) $out[] = ['release', (int)$x];
            foreach ($d['kept_tracks'] ?? [] as $x) $out[] = ['track', (int)$x];
            foreach ($d['artists'] ?? [] as $x) $out[] = ['artist', (int)$x['artist_id']];
        }
        foreach ($account['user_names'] ?? [] as $r) {
            if (in_array($r['kind'], ['artist', 'release', 'track'], true)) $out[] = [$r['kind'], (int)$r['entity_id']];
        }
        foreach ($account['various'] ?? [] as $r) $out[] = ['release', (int)$r['release_id']];
        foreach ($account['release_artists'] ?? [] as $r) {
            $out[] = ['release', (int)$r['release_id']];
            $out[] = ['artist', (int)$r['artist_id']];
        }
        foreach ($account['track_artists'] ?? [] as $r) {
            $out[] = ['track', (int)$r['track_id']];
            $out[] = ['artist', (int)$r['artist_id']];
        }
        foreach ($account['artist_defaults'] ?? [] as $r) $out[] = ['artist', (int)$r['artist_id']];
        foreach ($account['release_defaults'] ?? [] as $r) {
            if ((int)$r['artist_id'] > 0) $out[] = ['artist', (int)$r['artist_id']];
            $out[] = ['release', (int)$r['release_id']];
        }
        foreach ($account['review_skips'] ?? [] as $r) {
            $k = ['releases' => 'release', 'artists' => 'artist'][$r['kind']] ?? null;
            if ($k !== null) $out[] = [$k, (int)$r['item_id']];
        }

        return array_values(array_filter($out, static fn(array $x): bool => $x[1] > 0));
    }

    /**
     * The gallery of the account's artists: every picture added by hand (shared by all accounts, so all of them travel), whether this
     * account added it, and this account's pick ("deezer", a picture's file, or none).
     *
     * @return array<int,array{pictures?:list<array>,pick?:string}>
     */
    private static function galleryPictures(PDO $db, int $uid, array $artistIds): array
    {
        $out = [];
        $files = [];
        foreach ($db->query('SELECT id, artist_id, file, source, user_id, created_at, credit FROM artist_pictures ORDER BY id') as $r) {
            $aid = (int)$r['artist_id'];
            $files[(int)$r['id']] = (string)$r['file'];
            if (!isset($artistIds[$aid]) || ArtistImages::galleryPath((string)$r['file'], true) === null) {
                continue;
            }
            $out[$aid]['pictures'][] = ['file' => (string)$r['file'], 'source' => (string)$r['source'], 'created_at' => (int)$r['created_at'],
                'mine' => $r['user_id'] !== null && (int)$r['user_id'] === $uid] + ($r['credit'] !== null ? ['credit' => json_decode((string)$r['credit'], true)] : []);
        }
        $q = $db->prepare('SELECT artist_id, picture_id FROM artist_picture_picks WHERE user_id = ?');
        $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$aid, $pid]) {
            if (isset($artistIds[(int)$aid]) && ((int)$pid === 0 || isset($files[(int)$pid]))) {
                $out[(int)$aid]['pick'] = (int)$pid === 0 ? 'deezer' : $files[(int)$pid];
            }
        }

        return $out;
    }

    /** @return array<int,array> id => the given columns of the rows of $table with these ids */
    private static function rows(PDO $db, string $table, array $columns, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $db->prepare('SELECT id, ' . implode(', ', $columns) . " FROM {$table} WHERE id IN (" . self::marks($chunk) . ')');
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $id = (int)$r['id'];
                unset($r['id']);
                $out[$id] = $r;
            }
        }

        return $out;
    }

    /** @return array<int,list<array>> key => its rows of $table (all columns but the key) */
    private static function rowsBy(PDO $db, string $table, string $key, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $db->prepare("SELECT * FROM {$table} WHERE {$key} IN (" . self::marks($chunk) . ')');
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $id = (int)$r[$key];
                unset($r[$key]);
                $out[$id][] = $r;
            }
        }

        return $out;
    }

    public static function coverDir(): string
    {
        return \App\Config::storage() . '/artwork';
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int)$v;
    }

    private static function marks(array $a): string
    {
        return implode(',', array_fill(0, count($a), '?'));
    }

    private static function json(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($s === false) {
            throw new RuntimeException('Cannot write JSON: ' . json_last_error_msg());
        }

        return $s;
    }
}
