<?php
declare(strict_types=1);

namespace App\Services;

use App\I18n;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Imports a whole account exported by AccountExport (another Earlog server, or this one) into account $uid.
 *
 * The file's artists, releases and tracks are matched to this server's rows, else created:
 *   artist   the row with the same MBID; else a row with the same name (one without an MBID first) whose MBID does not differ;
 *   release  the same, by title within the matched artist;
 *   track    the row with the same name, artist and release.
 * A row of this server is matched to one row of the file at most, so artists that share a name stay apart. A created row gets
 * everything the file has for it (MBID and lookup state, credits of a combined artist, lookup candidates, custom cover); a matched
 * row is shared with other accounts and is left as it is, but for an MBID it does not have yet and a custom cover it lacks.
 * Then the account's rows are added with their ids mapped: merge rules (with their undo records), name edits, artist lists,
 * Various Artists marks, chosen same-name rows, skipped review items, deleted listens, past imports, profile visibility and theme.
 * What the account already has wins over the file (its own merges, names...). Listens are added as stored; when the account
 * already has listens, those already there (HistoryImport's rule) and those deleted here are skipped.
 * All of it is one transaction: an import that fails leaves nothing behind. Pictures are copied once it is committed, never over
 * a file this server has. A dry run (Check) does everything, counts, and rolls back.
 */
final class AccountImport
{
    private const BATCH = 2000;

    /**
     * @param null|callable(string,array):void $progress ('count', ['listens' => n]) every 20,000 listens
     * @return array<string,int|bool> counts: listens, duplicates, deleted, artists/releases/tracks (created) and *_matched, merge_rules,
     *                                merge_log, user_names, artist_lists, various, defaults, deleted_listens, covers, custom_covers,
     *                                artist_pictures, settings
     */
    public static function run(PDO $db, int $uid, string $file, bool $dryRun = false, ?callable $progress = null): array
    {
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Cannot open ' . basename($file));
        }
        $c = array_fill_keys(['listens', 'duplicates', 'deleted', 'artists', 'artists_matched', 'releases', 'releases_matched', 'tracks', 'tracks_matched',
            'merge_rules', 'merge_log', 'user_names', 'artist_lists', 'various', 'defaults', 'deleted_listens', 'covers', 'custom_covers', 'artist_pictures'], 0);
        $c['settings'] = false;
        $copies = [];   // [zip entry, destination] once committed
        try {
            $entries = [];
            foreach (HistoryImport::zipEntries($fh) as $e) {
                $entries[$e['name']] = $e;
            }
            $manifest = self::json($fh, $entries, 'earlog.json');
            if (($manifest['format'] ?? '') !== 'earlog-account') {
                throw new RuntimeException(basename($file) . ' is not an Earlog account export');
            }
            if ((int)($manifest['version'] ?? 0) > AccountExport::VERSION) {
                throw new RuntimeException(basename($file) . ' was made by a newer Earlog: update this server first');
            }
            $account = self::json($fh, $entries, 'account.json');

            // The import has priority over the background jobs, and takes the write lock first (see HistoryImport::run).
            ImportGate::hold();
            $timeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
            $db->exec('PRAGMA busy_timeout = 300000');
            $db->exec('BEGIN IMMEDIATE');
            try {
                $before = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM listens')->fetchColumn();
                $q = $db->prepare('SELECT EXISTS(SELECT 1 FROM listens WHERE user_id = ?), EXISTS(SELECT 1 FROM deleted_listens WHERE user_id = ?)');
                $q->execute([$uid, $uid]);
                [$hadListens, $hadDeleted] = array_map('boolval', $q->fetch(PDO::FETCH_NUM));

                $map = ['artist' => [], 'release' => [], 'track' => []];
                $pictureLines = [];
                self::artists($db, $fh, $entries, $map, $c, $pictureLines);
                self::releases($db, $uid, $fh, $entries, $map, $c, $copies);
                self::tracks($db, $fh, $entries, $map, $c);
                self::account($db, $uid, $account, $map, $c);
                self::listens($db, $uid, $fh, $entries, $map, $c, $hadListens ? $before : 0, $hadDeleted, $progress);
                self::covers($db, $fh, $entries, $map, $c, $copies);
                self::pictures($db, $uid, $fh, $entries, $map, $pictureLines, $c, $copies, $dryRun);

                if (!$dryRun) {
                    $db->prepare('INSERT INTO history_imports (user_id, source, files, imported, duplicates, ignored, created_at) VALUES (?,?,?,?,?,?,?)')
                        ->execute([$uid, 'earlog', json_encode([basename($file)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $c['listens'], $c['duplicates'], 0, time()]);
                }
                $db->exec($dryRun ? 'ROLLBACK' : 'COMMIT');
            } catch (Throwable $e) {
                try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
                throw $e;
            } finally {
                $db->exec('PRAGMA busy_timeout = ' . max(0, $timeout));
                ImportGate::release();
            }

            if (!$dryRun) {
                foreach ($copies as [$entry, $dest]) {
                    if (isset($entries[$entry]) && !is_file($dest)) {
                        if (!is_dir(dirname($dest))) {
                            @mkdir(dirname($dest), 0775, true);
                        }
                        $data = '';
                        foreach (HistoryImport::zipChunks($fh, $entries[$entry]) as $chunk) {
                            $data .= $chunk;
                        }
                        @file_put_contents($dest, $data);
                    }
                }
                UserNames::forget($uid);
            }
        } finally {
            fclose($fh);
        }

        return $c;
    }

    /** What an import (or its Check) did, in words: what came with the listens, then what was skipped. */
    public static function summary(array $c): string
    {
        // In the page's language (English on the command line).
        $parts = [
            I18n::text('{artists}, {releases} and {tracks} new on this server ({n} already here)', [
                'artists' => I18n::plural((int)$c['artists'], '{n} artist', '{n} artists'), 'releases' => I18n::plural((int)$c['releases'], '{n} release', '{n} releases'),
                'tracks' => I18n::plural((int)$c['tracks'], '{n} track', '{n} tracks'), 'n' => I18n::number($c['artists_matched'] + $c['releases_matched'] + $c['tracks_matched'])]),
        ];
        if ($c['merge_rules'] > 0) $parts[] = I18n::plural((int)$c['merge_rules'], '{n} merge rule', '{n} merge rules') . ($c['merge_log'] > 0 ? ' (' . I18n::plural((int)$c['merge_log'], '{n} merge can be undone', '{n} merges can be undone') . ')' : '');
        if ($c['user_names'] > 0) $parts[] = I18n::plural((int)$c['user_names'], '{n} name edit', '{n} name edits');
        if ($c['artist_lists'] > 0) $parts[] = I18n::plural((int)$c['artist_lists'], '{n} artist list set by hand', '{n} artist lists set by hand');
        if ($c['various'] > 0) $parts[] = I18n::plural((int)$c['various'], '{n} Various Artists mark', '{n} Various Artists marks');
        if ($c['defaults'] > 0) $parts[] = I18n::plural((int)$c['defaults'], '{n} chosen same-name artist or release', '{n} chosen same-name artists and releases');
        if ($c['deleted_listens'] > 0) $parts[] = I18n::plural((int)$c['deleted_listens'], '{n} deleted listen remembered', '{n} deleted listens remembered');
        $pics = array_filter([$c['custom_covers'] > 0 ? I18n::plural((int)$c['custom_covers'], '{n} custom cover', '{n} custom covers') : '', $c['covers'] > 0 ? I18n::plural((int)$c['covers'], '{n} cover', '{n} covers') : '',
            $c['artist_pictures'] > 0 ? I18n::plural((int)$c['artist_pictures'], '{n} artist picture', '{n} artist pictures') : '']);
        if ($pics !== []) $parts[] = implode(', ', $pics);
        if (!empty($c['settings'])) $parts[] = I18n::text('your profile visibility and theme');
        $last = array_pop($parts);
        $text = $parts === [] ? I18n::text('Also: {last}.', ['last' => $last]) : I18n::text('Also: {list}; and {last}.', ['list' => implode('; ', $parts), 'last' => $last]);
        $skipped = array_filter([
            $c['duplicates'] > 0 ? I18n::plural((int)$c['duplicates'], '{n} listen is already in your history', '{n} listens are already in your history') : '',
            $c['deleted'] > 0 ? I18n::plural((int)$c['deleted'], '{n} listen you deleted is skipped', '{n} listens you deleted are skipped') : '',
        ]);

        return $text . ($skipped !== [] ? ' ' . I18n::ucfirst(implode(', ', $skipped)) . '.' : '');
    }

    /** Whether a file is an account export, and what it says about itself (null when it is not one). */
    public static function manifest(string $file): ?array
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            $entries = [];
            foreach (HistoryImport::zipEntries($fh) as $e) {
                $entries[$e['name']] = $e;
            }
            $m = isset($entries['earlog.json']) ? self::json($fh, $entries, 'earlog.json') : null;

            return is_array($m) && ($m['format'] ?? '') === 'earlog-account' ? $m : null;
        } catch (Throwable) {
            return null;
        } finally {
            fclose($fh);
        }
    }

    /* ------------------------------------------------------------------ library */

    private static function artists(PDO $db, $fh, array $entries, array &$map, array &$c, array &$pictureLines): void
    {
        $claimed = [];
        $byMbid = $db->prepare('SELECT id FROM artists WHERE mbid = ? ORDER BY id');
        $byName = $db->prepare("SELECT id, mbid, mbid_locked FROM artists WHERE name = ? ORDER BY (mbid IS NULL OR mbid = '') DESC, id");
        $fill = $db->prepare("UPDATE artists SET mbid = ? WHERE id = ? AND (mbid IS NULL OR mbid = '') AND mbid_locked = 0");
        $cols = ['name', 'mbid', 'last_error', 'mbid_locked', 'credits_manual', 'credits_off', 'deep_looked_up_at'];
        $insert = $db->prepare('INSERT INTO artists (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        foreach (self::lines($fh, $entries, 'library/artists.jsonl') as $a) {
            $name = (string)($a['name'] ?? '');
            if (!isset($a['id']) || $name === '') {
                continue;
            }
            $mbid = self::mbid($a['mbid'] ?? '');
            $id = null;
            if ($mbid !== '') {
                $byMbid->execute([$mbid]);
                foreach ($byMbid->fetchAll(PDO::FETCH_COLUMN) as $x) {
                    if (!isset($claimed[(int)$x])) { $id = (int)$x; break; }
                }
            }
            if ($id === null) {
                $byName->execute([$name]);
                foreach ($byName->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $theirs = self::mbid($r['mbid'] ?? '');
                    if (!isset($claimed[(int)$r['id']]) && ($theirs === '' || $mbid === '' || $theirs === $mbid)) {
                        $id = (int)$r['id'];
                        if ($mbid !== '' && $theirs === '') $fill->execute([$mbid, $id]);
                        break;
                    }
                }
            }
            if ($id !== null) {
                $c['artists_matched']++;
            } else {
                $insert->execute(array_map(static fn(string $k) => $k === 'name' ? $name : self::scalar($a[$k] ?? null, $k), $cols));
                $id = (int)$db->lastInsertId();
                $c['artists']++;
                foreach ($a['credits'] ?? [] as $r) self::insertRow($db, 'artist_credits', ['artist_id' => $id] + $r);
                foreach ($a['candidates'] ?? [] as $r) self::insertRow($db, 'artist_candidates', ['artist_id' => $id] + $r);
                foreach ($a['credit_candidates'] ?? [] as $r) self::insertRow($db, 'artist_credit_candidates', ['artist_id' => $id] + $r);
                if (is_array($a['release_check'] ?? null)) self::insertRow($db, 'artist_release_checks', ['artist_id' => $id] + $a['release_check']);
            }
            $claimed[$id] = true;
            $map['artist'][(int)$a['id']] = $id;
            if (is_array($a['picture'] ?? null)) {   // an export made before the gallery: one picture added by hand
                $pictureLines[$id]['legacy'] = ['name' => $name] + $a['picture'];
            }
            if (is_array($a['pictures'] ?? null)) {
                $pictureLines[$id]['pictures'] = $a['pictures'];
            }
            if (is_string($a['pick'] ?? null)) {
                $pictureLines[$id]['pick'] = $a['pick'];
            }
        }
    }

    private static function releases(PDO $db, int $uid, $fh, array $entries, array &$map, array &$c, array &$copies): void
    {
        $claimed = [];
        $byMbid = $db->prepare('SELECT id FROM releases WHERE mbid = ? AND title IS ? AND artist_id IS ? ORDER BY id');
        $byTitle = $db->prepare("SELECT id, mbid FROM releases WHERE title IS ? AND artist_id IS ? ORDER BY (mbid IS NULL OR mbid = '') DESC, id");
        $fill = $db->prepare("UPDATE releases SET mbid = ? WHERE id = ? AND (mbid IS NULL OR mbid = '') AND mbid_locked = 0");
        $hasArt = $db->prepare('SELECT 1 FROM release_artwork WHERE release_id = ?');
        $cols = ['title', 'artist_id', 'mbid', 'last_error', 'looked_up_at', 'mbid_locked', 'deep_looked_up_at'];
        $insert = $db->prepare('INSERT INTO releases (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        foreach (self::lines($fh, $entries, 'library/releases.jsonl') as $r) {
            if (!isset($r['id'])) {
                continue;
            }
            $title = $r['title'] ?? null;
            $title = is_scalar($title) ? (string)$title : null;
            $artist = isset($r['artist']) ? ($map['artist'][(int)$r['artist']] ?? null) : null;
            $mbid = self::mbid($r['mbid'] ?? '');
            $id = null;
            if ($mbid !== '') {
                $byMbid->execute([$mbid, $title, $artist]);
                foreach ($byMbid->fetchAll(PDO::FETCH_COLUMN) as $x) {
                    if (!isset($claimed[(int)$x])) { $id = (int)$x; break; }
                }
            }
            if ($id === null) {
                $byTitle->execute([$title, $artist]);
                foreach ($byTitle->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    $theirs = self::mbid($x['mbid'] ?? '');
                    if (!isset($claimed[(int)$x['id']]) && ($theirs === '' || $mbid === '' || $theirs === $mbid)) {
                        $id = (int)$x['id'];
                        if ($mbid !== '' && $theirs === '') $fill->execute([$mbid, $id]);
                        break;
                    }
                }
            }
            $created = $id === null;
            if ($created) {
                $insert->execute(array_map(static fn(string $k) => match ($k) { 'title' => $title, 'artist_id' => $artist, default => self::scalar($r[$k] ?? null, $k) }, $cols));
                $id = (int)$db->lastInsertId();
                $c['releases']++;
                foreach ($r['candidates'] ?? [] as $x) self::insertRow($db, 'release_candidates', ['release_id' => $id] + $x);
            } else {
                $c['releases_matched']++;
            }
            $claimed[$id] = true;
            $map['release'][(int)$r['id']] = $id;

            // A custom cover: kept when this server's release has none.
            $art = $r['artwork'] ?? null;
            if (is_array($art) && preg_match('/^[a-f0-9]+$/', (string)($art['hash'] ?? '')) === 1) {
                $hasArt->execute([$id]);
                if ($hasArt->fetchColumn() === false) {
                    $row = $art;
                    $row['user_id'] = !empty($art['mine']) ? $uid : null;
                    unset($row['mine']);
                    self::insertRow($db, 'release_artwork', ['release_id' => $id] + $row);
                    foreach ([true, false] as $full) {
                        $old = Artwork::path((int)$r['id'], (string)$art['hash'], $full);
                        $copies[] = ['pictures/custom-covers/' . basename($old), Artwork::path($id, (string)$art['hash'], $full)];
                    }
                    $c['custom_covers']++;
                }
            }
        }
    }

    private static function tracks(PDO $db, $fh, array $entries, array &$map, array &$c): void
    {
        $claimed = [];
        $find = $db->prepare('SELECT id FROM tracks WHERE name = ? AND artist_id IS ? AND release_id IS ? ORDER BY id');
        $insert = $db->prepare('INSERT INTO tracks (name, artist_id, release_id) VALUES (?,?,?)');
        foreach (self::lines($fh, $entries, 'library/tracks.jsonl') as $t) {
            $name = $t['name'] ?? null;
            if (!isset($t['id']) || !is_scalar($name)) {
                continue;
            }
            $artist = isset($t['artist']) ? ($map['artist'][(int)$t['artist']] ?? null) : null;
            $release = isset($t['release']) ? ($map['release'][(int)$t['release']] ?? null) : null;
            $find->execute([(string)$name, $artist, $release]);
            $id = null;
            foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $x) {
                if (!isset($claimed[(int)$x])) { $id = (int)$x; break; }
            }
            if ($id === null) {
                $insert->execute([(string)$name, $artist, $release]);
                $id = (int)$db->lastInsertId();
                $c['tracks']++;
            } else {
                $c['tracks_matched']++;
            }
            $claimed[$id] = true;
            $map['track'][(int)$t['id']] = $id;
        }
    }

    /* ------------------------------------------------------------------ account */

    private static function account(PDO $db, int $uid, array $a, array $map, array &$c): void
    {
        $id = static fn(string $kind, mixed $v): ?int => $v === null ? null : ($map[$kind][(int)$v] ?? null);
        $ruleKinds = ['artist' => ['artist', 'artist'], 'release' => ['release', 'release'], 'track' => ['track', 'track'], 'release_artist' => ['release', 'artist']];

        if (is_array($a['settings'] ?? null)) {
            $db->prepare('UPDATE users SET public = ?, theme = ? WHERE id = ?')
                ->execute([(int)!empty($a['settings']['public']), (string)($a['settings']['theme'] ?? ''), $uid]);
            $c['settings'] = true;
        }

        // Merge rules; their new ids, for the undo records that name them.
        $rules = [];
        $addRule = $db->prepare('INSERT OR IGNORE INTO merge_rules (user_id, kind, source_id, target_id, created_at) VALUES (?,?,?,?,?)');
        $ruleId = $db->prepare('SELECT id FROM merge_rules WHERE user_id = ? AND kind = ? AND source_id = ?');
        foreach ($a['merge_rules'] ?? [] as $r) {
            [$sk, $tk] = $ruleKinds[$r['kind'] ?? ''] ?? [null, null];
            $s = $sk !== null ? $id($sk, $r['source_id'] ?? null) : null;
            $t = $tk !== null ? $id($tk, $r['target_id'] ?? null) : null;
            if ($s === null || $t === null || ($sk === $tk && $s === $t)) {
                continue;
            }
            $addRule->execute([$uid, $r['kind'], $s, $t, (int)($r['created_at'] ?? time())]);
            if ($addRule->rowCount() > 0) {
                $c['merge_rules']++;
            }
            $ruleId->execute([$uid, $r['kind'], $s]);
            $rules[(int)$r['id']] = (int)$ruleId->fetchColumn();
        }

        // Undo records of merges: every id they hold, mapped; what cannot be mapped is left out.
        $addLog = $db->prepare('INSERT OR IGNORE INTO merge_log (user_id, kind, source_id, target_id, created_at, data) VALUES (?,?,?,?,?,?)');
        foreach ($a['merge_log'] ?? [] as $l) {
            $kind = (string)($l['kind'] ?? '');
            $s = isset($ruleKinds[$kind]) ? $id($kind, $l['source_id'] ?? null) : null;
            $t = isset($ruleKinds[$kind]) ? $id($kind, $l['target_id'] ?? null) : null;
            if ($s === null || $t === null) {
                continue;
            }
            $d = is_array($l['data'] ?? null) ? $l['data'] : [];
            $out = [];
            foreach ($d as $key => $v) {
                $out[$key] = match ($key) {
                    'retargeted' => array_values(array_filter(array_map(static function ($x) use ($id, $ruleKinds) {
                        [$sk, $tk] = $ruleKinds[$x[0] ?? ''] ?? [null, null];
                        if ($sk === null) return null;
                        $m = [$x[0], $id($sk, $x[1] ?? null), $id($tk, $x[2] ?? null), $id($tk, $x[3] ?? null)];
                        return in_array(null, $m, true) ? null : $m;
                    }, (array)$v))),
                    'created_rules' => array_values(array_filter(array_map(static function ($x) use ($id, $ruleKinds, $rules) {
                        [$sk, $tk] = $ruleKinds[$x[1] ?? ''] ?? [null, null];
                        if ($sk === null || !isset($rules[(int)($x[0] ?? 0)])) return null;
                        $m = [$rules[(int)$x[0]], $x[1], $id($sk, $x[2] ?? null), $id($tk, $x[3] ?? null)];
                        return in_array(null, $m, true) ? null : $m;
                    }, (array)$v))),
                    'release_artists' => self::mapRows((array)$v, 'release_id', 'release', $id),
                    'track_artists' => self::mapRows((array)$v, 'track_id', 'track', $id),
                    'artists' => self::mapRows((array)$v, 'artist_id', 'artist', $id),
                    'kept_releases' => array_values(array_filter(array_map(static fn($x) => $id('release', $x), (array)$v))),
                    'kept_tracks' => array_values(array_filter(array_map(static fn($x) => $id('track', $x), (array)$v))),
                    default => $v,   // mbid_copied, various
                };
            }
            $addLog->execute([$uid, $kind, $s, $t, (int)($l['created_at'] ?? time()), json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            $c['merge_log'] += $addLog->rowCount();
        }

        foreach ($a['user_names'] ?? [] as $r) {
            $e = in_array($r['kind'] ?? '', ['artist', 'release', 'track'], true) ? $id($r['kind'], $r['entity_id'] ?? null) : null;
            if ($e !== null && is_scalar($r['name'] ?? null)) {
                $c['user_names'] += self::insertRow($db, 'user_names', ['user_id' => $uid, 'kind' => $r['kind'], 'entity_id' => $e, 'name' => (string)$r['name'], 'updated_at' => (int)($r['updated_at'] ?? time())]);
            }
        }
        foreach ($a['various'] ?? [] as $r) {
            if (($rid = $id('release', $r['release_id'] ?? null)) !== null) {
                $c['various'] += self::insertRow($db, 'user_various_releases', ['user_id' => $uid, 'release_id' => $rid, 'created_at' => (int)($r['created_at'] ?? time())]);
            }
        }
        $lists = [];
        foreach ($a['release_artists'] ?? [] as $r) {
            $rid = $id('release', $r['release_id'] ?? null);
            $aid = $id('artist', $r['artist_id'] ?? null);
            if ($rid !== null && $aid !== null && self::insertRow($db, 'user_release_artists', ['user_id' => $uid, 'release_id' => $rid, 'artist_id' => $aid, 'position' => (int)($r['position'] ?? 0)])) {
                $lists['r' . $rid] = true;
            }
        }
        foreach ($a['track_artists'] ?? [] as $r) {
            $tid = $id('track', $r['track_id'] ?? null);
            $aid = $id('artist', $r['artist_id'] ?? null);
            if ($tid !== null && $aid !== null && self::insertRow($db, 'user_track_artists', ['user_id' => $uid, 'track_id' => $tid, 'artist_id' => $aid, 'position' => (int)($r['position'] ?? 0)])) {
                $lists['t' . $tid] = true;
            }
        }
        $c['artist_lists'] = count($lists);
        foreach ($a['artist_defaults'] ?? [] as $r) {
            if (($aid = $id('artist', $r['artist_id'] ?? null)) !== null && is_scalar($r['name'] ?? null)) {
                $c['defaults'] += self::insertRow($db, 'user_artist_defaults', ['user_id' => $uid, 'name' => (string)$r['name'], 'artist_id' => $aid]);
            }
        }
        foreach ($a['release_defaults'] ?? [] as $r) {
            $rid = $id('release', $r['release_id'] ?? null);
            $aid = (int)($r['artist_id'] ?? 0) > 0 ? $id('artist', $r['artist_id']) : 0;
            if ($rid !== null && $aid !== null && is_scalar($r['title'] ?? null)) {
                $c['defaults'] += self::insertRow($db, 'user_release_defaults', ['user_id' => $uid, 'artist_id' => $aid, 'title' => (string)$r['title'], 'release_id' => $rid]);
            }
        }
        foreach ($a['review_skips'] ?? [] as $r) {
            $k = ['releases' => 'release', 'artists' => 'artist'][$r['kind'] ?? ''] ?? null;
            if ($k !== null && ($item = $id($k, $r['item_id'] ?? null)) !== null) {
                self::insertRow($db, 'review_skips', ['user_id' => $uid, 'kind' => $r['kind'], 'item_id' => $item, 'skipped_at' => (int)($r['skipped_at'] ?? time())]);
            }
        }
        $known = $db->prepare('SELECT 1 FROM deleted_listens WHERE user_id = ? AND listened_at = ? AND track_name = ?');
        foreach ($a['deleted_listens'] ?? [] as $r) {
            if (!isset($r['listened_at']) || !is_scalar($r['track_name'] ?? null)) {
                continue;
            }
            $known->execute([$uid, (int)$r['listened_at'], (string)$r['track_name']]);
            if ($known->fetchColumn() === false) {
                $c['deleted_listens'] += self::insertRow($db, 'deleted_listens', ['user_id' => $uid, 'listened_at' => (int)$r['listened_at'], 'track_name' => (string)$r['track_name'],
                    'scrobbled_track_name' => is_scalar($r['scrobbled_track_name'] ?? null) ? (string)$r['scrobbled_track_name'] : null, 'deleted_at' => (int)($r['deleted_at'] ?? time())]);
            }
        }
        foreach ($a['history_imports'] ?? [] as $r) {
            if (isset($r['source'], $r['created_at'])) {
                self::insertRow($db, 'history_imports', ['user_id' => $uid] + $r);
            }
        }
    }

    /* ------------------------------------------------------------------ listens */

    private static function listens(PDO $db, int $uid, $fh, array $entries, array $map, array &$c, int $before, bool $hadDeleted, ?callable $progress): void
    {
        $names = array_values(array_filter(array_keys($entries), static fn(string $n): bool => preg_match('#^listens/\d+/\d+\.jsonl$#', $n) === 1));
        usort($names, 'strnatcmp');
        $insert = $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id) VALUES (?,?,?,?,?,?,?,?,?)');
        $near = $db->prepare('SELECT listened_at, track_name, metadata_json FROM listens WHERE user_id = ? AND listened_at BETWEEN ? AND ? AND id <= ?');
        $gone = $db->prepare('SELECT listened_at, track_name, scrobbled_track_name FROM deleted_listens WHERE user_id = ? AND listened_at BETWEEN ? AND ?');
        $window = HistoryImport::WINDOW;
        $same = HistoryImport::SAME_PLAY;
        foreach ($names as $name) {
            foreach (HistoryImport::jsonLines(HistoryImport::zipChunks($fh, $entries[$name])) as $l) {
                if (!isset($l['listened_at'], $l['artist_name'], $l['track_name'], $l['metadata_json'])) {
                    continue;
                }
                $ts = (int)$l['listened_at'];
                $key = HistoryImport::titleKey((string)$l['track_name']);
                if ($before > 0) {   // the account already had listens: those already there are skipped
                    $near->execute([$uid, $ts - $window, $ts + $window, $before]);
                    foreach ($near->fetchAll(PDO::FETCH_NUM) as [$at, $title, $json]) {
                        $gap = abs((int)$at - $ts);
                        $raw = json_decode((string)$json, true);
                        $rawTitle = is_array($raw) && is_string($raw['track_name'] ?? null) ? $raw['track_name'] : '';
                        if ($gap <= $same || HistoryImport::titleKey((string)$title) === $key || ($rawTitle !== '' && HistoryImport::titleKey($rawTitle) === $key)) {
                            $c['duplicates']++;
                            continue 2;
                        }
                    }
                }
                if ($hadDeleted) {   // deleted on this server before the import
                    $gone->execute([$uid, $ts - $window, $ts + $window]);
                    foreach ($gone->fetchAll(PDO::FETCH_NUM) as [$at, $title, $scrobbled]) {
                        $gap = abs((int)$at - $ts);
                        if ($gap <= $same || HistoryImport::titleKey((string)$title) === $key || ($scrobbled !== null && HistoryImport::titleKey((string)$scrobbled) === $key)) {
                            $c['deleted']++;
                            continue 2;
                        }
                    }
                }
                $insert->execute([$uid, $ts, (string)$l['artist_name'], (string)$l['track_name'], isset($l['release_name']) ? (string)$l['release_name'] : null, (string)$l['metadata_json'],
                    isset($l['artist']) ? ($map['artist'][(int)$l['artist']] ?? null) : null,
                    isset($l['release']) ? ($map['release'][(int)$l['release']] ?? null) : null,
                    isset($l['track']) ? ($map['track'][(int)$l['track']] ?? null) : null]);
                if (++$c['listens'] % 20000 === 0 && $progress) {
                    $progress('count', ['listens' => $c['listens']]);
                }
            }
        }
    }

    /* ------------------------------------------------------------------ covers and pictures */

    private static function covers(PDO $db, $fh, array $entries, array $map, array &$c, array &$copies): void
    {
        if (isset($entries['library/covers.jsonl'])) {
            foreach (self::lines($fh, $entries, 'library/covers.jsonl') as $r) {
                $mbid = self::mbid($r['release_mbid'] ?? '');
                if ($mbid === '') {
                    continue;
                }
                $file = is_string($r['artwork_file'] ?? null) && $r['artwork_file'] !== '' ? basename($r['artwork_file']) : null;
                if ($file !== null && !isset($entries['pictures/covers/' . $file])) {
                    continue;   // its picture is not in the file: the row would stop the cover from being downloaded, so the job below fetches both
                }
                if (self::insertRow($db, 'release_cache', ['release_mbid' => $mbid, 'artwork_file' => $file] + $r) && $file !== null) {
                    $copies[] = ['pictures/covers/' . $file, \App\Shards::file(AccountExport::coverDir(), $file)];
                    $c['covers']++;
                }   // a release with no cover anywhere keeps that state (with its date and release group)
            }
        }
        // Releases with an MBID and no cached data: their cover and data are fetched like after any import.
        $mbids = [];
        if ($map['release'] !== []) {
            foreach (array_chunk(array_values(array_unique($map['release'])), 500) as $chunk) {
                $q = $db->prepare("SELECT DISTINCT r.mbid FROM releases r LEFT JOIN release_cache c ON c.release_mbid = r.mbid
                    WHERE r.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND r.mbid IS NOT NULL AND r.mbid <> '' AND c.release_mbid IS NULL");
                $q->execute($chunk);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $m) {
                    $mbids[] = (string)$m;
                }
            }
        }
        $queue = $db->prepare('INSERT OR IGNORE INTO metadata_jobs (release_mbid) VALUES (?)');
        foreach ($mbids as $m) {
            $queue->execute([$m]);
        }
    }

    /** Artist pictures: from Deezer (by name, kept when this server has none) and added by hand (on the artist's new id). */
    private static function pictures(PDO $db, int $uid, $fh, array $entries, array $map, array $custom, array &$c, array &$copies, bool $dryRun): void
    {
        $dir = ArtistImages::directory();
        if (isset($entries['library/artist-pictures.jsonl'])) {
            foreach (self::lines($fh, $entries, 'library/artist-pictures.jsonl') as $p) {
                $key = (string)($p['key'] ?? '');
                if (preg_match('/^[a-f0-9]{16}$/', $key) !== 1 || !is_array($p['meta'] ?? null) || \App\Shards::find($dir . '/meta', $key . '.json') !== null) {
                    continue;
                }
                $ok = ($p['meta']['status'] ?? '') === 'ok' && isset($entries['pictures/artists/' . $key . '.jpg']);
                if (($p['meta']['status'] ?? '') === 'ok' && !$ok) {
                    continue;   // a picture without its file: looked up again here
                }
                if (!$dryRun) {
                    @file_put_contents(\App\Shards::file($dir . '/meta', $key . '.json', true), json_encode($p['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
                if ($ok) {
                    $copies[] = ['pictures/artists/' . $key . '.jpg', \App\Shards::file($dir, $key . '.jpg')];
                    $copies[] = ['pictures/artists/' . $key . '-250.jpg', \App\Shards::file($dir, $key . '-250.jpg')];
                    $c['artist_pictures']++;
                }
            }
        }
        // The gallery (pictures added by hand): a picture this server already has (same file name) is not added twice. One this account
        // added stays "added by this account"; the others are added by nobody in particular. Then this account's pick.
        ArtistImages::setViewer($uid);   // (also forgets a gallery read earlier in this request)
        $known = $db->query('SELECT file, id FROM artist_pictures')->fetchAll(PDO::FETCH_KEY_PAIR);
        $insert = $db->prepare('INSERT INTO artist_pictures (artist_id, file, source, user_id, width, height, created_at, credit) VALUES (?,?,?,?,0,0,?,?)');
        $gallery = $dryRun ? '' : ArtistImages::galleryDir();
        foreach ($custom as $artistId => $p) {
            $added = [];   // exported file => this server's file
            $list = $p['pictures'] ?? [];
            if (isset($p['legacy']['key']) && preg_match('/^[a-f0-9]{16}$/', (string)$p['legacy']['key']) === 1) {
                $list[] = ['file' => null, 'legacy' => (string)$p['legacy']['key'], 'source' => (string)($p['legacy']['meta']['via'] ?? 'upload'),
                    'created_at' => (int)($p['legacy']['meta']['at'] ?? time()), 'mine' => true];
            }
            foreach ($list as $pic) {
                $old = isset($pic['legacy']) ? (string)$pic['legacy'] : (string)($pic['file'] ?? '');
                $from = isset($pic['legacy']) ? 'pictures/artists/' . $old : 'pictures/artists/gallery/' . $old;
                if ($old === '' || !isset($entries[$from . '.jpg'])) {
                    continue;
                }
                if (!isset($pic['legacy']) && preg_match('/^\d+-[a-f0-9]{12}$/', $old) === 1 && isset($known[$old])) {
                    $added[$old] = $old;   // already here, same name
                    continue;
                }
                $same = self::sameGalleryPicture($db, $fh, $entries[$from . '.jpg'], $artistId);   // already here under another name
                if ($same !== null) {
                    $added[$old] = $same;
                    continue;
                }
                $file = $artistId . '-' . bin2hex(random_bytes(6));
                $source = in_array($pic['source'] ?? '', ArtistImages::SOURCES, true) ? $pic['source'] : 'upload';
                $credit = $source === 'commons' && is_array($pic['credit'] ?? null) ? json_encode(array_map('strval', array_intersect_key($pic['credit'],
                    array_flip(['author', 'license', 'license_url', 'page', 'file', 'qid']))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
                $insert->execute([$artistId, $file, $source, !empty($pic['mine']) ? $uid : null, (int)($pic['created_at'] ?? time()), $credit]);
                $known[$file] = (int)$db->lastInsertId();
                $added[$old] = $file;
                $copies[] = [$from . '.jpg', \App\Shards::file($gallery, $file . '.jpg')];
                $copies[] = [isset($entries[$from . '-250.jpg']) ? $from . '-250.jpg' : $from . '.jpg', \App\Shards::file($gallery, $file . '-250.jpg')];
                $c['artist_pictures']++;
            }
            $pick = $p['pick'] ?? (isset($p['legacy']) && $added !== [] ? end($added) : null);
            if ($pick === 'deezer') {
                ArtistImages::setPick($db, $uid, $artistId, 0);
            } elseif (is_string($pick) && (isset($added[$pick]) || in_array($pick, $added, true))) {
                ArtistImages::setPick($db, $uid, $artistId, (int)$known[$added[$pick] ?? $pick]);
            }
        }
        if (!$dryRun) {
            ArtistImages::forgetIndex();   // meta files were written directly: the index is built again from them
        }
    }

    /** The gallery picture of this artist whose large file has the same content as this ZIP entry (its file name), or null. */
    private static function sameGalleryPicture(PDO $db, $fh, array $entry, int $artistId): ?string
    {
        $q = $db->prepare('SELECT file FROM artist_pictures WHERE artist_id = ?');
        $q->execute([$artistId]);
        $files = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($files === []) {
            return null;
        }
        $data = '';
        foreach (HistoryImport::zipChunks($fh, $entry) as $chunk) {
            $data .= $chunk;
        }
        $hash = sha1($data);
        foreach ($files as $f) {
            $path = ArtistImages::galleryPath((string)$f, true);
            if ($path !== null && sha1_file($path) === $hash) {
                return (string)$f;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ helpers */

    /** Insert a row, columns checked against the table (a file never names a column); existing rows win. @return int 1 if added */
    private static function insertRow(PDO $db, string $table, array $row): int
    {
        static $columns = [];
        if (!isset($columns[$table])) {
            $columns[$table] = array_flip(array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name'));
        }
        $row = array_filter($row, static fn($v, $k): bool => isset($columns[$table][$k]) && ($v === null || is_scalar($v)), ARRAY_FILTER_USE_BOTH);
        if ($row === []) {
            return 0;
        }
        $q = $db->prepare("INSERT OR IGNORE INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
        $q->execute(array_values($row));

        return $q->rowCount();
    }

    private static function mapRows(array $rows, string $col, string $kind, callable $id): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r) && ($v = $id($kind, $r[$col] ?? null)) !== null) {
                $r[$col] = $v;
                $out[] = $r;
            }
        }

        return $out;
    }

    /** @return \Generator<int,array> */
    private static function lines($fh, array $entries, string $name): \Generator
    {
        if (isset($entries[$name])) {
            yield from HistoryImport::jsonLines(HistoryImport::zipChunks($fh, $entries[$name]));
        }
    }

    private static function json($fh, array $entries, string $name): array
    {
        if (!isset($entries[$name])) {
            throw new RuntimeException($name . ' is missing from the file');
        }
        $s = '';
        foreach (HistoryImport::zipChunks($fh, $entries[$name]) as $chunk) {
            $s .= $chunk;
        }
        $d = json_decode($s, true);
        if (!is_array($d)) {
            throw new RuntimeException($name . ' cannot be read');
        }

        return $d;
    }

    private static function mbid(mixed $v): string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';

        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $v) === 1 ? $v : '';
    }

    /** A column value from the file: scalars only; flags as 0/1. */
    private static function scalar(mixed $v, string $col): mixed
    {
        if (in_array($col, ['mbid_locked', 'credits_manual', 'credits_off'], true)) {
            return (int)(bool)$v;
        }
        if ($col === 'mbid') {
            return self::mbid($v) !== '' ? self::mbid($v) : null;
        }

        return is_scalar($v) ? $v : null;
    }
}
