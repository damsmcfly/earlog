<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Exports an account's listening history in the format of a ListenBrainz export: a ZIP with listens/YYYY/M.jsonl (UTC months, oldest
 * first), one listen per line ({"listened_at", "track_metadata": {"artist_name", "track_name", "release_name", "additional_info"}}),
 * and user.json. HistoryImport reads it back (ListenBrainz source), and so do other tools that read ListenBrainz exports.
 *
 * Names are the ones the pages show: the user's renames, merges and artist lists applied (the track's list, else the release's unless
 * it is marked Various Artists, else the listen's artist). The MBIDs are Earlog's: the release's, and the artists' when every
 * artist of the credit has one (a combination such as "A & B" gives its members' MBIDs, in order, when it has none of its own and
 * every member was matched: MusicBrainz has no artist for the pair, only its members); the scrobbled recording MBID stays when the track title is unchanged. What the scrobble said is
 * kept in additional_info: its other fields as received, and original_artist_name / original_track_name / original_release_name
 * when the exported name differs.
 *
 * Files are written in storage/exports/ (u<user id>-<random>.zip, with a .json note next to it). An account keeps its last export of
 * each kind (KINDS: this one, and AccountExport's whole-account file), for KEEP seconds; anything older is deleted whenever exports are listed.
 */
final class HistoryExport
{
    public const KEEP = 86400;
    /** Kinds of export => what they are for. */
    public const KINDS = ['listenbrainz' => 'for another platform', 'earlog' => 'for another Earlog'];
    private const BATCH = 2000;
    /** Scrobbled IDs that would describe the original names rather than the exported ones. */
    private const DROPPED = ['artist_mbids', 'release_mbid', 'recording_mbid', 'release_group_mbid', 'track_mbid', 'work_mbids'];

    /** @return array{path:string,name:string,kind:string,created_at:int,listens:int,pictures:bool,size:int}|null the account's export of this kind still kept */
    public static function latest(int $uid, string $kind = 'listenbrainz'): ?array
    {
        self::cleanup();
        $best = null;
        foreach (glob(self::dir() . '/u' . $uid . '-*.json') ?: [] as $note) {
            $info = json_decode((string)@file_get_contents($note), true);
            $zip = substr($note, 0, -5) . '.zip';
            if (!is_array($info) || !is_file($zip) || (string)($info['kind'] ?? 'listenbrainz') !== $kind) {
                continue;
            }
            if ($best === null || (int)$info['created_at'] > $best['created_at']) {
                $best = ['path' => $zip, 'name' => (string)$info['name'], 'kind' => $kind, 'created_at' => (int)$info['created_at'], 'listens' => (int)$info['listens'], 'pictures' => (bool)($info['pictures'] ?? false), 'size' => (int)filesize($zip)];
            }
        }

        return $best;
    }

    /** @return array<string,array> kind => the account's export of that kind still kept (kinds without one left out) */
    public static function all(int $uid): array
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $x = self::latest($uid, $kind);
            if ($x !== null) {
                $out[$kind] = $x;
            }
        }

        return $out;
    }

    /**
     * Start an export file of account $uid.
     * @return array{username:string,base:string,part:string,now:int}
     */
    public static function start(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT username FROM users WHERE id = ?');
        $q->execute([$uid]);
        $username = (string)$q->fetchColumn();
        if ($username === '') {
            throw new RuntimeException('Unknown account');
        }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
        $base = $dir . '/u' . $uid . '-' . bin2hex(random_bytes(12));

        return ['username' => $username, 'base' => $base, 'part' => $base . '.part', 'now' => time()];
    }

    /**
     * Keep a finished export file (start()'s .part): the account's previous export of the same kind is deleted.
     * @param array{username:string,base:string,part:string,now:int} $file
     * @return array{path:string,name:string,kind:string,created_at:int,listens:int,pictures:bool,size:int}
     */
    public static function finish(int $uid, string $kind, array $file, string $name, int $listens, bool $pictures = false): array
    {
        foreach (glob(self::dir() . '/u' . $uid . '-*.json') ?: [] as $note) {
            $info = json_decode((string)@file_get_contents($note), true);
            if (!is_array($info) || (string)($info['kind'] ?? 'listenbrainz') === $kind) {
                @unlink(substr($note, 0, -5) . '.zip');   // one export of each kind per account
                @unlink($note);
            }
        }
        if (!rename($file['part'], $file['base'] . '.zip')) {
            @unlink($file['part']);
            throw new RuntimeException('Cannot finish the export file');
        }
        file_put_contents($file['base'] . '.json', json_encode(['name' => $name, 'kind' => $kind, 'created_at' => $file['now'], 'listens' => $listens, 'pictures' => $pictures]));

        return self::latest($uid, $kind) ?? throw new RuntimeException('Cannot finish the export file');
    }

    /**
     * Write a new export of account $uid (its previous one is deleted).
     *
     * @param null|callable(int):void $progress called with the number of listens written, every 20,000
     * @return array{path:string,name:string,kind:string,created_at:int,listens:int,pictures:bool,size:int}
     */
    public static function run(PDO $db, int $uid, ?callable $progress = null): array
    {
        $file = self::start($db, $uid);
        [$username, $part, $now] = [$file['username'], $file['part'], $file['now']];
        $name = 'earlog_' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $username) . '_' . date('Y-m-d_His', $now) . '.zip';

        $zip = new ZipWriter($part);
        $count = 0;
        try {
            $page = $db->prepare('SELECT l.id, l.listened_at, l.artist_id, l.release_id, l.track_id, l.artist_name, l.track_name, l.release_name, l.metadata_json, r.mbid AS release_mbid
                FROM listens l LEFT JOIN releases r ON r.id = l.release_id
                WHERE l.user_id = ? AND l.listened_at >= ? AND NOT (l.listened_at = ? AND l.id <= ?)
                ORDER BY l.listened_at, l.id LIMIT ' . self::BATCH);
            $month = '';
            $buffer = '';
            [$lastTs, $lastId] = [PHP_INT_MIN, 0];
            do {
                $page->execute([$uid, $lastTs === PHP_INT_MIN ? 0 : $lastTs, $lastTs, $lastId]);
                $rows = $page->fetchAll(PDO::FETCH_ASSOC);
                if ($rows === []) {
                    break;
                }
                $rows = Library::withArtistLists($db, $uid, $rows);
                $mbids = self::artistMbids($db, $rows);
                foreach ($rows as $r) {
                    $m = gmdate('Y/n', (int)$r['listened_at']);
                    if ($m !== $month) {
                        $zip->add($buffer);
                        $buffer = '';
                        $zip->begin('listens/' . $m . '.jsonl', $now);
                        $month = $m;
                    }
                    $buffer .= json_encode(self::listen($r, $mbids), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                    if (strlen($buffer) > 1048576) {
                        $zip->add($buffer);
                        $buffer = '';
                    }
                    $count++;
                    if ($progress && $count % 20000 === 0) {
                        $progress($count);
                    }
                }
                $last = end($rows);
                [$lastTs, $lastId] = [(int)$last['listened_at'], (int)$last['id']];
            } while (count($rows) === self::BATCH);
            $zip->add($buffer);

            $zip->begin('user.json', $now);
            $zip->add((string)json_encode(['username' => $username, 'exported_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'exported_by' => 'Earlog', 'listens' => $count], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $zip->close();
        } catch (Throwable $e) {
            @unlink($part);
            throw $e;
        }

        return self::finish($uid, 'listenbrainz', $file, $name, $count);
    }

    /** One line of the export. */
    private static function listen(array $r, array $mbids): array
    {
        $raw = json_decode((string)$r['metadata_json'], true);
        $raw = is_array($raw) ? $raw : [];
        $names = array_column($r['artists'], 'name');
        $artist = Library::joinNames($names);
        $track = (string)$r['track_name'];
        $release = $r['release_name'] !== null && $r['release_name'] !== '' ? (string)$r['release_name'] : null;

        $info = is_array($raw['additional_info'] ?? null) ? $raw['additional_info'] : [];
        $recording = $raw['recording_mbid'] ?? ($info['recording_mbid'] ?? null);
        foreach (self::DROPPED as $key) {
            unset($info[$key]);
        }
        $ids = [];
        foreach ($r['artists'] as $a) {
            if (!isset($mbids[(int)$a['id']])) {
                $ids = [];   // an artist without an MBID: none at all rather than a list that leaves one out
                break;
            }
            array_push($ids, ...$mbids[(int)$a['id']]);
        }
        if ($ids !== []) {
            $info['artist_mbids'] = $ids;
        }
        if (is_string($r['release_mbid']) && preg_match('/^[a-f0-9-]{36}$/', $r['release_mbid'])) {
            $info['release_mbid'] = $r['release_mbid'];
        }
        $rawTrack = is_scalar($raw['track_name'] ?? null) ? (string)$raw['track_name'] : '';
        if (is_string($recording) && preg_match('/^[a-f0-9-]{36}$/i', trim($recording)) && mb_strtolower(trim($rawTrack)) === mb_strtolower(trim($track))) {
            $info['recording_mbid'] = strtolower(trim($recording));
        }
        foreach (['artist_name' => $artist, 'track_name' => $track, 'release_name' => $release] as $key => $shown) {
            $was = is_scalar($raw[$key] ?? null) ? trim((string)$raw[$key]) : '';
            if ($was !== '' && $was !== $shown) {
                $info['original_' . $key] = $was;
            }
        }

        return [
            'listened_at' => (int)$r['listened_at'],
            'track_metadata' => ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $release, 'additional_info' => $info === [] ? (object)[] : $info],
        ];
    }

    /**
     * The MBIDs of the artists of these rows' credits: an artist's own, else for a combination ("A & B") those of its members, in
     * order, when every member has one (ArtistCredits). An artist missing here has none to give.
     * @return array<int, list<string>> artist id => MBIDs
     */
    private static function artistMbids(PDO $db, array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            foreach ($r['artists'] as $a) {
                if ((int)$a['id'] > 0) {
                    $ids[(int)$a['id']] = true;
                }
            }
        }
        $out = [];
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $q = $db->prepare('SELECT id, mbid FROM artists WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ") AND mbid IS NOT NULL AND mbid <> ''");
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $mbid]) {
                $out[(int)$id] = [strtolower((string)$mbid)];
            }
        }
        $combos = array_values(array_diff(array_keys($ids), array_keys($out)));
        foreach (array_chunk($combos, 500) as $chunk) {
            $q = $db->prepare('SELECT artist_id, mbid FROM artist_credits WHERE artist_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY artist_id, position');
            $q->execute($chunk);
            $members = [];
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $mbid]) {
                $members[(int)$id][] = preg_match('/^[a-f0-9-]{36}$/i', (string)$mbid) === 1 ? strtolower((string)$mbid) : '';
            }
            foreach ($members as $id => $list) {
                if (count($list) >= 2 && !in_array('', $list, true)) {
                    $out[$id] = $list;   // every member matched; one missing would make the list wrong
                }
            }
        }

        return $out;
    }

    private static function cleanup(): void
    {
        foreach (glob(self::dir() . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - self::KEEP) {
                @unlink($f);
            }
        }
    }

    public static function dir(): string
    {
        return \App\Config::storage() . '/exports';
    }
}
