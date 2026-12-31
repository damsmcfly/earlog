<?php
declare(strict_types=1);

/*
 * The read-only API for other programs and websites (docs/api.html), in the style of ListenBrainz's:
 *   /1/user/<name>/info          the profile, and the Overview's numbers (listens, artists, releases, tracks, labels) of a period
 *   /1/user/<name>/listens       the listens, newest first, a page at a time (max_ts / min_ts); of one artist, release, track or label
 *   /1/user/<name>/listen-count  how many listens
 *   /1/user/<name>/playing-now   the track playing now, if any
 *   /1/stats/user/<name>/artists | releases | recordings (or tracks) | labels   the most played of a period (range=…, or from/to)
 * A public profile is readable by anyone; a private one only with its owner's token, like its pages. Names are the ones the pages
 * show (after merges and edits); ?raw=1 on /listens gives the listens as they were scrobbled. Websites may call it from the browser
 * (Access-Control-Allow-Origin: *).
 */

const API_MAX_LISTENS = 1000;
const API_MAX_STATS = 1000;

/** Handles the read API's requests; returns without answering for any other path. */
function api_read_routes(PDO $db, string $method, string $path): void {
    if (preg_match('#^/1/user/([^/]+)/(info|listens|listen-count|playing-now)$#', $path, $m) === 1) {
        $what = $m[2];
    } elseif (preg_match('#^/1/stats/user/([^/]+)/(artists|releases|recordings|tracks|labels)$#', $path, $m) === 1) {
        $what = 'stats';
    } else {
        return;
    }
    header('Access-Control-Allow-Origin: *');
    if ($method === 'OPTIONS') {   // a website's browser asking first (a request with a token)
        header('Access-Control-Allow-Methods: GET');
        header('Access-Control-Allow-Headers: Authorization');
        header('Access-Control-Max-Age: 86400');
        http_response_code(204);
        exit;
    }
    if ($method !== 'GET') return;
    header('Cache-Control: no-cache');
    $u = api_profile($db, rawurldecode($m[1]));
    $uid = (int)$u['id'];

    if ($what === 'listen-count') {
        $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        json_response(['payload' => ['count' => (int)$q->fetchColumn()]]);
    }
    if ($what === 'playing-now') {
        $p = now_playing_for($db, $uid);
        $listens = $p === null ? [] : [[
            'playing_now' => true,
            'track_metadata' => ['artist_name' => $p['artist_name'], 'track_name' => $p['track_name'], 'release_name' => $p['release_name']],
            'cover_url' => api_absolute($p['artwork_url'] ?? null),
        ]];
        json_response(['payload' => ['count' => count($listens), 'playing_now' => $p !== null, 'user_id' => $u['username'], 'listens' => $listens]]);
    }
    if ($what === 'info') {
        api_info($db, $u);
    }
    if ($what === 'listens') {
        api_listens($db, $u);
    }
    api_stats($db, $u, $m[2]);
}

/**
 * The account a request names, if the caller may read it: a public profile, or a private one with its owner's token. A private
 * profile without a token gets the same 404 as an unknown name (as its pages do); with another account's token, 401.
 * @return array{id:int,username:string,public:int}
 */
function api_profile(PDO $db, string $name): array {
    $q = $db->prepare('SELECT id, username, public, language FROM users WHERE username = :n COLLATE NOCASE ORDER BY username = :n DESC LIMIT 1');
    $q->execute([':n' => $name]);
    $u = $q->fetch();
    if (!$u) json_response(['code' => 404, 'error' => 'User not found'], 404);
    if (!(int)$u['public']) {
        if (!api_token_sent()) json_response(['code' => 404, 'error' => 'User not found'], 404);
        $caller = api_user($db);
        if (!$caller || (int)$caller['id'] !== (int)$u['id']) json_response(['code' => 401, 'error' => 'Unauthorized'], 401);
    }
    // Links to the profile's pages: at the root of a one-account server, else under /u/<name>. Artist pictures: this profile's picks.
    $solo = solo_owner($db);
    profile_base($solo !== null && (int)$solo['id'] === (int)$u['id'] ? '' : '/u/' . rawurlencode((string)$u['username']));
    \App\Services\ArtistImages::setViewer((int)$u['id']);
    // The owner's language (else English), whatever the caller's: the lists are then the ones its pages saved (the cache keeps one
    // per language), and a name such as "Various Artists" does not change with the program that asks.
    \App\I18n::set((string)$u['language'] !== '' ? (string)$u['language'] : 'en');
    return $u;
}

/**
 * A path of this site as a full address (https://host/path), for programs that read it elsewhere; null stays null. It starts with
 * EARLOG_PUBLIC_URL when set, else with the address the request came to (a program calling http://earlog inside Docker would
 * otherwise get links only Docker can open).
 */
function api_absolute(?string $path): ?string {
    if ($path === null || $path === '') return null;
    if (!str_starts_with($path, '/')) return $path;
    $public = \App\Config::publicUrl();
    if ($public !== null) return $public . $path;
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) !== 1) $host = 'localhost';
    return ($https ? 'https://' : 'http://') . $host . $path;
}

/** A whole number from the query string, within [$min, $max]; $default when missing; an error answer when not a number. */
function api_int(string $name, int $default, int $min, int $max): int {
    $v = $_GET[$name] ?? null;
    if ($v === null || $v === '') return $default;
    if (!is_string($v) || preg_match('/^-?\d{1,12}$/', $v) !== 1) json_response(['code' => 400, 'error' => "Invalid $name"], 400);
    return max($min, min($max, (int)$v));
}

/**
 * The profile and the numbers of the Overview's cards, over a period (api_period(); all time by default): listens, artists,
 * releases, tracks and labels, and the first and last listen in it. All time comes from the Overview's saved numbers.
 */
function api_info(PDO $db, array $u): never {
    $uid = (int)$u['id'];
    $period = api_period();
    [$from, $to] = [$period['from'], $period['to']];
    $q = $db->prepare('SELECT COUNT(*), MIN(listened_at), MAX(listened_at) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');
    $q->execute([$uid, $from, $to]);
    [$listens, $firstAt, $lastAt] = $q->fetch(PDO::FETCH_NUM);
    if ($period['range'] === 'all_time') {
        [$artists, $releases, $tracks] = overview_counts($db, $uid);
        $labels = overview_label_count($db, $uid);
    } else {
        // Counted as the Overview counts them (items without an id by name), over the period's listens only; not saved.
        $count = static function (string $sql) use ($db, $uid, $from, $to): int {
            $q = $db->prepare($sql);
            $q->execute([$uid, $from, $to]);
            return (int)$q->fetchColumn();
        };
        $in = 'user_id = ? AND listened_at >= ? AND listened_at < ?';
        $artists = $count("SELECT COUNT(DISTINCT artist_name) FROM listens WHERE $in");
        $releases = $count("SELECT COUNT(DISTINCT release_id) FROM listens WHERE $in AND release_id IS NOT NULL")
            + $count("SELECT COUNT(DISTINCT release_name) FROM listens WHERE $in AND release_id IS NULL AND release_name IS NOT NULL AND release_name <> ''");
        $tracks = $count("SELECT COUNT(DISTINCT track_id) FROM listens WHERE $in AND track_id IS NOT NULL")
            + $count("SELECT COUNT(DISTINCT track_name || char(0) || artist_name) FROM listens WHERE $in AND track_id IS NULL");
        $labels = \App\Services\Labels::count($db, $uid, $from, $to);
    }
    // The cards of Weird stats, over the period: its first listen, the days since it (until today, or the period's last day), and
    // the numbers drawn from the listens per local day (saved for the whole history, worked out for another period).
    $first = null;
    $since = null;
    if ($firstAt !== null) {
        $q = $db->prepare('SELECT listened_at, artist_name, track_name, release_name FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? ORDER BY listened_at, id LIMIT 1');
        $q->execute([$uid, $from, $to]);
        $f = $q->fetch(PDO::FETCH_ASSOC);
        $first = ['listened_at' => (int)$f['listened_at'], 'artist_name' => $f['artist_name'], 'track_name' => $f['track_name'],
            'release_name' => $f['release_name'], 'url' => api_absolute(purl('/' . date('Y-m-d', (int)$f['listened_at']) . '.html'))];
        $end = min(strtotime('today'), strtotime(date('Y-m-d', min($to, 4102444800) - 1)));
        $since = (int)round(($end - strtotime(date('Y-m-d', (int)$f['listened_at']))) / 86400);   // round: a day of 23 or 25 hours on the way
    }
    $cards = \App\Services\WeirdStats::days($db, $uid, $from, $to);
    // null when the period lies within one year (month, day): its busiest year would only be that year, with all its listens.
    $spans = api_spans($from, $to);
    $busiest = static fn(?array $b, string $key): ?array => $b === null || !$spans[$key] ? null
        : [$key => $b[0], 'listen_count' => $b[1], 'url' => api_absolute(purl('/' . $b[0] . '.html'))];
    $q = $db->prepare('SELECT created_at FROM users WHERE id = ?');
    $q->execute([$uid]);
    json_response(['payload' => [
        'user_name' => $u['username'], 'url' => api_absolute(purl('/')), 'registered_at' => (int)$q->fetchColumn(),
        'range' => $period['range'], 'from_ts' => $from, 'to_ts' => min($to, 4102444800),
        'listen_count' => (int)$listens, 'artist_count' => (int)$artists, 'release_count' => (int)$releases,
        'track_count' => (int)$tracks, 'label_count' => (int)$labels,
        'first_listen_at' => $firstAt !== null ? (int)$firstAt : null, 'last_listen_at' => $lastAt !== null ? (int)$lastAt : null,
        'first_listen' => $first, 'days_since_first_listen' => $since, 'active_day_count' => $cards['activeDays'],
        'eddington_number' => $cards['eddington'], 'busiest_year' => $busiest($cards['year'], 'year'),
        'busiest_month' => $busiest($cards['month'], 'month'), 'busiest_day' => $busiest($cards['day'], 'day'),
    ]]);
}

/**
 * Whether a period runs over more than one year, month and day, from its first day to its last one (today for a period that has
 * not ended), in the server's time zone.
 * @return array{year:bool,month:bool,day:bool}
 */
function api_spans(int $from, int $to): array {
    $last = max($from, min($to, time()) - 1);
    $spans = static fn(string $f): bool => date($f, $from) !== date($f, $last);
    return ['year' => $spans('Y'), 'month' => $spans('Y-m'), 'day' => $spans('Y-m-d')];
}

/**
 * The listens, newest first: count (default 25, at most 1000), max_ts (before that time), min_ts (after it), raw=1; with
 * artist_id, release_id, track_id or label_id, only that item's (the ids the API gives), as the Listens tab of its page lists them
 * (an artist's: its own and the credited ones).
 */
function api_listens(PDO $db, array $u): never {
    $uid = (int)$u['id'];
    $count = api_int('count', 25, 1, API_MAX_LISTENS);
    $sql = 'SELECT id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id FROM listens WHERE user_id = :u';
    $args = [':u' => $uid];
    $item = null;
    foreach (['artist', 'release', 'track', 'label'] as $kind) {
        if (($_GET[$kind . '_id'] ?? '') === '') continue;
        if ($item !== null) json_response(['code' => 400, 'error' => 'Give only one of artist_id, release_id, track_id, label_id'], 400);
        $id = \App\Services\Library::alias($db, $uid, $kind, api_int($kind . '_id', 0, 1, PHP_INT_MAX));   // a merged one: the one it went into
        $q = $db->prepare('SELECT 1 FROM ' . ['artist' => 'artists', 'release' => 'releases', 'track' => 'tracks', 'label' => 'labels'][$kind] . ' WHERE id = ?');
        $q->execute([$id]);
        if ($q->fetchColumn() === false) json_response(['code' => 404, 'error' => ucfirst($kind) . ' not found'], 404);
        $item = [$kind, $id];
    }
    if ($item !== null) {
        [$kind, $id] = $item;
        $sql .= ' AND id IN (' . match ($kind) {
            'artist' => 'SELECT id FROM listens WHERE user_id = :u AND artist_id = :item UNION SELECT id FROM ' . artist_credited_from($db, $uid, $id) . ' WHERE artist_id IS NOT :item',
            'release' => 'SELECT id FROM listens WHERE user_id = :u AND release_id = :item',
            'track' => 'SELECT id FROM listens WHERE user_id = :u AND track_id = :item',
            'label' => 'SELECT id FROM listens WHERE user_id = :u AND release_id IN (' . str_replace(':label', ':item', \App\Services\Labels::releaseIdsSql()) . ')',
        } . ')';
        $args[':item'] = $id;
    }
    if (($_GET['max_ts'] ?? '') !== '') { $sql .= ' AND listened_at < :max'; $args[':max'] = api_int('max_ts', 0, 0, PHP_INT_MAX); }
    if (($_GET['min_ts'] ?? '') !== '') { $sql .= ' AND listened_at > :min'; $args[':min'] = api_int('min_ts', 0, 0, PHP_INT_MAX); }
    $q = $db->prepare($sql . ' ORDER BY listened_at DESC, id DESC LIMIT ' . $count);
    $q->execute($args);
    $rows = $q->fetchAll();

    $listens = [];
    if (!empty($_GET['raw'])) {
        // As the scrobbler sent them (what ListenBrainz programs compare with what they sent).
        foreach ($rows as $row) {
            $listens[] = ['listened_at' => (int)$row['listened_at'], 'track_metadata' => json_decode((string)$row['metadata_json'], true) ?: [
                'artist_name' => $row['artist_name'], 'track_name' => $row['track_name'], 'release_name' => $row['release_name'],
            ]];
        }
    } else {
        // As the pages show them: after merges and edits, with every artist of the track and the links to their pages.
        foreach ($rows as &$row) {
            $row['meta'] = json_decode((string)$row['metadata_json'], true) ?: [];
            $row['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, $row['release_id'] !== null ? (int)$row['release_id'] : null, $row['meta']);
        }
        unset($row);
        $rows = \App\Services\Library::withArtistLists($db, $uid, $rows);
        foreach ($rows as &$row) $row['credited'] = api_credited_artists($db, $uid, $row['artists']);
        unset($row);
        $artistIds = [];
        foreach ($rows as $row) foreach ($row['credited'] as $a) if ($a['id'] > 0) $artistIds[] = (int)$a['id'];
        $artistMbids = api_mbids($db, 'artists', $artistIds);
        $releaseMbids = api_mbids($db, 'releases', array_map('intval', array_filter(array_column($rows, 'release_id'))));
        foreach ($rows as $row) {
            $info = is_array($row['meta']['additional_info'] ?? null) ? $row['meta']['additional_info'] : [];
            $artists = array_map(static fn(array $a): array => [
                'id' => $a['id'] ?: null, 'name' => $a['name'], 'mbid' => $a['mbid'] ?? $artistMbids[$a['id']] ?? null,
                'url' => api_absolute(artist_href($a['id'] ?: null, $a['name'])), 'join_phrase' => $a['join'],
            ], $row['credited']);
            // A listen credited to a combination ("A & B"): its own page, besides the artists above.
            $combo = count($row['artists']) === 1 && count($row['credited']) > 1 ? $row['artists'][0] : null;
            $rid = $row['release_id'] !== null ? (int)$row['release_id'] : null;
            $releaseMbid = $rid !== null ? ($releaseMbids[$rid] ?? null) : null;
            $recordingMbid = is_string($info['recording_mbid'] ?? null) && preg_match('/^[a-f0-9-]{36}$/i', $info['recording_mbid']) === 1 ? strtolower($info['recording_mbid']) : null;
            $listens[] = [
                'listened_at' => (int)$row['listened_at'],
                'track_metadata' => [
                    'artist_name' => $row['artist_name'], 'track_name' => $row['track_name'], 'release_name' => $row['release_name'],
                    'additional_info' => array_filter([
                        'artist_mbids' => array_values(array_filter(array_column($artists, 'mbid'))),
                        'release_mbid' => $releaseMbid,
                        'recording_mbid' => $recordingMbid,
                    ], static fn($v): bool => $v !== null && $v !== []),
                ],
                'artists' => $artists,
                'artist_credit' => $combo !== null ? ['id' => (int)$combo['id'], 'name' => $combo['name'],
                    'url' => api_absolute(artist_href((int)$combo['id'], $combo['name']))] : null,
                'release' => $rid !== null ? ['id' => $rid, 'name' => $row['release_name'], 'mbid' => $releaseMbid,
                    'url' => api_absolute(release_href((int)$row['artist_id'], $row['artist_name'], $rid, $row['release_name']))] : null,
                'track' => $row['track_id'] !== null ? ['id' => (int)$row['track_id'], 'name' => $row['track_name'],
                    'url' => api_absolute(track_href((int)$row['artist_id'], $row['artist_name'], $rid, $row['release_name'], (int)$row['track_id'], $row['track_name']))] : null,
                'cover_url' => api_absolute($row['artwork_url']),
            ];
        }
    }
    json_response(['payload' => ['user_name' => $u['username'], 'count' => count($listens), 'listens' => $listens]]);
}

/**
 * A listen's artists one by one, as its release page names them: a combination ("A & B") gives the artists credited in it, each
 * with its MBID when the credit has one, and the words that join each one to the next (join, "" after the last).
 * @param list<array{id:int,name:string}> $list Library::withArtistLists()'s
 * @return list<array{id:int,name:string,mbid:?string,join:string}>
 */
function api_credited_artists(PDO $db, int $uid, array $list): array {
    $out = [];
    foreach (\App\Services\Library::listJoins($list) as $a) {
        $members = \App\Services\ArtistCredits::members($db, $uid, (int)$a['id']);
        if ($members === []) { $out[] = ['id' => (int)$a['id'], 'name' => $a['name'], 'mbid' => null, 'join' => $a['join']]; continue; }
        foreach ($members as $i => $m) {
            $out[] = ['id' => (int)($m['id'] ?? 0), 'name' => $m['name'], 'mbid' => ($m['mbid'] ?? '') !== '' ? strtolower($m['mbid']) : null,
                'join' => $i === count($members) - 1 ? $a['join'] : $m['join']];
        }
    }
    return $out;
}

/** @return array<int,string> id => MBID, for the rows of $table ('artists' or 'releases') that have one */
function api_mbids(PDO $db, string $table, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if ($ids === [] || !in_array($table, ['artists', 'releases'], true)) return [];
    return $db->query("SELECT id, mbid FROM $table WHERE mbid IS NOT NULL AND mbid <> '' AND id IN (" . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * The period a stats request asks for: from=YYYY-MM-DD and/or to=YYYY-MM-DD (days included), else min_ts / max_ts (Unix time, the
 * end excluded), else range= today | this_week | last_week | this_month | last_month | this_year | last_year | all_time | 2024 |
 * 2024-03 | 2024-03-15 | last_7_days | last_30_days | last_90_days | last_180_days | last_365_days (up to now; all_time when
 * missing). Days, weeks (from Monday) and months follow the server's time zone, like the pages.
 * @return array{range:string,from:int,to:int,named:bool} named: one of the usual periods (its first page may be saved, see api_top())
 */
function api_period(): array {
    $get = static fn(string $k): ?string => is_string($_GET[$k] ?? null) && trim($_GET[$k]) !== '' ? trim($_GET[$k]) : null;
    $bad = static fn(string $what): never => json_response(['code' => 400, 'error' => "Invalid $what"], 400);
    $day = static function (string $s) use ($bad, $get): DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if ($d === false || $d->format('Y-m-d') !== $s) $bad('date ' . $s);
        return $d;
    };
    $far = 4102444800;   // 2100-01-01: "no end", as the pages use it
    if ($get('from') !== null || $get('to') !== null) {
        $from = $get('from') !== null ? $day($get('from'))->getTimestamp() : 0;
        $to = $get('to') !== null ? $day($get('to'))->modify('+1 day')->getTimestamp() : $far;
        if ($to <= $from) $bad('period: to is before from');
        return ['range' => 'custom', 'from' => $from, 'to' => $to, 'named' => false];
    }
    if ($get('min_ts') !== null || $get('max_ts') !== null) {
        $from = $get('min_ts') !== null ? api_int('min_ts', 0, 0, $far) : 0;
        $to = $get('max_ts') !== null ? api_int('max_ts', $far, 0, $far) : $far;
        if ($to <= $from) $bad('period: max_ts is not after min_ts');
        return ['range' => 'custom', 'from' => $from, 'to' => $to, 'named' => false];
    }
    $range = $get('range') ?? 'all_time';
    if ($range === 'all_time') return ['range' => $range, 'from' => 0, 'to' => $far, 'named' => true];
    if (preg_match('/^last_(7|30|90|180|365)_days$/', $range, $m) === 1) {   // rolling: the last N × 24 hours, as Last.fm's 7day, 1month…
        return ['range' => $range, 'from' => time() - (int)$m[1] * 86400, 'to' => $far, 'named' => false];
    }
    if ($range === 'today') {
        $t = new DateTimeImmutable('today');
        return ['range' => $range, 'from' => $t->getTimestamp(), 'to' => $t->modify('+1 day')->getTimestamp(), 'named' => true];
    }
    if (in_array($range, ['this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year'], true)) {
        $p = \App\Services\Dashboard::period(str_replace('_', '-', $range));   // the same periods as My Library's
        return ['range' => $range, 'from' => (int)$p['from'], 'to' => (int)$p['to'], 'named' => true];
    }
    if (preg_match('/^\d{4}$/', $range) === 1) {
        $s = $day($range . '-01-01');
        return ['range' => $range, 'from' => $s->getTimestamp(), 'to' => $s->modify('+1 year')->getTimestamp(), 'named' => false];
    }
    if (preg_match('/^\d{4}-\d{2}$/', $range) === 1) {
        $s = $day($range . '-01');
        return ['range' => $range, 'from' => $s->getTimestamp(), 'to' => $s->modify('+1 month')->getTimestamp(), 'named' => false];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $range) === 1) {
        $s = $day($range);
        return ['range' => $range, 'from' => $s->getTimestamp(), 'to' => $s->modify('+1 day')->getTimestamp(), 'named' => false];
    }
    $bad('range');
}

/**
 * $count + 1 rows of a My Library list from $offset (the extra one tells whether there are more). The first page of a usual period
 * comes from My Library's saved page (the same one); other pages and periods are worked out each time and not saved, so that
 * a program going through many of them does not push the pages' saved results out of the cache (it keeps 150).
 */
function api_top(PDO $db, int $uid, string $kind, array $period, int $count, int $offset): array {
    if ($period['named'] && $offset + $count <= 100) {
        $rows = $kind === 'labels'
            ? labels_cached($db, $uid, 100, 1, $period['from'], $period['to'], 'plays')
            : library_cached($db, $uid, $kind, 100, 1, $period['from'], $period['to'], 'plays');
        return array_slice($rows, $offset, $count + 1);
    }
    return $kind === 'labels'
        ? \App\Services\Labels::library($db, $uid, $count + 1, $offset, $period['from'], $period['to'], 'plays')
        : library_rows($db, $uid, $kind, $count + 1, $offset, $period['from'], $period['to'], 'plays', false);
}

/** The most played artists, releases, recordings (tracks) or labels of a period: count (default 25, at most 1000), offset. */
function api_stats(PDO $db, array $u, string $what): never {
    $uid = (int)$u['id'];
    $period = api_period();
    $count = api_int('count', 25, 1, API_MAX_STATS);
    $offset = api_int('offset', 0, 0, 1000000);
    $what = $what === 'tracks' ? 'recordings' : $what;   // ListenBrainz's word; "tracks" is accepted too
    $kind = $what === 'recordings' ? 'tracks' : $what;
    $rows = api_top($db, $uid, $kind, $period, $count, $offset);
    $more = count($rows) > $count;
    $rows = array_slice($rows, 0, $count);

    if ($kind === 'tracks') {   // the release's MBID (My Library's track rows do not carry it)
        $releaseMbids = api_mbids($db, 'releases', array_column($rows, 'release_id'));
    }
    $items = [];
    foreach ($rows as $r) {
        $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
        $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
        $artistMbid = ($r['artist_mbid'] ?? '') !== '' ? $r['artist_mbid'] : null;
        $items[] = match ($kind) {
            'artists' => [
                'artist_name' => $r['name'], 'artist_mbid' => $artistMbid, 'listen_count' => (int)$r['plays'],
                'credited_listen_count' => (int)($r['credited_plays'] ?? 0),
                'id' => $aid, 'url' => api_absolute(artist_href($aid, $r['name'])),
                'image_url' => api_absolute($r['artwork_url'] ?? null),   // as My Library shows it: the artist's picture, else a cover
            ],
            'releases' => [
                'release_name' => $r['name'], 'release_mbid' => ($r['release_mbid'] ?? '') !== '' ? $r['release_mbid'] : null,
                'artist_name' => $r['artist_name'], 'artist_mbids' => $artistMbid !== null ? [$artistMbid]
                    : array_values(array_filter(array_column(api_credited_artists($db, $uid, [['id' => (int)$aid, 'name' => (string)$r['artist_name']]]), 'mbid'))), 'listen_count' => (int)$r['plays'],
                'id' => $rid, 'url' => api_absolute(release_href($aid, $r['artist_name'], $rid, $r['name'])),
                'cover_url' => api_absolute($r['artwork_url'] ?? null),
            ],
            'tracks' => [
                'track_name' => $r['name'], 'release_name' => $r['release_name'], 'release_mbid' => $rid !== null ? ($releaseMbids[$rid] ?? null) : null,
                'artist_name' => $r['artist_name'], 'listen_count' => (int)$r['plays'],
                'id' => !empty($r['track_id']) ? (int)$r['track_id'] : null,
                'url' => api_absolute(track_href($aid, $r['artist_name'], $rid, $r['release_name'], !empty($r['track_id']) ? (int)$r['track_id'] : null, $r['name'])),
                'cover_url' => api_absolute($r['artwork_url'] ?? null),
            ],
            'labels' => [
                'label_name' => $r['name'], 'label_mbid' => ($r['mbid'] ?? '') !== '' ? $r['mbid'] : null, 'listen_count' => (int)$r['plays'],
                'release_count' => (int)($r['releases'] ?? 0), 'artist_count' => (int)($r['artists'] ?? 0),
                'id' => (int)$r['label_id'], 'url' => api_absolute(label_href((int)$r['label_id'], $r['name'])),
                'image_url' => api_absolute($r['artwork_url'] ?? null),
            ],
        };
    }
    json_response(['payload' => [
        'user_id' => $u['username'], 'range' => $period['range'],
        'from_ts' => $period['from'], 'to_ts' => min($period['to'], 4102444800),
        'offset' => $offset, 'count' => count($items), 'has_more' => $more,
        $what => $items,
    ]]);
}
