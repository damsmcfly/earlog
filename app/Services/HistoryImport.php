<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Imports a listening history from export files, used by the Data tab of the settings and by scripts/import-history.php.
 *
 * Formats, recognised per listen, so one folder can hold several:
 *  - ListenBrainz: the export .zip as downloaded (its listens/YYYY/M.jsonl files are read straight from it), one of those .jsonl
 *    files, or a JSON array of listens ({"listened_at", "track_metadata": {...}}).
 *  - Last.fm: pages of the API (recenttracks) and flat exports such as lastfmstats ({"scrobbles": [{"track", "artist", "album", "date"}]}).
 *  - Spotify: the .zip of "Download your data" or its JSON files, either the Extended streaming history (Streaming_History_Audio_*.json:
 *    {"ts", "ms_played", "master_metadata_track_name", "master_metadata_album_artist_name", "master_metadata_album_album_name",
 *    "spotify_track_uri"}, the account's whole life) or the Account data one (StreamingHistory_music_*.json: {"endTime", "artistName",
 *    "trackName", "msPlayed"}, the last year, no album). Spotify logs every stream, skips included, with the time it ENDED: a stream
 *    becomes a listen however short it played (only a stream that played nothing, 0 ms, is left out), dated when it started (end minus
 *    time played); a stream Spotify marks as skipped keeps that mark (additional_info.skipped).
 *    Podcast episodes (audio and video) and audiobook chapters are listens too, named as scrobblers name them: the show (or the book)
 *    is the artist and the release, the episode (or the chapter) the track.
 *  - Maloja: the maloja_export_*.json file ({"maloja": {"export_time"}, "scrobbles": [{"time", "duration", "origin", "track": {"title",
 *    "artists": [...], "length", "album": {"albumtitle", "artists": [...]}}}]}). Maloja keeps a track's artists as a list (it moves
    *    "feat." artists out of the title, and sorts them by name): they are credited together, "A, B & C", the album's artists first,
 *    and the list is kept in the listen's metadata. No IDs.
 *  - Koito: the koito_export.json of its export ({"version": "1", "exported_at", "user", "listens": [{"listened_at" (RFC 3339, UTC, the
 *    start), "client", "track": {"mbid", "duration" (s), "aliases"}, "album": {"mbid", "aliases"}, "artists": [{"mbid",
 *    "is_primary", "aliases"}]}]}). Every name is the alias marked is_primary (else the first one). The track's artists are credited
 *    together, the primary ones first, and their MBIDs are kept when every artist has one, like a scrobble that sends them.
 *  - Rockbox and other portable players: the .scrobbler.log file (Audioscrobbler portable player format 1.0/1.1: "#AUDIOSCROBBLER/1.1",
 *    "#TZ/UTC" or "#TZ/UNKNOWN", "#CLIENT/…" headers, then one line per play: artist, album, title, track number, length (s), rating
 *    (L listened, S skipped), start time (Unix), recording MBID, separated by tabs). Skipped plays are listens too, marked
 *    additional_info.skipped. With "#TZ/UNKNOWN" the
 *    times are the player's clock, taken as local time in the server's time zone (the one every page uses).
 *
 * Each listen is linked exactly like a live scrobble: merge rules and name edits apply, the MBIDs the player sent are stored and the
 * cover of every release MBID is queued. ListenBrainz's own automatic matching (mbid_mapping) is kept in the listen's metadata but
 * never stamped on an artist or a release: only the MBIDs the player sent are.
 *
 * A listen is skipped as "already there" when the history as it was before the import has a listen within SAME_PLAY seconds of it
 * (the same play, even when one service has the title edited), or one of the same track title (case, punctuation and "(feat. X)"
 * ignored) within $window seconds of it: the same play sent by two scrobblers rarely carries the exact same second. Each file is
 * compared with the history as it was before that file (so with the files read before it too: two overlapping exports in one import
 * add their common listens once), but the listens of one file are never compared with each other: an export is taken as it is (its
 * short tracks played back to back, and the doubles the service itself has), and importing it again adds nothing, since each listen
 * then finds itself. A listen the user deleted (deleted_listens: its time and title) is skipped by the same rule, dedupe or not: an
 * export that still has it does not bring it back. Files are streamed (memory stays
 * flat for a big export) and written in transactions of 2000 listens, so an interrupted import can simply be started again. A dry run reads and counts everything and writes nothing.
 */
final class HistoryImport
{
    public const EXTENSIONS = ['json', 'jsonl', 'zip', 'log'];
    public const WINDOW = 60;
    public const SAME_PLAY = 10;
    /** The sources an import is made from (one per import), as stored in history_imports.source => as shown and as format() names them. */
    public const SOURCES = ['listenbrainz' => 'ListenBrainz', 'lastfm' => 'Last.fm', 'spotify' => 'Spotify', 'maloja' => 'Maloja', 'koito' => 'Koito', 'rockbox' => 'Rockbox', 'earlog' => 'Earlog'];
    /** A Spotify stream shorter than this is a skip, not a listen. */
    /** The listening history files of a Spotify export (not its playlists, library, searches, podcasts or videos). */
    private const SPOTIFY_FILES = '#(^|/)(Streaming_History_(Audio|Video)_[^/]*|StreamingHistory(_music_|_podcast_)?\d+|endsong_\d+)\.json$#i';

    /**
     * The last finished import of each source of an account.
     *
     * @return array<string,array{created_at:int,imported:int,duplicates:int,files:list<string>}>
     */
    public static function lastImports(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT source, created_at, imported, duplicates, files FROM history_imports h WHERE user_id = ? AND id = (SELECT MAX(id) FROM history_imports x WHERE x.user_id = h.user_id AND x.source = h.source)');
        $q->execute([$uid]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['source']] = ['created_at' => (int)$r['created_at'], 'imported' => (int)$r['imported'], 'duplicates' => (int)$r['duplicates'], 'files' => json_decode((string)$r['files'], true) ?: []];
        }

        return $out;
    }

    /** The folder export files are put in to be imported: "import" at the project root (with Docker, the ./import volume). */
    public static function folder(): string
    {
        return dirname(__DIR__, 2) . '/import';
    }

    /**
     * The files of a folder that can be imported, sorted by name.
     *
     * @return list<array{path:string,name:string,size:int,mtime:int,format:?string}>
     */
    public static function files(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = rtrim($dir, '/\\') . '/' . $name;
            if (!is_file($path) || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                continue;
            }
            $out[] = ['path' => $path, 'name' => $name, 'size' => (int)@filesize($path), 'mtime' => (int)@filemtime($path), 'format' => self::format($path)];
        }

        return $out;
    }

    /** 'Earlog', 'ListenBrainz', 'Last.fm', 'Spotify', 'Maloja', 'Koito', 'Rockbox' or null (not recognised), judged from the start of the file (a ZIP from its file names). */
    public static function format(string $file): ?string
    {
        try {
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'zip') {
                $fh = fopen($file, 'rb');
                if ($fh === false) {
                    return null;
                }
                try {
                    $entries = self::zipEntries($fh);
                    foreach ($entries as $e) {
                        if ($e['name'] === 'earlog.json') {
                            return 'Earlog';   // a whole account (AccountExport): before ListenBrainz, it has a listens/ folder too
                        }
                    }
                    foreach ($entries as $e) {
                        if (preg_match('#(^|/)listens/.*\.jsonl$#i', $e['name'])) {
                            return 'ListenBrainz';
                        }
                        if (preg_match(self::SPOTIFY_FILES, $e['name'])) {
                            return 'Spotify';
                        }
                    }
                } finally {
                    fclose($fh);
                }

                return null;
            }
            $head = (string)@file_get_contents($file, false, null, 0, 65536);
            if (preg_match('/^(\xEF\xBB\xBF)?#AUDIOSCROBBLER\//', $head)) {
                return 'Rockbox';
            }
            if ((preg_match('/"listens"\s*:\s*\[/', $head) && preg_match('/"exported_at"\s*:/', $head)) || preg_match('#(^|[/\\\\])koito_export[^/\\\\]*\.json$#i', $file)) {
                return 'Koito';
            }
            if (str_contains($head, '"track_metadata"')) {
                return 'ListenBrainz';
            }
            if (preg_match('/"maloja"\s*:\s*\{/', $head) || preg_match('#(^|[/\\\\])maloja_export[_0-9]*\.json$#i', $file)) {
                return 'Maloja';   // before Last.fm: lastfmstats files have a "scrobbles" list too
            }
            if (preg_match('/"(ms_played|msPlayed)"\s*:/', $head)) {
                return 'Spotify';
            }
            if (preg_match('/"(recenttracks|scrobbles|track|artist)"\s*:/', $head)) {
                return 'Last.fm';
            }
        } catch (Throwable) {
        }

        return null;
    }

    /**
     * Import the listens of $files into account $uid.
     *
     * @param list<string> $files
     * With a source ('listenbrainz' or 'lastfm'), listens of the other format are skipped (counted as ignored) and a finished import
     * is recorded in history_imports.
     *
     * @param array{dry_run?:bool,dedupe?:bool,window?:int,source?:string} $options
     * @param null|callable(string,array):void $progress called with ('file', ...) when a file starts and ('count', $counts) every 20,000 listens
     * @return array{imported:int,duplicates:int,deleted:int,ignored:int,files:int}
     */
    public static function run(PDO $db, int $uid, array $files, array $options = [], ?callable $progress = null): array
    {
        $dryRun = (bool)($options['dry_run'] ?? false);
        $dedupe = (bool)($options['dedupe'] ?? true);
        $source = isset($options['source']) && isset(self::SOURCES[$options['source']]) ? (string)$options['source'] : null;
        $window = max(0, (int)($options['window'] ?? self::WINDOW));

        $insert = $db->prepare('INSERT INTO listens (user_id,listened_at,artist_name,track_name,release_name,metadata_json,artist_id,release_id,track_id) VALUES (?,?,?,?,?,?,?,?,?)');
        $near = $db->prepare('SELECT listened_at, track_name, metadata_json FROM listens WHERE user_id = ? AND listened_at BETWEEN ? AND ? AND id <= ?');
        $queue = $db->prepare('INSERT OR IGNORE INTO metadata_jobs (release_mbid) VALUES (?)');
        $deleted = $db->prepare('SELECT listened_at, track_name, scrobbled_track_name FROM deleted_listens WHERE user_id = ? AND listened_at BETWEEN ? AND ?');
        $q = $db->prepare('SELECT 1 FROM deleted_listens WHERE user_id = ? LIMIT 1');
        $q->execute([$uid]);
        $anyDeleted = $q->fetchColumn() !== false;
        $q->closeCursor();   // no read left open: it would keep an old snapshot, and the first write would fail at once

        $counts = ['imported' => 0, 'duplicates' => 0, 'deleted' => 0, 'ignored' => 0, 'files' => 0];
        $inBatch = 0;

        // The import has priority: the background jobs stop while it runs (ImportGate). Each chunk takes the write lock first
        // (BEGIN IMMEDIATE), waiting up to 5 minutes for a job or a scrobble that is writing, rather than failing after reading.
        ImportGate::hold();
        $timeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout = 300000');
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($files as $file) {
                $counts['files']++;
                // Compared with the listens there before this file (earlier files included), never with the file's own listens.
                $before = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM listens')->fetchColumn();
                if ($progress) {
                    $progress('file', ['name' => basename($file)]);
                }
                foreach (self::listens($file) as $l) {
                    if ($l === null || ($source !== null && $l['source'] !== $source)) {
                        $counts['ignored']++;
                        continue;
                    }

                    if ($dedupe) {
                        $w = max($window, self::SAME_PLAY);
                        $near->execute([$uid, $l['ts'] - $w, $l['ts'] + $w, $before]);
                        $key = self::titleKey($l['track']);
                        $dup = false;
                        foreach ($near->fetchAll(PDO::FETCH_NUM) as [$at, $storedTitle, $json]) {
                            if (abs((int)$at - $l['ts']) <= self::SAME_PLAY) {
                                $dup = true;
                                break;
                            }
                            if (abs((int)$at - $l['ts']) > $window) {
                                continue;
                            }
                            $raw = json_decode((string)$json, true);
                            $rawTitle = is_array($raw) && is_string($raw['track_name'] ?? null) ? $raw['track_name'] : '';
                            if (self::titleKey((string)$storedTitle) === $key || ($rawTitle !== '' && self::titleKey($rawTitle) === $key)) {
                                $dup = true;
                                break;
                            }
                        }
                        if ($dup) {
                            $counts['duplicates']++;
                            continue;
                        }
                    }

                    if ($anyDeleted) {
                        // Deleted by the user: the same rule (any title within SAME_PLAY seconds, the same title within the window).
                        $deleted->execute([$uid, $l['ts'] - max($window, self::SAME_PLAY), $l['ts'] + max($window, self::SAME_PLAY)]);
                        $key = self::titleKey($l['track']);
                        foreach ($deleted->fetchAll(PDO::FETCH_NUM) as [$at, $title, $scrobbled]) {
                            $gap = abs((int)$at - $l['ts']);
                            if ($gap <= self::SAME_PLAY || ($gap <= $window && (self::titleKey((string)$title) === $key || ($scrobbled !== null && self::titleKey((string)$scrobbled) === $key)))) {
                                $counts['deleted']++;
                                continue 2;
                            }
                        }
                    }

                    $json = json_encode($l['meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    if ($dryRun) {
                        // Written (and rolled back at the end) only so that the next files are compared with it, as in a real import.
                        $insert->execute([$uid, $l['ts'], $l['artist'], $l['track'], $l['release'], $json, null, null, null]);
                    } else {
                        $ids = Library::resolve($db, $uid, $l['artist'], $l['track'], $l['release'], $l['meta']);
                        Library::applyScrobbleMbids($db, $ids, $l['meta']);
                        $ids = UserNames::decorate($db, $uid, $ids);
                        $insert->execute([$uid, $l['ts'], $ids['artist_name'], $ids['track_name'], $ids['release_name'], $json, $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
                        if ($l['release_mbid'] !== '' && !Library::deadReleaseMbid($db, $l['release_mbid'])) {
                            $queue->execute([$l['release_mbid']]);
                        }
                    }
                    $counts['imported']++;

                    if (++$inBatch >= 2000) {
                        if (!$dryRun) {
                            $db->exec('COMMIT');
                            $db->exec('BEGIN IMMEDIATE');
                        }
                        $inBatch = 0;
                        if ($progress && $counts['imported'] % 20000 === 0) {
                            $progress('count', $counts);
                        }
                    }
                }
            }
            if (!$dryRun && $source !== null) {
                $db->prepare('INSERT INTO history_imports (user_id, source, files, imported, duplicates, ignored, created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$uid, $source, json_encode(array_map('basename', $files), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $counts['imported'], $counts['duplicates'], $counts['ignored'], time()]);
            }
            $db->exec($dryRun ? 'ROLLBACK' : 'COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        } finally {
            $db->exec('PRAGMA busy_timeout = ' . max(0, $timeout));
            ImportGate::release();
        }

        return $counts;
    }

    /**
     * The listens of one file, in the order of the file: null for an entry that is skipped (now playing, no date, no artist or title).
     *
     * @return Generator<int,?array{source:string,ts:int,artist:string,track:string,release:?string,meta:array,release_mbid:string}>
     */
    public static function listens(string $file): Generator
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'log') {
            yield from self::scrobblerLog($file);
            return;
        }
        if ($ext === 'zip') {
            $items = self::zipItems($file);
        } elseif ($ext === 'jsonl') {
            $items = self::jsonLines(self::fileChunks($file));
        } else {
            $items = self::jsonItems($file);
        }
        foreach ($items as $item) {
            yield from self::fromItem($item);
        }
    }

    /* ------------------------------------------------------------------ one item of a file */

    private static function fromItem(array $item): Generator
    {
        if (isset($item['track_metadata']) && is_array($item['track_metadata'])) {
            yield self::fromListenBrainz($item);
            return;
        }
        if (array_key_exists('listened_at', $item) && is_array($item['track'] ?? null) && is_array($item['artists'] ?? null)) {
            yield self::fromKoito($item);   // before Last.fm, whose pages have a "track" array too
            return;
        }
        if (array_key_exists('time', $item) && is_array($item['track'] ?? null) && array_key_exists('title', $item['track'])) {
            yield self::fromMaloja($item);   // before Last.fm, whose pages have a "track" array too
            return;
        }
        if (array_key_exists('ms_played', $item) || (array_key_exists('msPlayed', $item) && array_key_exists('endTime', $item))) {
            yield self::fromSpotify($item);
            return;
        }
        if (isset($item['payload']['listens']) && is_array($item['payload']['listens'])) {
            $item = $item['payload']['listens'];   // a page of the ListenBrainz API saved as it came
        }
        if (array_is_list($item)) {
            foreach ($item as $sub) {   // a JSON array nested in an array (pages saved as a list)
                if (is_array($sub)) {
                    yield from self::fromItem($sub);
                }
            }
            return;
        }
        if (isset($item['recenttracks']) && is_array($item['recenttracks'])) {
            $item = $item['recenttracks'];
        }
        if (isset($item['track']) && is_array($item['track'])) {
            $tracks = array_is_list($item['track']) ? $item['track'] : [$item['track']];   // a page of tracks (or one track)
        } elseif (isset($item['name'], $item['artist']) || (isset($item['track'], $item['artist']) && is_string($item['track']))) {
            $tracks = [$item];                                                               // a bare track / scrobble
        } else {
            return;
        }
        foreach ($tracks as $t) {
            if (is_array($t)) {
                yield self::fromLastfm($t);
            }
        }
    }

    private static function fromListenBrainz(array $item): ?array
    {
        $meta = $item['track_metadata'];
        $ts = self::timestamp($item['listened_at'] ?? null);
        $artist = trim((string)(is_scalar($meta['artist_name'] ?? null) ? $meta['artist_name'] : ''));
        $track = trim((string)(is_scalar($meta['track_name'] ?? null) ? $meta['track_name'] : ''));
        if ($ts < 1 || $artist === '' || $track === '') {
            return null;
        }
        $release = trim((string)(is_scalar($meta['release_name'] ?? null) ? $meta['release_name'] : ''));
        $info = is_array($meta['additional_info'] ?? null) ? $meta['additional_info'] : [];

        return [
            'source' => 'listenbrainz',
            'ts' => $ts,
            'artist' => $artist,
            'track' => $track,
            'release' => $release === '' ? null : $release,
            'meta' => $meta,
            'release_mbid' => self::mbid($info['release_mbid'] ?? $meta['release_mbid'] ?? ''),
        ];
    }

    /**
     * The plays of a .scrobbler.log file (Rockbox and other portable players), null for a skipped play or an unusable line.
     *
     * @return Generator<int,?array>
     */
    private static function scrobblerLog(string $file): Generator
    {
        $utc = false;
        $client = '';
        $local = new DateTimeZone(date_default_timezone_get());
        $rest = '';
        $first = true;
        $parse = static function (string $line) use (&$utc, &$client, $local): Generator {
            $line = rtrim($line, "\r");
            if ($line === '') {
                return;
            }
            if ($line[0] === '#') {
                if (preg_match('#^\#TZ/(.*)$#', $line, $m)) {
                    $utc = strtoupper(trim($m[1])) === 'UTC';
                } elseif (preg_match('#^\#CLIENT/(.*)$#', $line, $m)) {
                    $client = trim(str_replace('$Revision$', '', $m[1]));
                }
                return;
            }
            $c = explode("\t", $line);
            if (count($c) < 7) {
                yield null;
                return;
            }
            [$artist, $album, $title, $num, $length, $rating, $time] = array_map('trim', array_slice($c, 0, 7));
            $ts = ctype_digit($time) ? (int)$time : 0;
            if ($ts > 0 && !$utc) {
                // The player's clock: these seconds are a local date and time, read in the server's time zone.
                $ts = (new DateTimeImmutable(gmdate('Y-m-d H:i:s', $ts), $local))->getTimestamp();
            }
            if ($ts < 1 || $artist === '' || $title === '') {
                yield null;
                return;
            }
            $info = ['submission_client' => 'Earlog .scrobbler.log import'];
            if (strtoupper($rating) === 'S') {
                $info['skipped'] = true;   // skipped on the player: a listen all the same, however short
            }
            if ($client !== '') {
                $info['media_player'] = $client;
            }
            if (isset($c[7]) && ($m = self::mbid($c[7])) !== '') {
                $info['recording_mbid'] = $m;
            }
            if (ctype_digit($length) && (int)$length > 0) {
                $info['duration_ms'] = (int)$length * 1000;
            }
            if (ctype_digit($num) && (int)$num > 0) {
                $info['tracknumber'] = (int)$num;
            }
            yield [
                'source' => 'rockbox',
                'ts' => $ts,
                'artist' => $artist,
                'track' => $title,
                'release' => $album === '' ? null : $album,
                'meta' => ['artist_name' => $artist, 'track_name' => $title, 'release_name' => $album === '' ? null : $album, 'additional_info' => $info],
                'release_mbid' => '',
            ];
        };
        foreach (self::fileChunks($file) as $chunk) {
            if ($first) {
                $first = false;
                if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
                    $chunk = substr($chunk, 3);
                }
            }
            $rest .= $chunk;
            $lines = explode("\n", $rest);
            $rest = (string)array_pop($lines);
            foreach ($lines as $line) {
                yield from $parse($line);
            }
        }
        yield from $parse($rest);
    }

    private static function fromKoito(array $k): ?array
    {
        // The name of an item: its alias marked primary, else its first alias.
        $name = static function (mixed $aliases): string {
            $first = '';
            foreach (is_array($aliases) ? $aliases : [] as $a) {
                $n = is_array($a) && is_scalar($a['alias'] ?? null) ? trim((string)$a['alias']) : '';
                if ($n === '') {
                    continue;
                }
                if (!empty($a['is_primary'])) {
                    return $n;
                }
                $first = $first === '' ? $n : $first;
            }
            return $first;
        };
        $ts = self::timestamp($k['listened_at'] ?? null);
        $track = $name($k['track']['aliases'] ?? []);

        // The primary artists first (in their order), then the others.
        $artists = [];
        foreach ([true, false] as $primary) {
            foreach ($k['artists'] as $a) {
                if (is_array($a) && (bool)($a['is_primary'] ?? false) === $primary && ($n = $name($a['aliases'] ?? [])) !== '') {
                    $artists[] = ['name' => $n, 'mbid' => self::mbid($a['mbid'] ?? '')];
                }
            }
        }
        if ($ts < 1 || $artists === [] || $track === '') {
            return null;
        }
        $names = array_column($artists, 'name');
        $last = array_pop($names);
        $artist = $names === [] ? $last : implode(', ', $names) . ' & ' . $last;
        $album = is_array($k['album'] ?? null) ? $name($k['album']['aliases'] ?? []) : '';

        $info = ['submission_client' => 'Earlog Koito import', 'artist_names' => array_column($artists, 'name')];
        $mbids = array_column($artists, 'mbid');
        if (!in_array('', $mbids, true)) {
            $info['artist_mbids'] = $mbids;   // only when every artist has one: a partial list would name the wrong artist
        }
        if (($m = self::mbid($k['track']['mbid'] ?? '')) !== '') {
            $info['recording_mbid'] = $m;
        }
        $releaseMbid = is_array($k['album'] ?? null) ? self::mbid($k['album']['mbid'] ?? '') : '';
        if ($releaseMbid !== '') {
            $info['release_mbid'] = $releaseMbid;
        }
        if (is_numeric($k['track']['duration'] ?? null) && (int)$k['track']['duration'] > 0) {
            $info['duration_ms'] = (int)$k['track']['duration'] * 1000;
        }
        if (is_scalar($k['client'] ?? null) && trim((string)$k['client']) !== '') {
            $info['koito_client'] = trim((string)$k['client']);
        }

        return [
            'source' => 'koito',
            'ts' => $ts,
            'artist' => $artist,
            'track' => $track,
            'release' => $album === '' ? null : $album,
            'meta' => ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $album === '' ? null : $album, 'additional_info' => $info],
            'release_mbid' => $releaseMbid,
        ];
    }

    private static function fromMaloja(array $m): ?array
    {
        $text = static fn(mixed $v): string => is_scalar($v) ? trim((string)$v) : '';
        $names = static fn(mixed $list): array => array_values(array_filter(array_map($text, is_array($list) ? $list : [$list]), static fn(string $n): bool => $n !== ''));
        $t = $m['track'];
        $artists = $names($t['artists'] ?? []);
        $track = $text($t['title'] ?? null);
        $ts = self::timestamp($m['time'] ?? null);
        if ($ts < 1 || $artists === [] || $track === '') {
            return null;
        }
        // Maloja sorts a track's artists by name ("Smog – Run (feat. Louisa)" is ["Louisa", "Smog"]): the album's artists, in their
        // order, come first when they are among them, so the main artist leads the credit again.
        $albumArtists = is_array($t['album'] ?? null) ? $names($t['album']['artists'] ?? []) : [];
        $lead = array_values(array_filter($albumArtists, static fn(string $a): bool => in_array(mb_strtolower($a), array_map('mb_strtolower', $artists), true)));
        $artists = array_merge($lead, array_values(array_filter($artists, static fn(string $a): bool => !in_array(mb_strtolower($a), array_map('mb_strtolower', $lead), true))));
        // One credit for the list, as Earlog writes several artists: "A", "A & B", "A, B & C".
        $last = array_pop($artists);
        $artist = $artists === [] ? $last : implode(', ', $artists) . ' & ' . $last;
        $artists[] = $last;
        $album = is_array($t['album'] ?? null) ? $text($t['album']['albumtitle'] ?? null) : '';

        $info = ['submission_client' => 'Earlog Maloja import', 'artist_names' => $artists];
        if ($albumArtists !== []) {
            $info['release_artist_names'] = $albumArtists;
        }
        if (is_numeric($t['length'] ?? null) && (int)$t['length'] > 0) {
            $info['duration_ms'] = (int)$t['length'] * 1000;
        }
        if ($text($m['origin'] ?? null) !== '') {
            $info['maloja_origin'] = $text($m['origin']);
        }

        return [
            'source' => 'maloja',
            'ts' => $ts,
            'artist' => $artist,
            'track' => $track,
            'release' => $album === '' ? null : $album,
            'meta' => ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $album === '' ? null : $album, 'additional_info' => $info],
            'release_mbid' => '',
        ];
    }

    private static function fromSpotify(array $s): ?array
    {
        $extended = array_key_exists('ms_played', $s);
        $text = static fn(mixed $v): string => is_scalar($v) ? trim((string)$v) : '';
        $ms = (int)($extended ? $s['ms_played'] : ($s['msPlayed'] ?? 0));
        $end = self::timestamp($extended ? ($s['ts'] ?? null) : ($s['endTime'] ?? null));
        $info = ['music_service' => 'spotify.com', 'submission_client' => 'Earlog Spotify import', 'ms_played' => $ms];

        // A song, else a podcast episode, else an audiobook chapter (the show / the book as artist and release).
        $artist = $text($extended ? ($s['master_metadata_album_artist_name'] ?? null) : ($s['artistName'] ?? null));
        $track = $text($extended ? ($s['master_metadata_track_name'] ?? null) : ($s['trackName'] ?? null));
        $album = $extended ? $text($s['master_metadata_album_album_name'] ?? null) : '';
        $uri = $text($s['spotify_track_uri'] ?? null);
        if ($artist === '' || $track === '') {
            $show = $text($extended ? ($s['episode_show_name'] ?? null) : ($s['podcastName'] ?? null));
            $episode = $text($extended ? ($s['episode_name'] ?? null) : ($s['episodeName'] ?? null));
            $book = $text($s['audiobook_title'] ?? null);
            $chapter = $text($s['audiobook_chapter_title'] ?? null);
            if ($show !== '' && $episode !== '') {
                [$artist, $track, $album, $uri] = [$show, $episode, $show, $text($s['spotify_episode_uri'] ?? null)];
                $info['media_type'] = 'podcast';
            } elseif ($book !== '' && $chapter !== '') {
                [$artist, $track, $album, $uri] = [$book, $chapter, $book, ''];
                $info['media_type'] = 'audiobook';
            }
        }
        if ($end < 1 || $artist === '' || $track === '' || $ms <= 0) {
            return null;   // nothing played, nothing to name, or no date
        }
        if (!empty($s['skipped'])) {
            $info['skipped'] = true;   // a listen all the same, however short
        }
        if (preg_match('/^spotify:(track|episode):([A-Za-z0-9]+)$/', $uri, $m)) {
            $info['spotify_id'] = 'https://open.spotify.com/' . $m[1] . '/' . $m[2];
        }

        return [
            'source' => 'spotify',
            'ts' => $end - intdiv($ms, 1000),   // Spotify gives the end of the stream; a listen is dated when it started
            'artist' => $artist,
            'track' => $track,
            'release' => $album === '' ? null : $album,
            'meta' => ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $album === '' ? null : $album, 'additional_info' => $info],
            'release_mbid' => '',
        ];
    }

    private static function fromLastfm(array $t): ?array
    {
        $ts = self::timestamp($t['date']['uts'] ?? $t['date'] ?? null);
        if ($ts < 1 || !empty($t['@attr']['nowplaying'])) {
            return null;
        }
        $a = $t['artist'] ?? '';
        $artist = trim((string)(is_array($a) ? ($a['#text'] ?? $a['name'] ?? '') : $a));
        $track = trim((string)($t['name'] ?? (is_string($t['track'] ?? null) ? $t['track'] : '')));
        if ($artist === '' || $track === '') {
            return null;
        }
        $al = $t['album'] ?? '';
        $album = trim((string)(is_array($al) ? ($al['#text'] ?? '') : $al));

        $albumMbid = self::mbid(is_array($al) ? ($al['mbid'] ?? '') : ($t['albumId'] ?? ''));
        $artistMbid = self::mbid(is_array($a) ? ($a['mbid'] ?? '') : ($t['artistId'] ?? ''));
        $info = array_filter([
            'recording_mbid' => self::mbid($t['mbid'] ?? ''),
            'release_mbid' => $albumMbid,
            'artist_mbids' => $artistMbid !== '' ? [$artistMbid] : null,
        ], static fn($v): bool => $v !== '' && $v !== null);
        $meta = ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $album === '' ? null : $album];
        if ($info !== []) {
            $meta['additional_info'] = $info;
        }

        return ['source' => 'lastfm', 'ts' => $ts, 'artist' => $artist, 'track' => $track, 'release' => $album === '' ? null : $album, 'meta' => $meta, 'release_mbid' => $albumMbid];
    }

    /** Seconds since 1970 from a number (seconds or milliseconds) or a date text (UTC unless it says otherwise); 0 when unusable. */
    private static function timestamp(mixed $v): int
    {
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            $n = (int)$v;
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        if (is_string($v) && trim($v) !== '') {
            try {
                return (new DateTimeImmutable(trim($v), new DateTimeZone('UTC')))->getTimestamp();
            } catch (Throwable) {
            }
        }

        return 0;
    }

    private static function mbid(mixed $value): string
    {
        $value = strtolower(trim(is_scalar($value) ? (string)$value : ''));

        return preg_match('/^[a-f0-9-]{36}$/', $value) === 1 ? $value : '';
    }

    /**
     * A track title compared loosely: lower case, without a bracketed "feat." part, punctuation and spaces. "Song (feat. X)" = "song",
     * but "Song [Part 2]" and "Song (Live)" stay different tracks.
     */
    public static function titleKey(string $title): string
    {
        $t = mb_strtolower($title);
        $stripped = trim((string)preg_replace('/\s*[(\[]\s*(?:feat\.?|ft\.?|featuring)\s[^)\]]*[)\]]/u', '', $t));
        if ($stripped !== '') {
            $t = $stripped;
        }
        $k = (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $t);

        return $k !== '' ? $k : $t;   // a title made only of punctuation is compared as it is
    }

    /* ------------------------------------------------------------------ reading files */

    /** @return Generator<int,string> */
    private static function fileChunks(string $file): Generator
    {
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Cannot open ' . $file);
        }
        try {
            while (($chunk = fread($fh, 1048576)) !== false && $chunk !== '') {
                yield $chunk;
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * One decoded object per line of JSON-lines text (blank and broken lines are passed over).
     *
     * @param iterable<string> $chunks
     * @return Generator<int,array>
     */
    public static function jsonLines(iterable $chunks): Generator
    {
        $rest = '';
        $first = true;
        foreach ($chunks as $chunk) {
            if ($first) {
                $first = false;
                if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
                    $chunk = substr($chunk, 3);
                }
            }
            $rest .= $chunk;
            $lines = explode("\n", $rest);
            $rest = (string)array_pop($lines);
            foreach ($lines as $line) {
                $item = json_decode($line, true);
                if (is_array($item)) {
                    yield $item;
                }
            }
        }
        $item = json_decode($rest, true);
        if (is_array($item)) {
            yield $item;
        }
    }

    /**
     * The items of an export ZIP: the listens/…/*.jsonl files of ListenBrainz, the streaming history files of Spotify (all .json/.jsonl
     * files when it is neither).
     *
     * @return Generator<int,array>
     */
    private static function zipItems(string $file): Generator
    {
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Cannot open ' . $file);
        }
        try {
            $entries = array_values(array_filter(self::zipEntries($fh), static fn(array $e): bool => preg_match('/\.jsonl?$/i', $e['name']) === 1));
            $listens = array_values(array_filter($entries, static fn(array $e): bool => preg_match('#(^|/)listens/#i', $e['name']) === 1));
            $spotify = array_values(array_filter($entries, static fn(array $e): bool => preg_match(self::SPOTIFY_FILES, $e['name']) === 1));
            if ($listens !== []) {
                $entries = $listens;
            } elseif ($spotify !== []) {
                $entries = $spotify;
            }
            // Oldest first (listens/2019/1.jsonl, listens/2019/2.jsonl ... listens/2019/10.jsonl)
            usort($entries, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            foreach ($entries as $e) {
                if (str_ends_with(strtolower($e['name']), '.jsonl')) {
                    yield from self::jsonLines(self::zipChunks($fh, $e));
                } else {
                    $whole = '';
                    foreach (self::zipChunks($fh, $e) as $chunk) {
                        $whole .= $chunk;
                    }
                    $data = json_decode($whole, true);
                    if (is_array($data)) {
                        yield $data;   // fromItem() walks a list
                    }
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * The files of a ZIP, from its central directory (ZIP64 included).
     *
     * @param resource $fh
     * @return list<array{name:string,method:int,flags:int,csize:int,offset:int}>
     */
    public static function zipEntries($fh): array
    {
        $size = (int)fstat($fh)['size'];
        $tailLen = min($size, 65557);
        fseek($fh, $size - $tailLen);
        $tail = (string)fread($fh, $tailLen);
        $p = strrpos($tail, "PK\x05\x06");
        if ($p === false || strlen($tail) < $p + 22) {
            throw new RuntimeException('Not a ZIP file (or a damaged one)');
        }
        $eocd = unpack('vdisk/vcdDisk/vhere/ventries/VcdSize/VcdOffset', substr($tail, $p + 4, 16));
        $count = $eocd['entries'];
        $cdSize = $eocd['cdSize'];
        $cdOffset = $eocd['cdOffset'];
        if ($count === 0xFFFF || $cdSize === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF) {
            $l = strrpos(substr($tail, 0, $p), "PK\x06\x07");
            if ($l === false) {
                throw new RuntimeException('Damaged ZIP64 file');
            }
            $loc = unpack('Vdisk/Poffset', substr($tail, $l + 4, 12));
            fseek($fh, (int)$loc['offset']);
            $z = (string)fread($fh, 56);
            if (!str_starts_with($z, "PK\x06\x06")) {
                throw new RuntimeException('Damaged ZIP64 file');
            }
            $r = unpack('Psize/vmade/vneed/Vdisk/VcdDisk/Phere/Pentries/PcdSize/PcdOffset', substr($z, 4));
            $count = (int)$r['entries'];
            $cdSize = (int)$r['cdSize'];
            $cdOffset = (int)$r['cdOffset'];
        }

        fseek($fh, $cdOffset);
        $cd = $cdSize > 0 ? (string)fread($fh, $cdSize) : '';
        $entries = [];
        $o = 0;
        for ($i = 0; $i < $count && substr($cd, $o, 4) === "PK\x01\x02"; $i++) {
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset', substr($cd, $o + 4, 42));
            $name = substr($cd, $o + 46, $h['nameLen']);
            $extra = substr($cd, $o + 46 + $h['nameLen'], $h['extraLen']);
            $usize = $h['usize'];
            $csize = $h['csize'];
            $offset = $h['offset'];
            for ($e = 0; $e + 4 <= strlen($extra);) {
                $f = unpack('vid/vlen', substr($extra, $e, 4));
                if ($f['id'] === 1) {   // ZIP64 sizes: only the fields that are 0xFFFFFFFF above, in this order
                    $d = substr($extra, $e + 4, $f['len']);
                    $k = 0;
                    foreach (['usize', 'csize', 'offset'] as $field) {
                        if ($$field === 0xFFFFFFFF && strlen($d) >= $k + 8) {
                            $$field = (int)unpack('P', substr($d, $k, 8))[1];
                            $k += 8;
                        }
                    }
                }
                $e += 4 + $f['len'];
            }
            if (!str_ends_with($name, '/')) {
                $entries[] = ['name' => $name, 'method' => $h['method'], 'flags' => $h['flags'], 'csize' => $csize, 'offset' => $offset];
            }
            $o += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
        }

        return $entries;
    }

    /**
     * The uncompressed content of one file of a ZIP, piece by piece.
     *
     * @param resource $fh
     * @return Generator<int,string>
     */
    public static function zipChunks($fh, array $entry): Generator
    {
        if (($entry['flags'] & 1) === 1) {
            throw new RuntimeException($entry['name'] . ' is encrypted');
        }
        if ($entry['method'] !== 0 && $entry['method'] !== 8) {
            throw new RuntimeException($entry['name'] . ' uses a compression that cannot be read (only stored and deflate are)');
        }
        fseek($fh, $entry['offset']);
        $lh = (string)fread($fh, 30);
        if (!str_starts_with($lh, "PK\x03\x04")) {
            throw new RuntimeException('Damaged ZIP file at ' . $entry['name']);
        }
        $h = unpack('vnameLen/vextraLen', substr($lh, 26, 4));
        fseek($fh, $entry['offset'] + 30 + $h['nameLen'] + $h['extraLen']);

        $ctx = $entry['method'] === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
        $left = $entry['csize'];
        while ($left > 0) {
            $chunk = fread($fh, (int)min(1048576, $left));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Truncated ZIP file at ' . $entry['name']);
            }
            $left -= strlen($chunk);
            $out = $ctx !== null ? inflate_add($ctx, $chunk, $left > 0 ? ZLIB_SYNC_FLUSH : ZLIB_FINISH) : $chunk;
            if ($out === false) {
                throw new RuntimeException('Damaged compressed data in ' . $entry['name']);
            }
            if ($out !== '') {
                yield $out;
            }
        }
    }

    /**
     * The elements of the top-level JSON array of a file, one by one, without loading the file. A root object holding an array
     * ({"username": "...", "scrobbles": [ ... ]}) has that array streamed; any other root object is decoded whole and yielded once.
     *
     * @return Generator<int,array>
     */
    private static function jsonItems(string $file): Generator
    {
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Cannot open ' . $file);
        }
        try {
            if (fread($fh, 3) !== "\xEF\xBB\xBF") {   // skip a UTF-8 byte order mark
                rewind($fh);
            }
            $start = ftell($fh);
            do {
                $c = fgetc($fh);
            } while ($c !== false && ctype_space($c));
            if ($c === false) {
                return;
            }
            if ($c === '{') {
                $d = 1;
                $str = false;
                $esc = false;
                while (($c = fgetc($fh)) !== false) {
                    if ($esc) {
                        $esc = false;
                        continue;
                    }
                    if ($str) {
                        if ($c === '\\') {
                            $esc = true;
                        } elseif ($c === '"') {
                            $str = false;
                        }
                        continue;
                    }
                    if ($c === '"') {
                        $str = true;
                    } elseif ($c === '{') {
                        $d++;
                    } elseif ($c === '}') {
                        $d--;
                    } elseif ($c === '[' && $d === 1) {
                        break;
                    }
                }
                if ($c !== '[') {
                    fseek($fh, $start);
                    $whole = json_decode((string)stream_get_contents($fh), true);
                    if (is_array($whole)) {
                        yield $whole;
                    }
                    return;
                }
            } elseif ($c !== '[') {
                $whole = json_decode($c . stream_get_contents($fh), true);
                if (is_array($whole)) {
                    yield $whole;
                }
                return;
            }

            $depth = 1;        // inside the root array
            $inString = false;
            $escaped = false;
            $inItem = false;
            $buffer = '';
            while (($chunk = fread($fh, 1048576)) !== false && $chunk !== '') {
                $len = strlen($chunk);
                $i = 0;
                $from = $inItem ? 0 : -1;   // where the current element's text starts inside this chunk
                while ($i < $len) {
                    if ($escaped) {
                        $escaped = false;
                        $i++;
                        continue;
                    }
                    if ($inString) {
                        $i += strcspn($chunk, "\"\\", $i);
                        if ($i >= $len) {
                            break;
                        }
                        if ($chunk[$i] === '\\') {
                            $escaped = true;
                        } else {
                            $inString = false;
                        }
                        $i++;
                        continue;
                    }
                    $i += strcspn($chunk, "\"{}[]", $i);
                    if ($i >= $len) {
                        break;
                    }
                    $c = $chunk[$i];
                    if ($c === '"') {
                        $inString = true;
                    } elseif ($c === '{' || $c === '[') {
                        if ($depth === 1) {
                            $inItem = true;
                            $from = $i;
                            $buffer = '';
                        }
                        $depth++;
                    } else {
                        $depth--;
                        if ($depth === 1 && $inItem) {
                            $text = $buffer . substr($chunk, $from, $i - $from + 1);
                            $buffer = '';
                            $inItem = false;
                            $from = -1;
                            $item = json_decode($text, true);
                            if (is_array($item)) {
                                yield $item;
                            }
                        } elseif ($depth === 0) {
                            break 2;
                        }
                    }
                    $i++;
                }
                if ($inItem) {
                    $buffer .= substr($chunk, max(0, $from));   // the element goes on in the next chunk
                }
            }
        } finally {
            fclose($fh);
        }
    }
}
