<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Artist pictures from Deezer's public search API (GET /search/artist?q=<name>, no key), cached on this server.
 *
 * - OFF until switched on in Settings -> Artist images. Only the artist NAME is sent to Deezer; nothing about the account or the history.
 * - Pages only READ the cache (url(), imagePath()): a visitor never causes a request. Lookups happen in the settings job and, for
 *   the artist just scrobbled, in the automatic step after a scrobble (lookupPlayed()), under the same limits.
 * - Exact names only (NameMatcher::normalize): no exact match = no picture, never a best guess. Namesakes: the one with most fans wins.
 * - A real picture only: a URL on Deezer's CDN with a real hash (Deezer's "no picture" placeholder has an empty hash).
 * - Paced: at least "pause" seconds (+ up to 50 % random) between two API requests, at most "daily limit" requests a day.
 * - Slows down when asked to: HTTP 429/403/503/451 pause the job (Retry-After, clamped to 10 min ... 24 h), Deezer's quota error
 *   (HTTP 200 with error.code 4) for 5 minutes; three failed requests in a row pause it for an hour.
 * - Answers are checked: anything unexpected is an ERROR with its reason, never silently a "no picture".
 * - One cache file per artist (storage/artist-images/meta/<key>.json): ok / none (looked up again after 180 days) / error
 *   (retried after 1, 2, 4 ... days, at most 14; after 5 errors in a row it counts as none). Entries written by another lookup
 *   method (METHOD) are looked at again.
 */
final class ArtistImages
{
    public const METHOD = 'deezer-v1';
    /** How a gallery picture came: added by hand (upload, link, Deezer suggestion) or found by the Commons job. */
    public const SOURCES = ['upload', 'url', 'deezer', 'commons'];
    public const NONE_TTL = 15552000;        // 180 days
    public const ERROR_GIVE_UP = 5;
    public const MAX_ERROR_DAYS = 14;
    private const API = 'https://api.deezer.com/search/artist';
    private const USER_AGENT = 'Mozilla/5.0 (compatible; Earlog/' . \App\Config::VERSION . '; self-hosted scrobbler)';

    /* ------------------------------------------------------------------ settings (section artist_images) */

    /** @var array<int,array{enabled:bool,pause:int,daily_limit:int}> settings() per connection */
    private static array $settingsCache = [];

    /** @return array{enabled:bool,pause:int,daily_limit:int} */
    public static function settings(PDO $db): array
    {
        $cache = &self::$settingsCache;
        $id = spl_object_id($db);
        if (!isset($cache[$id])) {
            $rows = [];
            try {
                $rows = $db->query("SELECT name, value FROM app_settings WHERE name LIKE 'artist_images.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (Throwable $e) {
                $rows = [];
            }
            $cache[$id] = [
                'enabled' => ($rows['artist_images.enabled'] ?? '0') === '1',
                'pause' => max(1, min(60, (int)($rows['artist_images.pause'] ?? 5))),
                'daily_limit' => max(1, min(10000, (int)($rows['artist_images.daily_limit'] ?? 500))),
            ];
        }

        return $cache[$id];
    }

    public static function saveSettings(PDO $db, bool $enabled, int $pause, int $dailyLimit): void
    {
        $values = [
            'artist_images.enabled' => $enabled ? '1' : '0',
            'artist_images.pause' => (string)max(1, min(60, $pause)),
            'artist_images.daily_limit' => (string)max(1, min(10000, $dailyLimit)),
        ];
        $q = $db->prepare('INSERT INTO app_settings (name, value) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value');
        foreach ($values as $k => $v) {
            $q->execute([$k, $v]);
        }
        unset(self::$settingsCache[spl_object_id($db)]);   // read again, not the values from before the save
    }

    /* ------------------------------------------------------------------ cache (read only: no network) */

    public static function directory(): string
    {
        $dir = \App\Config::storage() . '/artist-images';
        foreach ([$dir, $dir . '/meta'] as $d) {
            if (!is_dir($d) && !mkdir($d, 0750, true) && !is_dir($d)) {
                throw new RuntimeException('Cannot create the artist image directory.');
            }
        }

        return $dir;
    }

    public static function key(string $name): string
    {
        $n = NameMatcher::normalize($name);

        return substr(sha1($n !== '' ? $n : mb_strtolower(trim($name), 'UTF-8')), 0, 16);
    }

    /** The record of a key (meta/<sub>/<key>.json, see App\Shards); with $create, ready to be written. */
    private static function metaFile(string $key, bool $create = false): string
    {
        return \App\Shards::file(self::directory() . '/meta', $key . '.json', $create);
    }

    /**
     * What is known about each artist's picture (key => meta), from meta/index.json: one file read instead of one per artist (thousands,
     * slow on a cold or network disk). The meta/<key>.json files stay the reference: the index is rebuilt from them when it is missing.
     *
     * @var array<string, array<string,mixed>>|null
     */
    private static ?array $metaIndex = null;
    /** @var array<string, true>|null keys that have a thumbnail, from one listing of the folder */
    private static ?array $thumbs = null;

    private static function indexFile(): string
    {
        return self::directory() . '/meta/index.json';
    }

    /** @return array<string, array<string,mixed>> */
    private static function metaIndex(): array
    {
        if (self::$metaIndex !== null) {
            return self::$metaIndex;
        }
        $d = is_file(self::indexFile()) ? json_decode((string)@file_get_contents(self::indexFile()), true) : null;
        if (is_array($d)) {
            return self::$metaIndex = $d;
        }
        return self::updateIndex(static function (array $idx): array {   // first use: read every meta file once
            foreach (\App\Shards::all(self::directory() . '/meta', '/^[a-f0-9]{16}\.json$/') as $f) {
                $key = basename($f, '.json');
                $m = json_decode((string)@file_get_contents($f), true);
                if (is_array($m)) {
                    $idx[$key] = $m;
                }
            }
            return $idx;
        }, true);
    }

    /**
     * Changes the index under a lock, starting from the copy on disk (another request may have written meanwhile).
     *
     * @param callable(array<string, array<string,mixed>>): array<string, array<string,mixed>> $change
     * @return array<string, array<string,mixed>>
     */
    private static function updateIndex(callable $change, bool $fromScratch = false): array
    {
        $lock = @fopen(self::directory() . '/meta/index.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $d = $fromScratch ? null : json_decode((string)@file_get_contents(self::indexFile()), true);
            $idx = $change(is_array($d) ? $d : []);
            $tmp = self::indexFile() . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
                @rename($tmp, self::indexFile());
            }
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return self::$metaIndex = $idx;
    }

    /** Drops the index after meta files were written by other code (an account import): it is built again on next use. */
    public static function forgetIndex(): void
    {
        @unlink(self::indexFile());
        self::$metaIndex = null;
    }

    /** @return array<string,mixed>|null */
    private static function readMeta(string $key): ?array
    {
        return self::metaIndex()[$key] ?? null;
    }

    /** @param array<string,mixed> $meta */
    private static function writeMeta(string $key, array $meta): void
    {
        $meta['method'] = self::METHOD;
        $meta['at'] = time();
        file_put_contents(self::metaFile($key, true), json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        if (self::$metaIndex === null) {
            self::metaIndex();   // built from the files, this one included
            return;
        }
        self::updateIndex(static function (array $idx) use ($key, $meta): array {
            $idx[$key] = $meta;
            return $idx;
        });
    }

    private static function deleteMeta(string $key): void
    {
        \App\Shards::delete(self::directory() . '/meta', $key . '.json');
        self::metaIndex();
        self::updateIndex(static function (array $idx) use ($key): array {
            unset($idx[$key]);
            return $idx;
        });
    }

    /** Whether the thumbnail of a key exists (the folder is listed once per request; a key not in that list is checked on disk). */
    private static function hasThumb(string $key): bool
    {
        if (self::$thumbs === null) {
            self::$thumbs = [];
            foreach (@scandir(self::directory()) ?: [] as $f) {
                if (str_ends_with($f, '-250.jpg')) {
                    self::$thumbs[substr($f, 0, -8)] = true;
                }
            }
        }
        return isset(self::$thumbs[$key]) || self::imagePathForKey($key, false) !== null;
    }

    public static function imagePathForKey(string $key, bool $full): ?string
    {
        if (preg_match('/^[a-f0-9]{16}$/', $key) !== 1) {
            return null;
        }
        return \App\Shards::find(\App\Config::storage() . '/artist-images', $key . ($full ? '' : '-250') . '.jpg');
    }

    /** Local file of the cached picture of an artist, or null. Never touches the network. */
    public static function imagePath(string $name, bool $full = false): ?string
    {
        return self::imagePathForKey(self::key($name), $full);
    }

    /* ------------------------------------------------------------------ the gallery: pictures added by hand, each account's pick */

    /** The account whose picks are used (the profile shown), set by the router; null: nobody's (the most picked picture shows). */
    private static ?int $viewer = null;
    /** @var array<string,mixed>|null the gallery, read once per request (see gallery()) */
    private static ?array $g = null;

    public static function setViewer(?int $uid): void
    {
        self::$viewer = $uid;
        self::$g = null;
    }

    public static function galleryDir(): string
    {
        $dir = self::directory() . '/gallery';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the artist gallery directory.');
        }

        return $dir;
    }

    /** Files of a gallery picture: its name is "<artist id>-<12 hex>", random, so its address never shows an older picture. */
    public static function galleryPath(string $file, bool $full): ?string
    {
        if (preg_match('/^\d+-[a-f0-9]{12}$/', $file) !== 1) {
            return null;
        }
        return \App\Shards::find(self::directory() . '/gallery', $file . ($full ? '' : '-250') . '.jpg');
    }

    /**
     * Every gallery picture (a few per artist at most), the picks counted per picture, and the viewer's own picks. A picture of an
     * artist the viewer merged into another one also counts for that other one.
     *
     * @return array{rows:array<int,array<string,mixed>>,by:array<int,list<int>>,counts:array<int,int>,deezer:array<int,int>,picks:array<int,int>}
     */
    private static function gallery(PDO $db): array
    {
        if (self::$g !== null) {
            return self::$g;
        }
        self::migrateCustom($db);
        $merged = [];
        if (self::$viewer !== null) {
            $q = $db->prepare("SELECT source_id, target_id FROM merge_rules WHERE user_id = ? AND kind = 'artist'");
            $q->execute([self::$viewer]);
            $merged = array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
        }
        $rows = [];
        $by = [];
        $hidden = [];
        $commonsOn = self::settings($db)['enabled'];   // pictures found by the Commons job show only while artist images are on, like Deezer's
        foreach ($db->query('SELECT p.id, p.artist_id, p.file, p.source, p.user_id, p.width, p.height, p.created_at, p.credit, a.name, u.username
                             FROM artist_pictures p LEFT JOIN artists a ON a.id = p.artist_id LEFT JOIN users u ON u.id = p.user_id ORDER BY p.id') as $r) {
            if ($r['source'] === 'commons' && !$commonsOn) {
                $hidden[(int)$r['artist_id']][] = (int)$r['id'];   // still a valid pick (an import keeps it), shown again once artist images are on
                continue;
            }
            $id = (int)$r['id'];
            $aid = (int)$r['artist_id'];
            $r['id'] = $id;
            $r['artist_id'] = $aid;
            $r['user_id'] = $r['user_id'] !== null ? (int)$r['user_id'] : null;
            $rows[$id] = $r;
            $by[$aid][] = $id;
            if (isset($merged[$aid]) && $merged[$aid] !== $aid) {
                $by[$merged[$aid]][] = $id;
            }
        }
        $counts = [];
        $deezer = [];
        foreach ($db->query('SELECT artist_id, picture_id, COUNT(*) FROM artist_picture_picks GROUP BY artist_id, picture_id')->fetchAll(PDO::FETCH_NUM) as [$aid, $pid, $n]) {
            if ((int)$pid === 0) {
                $deezer[(int)$aid] = (int)$n;
            } else {
                $counts[(int)$pid] = ($counts[(int)$pid] ?? 0) + (int)$n;
            }
        }
        $picks = [];
        if (self::$viewer !== null) {
            $q = $db->prepare('SELECT artist_id, picture_id FROM artist_picture_picks WHERE user_id = ?');
            $q->execute([self::$viewer]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$aid, $pid]) {
                $picks[(int)$aid] = (int)$pid;
            }
        }

        return self::$g = ['rows' => $rows, 'by' => $by, 'hidden' => $hidden, 'counts' => $counts, 'deezer' => $deezer, 'picks' => $picks];
    }

    /**
     * What an artist shows: the viewer's pick; else the most picked picture. On a tie: a picture added by hand (the newest, so a
     * picture just added shows), then the Deezer picture, then the one from Wikimedia Commons (so Commons shows only when there is
     * no Deezer picture, or when accounts picked it). Returns a gallery row, 'deezer', or null (no gallery picture: Deezer as always).
     *
     * @return array<string,mixed>|string|null
     */
    private static function chosen(PDO $db, int $aid, bool $deezerAvailable)
    {
        $g = self::gallery($db);
        $ids = $g['by'][$aid] ?? [];
        $pick = $g['picks'][$aid] ?? null;
        if ($pick === 0 && $deezerAvailable) {
            return 'deezer';
        }
        if ($pick !== null && $pick > 0 && in_array($pick, $ids, true)) {
            return $g['rows'][$pick];
        }
        if ($ids === []) {
            return null;
        }
        // Ranked by [picks, kind (2 by hand, 1 Deezer, 0 Commons), id]
        $best = null;
        $bestRank = null;
        if ($deezerAvailable) {
            [$best, $bestRank] = ['deezer', [$g['deezer'][$aid] ?? 0, 1, 0]];
        }
        foreach ($ids as $id) {
            $rank = [$g['counts'][$id] ?? 0, $g['rows'][$id]['source'] === 'commons' ? 0 : 2, $id];
            if ($bestRank === null || $rank > $bestRank) {
                [$best, $bestRank] = [$id, $rank];
            }
        }

        return $best === 'deezer' ? 'deezer' : $g['rows'][$best];
    }

    /** The artist a name-only caller means, when exactly one artist of that name has gallery pictures (namesakes: none). */
    private static function galleryArtistByName(PDO $db, string $name): ?int
    {
        static $byKey = null;
        static $for = null;
        $g = self::gallery($db);
        if ($for !== $g) {
            $byKey = [];
            foreach ($g['rows'] as $r) {
                if ($r['name'] !== null) {
                    $byKey[self::key((string)$r['name'])][(int)$r['artist_id']] = true;
                }
            }
            $for = $g;
        }
        $found = $byKey[self::key($name)] ?? [];

        return count($found) === 1 ? (int)array_key_first($found) : null;
    }

    /** @param array<string,mixed> $row */
    private static function galleryUrl(array $row): string
    {
        return '/artist-image/g/' . $row['file'];
    }

    /** URL of the Deezer picture of a name when the feature is on and the picture exists, else null. */
    private static function deezerUrl(PDO $db, string $name): ?string
    {
        if (!self::settings($db)['enabled'] || trim($name) === '') {
            return null;   // Deezer pictures only show while the feature is on
        }
        $key = self::key($name);
        $meta = self::readMeta($key);
        if ($meta === null || ($meta['status'] ?? '') !== 'ok' || ($meta['source'] ?? '') === 'custom') {
            return null;
        }
        $file = self::imagePathForKey($key, false);

        return $file === null ? null : '/artist-image/' . $key . '?v=' . (int)@filemtime($file);
    }

    /** URL of the picture an artist shows to the viewer (see chosen()), or null. Never touches the network. */
    public static function url(PDO $db, string $name, ?int $artistId = null): ?string
    {
        $aid = $artistId ?? self::galleryArtistByName($db, $name);
        $deezer = self::deezerUrl($db, $name);
        if ($aid !== null) {
            $c = self::chosen($db, $aid, $deezer !== null);
            if (is_array($c)) {
                return self::galleryUrl($c);
            }
        }

        return $deezer;
    }

    /** File of the large picture an artist shows to the viewer (for "Download"), or null. */
    public static function shownFile(PDO $db, string $name, int $artistId): ?string
    {
        $deezer = self::deezerUrl($db, $name) !== null;
        $c = self::chosen($db, $artistId, $deezer);
        if (is_array($c)) {
            return self::galleryPath((string)$c['file'], true);
        }

        return $deezer ? self::imagePathForKey(self::key($name), true) : null;
    }

    /**
     * The credit of a Commons picture (author, licence, links), as stored, or null.
     *
     * @param array<string,mixed> $row
     * @return array{author:string,license:string,license_url:string,page:string}|null
     */
    private static function credit(array $row): ?array
    {
        $c = is_string($row['credit'] ?? null) ? json_decode($row['credit'], true) : null;
        if (!is_array($c) || !preg_match('#^https://commons\.wikimedia\.org/#', (string)($c['page'] ?? ''))) {
            return null;
        }
        $url = (string)($c['license_url'] ?? '');

        return ['author' => (string)($c['author'] ?? ''), 'license' => (string)($c['license'] ?? ''),
            'license_url' => preg_match('#^https?://#', $url) ? $url : '', 'page' => (string)$c['page']];
    }

    /**
     * Every picture of an artist for the zoom window, the one shown first, then the others as the gallery window lists them (the
     * Deezer picture, then the pictures added by hand, newest first). Each: small and large URL, its id for a pick ("deezer" or the
     * gallery id), whether it is the viewer's own pick, and the credit of a Commons picture (shown under it).
     *
     * @return list<array{thumb:string,full:string,id:string,mine:bool,credit?:array}>
     */
    public static function zoomSet(PDO $db, string $name, int $artistId): array
    {
        $g = self::gallery($db);
        $deezer = self::deezerUrl($db, $name);
        $shown = self::chosen($db, $artistId, $deezer !== null);
        $pick = $g['picks'][$artistId] ?? null;
        $first = [];
        $rest = [];
        if ($deezer !== null) {
            $item = ['thumb' => $deezer, 'full' => \zoom_url($deezer), 'id' => 'deezer', 'mine' => $pick === 0];
            if ($shown === 'deezer' || $shown === null) {
                $first[] = $item;
            } else {
                $rest[] = $item;
            }
        }
        foreach (array_reverse($g['by'][$artistId] ?? []) as $id) {
            $url = self::galleryUrl($g['rows'][$id]);
            $item = ['thumb' => $url, 'full' => $url . '/full', 'id' => (string)$id, 'mine' => $pick === $id] + (self::credit($g['rows'][$id]) !== null ? ['credit' => self::credit($g['rows'][$id])] : []);
            if (is_array($shown) && (int)$shown['id'] === $id) {
                $first[] = $item;
            } else {
                $rest[] = $item;
            }
        }

        return array_merge($first, $rest);
    }

    /**
     * Everything the gallery window lists for an artist:the Deezer picture (when there is one) and the pictures added by hand, with
     * who added them, how many accounts picked them, whether the viewer picked it, whether it is the one shown, whether the viewer may
     * remove it (the Deezer one: anyone signed in; one added by hand: the account that added it, or anyone when that account is gone).
     *
     * @return array{items:list<array<string,mixed>>,picked:bool}
     */
    public static function galleryFor(PDO $db, string $name, int $artistId, int $uid): array
    {
        $g = self::gallery($db);
        $deezer = self::deezerUrl($db, $name);
        $shown = self::chosen($db, $artistId, $deezer !== null);
        $pick = $g['picks'][$artistId] ?? null;
        $items = [];
        if ($deezer !== null) {
            $items[] = ['id' => 'deezer', 'thumb' => $deezer, 'full' => \zoom_url($deezer), 'label' => \App\I18n::text('From Deezer'), 'by' => null,
                'picks' => $g['deezer'][$artistId] ?? 0, 'mine' => $pick === 0, 'shown' => $shown === 'deezer' || $shown === null, 'removable' => true];
        }
        foreach (array_reverse($g['by'][$artistId] ?? []) as $id) {
            $r = $g['rows'][$id];
            $via = \App\I18n::text(['upload' => 'Uploaded', 'url' => 'From a link', 'deezer' => 'Deezer suggestion', 'commons' => 'From Wikimedia Commons'][(string)$r['source']] ?? 'Added by hand');
            $items[] = ['credit' => self::credit($r), 'id' => $id, 'thumb' => self::galleryUrl($r), 'full' => self::galleryUrl($r) . '/full', 'label' => $via . ', ' . \ldate('M j, Y', (int)$r['created_at']),
                'by' => $r['user_id'] === null ? null : ($r['user_id'] === $uid ? 'you' : (string)$r['username']),
                'picks' => $g['counts'][$id] ?? 0, 'mine' => $pick === $id, 'shown' => is_array($shown) && (int)$shown['id'] === $id,
                'removable' => $r['user_id'] === null || $r['user_id'] === $uid, 'size' => (int)$r['width'] . ' × ' . (int)$r['height']];
        }

        return ['items' => $items, 'picked' => $pick !== null];
    }

    /**
     * Adds a picture by hand to an artist's gallery (upload, link or suggestion) and makes it the adding account's pick.
     *
     * @return array{id:int,bytes:int}
     */
    public static function addPicture(PDO $db, int $artistId, ?int $uid, string $bytes, string $source, ?array $credit = null): array
    {
        if (extension_loaded('gd')) {
            $img = Artwork::process($bytes);
            [$full, $thumb, $w, $h] = [$img['full'], $img['thumb'], (int)$img['width'], (int)$img['height']];
        } else {
            $info = @getimagesizefromstring($bytes);
            if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
                throw new RuntimeException('not a JPEG image (and PHP "gd" is not installed to convert it)');
            }
            [$full, $thumb, $w, $h] = [$bytes, $bytes, (int)$info[0], (int)$info[1]];
        }
        $file = $artistId . '-' . bin2hex(random_bytes(6));
        $dir = self::galleryDir();
        foreach ([$file . '.jpg' => $full, $file . '-250.jpg' => $thumb] as $name => $data) {
            if (file_put_contents(\App\Shards::file($dir, $name, true), $data, LOCK_EX) === false) {
                throw new RuntimeException('could not write the picture file (is storage/artist-images writable?)');
            }
        }
        $db->prepare('INSERT INTO artist_pictures (artist_id, file, source, user_id, width, height, created_at, credit) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$artistId, $file, in_array($source, self::SOURCES, true) ? $source : 'upload', $uid, $w, $h, time(),
               $credit !== null ? json_encode($credit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
        $id = (int)$db->lastInsertId();
        self::$g = null;   // read again with the new picture
        if ($uid !== null) {
            self::setPick($db, $uid, $artistId, $id);
        }

        return ['id' => $id, 'bytes' => strlen($full)];
    }

    /** An account's pick for an artist: a gallery picture id, 0 for the Deezer picture, null for none (the most picked one shows). */
    public static function setPick(PDO $db, int $uid, int $artistId, ?int $pictureId): void
    {
        if ($pictureId === null) {
            $db->prepare('DELETE FROM artist_picture_picks WHERE user_id = ? AND artist_id = ?')->execute([$uid, $artistId]);
        } else {
            if ($pictureId > 0 && !in_array($pictureId, array_merge(self::gallery($db)['by'][$artistId] ?? [], self::gallery($db)['hidden'][$artistId] ?? []), true)) {
                throw new RuntimeException('That picture is not one of this artist\'s.');
            }
            $db->prepare('INSERT INTO artist_picture_picks (user_id, artist_id, picture_id) VALUES (?,?,?) ON CONFLICT(user_id, artist_id) DO UPDATE SET picture_id = excluded.picture_id')
               ->execute([$uid, $artistId, $pictureId]);
        }
        self::$g = null;
    }

    /** Removes a picture added by hand: by the account that added it (or anyone once that account is gone). Picks of it are dropped. */
    public static function removeGalleryPicture(PDO $db, int $pictureId, int $uid): void
    {
        $q = $db->prepare('SELECT file, user_id FROM artist_pictures WHERE id = ?');
        $q->execute([$pictureId]);
        $r = $q->fetch();
        if (!$r) {
            throw new RuntimeException('That picture no longer exists.');
        }
        if ($r['user_id'] !== null && (int)$r['user_id'] !== $uid) {
            throw new RuntimeException('Only the account that added this picture can remove it.');
        }
        $db->prepare('DELETE FROM artist_picture_picks WHERE picture_id = ?')->execute([$pictureId]);
        $db->prepare('DELETE FROM artist_pictures WHERE id = ?')->execute([$pictureId]);
        foreach ([true, false] as $full) {
            $p = self::galleryPath((string)$r['file'], $full);
            if ($p !== null) {
                @unlink($p);
            }
        }
        self::$g = null;
    }

    /** Removes the Deezer picture of a name: a "none" mark keeps the job from fetching it again. Picks of it are dropped. */
    public static function removeDeezer(PDO $db, string $name, int $artistId): bool
    {
        $key = self::key($name);
        $had = false;
        foreach ([$key . '.jpg', $key . '-250.jpg'] as $f) {
            $had = \App\Shards::delete(self::directory(), $f) || $had;
        }
        if (self::readMeta($key) !== null) {
            self::writeMeta($key, ['status' => 'none', 'reason' => 'removed by hand']);
        }
        $db->prepare('DELETE FROM artist_picture_picks WHERE artist_id = ? AND picture_id = 0')->execute([$artistId]);
        self::$g = null;

        return $had;
    }

    /** Key of the picture added by hand to ONE artist before the gallery existed (custom.json; moved to the gallery, see below). */
    public static function artistKey(int $artistId): string
    {
        return substr(sha1('artist:' . $artistId), 0, 16);
    }

    /**
     * Once: the pictures added by hand before the gallery (one per artist, custom.json) become gallery pictures, shared and added by
     * nobody in particular (any account may remove them). Their files are copied, not moved, and custom.json is renamed
     * custom.migrated.json: nothing is lost if this has to be undone.
     */
    private static function migrateCustom(PDO $db): void
    {
        $f = self::directory() . '/custom.json';
        if (!is_file($f)) {
            return;
        }
        $lock = @fopen(self::directory() . '/gallery.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            clearstatcache(true, $f);
            if (!is_file($f)) {
                return;   // another request did it meanwhile
            }
            $idx = json_decode((string)@file_get_contents($f), true);
            $dir = self::galleryDir();
            $insert = $db->prepare('INSERT INTO artist_pictures (artist_id, file, source, user_id, width, height, created_at) VALUES (?,?,?,NULL,?,?,?)');
            foreach (is_array($idx) ? $idx : [] as $key => $v) {
                $aid = (int)($v['artist_id'] ?? 0);
                $big = \App\Shards::find(self::directory(), $key . '.jpg');
                $small = \App\Shards::find(self::directory(), $key . '-250.jpg');
                if ($aid <= 0 || $big === null) {
                    continue;
                }
                $file = $aid . '-' . bin2hex(random_bytes(6));
                if (!@copy($big, \App\Shards::file($dir, $file . '.jpg', true)) || !@copy($small ?? $big, \App\Shards::file($dir, $file . '-250.jpg', true))) {
                    continue;
                }
                $meta = self::readMeta((string)$key) ?? [];
                $info = @getimagesize($big) ?: [0, 0];
                $insert->execute([$aid, $file, in_array($meta['via'] ?? '', ['upload', 'url'], true) ? $meta['via'] : 'upload', (int)$info[0], (int)$info[1],
                    (int)($meta['at'] ?? @filemtime($big) ?: time())]);
            }
            @rename($f, self::directory() . '/custom.migrated.json');
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Pictures Deezer offers for this name (one request, started by a person opening the window; shown as suggestions only).
     *
     * @return array{groups:list<array<string,mixed>>,notes:list<string>}
     */
    public static function suggest(string $name): array
    {
        $r = self::request($name);
        if ($r['error'] !== '') {
            return ['groups' => [], 'notes' => [\App\I18n::text('Deezer: {error}.', ['error' => $r['error']])]];
        }
        $items = [];
        foreach ($r['items'] as $it) {
            $big = (string)($it['picture_xl'] ?? $it['picture_big'] ?? '');
            $small = (string)($it['picture_medium'] ?? $big);
            if (!self::realPicture($big)) {
                continue;
            }
            $exact = NameMatcher::same($name, (string)($it['name'] ?? ''));
            $items[] = ['label' => (string)($it['name'] ?? '?') . ($exact ? '' : ' ' . \App\I18n::text('(different name)')), 'thumb' => self::realPicture($small) ? $small : $big, 'full' => $big, 'source' => 'deezer'];
        }

        return $items === [] ? ['groups' => [], 'notes' => [\App\I18n::text('Deezer has no picture for this name.')]] : ['groups' => [['title' => 'Deezer', 'items' => $items]], 'notes' => []];
    }

    /* ------------------------------------------------------------------ queue and statistics */

    /**
     * Artists of the lists (this account's artists, most played first, one per normalised name; combined credits "A & B" are not
     * looked up: they are not a real artist name).
     *
     * @return list<array{key:string,name:string}>
     */
    public static function queue(PDO $db, int $uid): array
    {
        // Listens are counted per artist id from an index (no listen row is read); the name is the artist's, as this user named it
        // (the same name their listens carry).
        $q = $db->prepare('SELECT a.id, a.name, x.c FROM (SELECT artist_id, COUNT(*) AS c FROM listens WHERE user_id = ? AND artist_id IS NOT NULL GROUP BY artist_id) x
                           JOIN artists a ON a.id = x.artist_id WHERE a.id NOT IN (SELECT artist_id FROM artist_credits) AND ' . Merger::notHiddenSql($db, 'a.id') . ' ORDER BY x.c DESC, a.id');   // nor artists nobody sees
        $q->execute([$uid]);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $name = (string)UserNames::name($db, $uid, 'artist', (int)$r['id'], (string)$r['name']);
            if ($name === '') {
                continue;
            }
            $key = self::key($name);
            if (!isset($out[$key])) {
                $out[$key] = ['key' => $key, 'name' => $name];
            }
        }

        return array_values($out);
    }

    /** @param array<string,mixed>|null $meta */
    private static function decided(?array $meta, string $key, int $now): bool
    {
        if ($meta === null || ($meta['method'] ?? '') !== self::METHOD) {
            return false;
        }
        $status = (string)($meta['status'] ?? '');
        $at = (int)($meta['at'] ?? 0);
        if ($status === 'ok') {
            return self::hasThumb($key);   // looked up again only if the picture file is gone
        }
        if ($status === 'none') {
            return $now < $at + self::NONE_TTL;
        }
        if ($status === 'error') {
            $attempts = max(1, (int)($meta['attempts'] ?? 1));
            if ($attempts >= self::ERROR_GIVE_UP) {
                return $now < $at + self::NONE_TTL;   // counts as none
            }

            return $now < $at + min(self::MAX_ERROR_DAYS, 2 ** ($attempts - 1)) * 86400;
        }

        return false;
    }

    /** @return array{total:int,decided:int,with_picture:int,no_picture:int,errors:int,pending:int} */
    public static function stats(PDO $db, int $uid): array
    {
        $now = time();
        $s = ['total' => 0, 'decided' => 0, 'with_picture' => 0, 'no_picture' => 0, 'errors' => 0, 'pending' => 0];
        foreach (self::queue($db, $uid) as $a) {
            $s['total']++;
            $meta = self::readMeta($a['key']);
            if (!self::decided($meta, $a['key'], $now)) {
                $s['pending']++;
                if ($meta !== null && ($meta['method'] ?? '') === self::METHOD && ($meta['status'] ?? '') === 'error') {
                    $s['errors']++;
                }
                continue;
            }
            $s['decided']++;
            $status = (string)($meta['status'] ?? '');
            if ($status === 'ok') $s['with_picture']++;
            elseif ($status === 'none' || ($status === 'error' && (int)($meta['attempts'] ?? 1) >= self::ERROR_GIVE_UP)) $s['no_picture']++;
            else $s['errors']++;
        }

        return $s;
    }

    /* ------------------------------------------------------------------ job state (pause, counters), enforced on the server */

    /** @return array{method:string,pause_until:int,pause_reason:string,next_at_ms:int,day:string,count:int,fails:int} */
    private static function state(): array
    {
        $fresh = ['method' => self::METHOD, 'pause_until' => 0, 'pause_reason' => '', 'next_at_ms' => 0, 'day' => date('Y-m-d'), 'count' => 0, 'fails' => 0];
        $d = json_decode((string)@file_get_contents(self::directory() . '/state.json'), true);
        if (!is_array($d) || ($d['method'] ?? '') !== self::METHOD) {
            return $fresh;   // pause and counters written under another method are not carried over
        }
        $d = array_merge($fresh, $d);
        if ($d['day'] !== date('Y-m-d')) {
            $d['day'] = date('Y-m-d');
            $d['count'] = 0;
        }

        return $d;
    }

    /** @param array<string,mixed> $state */
    private static function saveState(array $state): void
    {
        file_put_contents(self::directory() . '/state.json', json_encode($state), LOCK_EX);
    }

    /** Forget the artists recorded as errors, so the next run tries them again. */
    public static function clearErrors(PDO $db, int $uid): int
    {
        $keys = [];
        foreach (self::queue($db, $uid) as $a) {
            $meta = self::readMeta($a['key']);
            if ($meta !== null && ($meta['status'] ?? '') === 'error') {
                \App\Shards::delete(self::directory() . '/meta', $a['key'] . '.json');
                $keys[] = $a['key'];
            }
        }
        $n = count($keys);
        if ($keys !== []) {
            self::updateIndex(static function (array $idx) use ($keys): array {   // one write for them all
                foreach ($keys as $k) unset($idx[$k]);
                return $idx;
            });
        }
        $st = self::state();
        $st['fails'] = 0;
        $st['pause_until'] = 0;
        self::saveState($st);

        return $n;
    }

    /* ------------------------------------------------------------------ one step of the job */

    /**
     * One step: at most one API request plus the picture download that follows. The caller (the settings job) loops, waiting for
     * wait_ms. The cache says what is left, the cursor only counts steps.
     *
     * @return array<string,mixed> the JSON of the batch response
     */
    public static function step(PDO $db, int $uid, int $cursor): array
    {
        $cfg = self::settings($db);
        $base = ['ok' => true, 'cursor' => $cursor + 1, 'processed' => 0, 'succeeded' => 0, 'failed' => 0, 'review' => 0, 'backoff' => false, 'done' => false, 'lines' => []];
        $line = static fn(string $level, string $text): array => ['level' => $level, 'text' => $text];
        $finish = static function (array $r) use ($db, $uid): array {
            $s = self::stats($db, $uid);
            $r['stats'] = $s;
            $r['remaining'] = $s['pending'];

            return $r;
        };

        if (!$cfg['enabled']) {
            $base['done'] = true;
            $base['lines'][] = $line('warn', 'Artist images are switched off. Tick "Enable artist images" and save first.');

            return $finish($base);
        }

        $now = time();
        $state = self::state();
        if ($state['pause_until'] > $now) {
            $base['done'] = true;
            $base['lines'][] = $line('warn', 'Paused until ' . date('H:i', $state['pause_until']) . ' (' . $state['pause_reason'] . '). Run it again after that; it continues where it stopped.');

            return $finish($base);
        }
        if ($state['count'] >= $cfg['daily_limit']) {
            $base['done'] = true;
            $base['lines'][] = $line('info', 'Daily limit reached (' . $state['count'] . ' of ' . $cfg['daily_limit'] . ' requests today). Run it again tomorrow; it continues where it stopped.');

            return $finish($base);
        }

        $next = null;
        foreach (self::queue($db, $uid) as $a) {
            if (!self::decided(self::readMeta($a['key']), $a['key'], $now)) {
                $next = $a;
                break;
            }
        }
        if ($next === null) {
            $base['done'] = true;
            $base['lines'][] = $line('ok', 'Every artist of your lists has been looked up. Pictures are looked up again only if their file is gone (or after 180 days when none was found).');

            return $finish($base);
        }

        $nowMs = (int)floor(microtime(true) * 1000);
        if ($state['next_at_ms'] > $nowMs) {
            $base['wait_ms'] = $state['next_at_ms'] - $nowMs;   // paced on the server: the driver waits and asks again
            $base['cursor'] = $cursor;

            return $finish($base);
        }

        return $finish(self::lookupOne($cfg, $state, $next, $now, $nowMs, $base));
    }

    /**
     * The automatic step after a scrobble: the picture of the artist just played, when this app has none for it (none from Deezer,
     * none added by hand, and not looked up before: "no picture" and errors wait as in the job). For a combined credit ("A & B"),
     * the first credited artist without one. One request at most, under the job's rules: nothing while the feature is off, during
     * a pause, past the daily limit, or before the pause between two requests is over (the next scrobble or the job catches up).
     *
     * @return list<array{level:string,text:string}>|null the log lines of the lookup, or null when nothing was asked
     */
    public static function lookupPlayed(PDO $db, int $uid, int $artistId): ?array
    {
        $cfg = self::settings($db);
        if (!$cfg['enabled'] || $artistId <= 0) {
            return null;
        }
        $now = time();
        $nowMs = (int)floor(microtime(true) * 1000);
        $state = self::state();
        if ($state['pause_until'] > $now || $state['count'] >= $cfg['daily_limit'] || $state['next_at_ms'] > $nowMs) {
            return null;
        }

        $q = $db->prepare('SELECT name FROM artist_credits WHERE artist_id = ? ORDER BY position');
        $q->execute([$artistId]);
        $credited = $q->fetchAll(PDO::FETCH_COLUMN);
        $targets = [];
        if ($credited !== []) {
            foreach ($credited as $n) {
                $targets[] = [null, (string)$n];
            }
        } else {
            $q = $db->prepare('SELECT name FROM artists WHERE id = ?');
            $q->execute([$artistId]);
            $n = $q->fetchColumn();
            if ($n === false) {
                return null;
            }
            $targets[] = [$artistId, (string)UserNames::name($db, $uid, 'artist', $artistId, (string)$n)];
        }

        foreach ($targets as [$id, $name]) {
            if (trim($name) === '' || self::url($db, $name, $id) !== null) {
                continue;   // a picture already shows
            }
            $key = self::key($name);
            if (self::decided(self::readMeta($key), $key, $now)) {
                continue;
            }
            $base = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'lines' => []];

            return self::lookupOne($cfg, $state, ['key' => $key, 'name' => $name], $now, $nowMs, $base)['lines'];
        }

        return null;
    }

    /**
     * The one API request for one artist (plus the picture download), with the job's pacing, pause and error rules; the result is
     * written to the cache and the state saved. $base is the batch response to fill in (processed, succeeded, failed, lines, wait_ms).
     * @param array{key:string,name:string} $next
     * @return array<string,mixed>
     */
    private static function lookupOne(array $cfg, array $state, array $next, int $now, int $nowMs, array $base): array
    {
        $line = static fn(string $level, string $text): array => ['level' => $level, 'text' => $text];
        $state['count']++;
        $name = $next['name'];
        $res = self::request($name);
        $gap = $cfg['pause'] * 1000;
        $state['next_at_ms'] = $nowMs + $gap + random_int(0, (int)($gap / 2));

        $base['processed'] = 1;
        $ok = false;
        if ($res['pause'] > 0) {
            // Not recorded: the artist stays waiting. The job stops with an explanation.
            $state['pause_until'] = $now + $res['pause'];
            $state['pause_reason'] = $res['error'];
            self::saveState($state);
            $base['processed'] = 0;
            $base['done'] = true;
            $base['lines'][] = $line('warn', $name . ' — not recorded: ' . $res['error'] . '. Paused until ' . date('H:i', $state['pause_until']) . '.');

            return $base;
        }
        if ($res['error'] !== '') {
            $state['fails']++;
            self::recordError($next['key'], $res['error']);
            $base['failed'] = 1;
            $base['lines'][] = $line('error', $name . ' — error: ' . $res['error']);
            if ($state['fails'] >= 3) {
                $state['pause_until'] = $now + 3600;
                $state['pause_reason'] = '3 failed requests in a row';
                self::saveState($state);
                $base['done'] = true;
                $base['lines'][] = $line('warn', 'Three failed requests in a row: paused for an hour (until ' . date('H:i', $state['pause_until']) . ').');

                return $base;
            }
        } else {
            $state['fails'] = 0;
            $names = $res['names'];
            $match = self::pick($name, $res['items']);
            if ($match === null) {
                $shown = implode(', ', array_slice($names, 0, 10));
                $reason = $names === [] ? 'Deezer returned no result' : 'no exact name match among ' . count($names) . ' result(s) (' . $shown . ')';
                self::writeMeta($next['key'], ['status' => 'none', 'name' => $name, 'reason' => $reason, 'names' => array_slice($names, 0, 10)]);
                $base['lines'][] = $line('info', $name . ' — no picture: ' . $reason);
            } elseif ($match['picture'] === null) {
                $reason = 'Deezer has no picture for "' . $match['name'] . '"';
                self::writeMeta($next['key'], ['status' => 'none', 'name' => $name, 'reason' => $reason, 'names' => array_slice($names, 0, 10)]);
                $base['lines'][] = $line('info', $name . ' — no picture: ' . $reason);
            } else {
                try {
                    $bytes = self::store($next['key'], Artwork::fetchRemote($match['picture']));
                    self::writeMeta($next['key'], ['status' => 'ok', 'name' => $name, 'matched' => $match['name'], 'deezer_id' => $match['id'], 'picture_url' => $match['picture'], 'bytes' => $bytes]);
                    $base['succeeded'] = 1;
                    $base['lines'][] = $line('ok', $name . ' — picture saved (' . max(1, (int)round($bytes / 1024)) . ' KB), Deezer: ' . $match['name']);
                    $ok = true;
                } catch (Throwable $e) {
                    self::recordError($next['key'], 'picture could not be saved: ' . $e->getMessage());
                    $base['failed'] = 1;
                    $base['lines'][] = $line('error', $name . ' — picture could not be saved: ' . $e->getMessage());
                }
            }
        }
        self::saveState($state);
        $base['wait_ms'] = max(0, $state['next_at_ms'] - (int)floor(microtime(true) * 1000));
        unset($ok);

        return $base;
    }

    private static function recordError(string $key, string $reason): void
    {
        $old = self::readMeta($key);
        $attempts = ($old !== null && ($old['method'] ?? '') === self::METHOD && ($old['status'] ?? '') === 'error') ? (int)($old['attempts'] ?? 0) + 1 : 1;
        self::writeMeta($key, ['status' => 'error', 'attempts' => $attempts, 'reason' => $reason]);
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array{id:int,name:string,picture:?string}|null the exact-name result with most fans
     */
    private static function pick(string $name, array $items): ?array
    {
        $best = null;
        foreach ($items as $it) {
            if (!is_array($it) || !is_string($it['name'] ?? null) || !NameMatcher::same($name, $it['name'])) {
                continue;
            }
            if ($best === null || (int)($it['nb_fan'] ?? 0) > (int)($best['nb_fan'] ?? 0)) {
                $best = $it;
            }
        }
        if ($best === null) {
            return null;
        }
        $picture = null;
        foreach (['picture_xl', 'picture_big', 'picture_medium'] as $field) {   // the largest (1000 px); the 250 px one is made from it
            $url = $best[$field] ?? null;
            if (is_string($url) && self::realPicture($url)) {
                $picture = $url;
                break;
            }
        }

        return ['id' => (int)($best['id'] ?? 0), 'name' => (string)$best['name'], 'picture' => $picture];
    }

    /** On Deezer's CDN, with a real hash: an artist without picture has an empty hash (or the hash of nothing) in the same place. */
    private static function realPicture(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string)($p['host'] ?? ''));
        if ($host !== 'dzcdn.net' && !str_ends_with($host, '.dzcdn.net')) {
            return false;
        }
        if (preg_match('#/images/artist/([^/]*)/#', (string)($p['path'] ?? ''), $m) !== 1) {
            return false;
        }

        return preg_match('/^[a-f0-9]{16,}$/i', $m[1]) === 1 && strtolower($m[1]) !== 'd41d8cd98f00b204e9800998ecf8427e';
    }

    /**
     * The request. pause > 0: the service asked us to slow down (the artist is not recorded). error != '': a failed request.
     *
     * @return array{error:string,pause:int,items:list<array<string,mixed>>,names:list<string>}
     */
    private static function request(string $name): array
    {
        $out = ['error' => '', 'pause' => 0, 'items' => [], 'names' => []];
        $headers = [];
        $ch = curl_init(self::API . '?' . http_build_query(['q' => $name, 'limit' => 10]));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$headers): int {
                $p = explode(':', $l, 2);
                if (count($p) === 2) {
                    $headers[strtolower(trim($p[0]))] = trim($p[1]);
                }

                return strlen($l);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($body === false) {
            $out['error'] = 'could not reach Deezer: ' . ($err !== '' ? $err : 'unknown error');

            return $out;
        }
        if (in_array($status, [429, 403, 503, 451], true)) {
            $default = [429 => 3600, 503 => 900, 403 => 86400, 451 => 86400][$status];
            $out['pause'] = max(600, min(86400, self::retryAfter($headers['retry-after'] ?? '') ?? $default));
            $out['error'] = 'Deezer answered HTTP ' . $status;

            return $out;
        }
        if ($status >= 300 && $status < 400) {
            $out['error'] = 'the answer came from another host (redirect to ' . ($headers['location'] ?? '?') . ')';

            return $out;
        }
        if ($status !== 200) {
            $out['error'] = 'Deezer answered HTTP ' . $status;

            return $out;
        }
        $json = json_decode((string)$body, true);
        if (!is_array($json)) {
            $out['error'] = 'the answer is not JSON';

            return $out;
        }
        if (isset($json['error'])) {
            $e = is_array($json['error']) ? $json['error'] : [];
            if ((int)($e['code'] ?? 0) === 4) {
                $out['pause'] = 300;
                $out['error'] = 'Deezer quota exceeded';

                return $out;
            }
            $out['error'] = 'Deezer error ' . (string)($e['code'] ?? '?') . ': ' . (string)($e['message'] ?? $e['type'] ?? 'unknown');

            return $out;
        }
        if (!isset($json['data']) || !is_array($json['data']) || !array_is_list($json['data'])) {
            $out['error'] = 'the answer has no "data" list';

            return $out;
        }
        foreach ($json['data'] as $it) {
            if (is_array($it)) {
                $out['items'][] = $it;
                $out['names'][] = (string)($it['name'] ?? '?');
            }
        }

        return $out;
    }

    private static function retryAfter(string $v): ?int
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (ctype_digit($v)) {
            return (int)$v;
        }
        $t = strtotime($v);

        return $t === false ? null : max(0, $t - time());
    }

    /* ------------------------------------------------------------------ picture storage */

    /**
     * The job keeps Deezer's 500 px picture. The first time a picture is opened larger (GET /artist-image/<key>/full), its 1000 px
     * version replaces the large file (the thumbnail stays). Done once; after a failure, tried again a day later. Pictures added by
     * hand are left alone.
     */
    public static function upgradeFull(string $key): void
    {
        $meta = self::readMeta($key);
        if ($meta === null || ($meta['status'] ?? '') !== 'ok' || ($meta['source'] ?? '') === 'custom' || !empty($meta['xl'])) {
            return;
        }
        if ((int)($meta['xl_failed_at'] ?? 0) > time() - 86400) {
            return;
        }
        $url = (string)($meta['picture_url'] ?? '');
        if (!self::realPicture($url) || !str_contains($url, '/500x500-')) {
            return;
        }
        try {
            $bytes = Artwork::fetchRemote(str_replace('/500x500-', '/1000x1000-', $url));
            if (extension_loaded('gd')) {
                $full = Artwork::process($bytes)['full'];
            } else {
                $info = @getimagesizefromstring($bytes);
                if ($info === false || $info[2] !== IMAGETYPE_JPEG) throw new RuntimeException('not a JPEG image');
                $full = $bytes;
            }
            $file = \App\Shards::file(self::directory(), $key . '.jpg', true);
            if (file_put_contents($file . '.tmp', $full, LOCK_EX) === false || !@rename($file . '.tmp', $file)) {
                @unlink($file . '.tmp');
                throw new RuntimeException('could not write the picture file');
            }
            $meta['xl'] = true;
            unset($meta['xl_failed_at']);
        } catch (Throwable $e) {
            $meta['xl_failed_at'] = time();
        }
        // Written as is, not through writeMeta(): the record keeps the date the picture was found.
        file_put_contents(self::metaFile($key, true), json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        self::updateIndex(static function (array $idx) use ($key, $meta): array {
            $idx[$key] = $meta;
            return $idx;
        });
    }

    /** Check it is a real image, shrink it to 1500 px when GD is available, store the picture and its thumbnail. Returns the size. */
    private static function store(string $key, string $bytes): int
    {
        $dir = self::directory();
        if (extension_loaded('gd')) {
            $img = Artwork::process($bytes);
            $full = $img['full'];
            $thumb = $img['thumb'];
        } else {
            $info = @getimagesizefromstring($bytes);
            if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
                throw new RuntimeException('not a JPEG image (and PHP "gd" is not installed to convert it)');
            }
            $full = $thumb = $bytes;
        }
        foreach ([$key . '.jpg' => $full, $key . '-250.jpg' => $thumb] as $name => $data) {
            $file = \App\Shards::file($dir, $name, true);
            $tmp = $file . '.tmp';
            if (file_put_contents($tmp, $data, LOCK_EX) === false || !@rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('could not write the picture file (is storage/artist-images writable?)');
            }
        }

        return strlen($full);
    }
}
