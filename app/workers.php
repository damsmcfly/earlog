<?php
declare(strict_types=1);

/**
 * Background workers shared by the web app (public/index.php) and the command-line scripts (scripts/*.php).
 *
 * Everything here is declarations only: nothing runs when the file is included.
 *   - MusicBrainz / Cover Art Archive access with pacing (about one request per second) and a shared lock
 *   - release metadata jobs, artist MBID lookups (incl. combined credits), release MBID lookups
 *   - the automatic background step that runs after a scrobble
 *   - helpers for the Now Playing card and custom artwork
 */

/* ---- Batched metadata workers (driven by the JS on the Settings page) ---- */
// MusicBrainz asks for an identifying User-Agent with a way to reach you; a browser one gets throttled harder. Set EARLOG_CONTACT to an e-mail or URL.
define('MB_USER_AGENT', 'Earlog/' . \App\Config::VERSION . ' ( ' . (\App\Config::env('CONTACT') ?: 'self-hosted scrobbler') . ' )');
// Wikimedia (Wikidata, Commons) answers HTTP 429 to every request whose User-Agent has no way to reach anyone: without EARLOG_CONTACT,
// the project's page stands in.
define('WIKIMEDIA_USER_AGENT', 'Earlog/' . \App\Config::VERSION . ' ( ' . (\App\Config::env('CONTACT') ?: 'https://github.com/damsmcfly/earlog; self-hosted scrobbler') . ' )');
const BATCH_TIME_BUDGET = 12.0;    // seconds after which a request stops starting new work
const BATCH_HARD_DEADLINE = 25.0;  // no single HTTP call is allowed to run past this (keeps us inside host limits)
const MB_MIN_INTERVAL = 1.05;      // seconds between the STARTS of two MusicBrainz requests
const MB_TIMEOUT = 25;             // seconds a MusicBrainz request may take in all (still cut at the hard deadline)
const MB_CONNECT_TIMEOUT = 20;     // of which to connect: a loaded MusicBrainz can take 10 s or more for its TLS handshake
const MB_SHED_RETRIES = 5;         // extra attempts of the same request after a 503 (MusicBrainz shedding load), ~1 s apart
const METADATA_BATCH_MAX = 8;      // max releases per request
const ARTIST_BATCH_MAX = 12;       // max artists per request

/** MusicBrainz / Cover Art Archive answered 429 or 503: not the item's fault, never counted as a failure. */
final class UpstreamThrottled extends RuntimeException {}
/** This request ran out of time: the item is simply left for the next request, not counted as a failure. */
final class DeadlineReached extends RuntimeException {}
/** Retrying cannot help (e.g. MusicBrainz 404): the job is marked failed immediately instead of after 5 attempts. */
class PermanentFailure extends RuntimeException {}
/** MusicBrainz has no release with this MBID (HTTP 404): it is dropped, and the release looked up by its title (Library::dropReleaseMbid). */
final class ReleaseNotFound extends PermanentFailure {}

/** Start of the current unit of work; pass true to start a new one (command-line loops do this for every batch). */
function batch_started(bool $reset = false): float
{
    static $t = null;
    if ($reset || $t === null) {
        $t = microtime(true);
    }

    return $t;
}
function batch_elapsed(): float { return microtime(true) - batch_started(); }

/** Clamp a wanted curl timeout to what is left before the hard deadline. @return array{0:int,1:bool} [timeout, wasClamped] */
function batch_timeout(int $want): array {
    $left = batch_limits()['hard'] - batch_elapsed();
    if ($left < 2.0) throw new DeadlineReached('time limit for this request reached');
    $t = (int)min($want, floor($left));
    return [$t, $t < $want];
}

/** $connect: seconds to open the connection, its TLS handshake included (MusicBrainz, when loaded, can take 10 s or more for it). */
function batch_curl_opts(int $timeout, bool $follow, int $connect = 8): array {
    return [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min($connect, $timeout), CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => MB_USER_AGENT, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 4,
        CURLOPT_ENCODING => '',   // accept gzip/deflate
    ];
}

function batch_curl_result(CurlHandle $ch, string|bool $body): array {
    return [
        'body' => $body, 'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'mime' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'error' => curl_error($ch), 'errno' => curl_errno($ch),
    ];
}

/** Single GET. Pass $reuse to keep the connection alive between calls. Throws UpstreamThrottled / DeadlineReached. */
function batch_http_get(string $url, int $timeout = 15, bool $follow = false, ?CurlHandle $reuse = null, int $connect = 8): array {
    [$t, $clamped] = batch_timeout($timeout);
    $ch = $reuse ?? curl_init();
    if ($reuse !== null) curl_reset($ch);
    curl_setopt_array($ch, [CURLOPT_URL => $url] + batch_curl_opts($t, $follow, $connect));
    if (preg_match('#^https://([a-z0-9-]+\.)*(wikidata|wikimedia)\.org/#i', $url) === 1) curl_setopt($ch, CURLOPT_USERAGENT, WIKIMEDIA_USER_AGENT);
    $r = batch_curl_result($ch, curl_exec($ch));
    if ($r['status'] === 429 || $r['status'] === 503) {
        throw new UpstreamThrottled((string)parse_url($url, PHP_URL_HOST) . ' answered HTTP ' . $r['status']);
    }
    if ($r['body'] === false && $r['errno'] === 28 && $clamped) throw new DeadlineReached('time limit for this request reached');
    return $r;
}

/**
 * EARLOG_MUSICBRAINZ_URL: the address of a MusicBrainz mirror (such as one run with musicbrainz-docker), without /ws/2, used
 * in place of musicbrainz.org and without the 1 request/second pacing. '' while unset (or not an http(s) address): musicbrainz.org.
 */
function mb_mirror(): string {
    static $mirror = null;
    if ($mirror === null) {
        $set = rtrim(trim((string)(\App\Config::env('MUSICBRAINZ_URL') ?: '')), '/');
        $host = strtolower((string)parse_url($set, PHP_URL_HOST));
        $mirror = preg_match('#^https?://#i', $set) === 1 && $host !== '' && $host !== 'musicbrainz.org' ? $set : '';
    }
    return $mirror;
}

/** MusicBrainz GET: ~1 request/second measured start-to-start, with a kept-alive connection; a mirror (mb_mirror) is not paced. */
function mb_get(string $url): array {
    static $ch = null, $lastStart = null;
    $mirror = mb_mirror();
    if ($mirror !== '' && str_starts_with($url, 'https://musicbrainz.org/')) $url = $mirror . substr($url, strlen('https://musicbrainz.org'));
    // The last request of anyone holding the turn before (another job, or this one before it handed the turn over): read again each time.
    $lastStart = max((float)($lastStart ?? 0.0), (float)(batch_lock_state()['last'] ?? 0.0));
    if ($lastStart > 0.0 && $mirror === '') {
        $wait = MB_MIN_INTERVAL - (microtime(true) - $lastStart);
        if ($wait > 0) usleep((int)round(min($wait, 2.0) * 1000000));
    }
    $ch ??= curl_init();
    // When MusicBrainz sheds load it answers 503 with "Retry-After: 1" to a share of the requests, at random: ask again, at the
    // usual pace, a few times before giving up (then the caller backs off). 429 (our own rate) and other errors are not retried.
    for ($attempt = 1; ; $attempt++) {
        $lastStart = microtime(true);
        batch_lock_save(['last' => $lastStart]);
        try {
            return batch_http_get($url, MB_TIMEOUT, true, $ch, MB_CONNECT_TIMEOUT);
        } catch (UpstreamThrottled $e) {
            if ($attempt >= MB_SHED_RETRIES + 1 || !str_contains($e->getMessage(), 'HTTP 503')
                || batch_limits()['hard'] - batch_elapsed() < 6.0) throw $e;
            usleep((int)round(MB_MIN_INTERVAL * 1000000));   // at least the usual gap between two requests
        }
    }
}

/** Several Cover Art Archive GETs in parallel (CAA has no 1 req/s rule). Returns key => result; never throws on HTTP status. */
function cover_fetch_parallel(array $urls): array {
    if (!$urls) return [];
    [$t] = batch_timeout(15);
    $mh = curl_multi_init();
    $handles = [];
    foreach ($urls as $k => $u) {
        $ch = curl_init();
        curl_setopt_array($ch, [CURLOPT_URL => $u] + batch_curl_opts($t, true));
        curl_multi_add_handle($mh, $ch);
        $handles[$k] = $ch;
    }
    $running = 0;
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running > 0 && curl_multi_select($mh, 1.0) === -1) usleep(2000);
    } while ($running > 0 && $st === CURLM_OK);
    $out = [];
    foreach ($handles as $k => $ch) {
        $body = curl_multi_getcontent($ch);
        $r = batch_curl_result($ch, curl_errno($ch) === 0 ? (string)$body : false);
        if ($st !== CURLM_OK && $r['status'] === 0 && $r['error'] === '') $r['error'] = 'curl_multi error ' . $st;
        $out[$k] = $r;
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

/** @return array{0:?string,1:string,2:?string,3:bool} [image, mime, problem, throttled] */
function cover_classify(array $c, string $kind): array {
    if ($c['status'] === 429 || $c['status'] === 503) return [null, '', $kind . ': HTTP ' . $c['status'], true];
    if ($c['body'] !== false && $c['status'] === 200 && str_starts_with($c['mime'], 'image/')) return [(string)$c['body'], $c['mime'], null, false];
    if ($c['status'] === 404) return [null, '', null, false];   // no artwork there: normal
    return [null, '', $kind . ': ' . ($c['error'] ?: ($c['status'] === 200 ? 'non-image response (' . $c['mime'] . ')' : 'HTTP ' . $c['status'])), false];
}

function batch_cursor(): int {
    return max(0, (int)($_POST['cursor'] ?? 0));
}

function batch_respond(array $payload, int $status = 200): never {
    while (ob_get_level()) ob_end_clean();   // drop stray notices so the JSON stays parseable
    // MusicBrainz is throttling and the server gives no contact in its User-Agent: the page shows a tip about EARLOG_CONTACT.
    if (!empty($payload['backoff']) && empty($payload['lock_busy']) && batch_service() === 'musicbrainz'
        && (string)(\App\Config::env('CONTACT') ?: '') === '') $payload['no_contact'] = true;
    json_response($payload, $status);
}

/**
 * One worker request at a time per upstream service, across ALL tabs and users. 'musicbrainz' (MusicBrainz and the Cover Art
 * Archive: every job but artist pictures) keeps MusicBrainz at ~1 request/second from us; 'deezer' (artist pictures) has a
 * lock of its own, so a Deezer job and a MusicBrainz job run side by side.
 */
function batch_lock(string $service = 'musicbrainz', bool $wait = false): bool {
    $dir = \App\Config::storage();
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Cannot create the storage directory.');
    $file = $service === 'musicbrainz' ? 'worker.lock' : 'worker-' . preg_replace('/[^a-z0-9-]/', '', $service) . '.lock';
    $fh = fopen($dir . '/' . $file, 'c+');
    if ($fh === false) throw new RuntimeException('Cannot open the worker lock file.');
    if (!flock($fh, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) { fclose($fh); return false; }   // released automatically when the request ends; $wait queues for it
    batch_lock_handle($fh);
    $st = json_decode((string)stream_get_contents($fh), true);
    batch_lock_state(is_array($st) ? $st : []);
    return true;
}

/** Releases the worker lock before the request ends (for a request that called MusicBrainz and then queues background work, which takes the lock again). */
function batch_unlock(): void {
    $fh = batch_lock_handle();
    if (!is_resource($fh)) return;
    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * Command-line workers: one run at a time (storage/worker-run.lock, kept until the process ends). Separate from the MusicBrainz
 * turn, which a run hands over between its batches (batch_take_turn): a second run started meanwhile would otherwise slip in.
 */
function worker_run_lock(): bool {
    static $fh = null;
    if (is_resource($fh)) return true;
    $dir = \App\Config::storage();
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Cannot create the storage directory.');
    $h = fopen($dir . '/worker-run.lock', 'c');
    if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) { if ($h) fclose($h); return false; }
    $fh = $h;
    return true;
}

/**
 * Command-line workers, before each batch: give the MusicBrainz turn back for a moment, then take it again, waiting up to $wait
 * seconds. A job started in Settings (which looks every 0.1 s, see batch_begin) gets it in between, so the two take turns batch by
 * batch instead of the Settings job waiting for the whole run. False when the turn could not be taken back in time.
 */
function batch_take_turn(float $wait = 300.0): bool {
    if (is_resource(batch_lock_handle())) {
        batch_unlock();
        usleep(500000);
    }
    $until = microtime(true) + $wait;
    while (!batch_lock()) {
        if (microtime(true) > $until) return false;
        usleep(250000);
    }
    return true;
}

/** The upstream service of the current batch request ('musicbrainz' or 'deezer'), set by batch_begin(). */
function batch_service(?string $set = null): string { static $s = 'musicbrainz'; if ($set !== null) $s = $set; return $s; }

function batch_begin(string $service = 'musicbrainz'): void {
    batch_service($service);
    verify_csrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();  // don't block other tabs while we work
    batch_started();
    @set_time_limit(60);
    ob_start();
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) && !headers_sent()) {
            while (ob_get_level()) ob_end_clean();
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'PHP fatal error: ' . $err['message']]);
        }
    });
    // An import has priority (ImportGate): the job waits until it is over, then goes on where it was.
    if (\App\Services\ImportGate::busy()) {
        batch_respond([
            'ok' => true, 'cursor' => batch_cursor(), 'processed' => 0, 'succeeded' => 0, 'failed' => 0,
            'remaining' => null, 'import_busy' => true, 'done' => false, 'stats' => null,
            'lines' => [['level' => 'info', 'text' => 'An import is running: this job waits for it to finish, then goes on.']],
        ]);
    }
    // Busy (another job's chunk, a Refresh, the background lookups): wait for the turn rather than give up at once, looking every
    // 0.1 s, sooner than a job that just finished its chunk asks again, so the two take turns chunk by chunk (the background lookups
    // leave a gap between their batches for this: batch_take_turn). At most 20 s: then the answer says so and the page asks again,
    // instead of waiting past the page's own time limit. The wait does not count in this request's time budget.
    if (!batch_lock($service)) {
        $until = microtime(true) + 20.0;
        do { usleep(100000); $got = batch_lock($service); } while (!$got && microtime(true) < $until);
        if ($got) { batch_started(true); @set_time_limit(60); }
    }
    if (!is_resource(batch_lock_handle())) {
        batch_respond([
            'ok' => true, 'cursor' => batch_cursor(), 'processed' => 0, 'succeeded' => 0, 'failed' => 0,
            'remaining' => null, 'backoff' => true, 'lock_busy' => true, 'done' => false, 'stats' => null,
            'lines' => [['level' => 'info', 'text' => 'Another ' . ($service === 'musicbrainz' ? 'MusicBrainz' : 'Deezer') . ' job has the turn (the background lookups, another tab or another user): waiting for it.']],
        ]);
    }
}

function metadata_stats(PDO $db): array {
    $rows = $db->query('SELECT status, COUNT(*) FROM metadata_jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'done' => (int)($rows['done'] ?? 0),
        'failed' => (int)($rows['failed'] ?? 0),
        'pending' => (int)($rows['pending'] ?? 0),
    ];
}

function artist_stats(PDO $db): array
{
    // A combined credit ("A & B") counts as having an MBID once every credited artist has one.
    $r = $db->query(
        "SELECT COUNT(*),
            SUM(CASE WHEN (a.mbid IS NOT NULL AND a.mbid <> '')
                       OR (EXISTS (SELECT 1 FROM artist_credits c WHERE c.artist_id = a.id)
                           AND NOT EXISTS (SELECT 1 FROM artist_credits c WHERE c.artist_id = a.id AND (c.mbid IS NULL OR c.mbid = '')))
                     THEN 1 ELSE 0 END),
            SUM(CASE WHEN a.last_error IS NOT NULL AND " . \App\Services\Merger::notHiddenSql($db, 'a.id') . " THEN 1 ELSE 0 END),
            SUM(CASE WHEN a.mbid IS NULL AND " . \App\Services\Merger::notHiddenSql($db, 'a.id') . " THEN 1 ELSE 0 END)   -- never looked up: what Run does next
         FROM artists a"
    )->fetch(PDO::FETCH_NUM);

    $review = (int)$db->query(
        "SELECT COUNT(*) FROM artists a
         WHERE (a.mbid IS NULL OR a.mbid = '') AND " . \App\Services\Merger::notHiddenSql($db, 'a.id') . "
           AND (EXISTS (SELECT 1 FROM artist_candidates c WHERE c.artist_id = a.id)
                OR EXISTS (SELECT 1 FROM artist_credit_candidates cc WHERE cc.artist_id = a.id))"
    )->fetchColumn();

    $total = (int)$r[0];
    $withMbid = (int)$r[1];

    return ['total' => $total, 'with_mbid' => $withMbid, 'without' => $total - $withMbid, 'errors' => (int)$r[2], 'needs_review' => $review, 'pending' => (int)$r[3]];
}

/** Print worker log lines (as produced by the batch functions) to the console; problems go to STDERR. */
function worker_print_lines(array $lines): void
{
    foreach ($lines as $line) {
        $level = strtoupper((string)($line['level'] ?? 'info'));
        $stream = ($level === 'ERROR' || $level === 'WARN') ? STDERR : STDOUT;
        fwrite($stream, sprintf("[%s] %s%s\n", $level, (string)($line['label'] ?? ''), (string)($line['text'] ?? '')));
    }
}

/** MusicBrainz lookup of one release (no cover art). Throws PermanentFailure for 404/400/invalid MBID. */
function metadata_mb_release(string $mbid): array {
    if (!preg_match('/^[a-f0-9-]{36}$/', $mbid)) throw new PermanentFailure('Invalid release MBID.');
    $r = mb_get('https://musicbrainz.org/ws/2/release/' . rawurlencode($mbid) . '?inc=artists+release-groups+labels&fmt=json');
    if ($r['status'] === 404) throw new ReleaseNotFound('MusicBrainz HTTP 404: release not found (deleted?).');
    if ($r['status'] === 400) throw new PermanentFailure('MusicBrainz HTTP 400: release rejected.');
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('MusicBrainz returned an unexpected payload.');
    $artist = '';
    foreach (($data['artist-credit'] ?? []) as $credit) {
        if (is_array($credit)) $artist .= (string)($credit['name'] ?? $credit['artist']['name'] ?? '') . (string)($credit['joinphrase'] ?? '');
    }
    $rgid = $data['release-group']['id'] ?? null;
    // Every label of the release, once each (a release can list the same label twice, with two catalog numbers).
    $labels = [];
    foreach (($data['label-info'] ?? []) as $info) {
        $l = is_array($info) && is_array($info['label'] ?? null) ? $info['label'] : null;
        $lname = trim((string)($l['name'] ?? ''));
        if ($lname === '' || strcasecmp($lname, '[no label]') === 0) continue;
        $lid = is_string($l['id'] ?? null) && preg_match('/^[a-f0-9-]{36}$/', $l['id']) ? $l['id'] : null;
        $labels[$lid ?? mb_strtolower($lname)] = ['name' => $lname, 'mbid' => $lid];
    }
    return [
        'labels' => array_values($labels),
        'title' => isset($data['title']) ? (string)$data['title'] : null,
        'date' => isset($data['date']) ? (string)$data['date'] : null,
        'rgid' => (is_string($rgid) && preg_match('/^[a-f0-9-]{36}$/', $rgid)) ? $rgid : null,
        'group' => is_array($data['release-group'] ?? null) ? release_group_fields($data['release-group']) : null,
        'artist' => $artist,
    ];
}

/**
 * What a release group says of all its editions: the date of the first one (the original release, not a reissue's), its type
 * (Album, EP, Single...) and its other types (Compilation, Live, Remix...).
 * @return array{date:?string,type:?string,secondary:?string}
 */
function release_group_fields(array $g): array {
    $date = trim((string)($g['first-release-date'] ?? ''));
    $secondary = array_values(array_filter(array_map('strval', is_array($g['secondary-types'] ?? null) ? $g['secondary-types'] : [])));
    return [
        'date' => $date !== '' ? $date : null,
        'type' => isset($g['primary-type']) && $g['primary-type'] !== '' ? (string)$g['primary-type'] : null,
        'secondary' => $secondary ? implode(', ', $secondary) : null,
    ];
}

/** Keeps what a release group says (see release_group_fields()). */
function release_group_save(PDO $db, string $rgid, array $fields): void {
    $db->prepare('INSERT INTO release_groups (mbid, first_date, primary_type, secondary_types, fetched_at, attempts, last_error) VALUES (?, ?, ?, ?, ?, 0, NULL)
                  ON CONFLICT(mbid) DO UPDATE SET first_date = excluded.first_date, primary_type = excluded.primary_type, secondary_types = excluded.secondary_types,
                  fetched_at = excluded.fetched_at, attempts = 0, last_error = NULL')
       ->execute([$rgid, $fields['date'], $fields['type'], $fields['secondary'], time()]);
}

/**
 * Where a label's logo can come from, as MusicBrainz links it: the Wikidata item's logo image (P154, a Wikimedia Commons file) and
 * MusicBrainz's own "logo" link (any website). One MusicBrainz request, and one Wikidata request when the label links to Wikidata.
 * @return array{wikidata:?string,qid:?string,musicbrainz:?string} the Commons file name, the Wikidata item, the logo link
 */
function label_logo_sources(string $labelMbid): array {
    if (!preg_match('/^[a-f0-9-]{36}$/', $labelMbid)) throw new PermanentFailure('Invalid label MBID.');
    $r = mb_get('https://musicbrainz.org/ws/2/label/' . rawurlencode($labelMbid) . '?inc=url-rels&fmt=json');
    if ($r['status'] === 404 || $r['status'] === 400) throw new PermanentFailure('MusicBrainz HTTP ' . $r['status'] . ': label not found (merged or deleted?).');
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    $data = json_decode((string)$r['body'], true);
    if (!is_array($data)) throw new RuntimeException('MusicBrainz returned an unexpected payload.');
    $qid = null; $mbLogo = null;
    foreach (($data['relations'] ?? []) as $rel) {
        $url = (string)($rel['url']['resource'] ?? '');
        if (($rel['type'] ?? '') === 'wikidata' && preg_match('#wikidata\.org/wiki/(Q\d+)#', $url, $m)) $qid ??= $m[1];
        if (($rel['type'] ?? '') === 'logo' && preg_match('#^https?://#i', $url)) $mbLogo ??= preg_replace('#^http://#i', 'https://', $url);
    }
    $file = null;
    if ($qid !== null) {
        $w = batch_http_get('https://www.wikidata.org/wiki/Special:EntityData/' . $qid . '.json', 15, true);
        if ($w['body'] === false || $w['status'] !== 200) throw new RuntimeException('Wikidata HTTP ' . $w['status'] . ($w['error'] ? ' (' . $w['error'] . ')' : ''));
        $entity = json_decode((string)$w['body'], true);
        $entity = is_array($entity['entities'] ?? null) ? reset($entity['entities']) : null;
        foreach ((is_array($entity) ? ($entity['claims']['P154'] ?? []) : []) as $claim) {
            $v = $claim['mainsnak']['datavalue']['value'] ?? null;
            if (is_string($v) && $v !== '' && ($claim['rank'] ?? '') !== 'deprecated') {
                $file = $v;
                if (($claim['rank'] ?? '') === 'preferred') break;
            }
        }
    }
    return ['wikidata' => $file, 'qid' => $qid, 'musicbrainz' => $mbLogo];
}

/**
 * The address of a Wikimedia Commons file rendered as a PNG thumbnail (SVG files too) of a standard width, from the Commons API: the
 * way Wikimedia asks tools to get images, straight from its image servers.
 */
function label_logo_commons_thumb(string $file, int $width = 500): string {
    $api = 'https://commons.wikimedia.org/w/api.php?' . http_build_query(['action' => 'query', 'titles' => 'File:' . $file, 'prop' => 'imageinfo',
        'iiprop' => 'url', 'iiurlwidth' => $width, 'format' => 'json', 'formatversion' => 2]);
    $r = batch_http_get($api, 15, true);
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException('Wikimedia Commons HTTP ' . $r['status'] . ($r['error'] ? ' (' . $r['error'] . ')' : ''));
    $data = json_decode((string)$r['body'], true);
    $info = $data['query']['pages'][0]['imageinfo'][0] ?? null;
    $url = (string)($info['thumburl'] ?? $info['url'] ?? '');
    if (!preg_match('#^https://[a-z.]*wikimedia\.org/#', $url)) throw new PermanentFailure('Wikimedia Commons has no file "' . $file . '".');
    return $url;
}

/** Labels whose logo was never looked for on Wikidata (they need an MBID), unless that failed LABEL_LOGO_ATTEMPTS times. After $cursor (labels.id). */
const LABEL_LOGO_ATTEMPTS = 5;
function label_logo_pending_sql(): string {
    return "SELECT id AS rid, mbid, name AS title, logo_attempts AS attempts FROM labels
            WHERE mbid IS NOT NULL AND logo_checked_at IS NULL AND logo_attempts < " . LABEL_LOGO_ATTEMPTS . " AND id > CAST(? AS INTEGER) ORDER BY id";
}

/** @return array{done:int,found:int,pending:int,failed:int} */
function label_logo_stats(PDO $db): array {
    $done = (int)$db->query('SELECT COUNT(*) FROM labels WHERE logo_checked_at IS NOT NULL')->fetchColumn();
    $found = (int)$db->query("SELECT COUNT(*) FROM labels WHERE logo_hash IS NOT NULL AND logo_hash <> ''")->fetchColumn();
    $failed = (int)$db->query('SELECT COUNT(*) FROM labels WHERE mbid IS NOT NULL AND logo_checked_at IS NULL AND logo_attempts >= ' . LABEL_LOGO_ATTEMPTS)->fetchColumn();
    $q = $db->prepare('SELECT COUNT(*) FROM (' . label_logo_pending_sql() . ')');
    $q->execute([0]);
    return ['done' => $done, 'found' => $found, 'pending' => (int)$q->fetchColumn(), 'failed' => $failed];
}

/**
 * Looks for the logo of labels on Wikidata and keeps it (paced: one MusicBrainz request each), within the time budget. A label
 * whose logo was picked by hand meanwhile is left alone.
 * @param list<array{rid:int|string,mbid:string,title:?string,attempts:int|string}> $labels
 * @return array{lines:list<array>,ok:int,failed:int,backoff:bool,cursor:?int}
 */
function label_logo_run_batch(PDO $db, array $labels): array {
    $lines = []; $ok = 0; $failed = 0; $backoff = false; $cursor = null;
    foreach (array_values($labels) as $i => $l) {
        if ($i > 0 && batch_elapsed() > batch_limits()['budget'] - 1.5) break;
        $id = (int)$l['rid'];
        $mbid = strtolower((string)$l['mbid']);
        $href = 'https://musicbrainz.org/label/' . $mbid;
        $name = (string)($l['title'] ?? '') !== '' ? (string)$l['title'] : $mbid;
        try {
            $src = label_logo_sources($mbid);
            $text = ': no logo on Wikidata';
            if ($src['wikidata'] !== null) {
                $url = label_logo_commons_thumb($src['wikidata']);
                $img = batch_http_get($url, 20, true);
                if ($img['body'] === false || $img['status'] !== 200) throw new RuntimeException('Wikimedia Commons HTTP ' . $img['status'] . ' for ' . $src['wikidata']);
                $q = $db->prepare("SELECT logo_hash FROM labels WHERE id = ?");
                $q->execute([$id]);
                $picked = (string)$q->fetchColumn() !== '';
                $q->closeCursor();
                if (!$picked) {
                    \App\Services\LabelLogos::store($db, $id, (string)$img['body'], 'wikidata', 'https://www.wikidata.org/wiki/' . $src['qid']);
                    $text = ': logo found (' . $src['wikidata'] . ')';
                } else {
                    $text = ': has a logo picked by hand, left as it is';
                }
            }
            $db->prepare('UPDATE labels SET logo_checked_at = ?, logo_attempts = 0, logo_error = NULL WHERE id = ?')->execute([time(), $id]);
            $ok++;
            $lines[] = ['level' => 'ok', 'label' => $name, 'href' => $href, 'text' => $text];
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; ' . $name . ' was not counted as a failure.'];
            break;
        } catch (DeadlineReached $e) {
            if ($i > 0) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $failed += label_logo_fail($db, $id, (int)$l['attempts'], 'Answered too slowly (time limit of the request reached); try again later', false, $name, $href, $lines);
        } catch (Throwable $e) {
            $failed += label_logo_fail($db, $id, (int)$l['attempts'], $e->getMessage(), $e instanceof PermanentFailure, $name, $href, $lines);
        }
        $cursor = $id;
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** Counts a failed attempt at a label's logo (given up on after LABEL_LOGO_ATTEMPTS, or at once when permanent). @return int 1 */
function label_logo_fail(PDO $db, int $id, int $attempts, string $message, bool $permanent, string $name, string $href, array &$lines): int {
    $attempt = $permanent ? LABEL_LOGO_ATTEMPTS : $attempts + 1;
    $msg = substr($message, 0, 1000);
    $db->prepare('UPDATE labels SET logo_attempts = ?, logo_error = ? WHERE id = ?')->execute([$attempt, $msg, $id]);
    $state = $attempt >= LABEL_LOGO_ATTEMPTS ? 'marked failed' : 'will retry';
    $lines[] = ['level' => 'error', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . ' (' . ($permanent ? 'permanent, marked failed' : 'attempt ' . $attempt . '/' . LABEL_LOGO_ATTEMPTS . ', ' . $state) . ')'];
    return 1;
}

/**
 * The picture of an artist on Wikimedia Commons, as MusicBrainz and Wikidata link it: the artist's Wikidata item (MusicBrainz
 * url-rels), its "image" (P18, a Commons file), then the file's size, author and licence from the Commons API, and a copy at most
 * 1000 px wide. One MusicBrainz request (paced), then two Wikimedia requests and the download. A picture far from square (a logo,
 * a banner) or too small is not used.
 * @return array{none:string}|array{bytes:string,file:string,credit:array{author:string,license:string,license_url:string,page:string,file:string,qid:string}}
 */
function artist_commons_picture(string $mbid): array {
    if (!preg_match('/^[a-f0-9-]{36}$/', $mbid)) throw new PermanentFailure('Invalid artist MBID.');
    $r = mb_get('https://musicbrainz.org/ws/2/artist/' . rawurlencode($mbid) . '?inc=url-rels&fmt=json');
    if ($r['status'] === 404 || $r['status'] === 400) throw new PermanentFailure('MusicBrainz HTTP ' . $r['status'] . ': artist not found (merged or deleted?).');
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    $data = json_decode((string)$r['body'], true);
    if (!is_array($data)) throw new RuntimeException('MusicBrainz returned an unexpected payload.');
    $qid = null;
    foreach (($data['relations'] ?? []) as $rel) {
        if (($rel['type'] ?? '') === 'wikidata' && preg_match('#wikidata\.org/wiki/(Q\d+)#', (string)($rel['url']['resource'] ?? ''), $m)) { $qid = $m[1]; break; }
    }
    if ($qid === null) return ['none' => 'no Wikidata link on MusicBrainz'];

    $w = batch_http_get('https://www.wikidata.org/w/api.php?' . http_build_query(['action' => 'wbgetclaims', 'entity' => $qid, 'property' => 'P18', 'format' => 'json']), 15, true);
    if ($w['body'] === false || $w['status'] !== 200) throw new RuntimeException('Wikidata HTTP ' . $w['status'] . ($w['error'] ? ' (' . $w['error'] . ')' : ''));
    $claims = json_decode((string)$w['body'], true);
    if (!is_array($claims) || isset($claims['error'])) throw new RuntimeException('Wikidata: ' . (string)($claims['error']['info'] ?? 'unexpected answer'));
    $file = null;
    foreach (($claims['claims']['P18'] ?? []) as $claim) {
        $v = $claim['mainsnak']['datavalue']['value'] ?? null;
        if (is_string($v) && $v !== '' && ($claim['rank'] ?? '') !== 'deprecated') {
            $file = $v;
            if (($claim['rank'] ?? '') === 'preferred') break;
        }
    }
    if ($file === null) return ['none' => 'no picture on Wikidata (' . $qid . ')'];

    $api = 'https://commons.wikimedia.org/w/api.php?' . http_build_query(['action' => 'query', 'titles' => 'File:' . $file, 'prop' => 'imageinfo',
        'iiprop' => 'url|size|extmetadata', 'iiextmetadatafilter' => 'Artist|LicenseShortName|LicenseUrl', 'iiurlwidth' => 1000, 'format' => 'json', 'formatversion' => 2]);
    $c = batch_http_get($api, 15, true);
    if ($c['body'] === false || $c['status'] !== 200) throw new RuntimeException('Wikimedia Commons HTTP ' . $c['status'] . ($c['error'] ? ' (' . $c['error'] . ')' : ''));
    $info = json_decode((string)$c['body'], true)['query']['pages'][0]['imageinfo'][0] ?? null;
    $url = (string)($info['thumburl'] ?? $info['url'] ?? '');
    if (!is_array($info) || !preg_match('#^https://[a-z.]*wikimedia\.org/#', $url)) return ['none' => 'Wikimedia Commons has no file "' . $file . '"'];
    $width = (int)($info['width'] ?? 0); $height = (int)($info['height'] ?? 0);
    if (max($width, $height) > 2.2 * min($width, $height)) return ['none' => 'the picture on Commons is far from square (' . $width . ' × ' . $height . '), more likely a logo or a banner'];
    if (min($width, $height) < 200) return ['none' => 'the picture on Commons is too small (' . $width . ' × ' . $height . ')'];
    $meta = $info['extmetadata'] ?? [];
    $text = static fn(string $k, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)($meta[$k]['value'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, $max);
    $page = (string)($info['descriptionurl'] ?? '');
    if (!preg_match('#^https://commons\.wikimedia\.org/#', $page)) $page = 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', $file));

    $img = batch_http_get($url, 20, true);
    if ($img['body'] === false || $img['status'] !== 200) throw new RuntimeException('Wikimedia Commons HTTP ' . $img['status'] . ' for ' . $file);
    return ['bytes' => (string)$img['body'], 'file' => $file, 'credit' => ['author' => $text('Artist', 200), 'license' => $text('LicenseShortName', 60),
        'license_url' => $text('LicenseUrl', 300), 'page' => $page, 'file' => $file, 'qid' => $qid]];
}

/**
 * Artists whose Commons picture was never looked for with their current MBID (combined credits "A & B" and hidden artists are not),
 * unless that failed ARTIST_COMMONS_ATTEMPTS times. After $cursor (artists.id).
 */
const ARTIST_COMMONS_ATTEMPTS = 5;
function artist_commons_pending_sql(PDO $db): string {
    return "SELECT a.id AS rid, lower(a.mbid) AS mbid, a.name AS title, COALESCE(c.attempts, 0) AS attempts, c.mbid AS checked_mbid
            FROM artists a LEFT JOIN artist_commons c ON c.artist_id = a.id
            WHERE a.mbid IS NOT NULL AND a.mbid <> '' AND a.id NOT IN (SELECT artist_id FROM artist_credits) AND " . \App\Services\Merger::notHiddenSql($db, 'a.id') . "
              AND (c.artist_id IS NULL OR c.mbid <> lower(a.mbid) OR (c.checked_at IS NULL AND c.attempts < " . ARTIST_COMMONS_ATTEMPTS . "))
              AND a.id > CAST(? AS INTEGER) ORDER BY a.id";
}

/** @return array{done:int,found:int,pending:int,failed:int} */
function artist_commons_stats(PDO $db): array {
    $done = (int)$db->query("SELECT COUNT(*) FROM artist_commons c JOIN artists a ON a.id = c.artist_id WHERE c.checked_at IS NOT NULL AND c.mbid = lower(a.mbid)")->fetchColumn();
    $found = (int)$db->query("SELECT COUNT(DISTINCT artist_id) FROM artist_pictures WHERE source = 'commons'")->fetchColumn();
    $failed = (int)$db->query('SELECT COUNT(*) FROM artist_commons c JOIN artists a ON a.id = c.artist_id WHERE c.checked_at IS NULL AND c.mbid = lower(a.mbid) AND c.attempts >= ' . ARTIST_COMMONS_ATTEMPTS)->fetchColumn();
    $q = $db->prepare('SELECT COUNT(*) FROM (' . artist_commons_pending_sql($db) . ')');
    $q->execute([0]);
    return ['done' => $done, 'found' => $found, 'pending' => (int)$q->fetchColumn(), 'failed' => $failed];
}

/**
 * Looks for the picture of artists on Wikimedia Commons and adds it to their gallery, with its credit (paced: one MusicBrainz
 * request each), within the time budget. It shows when the artist has no Deezer picture, or when an account picks it. When an
 * artist's MBID changed, the Commons picture found with the old one is removed first.
 * @param list<array{rid:int|string,mbid:string,title:?string,attempts:int|string,checked_mbid:?string}> $artists
 * @return array{lines:list<array>,ok:int,failed:int,backoff:bool,cursor:?int}
 */
function artist_commons_run_batch(PDO $db, array $artists): array {
    $lines = []; $ok = 0; $failed = 0; $backoff = false; $cursor = null;
    foreach (array_values($artists) as $i => $a) {
        if ($i > 0 && batch_elapsed() > batch_limits()['budget'] - 1.5) break;
        $id = (int)$a['rid'];
        $mbid = (string)$a['mbid'];
        $href = purl('/artist/' . $id . slug_tail((string)($a['title'] ?? '')));
        $name = (string)($a['title'] ?? '') !== '' ? (string)$a['title'] : $mbid;
        $attempts = $a['checked_mbid'] !== null && $a['checked_mbid'] !== $mbid ? 0 : (int)$a['attempts'];
        try {
            $found = artist_commons_picture($mbid);
            $q = $db->prepare("SELECT id, credit FROM artist_pictures WHERE artist_id = ? AND source = 'commons'");
            $q->execute([$id]);
            $have = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            $q->closeCursor();
            $same = false;
            foreach ($have as $pid => $credit) {
                if (isset($found['file']) && (json_decode((string)$credit, true)['file'] ?? null) === $found['file']) { $same = true; continue; }
                if ($a['checked_mbid'] !== null && $a['checked_mbid'] !== $mbid) \App\Services\ArtistImages::removeGalleryPicture($db, (int)$pid, 0);   // found with the old MBID
            }
            if (isset($found['none'])) {
                $text = ': ' . $found['none'];
            } elseif ($same) {
                $text = ': has this Commons picture already (' . $found['file'] . ')';
            } else {
                \App\Services\ArtistImages::addPicture($db, $id, null, $found['bytes'], 'commons', $found['credit']);
                $text = ': picture found (' . $found['file'] . ($found['credit']['license'] !== '' ? ', ' . $found['credit']['license'] : '') . ')';
            }
            $db->prepare('INSERT INTO artist_commons (artist_id, mbid, checked_at, attempts, error, file) VALUES (?, ?, ?, 0, NULL, ?)
                          ON CONFLICT(artist_id) DO UPDATE SET mbid = excluded.mbid, checked_at = excluded.checked_at, attempts = 0, error = NULL, file = excluded.file')
               ->execute([$id, $mbid, time(), $found['file'] ?? null]);
            $ok++;
            $lines[] = ['level' => isset($found['none']) ? 'info' : 'ok', 'label' => $name, 'href' => $href, 'text' => $text];
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; ' . $name . ' was not counted as a failure.'];
            break;
        } catch (DeadlineReached $e) {
            if ($i > 0) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $failed += artist_commons_fail($db, $id, $mbid, $attempts, 'Answered too slowly (time limit of the request reached); try again later', false, $name, $href, $lines);
        } catch (Throwable $e) {
            $failed += artist_commons_fail($db, $id, $mbid, $attempts, $e->getMessage(), $e instanceof PermanentFailure, $name, $href, $lines);
        }
        $cursor = $id;
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** Counts a failed attempt at an artist's Commons picture (given up on after ARTIST_COMMONS_ATTEMPTS, or at once when permanent). @return int 1 */
function artist_commons_fail(PDO $db, int $id, string $mbid, int $attempts, string $message, bool $permanent, string $name, string $href, array &$lines): int {
    $attempt = $permanent ? ARTIST_COMMONS_ATTEMPTS : $attempts + 1;
    $msg = substr($message, 0, 1000);
    $db->prepare('INSERT INTO artist_commons (artist_id, mbid, checked_at, attempts, error, file) VALUES (?, ?, NULL, ?, ?, NULL)
                  ON CONFLICT(artist_id) DO UPDATE SET mbid = excluded.mbid, checked_at = NULL, attempts = excluded.attempts, error = excluded.error')
       ->execute([$id, $mbid, $attempt, $msg]);
    $state = $attempt >= ARTIST_COMMONS_ATTEMPTS ? 'marked failed' : 'will retry';
    $lines[] = ['level' => 'error', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . ' (' . ($permanent ? 'permanent, marked failed' : 'attempt ' . $attempt . '/' . ARTIST_COMMONS_ATTEMPTS . ', ' . $state) . ')'];
    return 1;
}

/** Forgets the large copy of a downloaded cover (kept for the zoom window), when the cover is replaced or dropped. */
function artwork_full_forget(string $mbid): void {
    if (preg_match('/^[a-f0-9-]{36}$/', $mbid) !== 1) return;
    $dir = \App\Config::storage() . '/artwork/full';
    foreach (['jpg', 'png', 'webp', 'none'] as $x) \App\Shards::delete($dir, $mbid . '.' . $x);
}

/**
 * Save artwork + release_cache row and mark the job done. The cover comes large (1200 px): it is kept in artwork/full/ for the zoom
 * window, and a 250 px copy, the one every list shows, is made from it. Without PHP's gd the large file is used everywhere.
 */
function metadata_store(PDO $db, string $mbid, array $meta, ?string $image, string $mime, string $artDir): array {
    $artFile = null;
    artwork_full_forget($mbid);   // a new cover: the previous large copy goes
    if ($image !== null) {
        if (!is_dir($artDir) && !mkdir($artDir, 0750, true) && !is_dir($artDir)) throw new RuntimeException('Cannot create the artwork directory.');
        $ext = str_contains($mime, 'png') ? 'png' : (str_contains($mime, 'webp') ? 'webp' : 'jpg');
        $small = $image;
        if (extension_loaded('gd')) {
            try {
                $small = \App\Services\Artwork::process($image)['thumb'];   // JPEG, 250 px
                $fullDir = $artDir . '/full';
                @file_put_contents(\App\Shards::file($fullDir, $mbid . '.' . $ext, true), $image, LOCK_EX);
                $ext = 'jpg';
            } catch (Throwable $e) {
                $small = $image;   // not decodable here: kept as downloaded
            }
        }
        foreach (['jpg', 'png', 'webp'] as $x) if ($x !== $ext) \App\Shards::delete($artDir, $mbid . '.' . $x);   // an older cover in another format
        $artFile = $mbid . '.' . $ext;   // the name only: the file is in its subfolder (see App\Shards)
        if (file_put_contents(\App\Shards::file($artDir, $artFile, true), $small, LOCK_EX) === false) throw new RuntimeException('Could not write the artwork file.');
    }
    $db->prepare("INSERT INTO release_cache(release_mbid,release_title,artist_credit,release_date,release_group_mbid,artwork_file,fetched_at,last_error,labels)
      VALUES(?,?,?,?,?,?,?,NULL,?) ON CONFLICT(release_mbid) DO UPDATE SET release_title=excluded.release_title,artist_credit=excluded.artist_credit,release_date=excluded.release_date,release_group_mbid=excluded.release_group_mbid,artwork_file=excluded.artwork_file,fetched_at=excluded.fetched_at,last_error=NULL,labels=excluded.labels,labels_attempts=0,labels_error=NULL")
       ->execute([$mbid, $meta['title'], $meta['artist'] ?: null, $meta['date'], $meta['rgid'], $artFile, time(), json_encode($meta['labels'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    if ($meta['rgid'] !== null && is_array($meta['group'] ?? null)) release_group_save($db, $meta['rgid'], $meta['group']);   // the original date, from the same answer
    \App\Services\Labels::save($db, $mbid, $meta['labels'] ?? []);   // its labels, for the label pages
    $db->prepare("UPDATE metadata_jobs SET status='done',last_error=NULL WHERE release_mbid=?")->execute([$mbid]);
    $title = (string)($meta['title'] ?? '');
    $label = trim($meta['artist']) !== '' ? trim($meta['artist']) . ' - ' . $title : ($title !== '' ? $title : $mbid);
    return ['label' => $label, 'art' => $artFile !== null];
}

/**
 * Process a batch of metadata jobs as a pipeline so the 1 req/s MusicBrainz limit is the only bottleneck:
 *   1. all release covers are downloaded in parallel,
 *   2. MusicBrainz lookups run serially at ~1/s,
 *   3. release-group cover fallbacks are downloaded in parallel,
 *   4. results are stored.
 * Jobs are finalised as a prefix of $jobs, so the returned cursor (rowid of the last finalised job) never skips one.
 * @return array{lines:array,ok:int,failed:int,backoff:bool,cursor:?int}
 */
function metadata_run_batch(PDO $db, array $jobs, string $artDir): array {
    $lines = []; $ok = 0; $failed = 0; $backoff = false; $cursor = null;
    $jobs = array_values($jobs);
    $mbids = []; $hrefs = []; $urls = [];
    foreach ($jobs as $i => $job) {
        $mbids[$i] = strtolower((string)$job['release_mbid']);
        $valid = (bool)preg_match('/^[a-f0-9-]{36}$/', $mbids[$i]);
        $hrefs[$i] = $valid ? 'https://musicbrainz.org/release/' . $mbids[$i] : null;
        if ($valid) $urls[$i] = 'https://coverartarchive.org/release/' . rawurlencode($mbids[$i]) . '/front-1200';   // large; the 250 px one is made here
    }

    // Phase 1: release covers, in parallel
    $cov = cover_fetch_parallel($urls);

    // Phase 2: MusicBrainz, serial and paced
    $mb = []; $err = []; $end = 0;
    foreach ($jobs as $i => $job) {
        if ($i > 0 && batch_elapsed() > batch_limits()['budget'] - 3.0) break;   // leave room for phases 3 and 4
        try {
            $mb[$i] = metadata_mb_release($mbids[$i]);
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; ' . $mbids[$i] . ' was not counted as a failure.'];
            break;
        } catch (DeadlineReached $e) {
            if ($i > 0) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            // The first job ran out of time: a failed attempt (retried later), else the next request would stall on it again.
            $err[$i] = new RuntimeException('MusicBrainz answered too slowly (time limit of the request reached); try again later');
        } catch (Throwable $e) {
            $err[$i] = $e;
        }
        $end = $i + 1;
    }

    // Phase 3: release-group cover fallback, in parallel
    $cover = []; $needRg = [];
    for ($i = 0; $i < $end; $i++) {
        if (!isset($mb[$i])) continue;
        $c = $cov[$i] ?? ['body' => false, 'status' => 0, 'mime' => '', 'error' => 'cover request was not made', 'errno' => 0];
        [$img, $mime, $problem, $thr] = cover_classify($c, 'release');
        if ($thr) {
            $end = $i; $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Cover Art Archive rate limit (HTTP ' . $c['status'] . '). Pausing; ' . $mbids[$i] . ' was not counted as a failure.'];
            break;
        }
        $cover[$i] = ['image' => $img, 'mime' => $mime, 'problems' => $problem !== null ? [$problem] : []];
        if ($img === null && $mb[$i]['rgid'] !== null) {
            $needRg[$i] = 'https://coverartarchive.org/release-group/' . rawurlencode($mb[$i]['rgid']) . '/front-1200';
        }
    }
    if ($needRg) {
        $rg = [];
        try {
            $rg = cover_fetch_parallel($needRg);
        } catch (DeadlineReached $e) {
            $first = min(array_keys($needRg));
            if ($first > 0) {
                $end = min($end, $first);
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
            } else {
                // The first job: a failed attempt (retried later) rather than no progress at all.
                $end = 1;
                $cover[0]['problems'][] = 'release-group: time limit of the request reached';
            }
        }
        foreach ($rg as $i => $c) {
            if ($i >= $end) continue;
            [$img, $mime, $problem, $thr] = cover_classify($c, 'release-group');
            if ($thr) {
                $end = min($end, $i); $backoff = true;
                $lines[] = ['level' => 'warn', 'text' => 'Cover Art Archive rate limit (HTTP ' . $c['status'] . '). Pausing; ' . $mbids[$i] . ' was not counted as a failure.'];
                continue;
            }
            if ($img !== null) { $cover[$i]['image'] = $img; $cover[$i]['mime'] = $mime; }
            if ($problem !== null) $cover[$i]['problems'][] = $problem;
        }
    }

    // Phase 4: store results
    for ($i = 0; $i < $end; $i++) {
        $job = $jobs[$i]; $mbid = $mbids[$i];
        try {
            if (isset($err[$i])) throw $err[$i];
            $c = $cover[$i];
            if ($c['image'] === null && $c['problems']) {
                throw new RuntimeException('Cover Art Archive lookup failed (' . implode('; ', $c['problems']) . ')');
            }
            $res = metadata_store($db, $mbid, $mb[$i], $c['image'], $c['mime'], $artDir);
            $ok++;
            $lines[] = ['level' => 'ok', 'label' => $res['label'], 'href' => $hrefs[$i], 'text' => $res['art'] ? '' : ' (no cover art found)'];
        } catch (ReleaseNotFound $e) {
            // Not there to fetch: the MBID is dropped and its releases looked up again by their title, which clears the error.
            $n = \App\Services\Library::dropReleaseMbid($db, $mbid);
            $failed++;
            $lines[] = ['level' => 'warn', 'label' => $mbid, 'href' => $hrefs[$i],
                'text' => ': MusicBrainz has no release with this MBID (deleted?). Removed' . ($n > 0 ? ' from ' . $n . ' release' . ($n > 1 ? 's' : '') . ', looked up again by title' : '') . '.'];
        } catch (Throwable $e) {
            $permanent = $e instanceof PermanentFailure;
            $attempt = $permanent ? 5 : (int)$job['attempts'] + 1;
            $state = $attempt >= 5 ? 'failed' : 'pending';
            $msg = substr($e->getMessage(), 0, 1000);
            $db->prepare('UPDATE metadata_jobs SET attempts=?,status=?,available_at=?,last_error=? WHERE release_mbid=?')
               ->execute([$attempt, $state, time() + 900, $msg, $mbid]);
            $failed++;
            $lines[] = ['level' => 'error', 'label' => $mbid, 'href' => $hrefs[$i],
                'text' => ': ' . $msg . ' (' . ($permanent ? 'permanent, marked failed' : 'attempt ' . $attempt . '/5, ' . ($state === 'failed' ? 'marked failed' : 'will retry')) . ')'];
        }
        $cursor = (int)$job['rid'];
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'backoff' => $backoff, 'cursor' => $cursor];
}

/**
 * Evaluate MusicBrainz artist search results for one artist name.
 *   - exactly one result whose name or alias equals the name            -> accepted
 *   - no exact match, but one result scores 100 and the runner-up <= 80  -> accepted
 *   - anything else (several same-named artists, no clear winner)        -> not accepted: the best few are returned as candidates to pick from
 * Every result also comes back under 'all' (name and MBID), accepted or not.
 * @return array{mbid:?string,candidates:list<array>,note:string,all:list<array>}
 */
function artist_match(string $name, array $data, bool $fuzzy = false): array {
    $norm = static fn(string $s): string => function_exists('mb_strtolower') ? mb_strtolower(trim($s), 'UTF-8') : strtolower(trim($s));
    $want = $norm($name);
    $cands = [];
    foreach (($data['artists'] ?? []) as $c) {
        if (!is_array($c) || !is_string($c['id'] ?? null) || !preg_match('/^[a-f0-9-]{36}$/', $c['id'])) continue;
        $exact = $norm((string)($c['name'] ?? '')) === $want;
        if (!$exact) {
            foreach (($c['aliases'] ?? []) as $al) {
                if (is_array($al) && $norm((string)($al['name'] ?? '')) === $want) { $exact = true; break; }
            }
        }
        $life = is_array($c['life-span'] ?? null) ? $c['life-span'] : [];
        $cands[] = [
            'mbid' => $c['id'], 'name' => (string)($c['name'] ?? ''), 'disambiguation' => (string)($c['disambiguation'] ?? ''),
            'type' => (string)($c['type'] ?? ''), 'country' => (string)($c['country'] ?? ''),
            'begin' => substr((string)($life['begin'] ?? ''), 0, 4), 'score' => (int)($c['score'] ?? 0), 'exact' => $exact,
        ];
    }
    if (!$cands) return ['mbid' => null, 'candidates' => [], 'note' => 'no search results'];

    $exactOnes = array_values(array_filter($cands, static fn(array $c): bool => $c['exact']));
    if (count($exactOnes) === 1) return ['mbid' => $exactOnes[0]['mbid'], 'candidates' => [], 'note' => '', 'all' => $cands];
    // A clear winner by score is good enough for an exact-phrase search, never for an approximate one (fuzzy: review only).
    if (!$fuzzy && !$exactOnes && $cands[0]['score'] >= 100 && (int)($cands[1]['score'] ?? 0) <= 80) {
        return ['mbid' => $cands[0]['mbid'], 'candidates' => [], 'note' => '', 'all' => $cands];
    }
    // Ambiguous: same-named artists first, then by MusicBrainz score.
    usort($cands, static fn(array $x, array $y): int => ((int)$y['exact'] <=> (int)$x['exact']) ?: ($y['score'] <=> $x['score']));
    return ['mbid' => null, 'candidates' => array_slice($cands, 0, 5), 'note' => count($cands) . ' possible matches', 'fuzzy' => $fuzzy, 'all' => $cands];
}

function artist_save_candidates(PDO $db, int $aid, array $cands): void {
    $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
    $ins = $db->prepare('INSERT OR REPLACE INTO artist_candidates (artist_id,mbid,name,disambiguation,type,country,begin_year,score,rank,fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
    foreach (array_values($cands) as $i => $c) {
        $ins->execute([$aid, $c['mbid'], $c['name'], $c['disambiguation'], $c['type'], $c['country'], $c['begin'], $c['score'], $i, time()]);
    }
}

/** Limits for the current request: the UI worker routes use the defaults, the background tick lowers them. */
function batch_limits(?array $set = null): array {
    static $l = ['budget' => BATCH_TIME_BUDGET, 'hard' => BATCH_HARD_DEADLINE];
    if ($set !== null) $l = $set + $l;
    return $l;
}

/** Shared state kept in the lock file (JSON): time of the last MusicBrainz request, and a cool-down after a rate limit. */
function batch_lock_handle($set = null) { static $fh = null; if ($set !== null) $fh = $set; return $fh; }
function batch_lock_state(?array $set = null): array { static $s = []; if ($set !== null) $s = $set; return $s; }
function batch_lock_save(array $patch): void {
    $fh = batch_lock_handle();
    if (!is_resource($fh)) return;
    $state = array_merge(batch_lock_state(), $patch);
    batch_lock_state($state);
    ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)json_encode($state)); fflush($fh);
}
function batch_cooldown_active(): bool { return (float)(batch_lock_state()['cool'] ?? 0) > microtime(true); }
function batch_cooldown_set(int $seconds): void { batch_lock_save(['cool' => microtime(true) + $seconds]); }

function artist_search_url(string $name): string
{
    $term = 'artist:"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '"';

    return 'https://musicbrainz.org/ws/2/artist/?query=' . rawurlencode($term) . '&fmt=json&limit=5';
}

/** Approximate artist search (name or alias, each word of 4+ letters tolerating small differences), for when the exact one finds nothing. */
function artist_fuzzy_url(string $name): string
{
    $name_q = mb_fuzzy_field('artist', $name);
    $alias_q = mb_fuzzy_field('alias', $name);
    if ($name_q === '') return '';

    return 'https://musicbrainz.org/ws/2/artist/?query=' . rawurlencode('(' . $name_q . ') OR (' . $alias_q . ')') . '&fmt=json&limit=5';
}

/**
 * Search MusicBrainz for an artist: the exact name first; only when that finds nothing at all, one approximate search, whose
 * results are accepted only when one has exactly the name (or alias), else offered for review. One request, two at most.
 */
function artist_search(string $name): array
{
    $match = artist_match($name, artist_search_get(artist_search_url($name)));
    if ($match['mbid'] !== null || $match['candidates']) return $match;
    $url = artist_fuzzy_url($name);
    if ($url === '') return $match;
    return artist_match($name, artist_search_get($url), true);
}
function artist_search_get(string $url): array
{
    $r = mb_get($url);
    if ($r['body'] === false || $r['status'] !== 200) {
        throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    }
    $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
    return is_array($data) ? $data : [];
}

/**
 * Look up every artist of a combined credit ("A & B") on its own and store the result per credited artist.
 * Artists that are already known (found earlier, taken from a scrobble or chosen by hand) are kept and not searched again.
 *
 * @return array{total:int,resolved:int,review:int,missing:list<string>}
 */
function artist_credit_run(PDO $db, int $artistId, string $credit): array
{
    $parts = \App\Services\ArtistCredits::split($credit);
    if ($parts === [] || \App\Services\ArtistCredits::isManual($db, $artistId)) {
        // Credits defined by hand (or kept from an earlier run) win over the automatic split of the name.
        $existing = \App\Services\ArtistCredits::forArtist($db, $artistId);
        if ($existing !== []) {
            $parts = array_map(static fn(array $row): array => ['name' => (string)$row['name'], 'join' => (string)$row['join_phrase']], $existing);
        }
    }

    $known = [];
    $locked = [];
    foreach (\App\Services\ArtistCredits::forArtist($db, $artistId) as $row) {
        $key = \App\Services\Library::lookupKey((string)$row['name']);
        if (!empty($row['mbid'])) {
            $known[$key] = (string)$row['mbid'];
        }
        if (!empty($row['locked'])) {
            $locked[$key] = (string)($row['last_error'] ?? '');   // no MBID by choice (deleted, or not on MusicBrainz): not looked up again
        }
    }
    foreach ($parts as $i => $part) {
        $key = \App\Services\Library::lookupKey($part['name']);
        $parts[$i]['mbid'] = $known[$key] ?? null;
        $parts[$i]['locked'] = isset($locked[$key]) ? 1 : 0;
        if (isset($locked[$key]) && $locked[$key] !== '') $parts[$i]['note'] = $locked[$key];
    }
    \App\Services\ArtistCredits::replace($db, $artistId, $parts);

    $resolved = 0;
    $review = 0;
    $missing = [];

    // Search every artist not known yet. A name can contain the separator itself ("The Last Electro‐Acoustic Space Jazz &
    // Percussion Ensemble & Madlib" is two artists, not three): when the search for one piece finds an artist named like that
    // piece joined to the next one, the two pieces are one artist, with that MBID.
    $matches = [];
    $joined = false;
    for ($i = 0; $i < count($parts); $i++) {
        if ($parts[$i]['mbid'] !== null || !empty($parts[$i]['locked'])) continue;
        $match = artist_search($parts[$i]['name']);
        if (isset($parts[$i + 1]) && count($parts) > 2 && trim($parts[$i]['join']) !== '') {   // (the whole name was looked up before the split)
            $whole = $parts[$i]['name'] . $parts[$i]['join'] . $parts[$i + 1]['name'];
            foreach ($match['all'] ?? [] as $c) {
                if (!\App\Services\NameMatcher::same((string)$c['name'], $whole)) continue;
                $parts[$i] = ['name' => $whole, 'join' => $parts[$i + 1]['join'], 'mbid' => (string)$c['mbid'], 'locked' => 0];
                array_splice($parts, $i + 1, 1);
                $joined = true;
                continue 2;
            }
        }
        $matches[$i] = $match;
    }
    if ($joined) \App\Services\ArtistCredits::replace($db, $artistId, $parts);

    foreach ($parts as $position => $part) {
        if ($part['mbid'] !== null) {
            $resolved++;
            continue;
        }
        if (!isset($matches[$position])) {
            continue;
        }

        $match = $matches[$position];

        if ($match['mbid'] !== null) {
            \App\Services\ArtistCredits::setMbid($db, $artistId, $position, $match['mbid']);
            $resolved++;
        } elseif ($match['candidates']) {
            \App\Services\ArtistCredits::saveCandidates($db, $artistId, $position, $match['candidates']);
            $review++;
        } else {
            \App\Services\ArtistCredits::setError($db, $artistId, $position, 'No MusicBrainz match found');
            $missing[] = $part['name'];
        }
    }

    return ['total' => count($parts), 'resolved' => $resolved, 'review' => $review, 'missing' => $missing];
}

/**
 * Look up a batch of artists on MusicBrainz and store the result: the MBID, candidates to pick from, or "no match".
 * A combined credit ("A & B") that is not a MusicBrainz artist of its own is split and every artist is looked up separately.
 *
 * @return array{lines:array,ok:int,failed:int,review:int,backoff:bool,cursor:?int}
 */
function artist_run_batch(PDO $db, array $artists): array
{
    $lines = [];
    $ok = 0;
    $failed = 0;
    $review = 0;
    $attempted = 0;
    $backoff = false;
    $cursor = null;

    foreach ($artists as $a) {
        if ($attempted > 0 && batch_elapsed() > batch_limits()['budget']) {
            break;
        }
        $attempted++;

        $aid = (int)$a['id'];
        $name = (string)$a['name'];
        $href = purl('/artist/' . $aid . slug_tail($name));

        try {
            $r = mb_get(artist_search_url($name));
            if ($r['body'] === false || $r['status'] !== 200) {
                throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
            }

            $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
            $match = artist_match($name, is_array($data) ? $data : []);
            if ($match['mbid'] !== null) {
                // Artists may share a name: an MBID that another artist already has is not this one's. Match again without it.
                $taken = $db->prepare('SELECT 1 FROM artists WHERE mbid = ? AND id <> ?');
                $taken->execute([$match['mbid'], $aid]);
                $isTaken = (bool)$taken->fetchColumn();
                $taken->closeCursor();   // left half-read, it would make the writes after the next search fail (see auto_metadata_tick)
                if ($isTaken) {
                    $data['artists'] = array_values(array_filter((array)($data['artists'] ?? []), static fn($c): bool => !is_array($c) || ($c['id'] ?? '') !== $match['mbid']));
                    $match = artist_match($name, $data);
                }
            }

            $isCombined = !\App\Services\ArtistCredits::isOff($db, $aid) && (\App\Services\ArtistCredits::split($name) !== [] || \App\Services\ArtistCredits::isManual($db, $aid));
            // Nothing at all for the exact name, and not a combination to split: one approximate search (review only, unless
            // a result has exactly this name). Results that another artist of the library already has are left out.
            if ($match['mbid'] === null && !$match['candidates'] && !$isCombined && ($fuzzyUrl = artist_fuzzy_url($name)) !== '') {
                $fdata = artist_search_get($fuzzyUrl);
                $taken = $db->prepare('SELECT 1 FROM artists WHERE mbid = ? AND id <> ?');
                $fdata['artists'] = array_values(array_filter((array)($fdata['artists'] ?? []), static function ($c) use ($taken, $aid): bool {
                    if (!is_array($c) || !is_string($c['id'] ?? null)) return false;
                    $taken->execute([$c['id'], $aid]);
                    $isTaken = (bool)$taken->fetchColumn();
                    $taken->closeCursor();
                    return !$isTaken;
                }));
                $match = artist_match($name, $fdata, true);
            }
            $hasSameNamedCandidate = (bool)array_filter($match['candidates'], static fn(array $c): bool => $c['exact']);

            if ($match['mbid'] !== null) {
                $db->prepare('UPDATE artists SET mbid=?, last_error=NULL WHERE id=?')->execute([$match['mbid'], $aid]);
                $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
                $ok++;
                $lines[] = ['level' => 'ok', 'label' => $name, 'href' => 'https://musicbrainz.org/artist/' . $match['mbid'], 'text' => ''];
            } elseif ($isCombined && !$hasSameNamedCandidate) {
                // Not an artist of its own: several artists written in one field. Look each of them up.
                $credit = artist_credit_run($db, $aid, $name);
                $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);

                if ($credit['review'] > 0) {
                    $msg = 'Needs review: pick the MusicBrainz artist for ' . $credit['review'] . ' of the ' . $credit['total'] . ' credited artists on the artist page';
                    $db->prepare('UPDATE artists SET mbid=?, last_error=? WHERE id=?')->execute(['', $msg, $aid]);
                    $review++;
                    $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.'];
                } elseif ($credit['missing'] !== []) {
                    $msg = 'No MusicBrainz match for: ' . implode(', ', $credit['missing']);
                    $db->prepare('UPDATE artists SET mbid=?, last_error=? WHERE id=?')->execute(['', $msg, $aid]);
                    $failed++;
                    $lines[] = ['level' => 'error', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg];
                } else {
                    $db->prepare('UPDATE artists SET mbid=?, last_error=NULL WHERE id=?')->execute(['', $aid]);
                    $ok++;
                    $lines[] = ['level' => 'ok', 'label' => $name, 'href' => $href, 'text' => ' (' . $credit['total'] . ' credited artists matched)'];
                }
            } elseif ($match['candidates']) {
                artist_save_candidates($db, $aid, $match['candidates']);
                $msg = 'Needs review: ' . count($match['candidates']) . ' possible MusicBrainz matches' . (!empty($match['fuzzy']) ? ' (approximate search)' : '') . ', pick one on the artist page';
                $db->prepare('UPDATE artists SET mbid=?, last_error=? WHERE id=?')->execute(['', $msg, $aid]);
                $review++;
                $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.'];
            } else {
                $db->prepare('UPDATE artists SET mbid=?, last_error=? WHERE id=?')->execute(['', 'No MusicBrainz match found', $aid]);
                $failed++;
                $lines[] = ['level' => 'error', 'label' => $name, 'text' => ': No MusicBrainz match found'];
            }
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; "' . $name . '" was not counted as a failure.'];
            break;
        } catch (Throwable $e) {
            // Out of time: a later item is left for the next request. Not the first one (the next request would run out of
            // time on it again, for ever): it is marked failed instead, for "Retry" to try again later.
            if ($e instanceof DeadlineReached && $attempted > 1) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $msg = $e instanceof DeadlineReached ? 'MusicBrainz answered too slowly (time limit of the request reached); try again later' : substr($e->getMessage(), 0, 1000);
            $db->prepare('UPDATE artists SET mbid=?, last_error=? WHERE id=?')->execute(['', $msg, $aid]);
            $failed++;
            $lines[] = ['level' => 'error', 'label' => $name, 'text' => ': ' . $msg];
        }

        $cursor = $aid;
    }

    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'review' => $review, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** @return list<string> the individual artists of a combined credit ("A & B"), or [] when it does not look combined */
function artist_credit_parts(string $credit): array
{
    return \App\Services\ArtistCredits::parts($credit);
}

/* ---- Unmatched artists: a second, looser search for the artists that Artist MBIDs could not find ---- */

const ARTIST_NO_MATCH = 'No MusicBrainz match found';

/** An artist name for loose comparisons: release_loose_key without a leading "The". */
function artist_loose_name(string $name): string
{
    return preg_replace('~^the ~', '', release_loose_key($name)) ?? '';
}

/** How alike two artist names are, from 0 to 1: 1 when they are the same once spaces, punctuation, case, accents and "The" are ignored. */
function artist_name_similarity(string $a, string $b): float
{
    $a = str_replace(' ', '', artist_loose_name($a));
    $b = str_replace(' ', '', artist_loose_name($b));
    if ($a === '' || $b === '') return 0.0;
    if ($a === $b) return 1.0;

    return max(0.0, 1 - levenshtein($a, $b) / max(strlen($a), strlen($b)));
}

/**
 * The looser artist search, in one request: the name as written, cleaned ("&" read as "and", punctuation dropped), without
 * "The", and without spaces ("Danger Doom" for "DANGERDOOM"), each as a name and as an alias, the sort name, and every word
 * approximate (70 % alike).
 */
function artist_loose_query(string $name): string
{
    $escape = static fn(string $s): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $s);
    $forms = array_values(array_unique(array_filter([trim($name), release_loose_key($name), artist_loose_name($name), str_replace(' ', '', artist_loose_name($name))])));
    $clauses = [];
    foreach ($forms as $f) {
        $clauses[] = 'artist:"' . $escape($f) . '"';
        $clauses[] = 'alias:"' . $escape($f) . '"';
    }
    $clauses[] = 'sortname:"' . $escape(trim($name)) . '"';
    foreach (['artist', 'alias'] as $field) {
        $fz = str_replace('~0.8', '~0.7', mb_fuzzy_field($field, $name));
        if ($fz !== '') $clauses[] = '(' . $fz . ')';
    }

    return implode(' OR ', $clauses);
}

/**
 * Titles that show who an artist is: its most played tracks and releases, without bracketed additions ("(Instrumental)") and
 * generic release titles. Keys are the loose forms the MusicBrainz titles are compared by.
 * @return array{tracks:array<string,string>,releases:array<string,string>} loose key => title
 */
function artist_known_titles(PDO $db, int $artistId, string $name): array
{
    $strip = static fn(string $t): string => trim(preg_replace('~\s*[\(\[][^\)\]]*[\)\]]~u', '', $t) ?? $t);
    $out = ['tracks' => [], 'releases' => []];
    $q = $db->prepare('SELECT t.name FROM listens l JOIN tracks t ON t.id = l.track_id WHERE l.artist_id = ? GROUP BY t.id ORDER BY COUNT(*) DESC LIMIT 20');
    $q->execute([$artistId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $t = $strip((string)$t);
        $k = release_loose_key($t);
        if (mb_strlen($k, 'UTF-8') >= 3 && !isset($out['tracks'][$k]) && count($out['tracks']) < 8) $out['tracks'][$k] = $t;
    }
    $q = $db->prepare('SELECT r.title FROM listens l JOIN releases r ON r.id = l.release_id WHERE l.artist_id = ? AND r.title IS NOT NULL GROUP BY r.id ORDER BY COUNT(*) DESC LIMIT 10');
    $q->execute([$artistId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $t = release_title_clean((string)$t);
        if (release_title_generic($t, $name)) continue;
        $k = release_loose_key($t);
        if ($k !== '' && !isset($out['releases'][$k]) && count($out['releases']) < 4) $out['releases'][$k] = $t;
    }

    return $out;
}

/**
 * Who MusicBrainz credits the titles to: one recording search for the tracks and releases (artist_known_titles) by an artist
 * named roughly like this one. For each credited MusicBrainz artist: its name, how alike it is, and which of the titles it has.
 * @return array<string,array{mbid:string,name:string,disambiguation:string,similar:float,titles:array<string,bool>}>
 */
function artist_title_evidence(string $name, array $titles): array
{
    if ($titles['tracks'] === [] && $titles['releases'] === []) return [];
    $escape = static fn(string $s): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $s);
    $t = [];
    foreach ($titles['tracks'] as $title) $t[] = 'recording:"' . $escape($title) . '"';
    foreach ($titles['releases'] as $title) $t[] = 'release:"' . $escape($title) . '"';
    $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $compact = str_replace(' ', '', artist_loose_name($name));
    if (count($words) > 1 && $compact !== '') $words[] = $compact;
    $words = array_map(static fn(string $w): string => mb_strlen($w, 'UTF-8') >= 4 ? $w . '~0.7' : $w, array_slice(array_unique($words), 0, 12));
    if ($words === []) return [];
    $a = '(' . implode(' OR ', $words) . ')';

    $r = mb_get('https://musicbrainz.org/ws/2/recording/?query=' . rawurlencode('(' . implode(' OR ', $t) . ') AND (artistname:' . $a . ' OR creditname:' . $a . ')') . '&fmt=json&limit=100');
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);

    $strip = static fn(string $s): string => release_loose_key(trim(preg_replace('~\s*[\(\[][^\)\]]*[\)\]]~u', '', $s) ?? $s));
    $out = [];
    foreach ((is_array($data['recordings'] ?? null) ? $data['recordings'] : []) as $rec) {
        if (!is_array($rec)) continue;
        $have = [];
        $k = $strip((string)($rec['title'] ?? ''));
        if (isset($titles['tracks'][$k])) $have['t:' . $k] = true;
        foreach ((is_array($rec['releases'] ?? null) ? $rec['releases'] : []) as $rel) {
            $k = release_loose_key(release_title_clean((string)($rel['title'] ?? '')));
            if (isset($titles['releases'][$k])) $have['r:' . $k] = true;
        }
        if ($have === []) continue;
        foreach ((is_array($rec['artist-credit'] ?? null) ? $rec['artist-credit'] : []) as $ac) {
            $id = is_array($ac) ? (string)($ac['artist']['id'] ?? '') : '';
            if (!preg_match('/^[a-f0-9-]{36}$/', $id)) continue;
            $sim = max(artist_name_similarity($name, (string)($ac['artist']['name'] ?? '')), artist_name_similarity($name, (string)($ac['name'] ?? '')));
            $out[$id] ??= ['mbid' => $id, 'name' => (string)($ac['artist']['name'] ?? ''), 'disambiguation' => (string)($ac['artist']['disambiguation'] ?? ''), 'similar' => 0.0, 'titles' => []];
            $out[$id]['similar'] = max($out[$id]['similar'], $sim);
            $out[$id]['titles'] += $have;
        }
    }

    return $out;
}

/**
 * The looser artist lookup (one request, two when the name is not enough).
 *   1. artist_loose_query: exactly one artist (name or alias) that is the same name once spaces, punctuation, accents and "The"
 *      are ignored is taken.
 *   2. Otherwise artist_title_evidence: exactly one credited artist with the played titles is taken when its name is close (80 %
 *      alike) and has 2 of them, roughly alike (60 %) with 3, or a same name from step 1 with 1.
 *   3. Otherwise the same names, the artists credited with a title and the close names (80 %) are offered for review.
 * $artistId (when not 0) is the library artist: MusicBrainz artists that another library artist already has are left out of the
 * review list, and a sure one that is taken comes back as 'taken' (the two are the same artist: a merge, not an MBID).
 * @return array{mbid:?string,candidates:list<array>,note:string,taken?:int}
 */
function artist_loose_lookup(PDO $db, string $name, array $titles, int $artistId = 0): array
{
    $data = artist_search_get('https://musicbrainz.org/ws/2/artist/?query=' . rawurlencode(artist_loose_query($name)) . '&fmt=json&limit=25');
    $rows = [];
    foreach ((is_array($data['artists'] ?? null) ? $data['artists'] : []) as $c) {
        if (!is_array($c) || !is_string($c['id'] ?? null) || !preg_match('/^[a-f0-9-]{36}$/', $c['id'])) continue;
        $sim = artist_name_similarity($name, (string)($c['name'] ?? ''));
        $as = '';
        foreach ((is_array($c['aliases'] ?? null) ? $c['aliases'] : []) as $al) {
            $s = is_array($al) ? artist_name_similarity($name, (string)($al['name'] ?? '')) : 0.0;
            if ($s > $sim) { $sim = $s; $as = (string)$al['name']; }
        }
        $life = is_array($c['life-span'] ?? null) ? $c['life-span'] : [];
        $rows[$c['id']] = [
            'mbid' => $c['id'], 'name' => (string)($c['name'] ?? ''), 'disambiguation' => (string)($c['disambiguation'] ?? ''),
            'type' => (string)($c['type'] ?? ''), 'country' => (string)($c['country'] ?? ''), 'begin' => substr((string)($life['begin'] ?? ''), 0, 4),
            'score' => (int)round($sim * 100), 'exact' => $sim >= 1.0, 'similar' => $sim, 'alias' => $as, 'titles' => 0,
        ];
    }
    $same = array_filter($rows, static fn(array $c): bool => $c['exact']);

    $pick = null;
    $note = '';
    if (count($same) === 1) {
        $pick = reset($same);
        $note = $pick['alias'] !== '' ? 'alias “' . $pick['alias'] . '” of ' . $pick['name'] : ($pick['name'] !== $name ? 'written “' . $pick['name'] . '” on MusicBrainz' : '');
    } else {
        $evidence = artist_title_evidence($name, $titles);
        $strong = array_filter($evidence, static function (array $e) use ($same): bool {
            $n = count($e['titles']);
            return ($e['similar'] >= 0.8 && $n >= 2) || ($e['similar'] >= 0.6 && $n >= 3) || (($e['similar'] >= 1.0 || isset($same[$e['mbid']])) && $n >= 1);
        });
        foreach ($evidence as $id => $e) {
            if ($e['similar'] < 0.5) continue;
            $rows[$id] = ($rows[$id] ?? ['mbid' => $id, 'name' => $e['name'], 'disambiguation' => $e['disambiguation'], 'type' => '', 'country' => '', 'begin' => '',
                'score' => (int)round($e['similar'] * 100), 'exact' => $e['similar'] >= 1.0, 'similar' => $e['similar'], 'alias' => '']);
            $rows[$id]['titles'] = count($e['titles']);
        }
        if (count($strong) === 1) {
            $pick = $rows[array_key_first($strong)];
            $n = $pick['titles'];
            $note = $n . ' of the played titles credited to ' . ($pick['name'] !== $name ? '“' . $pick['name'] . '”' : 'it') . ' on MusicBrainz';
        }
    }

    $heldBy = static function (string $mbid) use ($db, $artistId): ?int {
        if ($artistId === 0) return null;
        $q = $db->prepare('SELECT id FROM artists WHERE mbid = ? AND id <> ? LIMIT 1');
        $q->execute([$mbid, $artistId]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    };
    if ($pick !== null) {
        if ($artistId === 0) return ['mbid' => $pick['mbid'], 'candidates' => [], 'note' => $note];
        $holder = \App\Services\Merger::freeMbid($db, $pick['mbid'], $artistId);   // left-over rows give the MBID up
        if ($holder === null) return ['mbid' => $pick['mbid'], 'candidates' => [], 'note' => $note];
        return ['mbid' => null, 'candidates' => [], 'note' => '', 'taken' => $holder];
    }

    $cands = array_values(array_filter($rows, static fn(array $c): bool => ($c['exact'] || $c['titles'] > 0 || $c['similar'] >= 0.8) && $heldBy($c['mbid']) === null));
    usort($cands, static fn(array $x, array $y): int => ($y['titles'] <=> $x['titles']) ?: ($y['similar'] <=> $x['similar']));
    $cands = array_map(static fn(array $c): array => array_diff_key($c, ['similar' => 1, 'alias' => 1, 'titles' => 1]), array_slice($cands, 0, 5));

    return ['mbid' => null, 'candidates' => $cands, 'note' => $cands ? count($cands) . ' possible matches' : 'no match'];
}

/** Artists waiting for the looser search: looked up by Artist MBIDs without a result, nothing to review, not tried by this job yet. */
function artist_retry_pending_sql(PDO $db, string $select = 'a.id, a.name, a.last_error'): string {
    return "SELECT {$select} FROM artists a
            WHERE a.mbid = '' AND a.last_error IS NOT NULL AND a.deep_looked_up_at IS NULL AND a.mbid_locked = 0
              AND NOT EXISTS (SELECT 1 FROM artist_candidates c WHERE c.artist_id = a.id)
              AND NOT EXISTS (SELECT 1 FROM artist_credit_candidates cc WHERE cc.artist_id = a.id)
              AND " . \App\Services\Merger::notHiddenSql($db, 'a.id') . " AND a.id > ? ORDER BY a.id LIMIT ?";
}

function artist_retry_stats(PDO $db): array {
    $r = $db->query("SELECT
        SUM(CASE WHEN mbid = '' AND last_error IS NOT NULL AND deep_looked_up_at IS NULL AND mbid_locked = 0 AND NOT has_cands THEN 1 ELSE 0 END),
        SUM(CASE WHEN deep_looked_up_at IS NOT NULL AND last_error IS NULL AND (mbid <> '' OR has_credits) THEN 1 ELSE 0 END),
        SUM(CASE WHEN deep_looked_up_at IS NOT NULL AND mbid = '' AND has_cands THEN 1 ELSE 0 END),
        SUM(CASE WHEN deep_looked_up_at IS NOT NULL AND mbid = '' AND last_error IS NOT NULL AND NOT has_cands THEN 1 ELSE 0 END)
        FROM (SELECT a.*, (EXISTS (SELECT 1 FROM artist_candidates c WHERE c.artist_id = a.id)
                           OR EXISTS (SELECT 1 FROM artist_credit_candidates cc WHERE cc.artist_id = a.id)) AS has_cands,
                          EXISTS (SELECT 1 FROM artist_credits k WHERE k.artist_id = a.id) AS has_credits
              FROM artists a WHERE " . \App\Services\Merger::notHiddenSql($db, 'a.id') . ")")->fetch(PDO::FETCH_NUM);

    return ['pending' => (int)$r[0], 'found' => (int)$r[1], 'review' => (int)$r[2], 'not_found' => (int)$r[3]];
}

/**
 * One chunk of the Unmatched artists job: artist_loose_lookup for each artist, or, for a combined credit ("A & B"), for each
 * credited artist still unknown. Every artist handled is marked (deep_looked_up_at), found or not.
 * @param list<array{id:mixed,name:mixed,last_error:mixed}> $artists
 * @return array{lines:array,ok:int,failed:int,review:int,backoff:bool,cursor:?int}
 */
function artist_retry_batch(PDO $db, array $artists): array {
    $lines = []; $ok = 0; $failed = 0; $review = 0; $attempted = 0; $backoff = false; $cursor = null;
    $mark = $db->prepare('UPDATE artists SET deep_looked_up_at=? WHERE id=?');
    foreach ($artists as $a) {
        if ($attempted > 0 && batch_elapsed() > batch_limits()['budget']) break;
        $attempted++;
        $aid = (int)$a['id'];
        $name = (string)$a['name'];
        $href = purl('/artist/' . $aid . slug_tail($name));
        try {
            $titles = artist_known_titles($db, $aid, $name);
            $credits = \App\Services\ArtistCredits::forArtist($db, $aid);
            if ($credits !== []) {
                // A combined credit: each credited artist still unknown (and not marked "no MBID" by hand) on its own.
                $found = [];
                foreach ($credits as $row) {
                    if (!empty($row['mbid']) || !empty($row['locked'])) continue;
                    $pos = (int)$row['position'];
                    $m = artist_loose_lookup($db, (string)$row['name'], $titles);
                    if ($m['mbid'] !== null) { \App\Services\ArtistCredits::setMbid($db, $aid, $pos, $m['mbid']); $found[] = $row['name']; }
                    elseif ($m['candidates']) \App\Services\ArtistCredits::saveCandidates($db, $aid, $pos, $m['candidates']);
                    else \App\Services\ArtistCredits::setError($db, $aid, $pos, ARTIST_NO_MATCH . ', also with a looser search');
                }
                \App\Services\ArtistCredits::refreshStatus($db, $aid);
                $mark->execute([time(), $aid]);
                $q = $db->prepare('SELECT last_error FROM artists WHERE id=?');
                $q->execute([$aid]);
                $msg = (string)$q->fetchColumn();
                $q->closeCursor();
                if ($msg === '') { $ok++; $lines[] = ['level' => 'ok', 'label' => $name, 'href' => $href, 'text' => ' (found: ' . implode(', ', $found) . ')']; }
                elseif (str_starts_with($msg, 'Needs review')) { $review++; $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.']; }
                else { $failed++; $lines[] = ['level' => 'error', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . ($found ? ' (found: ' . implode(', ', $found) . ')' : '')]; }
            } else {
                $m = artist_loose_lookup($db, $name, $titles, $aid);
                if ($m['mbid'] !== null) {
                    $db->prepare('UPDATE artists SET mbid=?, last_error=NULL, deep_looked_up_at=? WHERE id=?')->execute([$m['mbid'], time(), $aid]);
                    $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
                    $ok++;
                    $lines[] = ['level' => 'ok', 'label' => $name, 'href' => 'https://musicbrainz.org/artist/' . $m['mbid'], 'text' => $m['note'] !== '' ? ' (' . $m['note'] . ')' : ''];
                } elseif (isset($m['taken'])) {
                    $q = $db->prepare('SELECT name FROM artists WHERE id=?');
                    $q->execute([$m['taken']]);
                    $holder = (string)$q->fetchColumn();
                    $q->closeCursor();
                    $msg = 'Same MusicBrainz artist as “' . $holder . '” (#' . $m['taken'] . '), already in your library: merge the two artists';
                    $db->prepare('UPDATE artists SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $aid]);
                    $failed++;
                    $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.'];
                } elseif ($m['candidates']) {
                    artist_save_candidates($db, $aid, $m['candidates']);
                    $msg = 'Needs review: ' . count($m['candidates']) . ' possible MusicBrainz matches (looser search), pick one on the artist page';
                    $db->prepare('UPDATE artists SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $aid]);
                    $review++;
                    $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.'];
                } else {
                    $msg = ARTIST_NO_MATCH . ', also with a looser search';
                    $db->prepare('UPDATE artists SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $aid]);
                    $failed++;
                    $lines[] = ['level' => 'error', 'label' => $name, 'text' => ': ' . $msg];
                }
            }
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; "' . $name . '" was not counted as a failure.'];
            break;
        } catch (Throwable $e) {
            // Out of time on a later artist: left for the next request. On the first one it is marked, as in artist_run_batch.
            if ($e instanceof DeadlineReached && $attempted > 1) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $msg = $e instanceof DeadlineReached ? 'MusicBrainz answered too slowly (time limit of the request reached); try again later' : substr($e->getMessage(), 0, 1000);
            $db->prepare('UPDATE artists SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $aid]);
            $failed++;
            $lines[] = ['level' => 'error', 'label' => $name, 'text' => ': ' . $msg];
        }
        $cursor = $aid;
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'review' => $review, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** A bare MBID or a pasted MusicBrainz link (https://musicbrainz.org/<entity>/<mbid>, optionally with a sub-page) => the MBID, or ''. */
function mbid_from_input(string $input, string $entity): string
{
    $input = strtolower(trim($input));

    if (preg_match('/^[a-f0-9-]{36}$/', $input)) {
        return $input;
    }

    $pattern = '~^https?://(?:[a-z0-9-]+\.)?musicbrainz\.org/' . preg_quote($entity, '~') . '/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:[/?#]|$)~';

    return preg_match($pattern, $input, $m) === 1 ? $m[1] : '';
}

/** MusicBrainz artist MBIDs of a release's artist: its own MBID, or those of every artist of a combined credit. */
function release_artist_mbids(PDO $db, int $artistId): array
{
    if ($artistId <= 0) {
        return [];
    }

    $q = $db->prepare('SELECT mbid FROM artists WHERE id = ?');
    $q->execute([$artistId]);
    $mbid = strtolower(trim((string)$q->fetchColumn()));
    if (preg_match('/^[a-f0-9-]{36}$/', $mbid)) {
        return [$mbid];
    }

    return \App\Services\ArtistCredits::mbids($db, $artistId);
}

/**
 * A release title without what scrobblers add and MusicBrainz titles do not have: "(CD 1)", "[Disc 2]", "(Deluxe Edition)",
 * "(Remastered 2011)", "(Expanded)", "- EP", "- Single"… Brackets whose content is something else ("(What's the Story) Morning
 * Glory?") are kept. Returns the title unchanged when nothing would be left.
 */
function release_title_clean(string $title): string
{
    $words = 'cd|dis[ck]|disque|vol(?:ume)?\.?\s*\d|deluxe|edition|édition|remaster(?:ed)?|remastered|expanded|anniversary|bonus|reissue|re-issue'
        . '|explicit|clean|mono|stereo|special|collector|limited|super|version|ep|single|lp|digital|import|japan(?:ese)?|\d{4}\s*remaster';
    $t = preg_replace('~\s*[\(\[][^\)\]]*\b(?:' . $words . ')\b[^\)\]]*[\)\]]~iu', '', $title) ?? $title;
    $t = preg_replace('~\s*[-–—:]\s*(?:ep|single|lp|(?:\d{4}\s+)?remaster(?:ed)?(?:\s+\d{4})?|deluxe(?:\s+edition)?|cd\s*\d+|dis[ck]\s*\d+)\s*$~iu', '', $t) ?? $t;
    $t = trim(preg_replace('~\s{2,}~', ' ', $t) ?? $t);

    return $t !== '' ? $t : $title;
}

/**
 * The release search, in one MusicBrainz request: every form of the title (as scrobbled, approximate, the loose forms of
 * release_loose_keys, a cut-off title as a prefix) OR'ed, AND the artist (MBIDs, name, or every credited artist of a combined
 * credit, each as its own clause: MusicBrainz indexes credited artists separately, so one phrase holding both names matches
 * nothing) OR'ed. Up to 100 results, judged here.
 */
function release_combined_query(string $title, string $artist, array $artistMbids): string
{
    $escape = static fn(string $s): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $s);
    $words = static fn(string $key): array => array_slice(explode(' ', $key), 0, 12);

    $titles = ['release:"' . $escape($title) . '"'];
    $spaced = trim(preg_replace('~\s*/\s*~u', ' / ', $title) ?? $title);   // "A/B" is indexed as one word: "A / B" is what MusicBrainz writes
    if ($spaced !== $title) $titles[] = 'release:"' . $escape($spaced) . '"';
    if (($f = mb_fuzzy_field('release', release_title_clean($title))) !== '') $titles[] = $f;
    foreach (release_loose_keys($title, $artist, true) as $key) {
        $titles[] = 'release:(' . implode(' AND ', $words($key)) . ')';
    }
    $stripped = release_stripped_key($title, $artist, true);
    if (mb_strlen($stripped, 'UTF-8') >= 20) {
        $w = $words($stripped);
        if (mb_strlen((string)end($w), 'UTF-8') >= 2) {
            $w[count($w) - 1] .= '*';   // "…wasteland blu" finds "…Wasteland Blues"
            $titles[] = 'release:(' . implode(' AND ', $w) . ')';
        }
    }

    $artists = [];
    if ($artistMbids !== []) $artists[] = '(' . implode(' AND ', array_map(static fn(string $m): string => 'arid:' . $m, $artistMbids)) . ')';
    if (trim($artist) !== '') $artists[] = 'artist:"' . $escape($artist) . '"';
    $parts = \App\Services\ArtistCredits::parts($artist);
    if ($parts !== []) $artists[] = '(' . implode(' AND ', array_map(static fn(string $p): string => 'artist:"' . $escape($p) . '"', $parts)) . ')';

    $query = '(' . implode(' OR ', array_unique($titles)) . ')';

    return $artists === [] ? $query : $query . ' AND (' . implode(' OR ', $artists) . ')';
}

/**
 * Search MusicBrainz for a release. One request (release_combined_query), whose results are judged in the order the separate
 * searches used to be made, so the most precise rule wins:
 *   1. the titles a search for the exact title finds, with the right artists: exactly one is taken, several are for review;
 *   2. a sure match by the loose rules (release_loose_match: "s/t", format words, splits, cut-off titles);
 *   3. the approximate rules: the cleaned title, exactly, with the right artists; else the results that credit one of them,
 *      for review.
 * Only when nothing at all came back, a second request searches the title alone (compilations scrobbled under one of their
 * artists): never taken by itself, for review.
 *
 * @return array{mbid:?string,candidates:list<array>,note:string}
 */
function release_lookup(string $title, string $artist, array $artistMbids = []): array
{
    $result = ['mbid' => null, 'candidates' => [], 'note' => 'no search results'];
    $r = mb_get('https://musicbrainz.org/ws/2/release/?query=' . rawurlencode(release_combined_query($title, $artist, $artistMbids)) . '&fmt=json&limit=100');
    if ($r['body'] === false || $r['status'] !== 200) {
        throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    }
    $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
    $all = is_array($data['releases'] ?? null) ? array_values(array_filter($data['releases'], 'is_array')) : [];

    if ($all !== []) {
        // 1. What a phrase search for the title finds: its words, in that order, in the release title.
        $key = ' ' . release_loose_key($title) . ' ';
        $phrase = array_values(array_filter($all, static fn(array $c): bool => trim($key) !== '' && str_contains(' ' . release_loose_key((string)($c['title'] ?? '')) . ' ', $key)));
        $result = release_match($title, $artist, ['releases' => $phrase], $artistMbids !== [] ? $artistMbids : false);
        if ($result['mbid'] !== null) return $result;
        if ($result['candidates']) {
            // Only close titles ("Murphy's Law/Back with a Bong!" for "Murphy's Law / Back With a Bong!"): the loose rules may be sure
            // of one, among the releases credited to the artist's own MBID.
            $own = $artistMbids === [] ? [] : array_values(array_filter($all, static fn(array $c): bool
                => array_intersect($artistMbids, array_map(static fn($ac): string => (string)($ac['artist']['id'] ?? ''), (array)($c['artist-credit'] ?? []))) !== []));
            $loose = $own === [] ? null : release_loose_match($title, $artist, $own);
            return $loose !== null && $loose['mbid'] !== null ? $loose : $result;
        }

        // 2. The loose rules: only a sure match here; several sure ones (editions) come after a sure one of the approximate rules.
        $loose = release_loose_match($title, $artist, $all);
        if ($loose['mbid'] !== null) return $loose;

        // 3. The approximate rules.
        $result = release_match(release_title_clean($title), $artist, ['releases' => $all], $artistMbids !== [] ? $artistMbids : false, false, true);
        $result['fuzzy'] = true;
        if ($result['mbid'] !== null) return $result;
        if (count($loose['sure']) > 1) return $loose;
        if ($result['candidates']) return $result;
        if ($loose['candidates']) return $loose + ['fuzzy' => true];
    }

    // Nothing: often a compilation scrobbled under the artist of the track ("70s Hits Vol 4" by one of its singers), which the
    // artist rules out. Last try: the title alone, without any bracketed part and only the first side of an "A / B" single.
    // Never taken by itself (the artists differ): the results are offered for review, where it can then be marked Various Artists.
    if (($url = release_title_only_url($title)) !== '') {
        $r = mb_get($url);
        if ($r['body'] === false || $r['status'] !== 200) {
            throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
        }
        $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
        $result = release_match(release_title_bare($title), $artist, is_array($data) ? $data : [], false, true);
        $result['fuzzy'] = true;
    }

    return $result;
}

/** The title for a title-only search: cleaned, without any bracketed part, and only the first side of an "A / B" single. */
function release_title_bare(string $title): string
{
    $t = trim(preg_replace('~\s*[\(\[][^\)\]]*[\)\]]~u', '', release_title_clean($title)) ?? '');
    $t = trim(explode(' / ', $t)[0]);

    return $t !== '' ? $t : release_title_clean($title);
}

/** Title-only approximate release search, for titles of at least two words (a bare "Demo" would match thousands). */
function release_title_only_url(string $title): string
{
    $bare = release_title_bare($title);
    $words = preg_split('/[^\p{L}\p{N}]+/u', $bare, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) < 2) return '';

    return 'https://musicbrainz.org/ws/2/release/?query=' . rawurlencode(mb_fuzzy_field('release', $bare)) . '&fmt=json&limit=10';
}

/**
 * Cover for the track that is playing right now, when its release is not in the library yet and the scrobble carries no MBID:
 * search MusicBrainz once per artist + release, remember the answer, and queue the cover download.
 *
 * The result is only used to display the Now Playing card. The release's real MBID is still chosen later by the release
 * lookup and its "pick one" list, so a wrong guess here never ends up stored on a release.
 *
 * @return bool true when a cover/metadata job was queued
 */
function now_playing_lookup(PDO $db): bool
{
    $queuedJob = false;

    $q = $db->prepare(
        "SELECT user_id, artist_name, release_name, metadata_json
         FROM playing_now
         WHERE updated_at > ? AND release_name IS NOT NULL AND release_name <> ''"
    );
    $q->execute([time() - 900]);

    foreach ($q->fetchAll() as $row) {
        $uid = (int)$row['user_id'];
        $artist = (string)$row['artist_name'];
        $title = (string)$row['release_name'];
        $meta = json_decode((string)$row['metadata_json'], true) ?: [];

        // Already has a cover: the release is in the library, or the scrobbled MBID has its cover cached.
        if (\App\Services\Library::artworkUrlForNames($db, $uid, $artist, $title, $meta) !== null) {
            continue;
        }

        // The scrobble carries a release MBID: its metadata job is already queued, no search needed.
        if (\App\Services\Library::releaseMbidFrom($meta) !== '') {
            continue;
        }

        $artistKey = \App\Services\Library::lookupKey($artist);
        $titleKey = \App\Services\Library::lookupKey($title);

        $seen = $db->prepare('SELECT 1 FROM release_lookup_cache WHERE artist_key=? AND title_key=?');
        $seen->execute([$artistKey, $titleKey]);
        if ($seen->fetchColumn()) {
            continue;   // searched before: the job (if any) is queued or done
        }

        try {
            $match = release_lookup($title, $artist, release_artist_mbids($db, (int)\App\Services\Library::artistIdForName($db, $uid, $artist)));
            $mbid = (string)($match['mbid'] ?? ($match['candidates'][0]['mbid'] ?? ''));
        } catch (UpstreamThrottled $e) {
            batch_cooldown_set(120);
            break;
        } catch (DeadlineReached $e) {
            break;
        } catch (Throwable $e) {
            // Not remembered, so a later scrobble tries again.
            error_log('earlog now playing lookup: ' . get_class($e) . ': ' . $e->getMessage());
            continue;
        }

        $db->prepare('INSERT OR REPLACE INTO release_lookup_cache (artist_key, title_key, mbid, looked_up_at) VALUES (?,?,?,?)')
            ->execute([$artistKey, $titleKey, $mbid, time()]);

        if ($mbid !== '') {
            $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)')->execute([$mbid]);
            $queuedJob = true;
        }

        break;   // one MusicBrainz search per tick keeps the background step short
    }

    return $queuedJob;
}

/**
 * Background work after a scrobble: look up new artists and pending release metadata without anyone pressing a button.
 * Runs after the response has been sent, takes the shared worker lock (skips if a worker is already running),
 * and stays well inside a few seconds. Failures are stored on the rows (last_error) exactly like the manual workers.
 */
function auto_metadata_tick(PDO $db): void {
    batch_limits(['budget' => 6.0, 'hard' => 15.0]);
    @set_time_limit(30);
    batch_started();
    $q = $db->prepare("SELECT 1 FROM metadata_jobs WHERE status='pending' AND available_at <= ? LIMIT 1");
    $q->execute([time()]);
    $hasJobs = (bool)$q->fetchColumn();
    // Closed before writing: a half-read query keeps an old snapshot of the database, and once anyone else writes meanwhile (a
    // scrobble, a job), the next write fails at once with "database is locked". The same for every read below.
    $q->closeCursor();
    $hasArtists = (bool)$db->query('SELECT 1 FROM artists WHERE mbid IS NULL AND ' . \App\Services\Merger::notHiddenSql($db, 'id') . ' LIMIT 1')->fetchColumn();
    $q = $db->prepare(release_pending_sql('ASC'));
    $q->bindValue(1, 1, PDO::PARAM_INT);
    $q->execute();
    $hasReleases = (bool)$q->fetch();
    $q->closeCursor();

    $q = $db->prepare("SELECT 1 FROM playing_now WHERE updated_at > ? AND release_name IS NOT NULL AND release_name <> '' LIMIT 1");
    $q->execute([time() - 900]);
    $hasNow = (bool)$q->fetchColumn();
    $q->closeCursor();

    $q = $db->prepare(label_logo_pending_sql() . ' LIMIT 1');
    $q->execute([0]);
    $hasLogos = (bool)$q->fetch();   // label logos never looked for: last, a few at a time
    $q->closeCursor();

    $hasCommons = false;   // artist pictures from Wikimedia Commons, when artist images are on: after the logos, a few at a time
    if (\App\Services\ArtistImages::settings($db)['enabled']) {
        $q = $db->prepare(artist_commons_pending_sql($db) . ' LIMIT 1');
        $q->execute([0]);
        $hasCommons = (bool)$q->fetch();
        $q->closeCursor();
    }

    if (!$hasJobs && !$hasArtists && !$hasReleases && !$hasNow && !$hasLogos && !$hasCommons) return;
    if (!batch_lock()) return;                 // a worker (button or another scrobble) is already running
    if (batch_cooldown_active()) return;       // MusicBrainz asked us to slow down a moment ago

    // The track playing right now comes first: its cover should show up while it is still playing.
    if ($hasNow && now_playing_lookup($db)) {
        $hasJobs = true;
    }

    if ($hasJobs) {
        $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status='pending' AND available_at <= ? ORDER BY rowid LIMIT 3");
        $q->execute([time()]);
        $res = metadata_run_batch($db, $q->fetchAll(), \App\Config::storage() . '/artwork');
        if ($res['backoff']) { batch_cooldown_set(120); return; }
    }
    if ($hasArtists && batch_elapsed() < batch_limits()['budget'] - 1.5) {
        // Newest first, so the artist you just scrobbled is looked up before any old backlog.
        $artists = $db->query('SELECT id, name FROM artists WHERE mbid IS NULL AND ' . \App\Services\Merger::notHiddenSql($db, 'id') . ' ORDER BY id DESC LIMIT 6')->fetchAll();
        $res = artist_run_batch($db, $artists);
        if ($res['backoff']) { batch_cooldown_set(120); return; }
    }
    if ($hasReleases && batch_elapsed() < batch_limits()['budget'] - 1.5) {
        $q = $db->prepare(release_pending_sql('DESC'));
        $q->bindValue(1, 3, PDO::PARAM_INT);
        $q->execute();
        $res = release_run_batch($db, $q->fetchAll());
        if ($res['backoff']) { batch_cooldown_set(120); return; }
        // MBIDs just found queued their cover jobs: fetch them now if time is left, else they would wait for the next scrobble.
        if ($res['ok'] > 0 && batch_elapsed() < batch_limits()['budget'] - 1.5) {
            $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status='pending' AND available_at <= ? ORDER BY rowid DESC LIMIT ?");
            $q->bindValue(1, time(), PDO::PARAM_INT);
            $q->bindValue(2, $res['ok'], PDO::PARAM_INT);
            $q->execute();
            if (metadata_run_batch($db, $q->fetchAll(), \App\Config::storage() . '/artwork')['backoff']) batch_cooldown_set(120);
        }
    }
    if ($hasLogos && batch_elapsed() < batch_limits()['budget'] - 1.5) {
        $q = $db->prepare(label_logo_pending_sql() . ' LIMIT 3');
        $q->execute([0]);
        if (label_logo_run_batch($db, $q->fetchAll())['backoff']) { batch_cooldown_set(120); return; }
    }
    if ($hasCommons && batch_elapsed() < batch_limits()['budget'] - 1.5) {
        $q = $db->prepare(artist_commons_pending_sql($db) . ' LIMIT 3');
        $q->execute([0]);
        if (artist_commons_run_batch($db, $q->fetchAll())['backoff']) batch_cooldown_set(120);
    }
}

/**
 * Fetch the details and cover of up to $max releases waiting for them (newest first), from inside a MusicBrainz job's chunk, which
 * already holds the worker lock. Without this, a long job (Release MBIDs, Artist MBIDs...) keeps the lock from chunk to chunk and
 * the background step after a scrobble, which skips when the lock is taken, never reaches them: a release whose MBID the job just
 * found would say "Fetching details and cover" until the job ends.
 */
function metadata_jobs_interleave(PDO $db, int $max = 2): void {
    $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status='pending' AND available_at <= ? ORDER BY rowid DESC LIMIT ?");
    $q->bindValue(1, time(), PDO::PARAM_INT);
    $q->bindValue(2, $max, PDO::PARAM_INT);
    $q->execute();
    $jobs = $q->fetchAll();
    $q->closeCursor();
    if ($jobs === []) return;
    try {
        metadata_run_batch($db, $jobs, \App\Config::storage() . '/artwork');   // failures are stored on the jobs (retried later)
    } catch (Throwable $e) {
        error_log('earlog metadata interleave: ' . get_class($e) . ': ' . $e->getMessage());
    }
}

/**
 * Run $work once the response has been sent: the browser gets its answer (or redirect) at once, and the session is released first
 * so the person's other requests do not wait for the work.
 */
function after_response(callable $work, string $label): void {
    $canFinish = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    if (!$canFinish) ob_start();   // lets us send Content-Length + "Connection: close" before the work starts
    register_shutdown_function(static function () use ($work, $canFinish, $label): void {
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            if (ob_get_level() > 0 && !headers_sent()) { header('Content-Length: ' . ob_get_length()); header('Connection: close'); }
            while (ob_get_level() > 0) ob_end_flush();
            flush();
        }
        try {
            $work();
        } catch (Throwable $e) {
            error_log('earlog ' . $label . ': ' . get_class($e) . ': ' . $e->getMessage());
        }
    });
}

/** Call right before answering a scrobble: the work runs after the response is on its way (set EARLOG_AUTO_METADATA=0 to disable). */
function auto_metadata_schedule(): void {
    if (\App\Config::env('AUTO_METADATA') === '0') return;
    after_response(static function (): void {
        if (\App\Services\ImportGate::busy()) return;   // an import has priority: the next scrobble after it catches up
        // A connection of its own: the request's connection may still hold half-read queries (an old snapshot) and could not write.
        $db = \App\Database\Database::open();
        @file_put_contents(auto_metadata_stamp_file(), (string)json_encode(['at' => time()]), LOCK_EX);   // shown in Settings › Metadata
        try {
            auto_metadata_tick($db);
        } finally {
            try {
                auto_artist_picture_tick($db);   // Deezer, not MusicBrainz: runs even when the MusicBrainz part had nothing to do or failed
            } finally {
                \App\Shards::migrate(2.0, 500);   // files from before the subfolder layout, a few hundred per scrobble (nothing once done)
            }
        }
    }, 'auto metadata');
}

function auto_metadata_stamp_file(): string {
    return \App\Config::storage() . '/auto-metadata.json';
}

/**
 * The automatic step as Settings › Metadata shows it: on unless EARLOG_AUTO_METADATA=0, and when it last ran (after the last
 * scrobble; null when it never ran since this stamp exists).
 * @return array{on:bool,last:?int}
 */
function auto_metadata_status(): array {
    $d = json_decode((string)@file_get_contents(auto_metadata_stamp_file()), true);
    return ['on' => \App\Config::env('AUTO_METADATA') !== '0', 'last' => is_array($d) && isset($d['at']) ? (int)$d['at'] : null];
}

/**
 * After a scrobble: the Deezer picture of the artist of the listen just saved, when there is none yet (ArtistImages::lookupPlayed:
 * one request at most, under the Artist pictures job's limits, only while artist images are on). Skipped while the Artist
 * pictures job runs from Settings (it holds the Deezer lock). Uses its own lock handle, so the MusicBrainz lock is not touched.
 */
function auto_artist_picture_tick(PDO $db): void {
    if (!\App\Services\ArtistImages::settings($db)['enabled']) return;
    $last = $db->query('SELECT user_id, artist_id FROM listens ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_NUM);
    if (!$last || (int)$last[1] <= 0) return;
    $fh = @fopen(\App\Config::storage() . '/worker-deezer.lock', 'c+');
    if ($fh === false) return;
    try {
        if (!flock($fh, LOCK_EX | LOCK_NB)) return;
        $lines = \App\Services\ArtistImages::lookupPlayed($db, (int)$last[0], (int)$last[1]);
        foreach ($lines ?? [] as $l) {
            if (($l['level'] ?? '') === 'error' || ($l['level'] ?? '') === 'warn') error_log('earlog artist picture: ' . $l['text']);
        }
        flock($fh, LOCK_UN);
    } catch (Throwable $e) {
        error_log('earlog artist picture: ' . get_class($e) . ': ' . $e->getMessage());
    } finally {
        fclose($fh);
    }
}

/**
 * Fetch a release's metadata and cover right after the response, for an MBID someone just chose (or, $fromPoll, for a job
 * already queued that the release page is waiting for). Paced and locked like every
 * MusicBrainz worker: when another worker holds the lock, it waits its turn (a worker request never holds it more than a minute).
 * A job batch that finds the lock taken waits and tries again.
 */
function metadata_fetch_after_response(PDO $db, string $mbid, bool $fromPoll = false): void {
    if (!$fromPoll) {
        $db->prepare("INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status='pending', attempts=0, available_at=unixepoch(), last_error=NULL")
           ->execute([$mbid]);
    }
    after_response(static function () use ($mbid, $fromPoll): void {
        @set_time_limit(120);
        // A connection of its own: the request's connection may still hold half-read queries (an old snapshot) and could not write.
        $db = \App\Database\Database::open();
        // A poll does not wait for the lock (it asks again in a few seconds; a running job fetches pending covers between its chunks).
        if (!batch_lock('musicbrainz', !$fromPoll)) return;
        if (batch_cooldown_active()) return;
        batch_limits(['budget' => 8.0, 'hard' => 20.0]);
        batch_started();
        // Still pending: another request (a second poll of the release page) may have fetched it while this one waited.
        $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE release_mbid=? AND status='pending'");
        $q->execute([$mbid]);
        $jobs = $q->fetchAll();
        if ($jobs && metadata_run_batch($db, $jobs, \App\Config::storage() . '/artwork')['backoff']) batch_cooldown_set(120);
    }, 'release metadata');
}

/**
 * Evaluate MusicBrainz release search results for one release (title + artist).
 * Editions and reissues share a title, so a release is only accepted automatically when exactly ONE result has the same title
 * and the same artists; otherwise the best few are returned as candidates to pick from.
 *
 * "Same artists" ignores order and the joining word: "AK420 & Alcynoos", "Alcynoos and AK420" and "AK420 feat. Alcynoos"
 * are the same pair, and a credit as written on MusicBrainz also counts when it equals the artist string exactly.
 *
 * $artistsKnown is true when the search itself was restricted to the release's artist MBIDs: the artists then always match. Given as
 * a list of artist MBIDs instead, a result has the right artists when its credit holds all of them.
 *
 * @return array{mbid:?string,candidates:list<array>,note:string}
 */
function release_match(string $title, string $artist, array $data, bool|array $artistsKnown = false, bool $reviewOnly = false, bool $loose = false): array
{
    $norm = static fn(string $s): string => function_exists('mb_strtolower') ? mb_strtolower(trim($s), 'UTF-8') : strtolower(trim($s));
    $asSet = static function (array $names): array {
        $names = array_values(array_unique(array_filter($names, static fn(string $n): bool => $n !== '')));
        sort($names);

        return $names;
    };

    $wantTitle = $norm($title);
    $wantArtist = $norm($artist);
    $parts = artist_credit_parts($artist);
    $wantSet = $asSet(array_map($norm, $parts !== [] ? $parts : [$artist]));

    $cands = [];
    foreach (($data['releases'] ?? []) as $c) {
        if (!is_array($c) || !is_string($c['id'] ?? null) || !preg_match('/^[a-f0-9-]{36}$/', $c['id'])) {
            continue;
        }

        $credit = '';
        $creditedNames = [];     // as credited on this release
        $canonicalNames = [];    // the artists' own MusicBrainz names
        $creditedIds = [];
        foreach (($c['artist-credit'] ?? []) as $ac) {
            if (!is_array($ac)) {
                continue;
            }
            $creditedIds[] = strtolower((string)($ac['artist']['id'] ?? ''));
            $creditName = (string)($ac['name'] ?? $ac['artist']['name'] ?? '');
            $artistName = (string)($ac['artist']['name'] ?? $creditName);
            $credit .= $creditName . (string)($ac['joinphrase'] ?? '');
            $creditedNames[] = $norm($creditName);
            $canonicalNames[] = $norm($artistName);
        }

        $sameArtists = $artistsKnown === true
            || (is_array($artistsKnown) && $artistsKnown !== [] && array_diff($artistsKnown, $creditedIds) === [])
            || $wantArtist === ''
            || $norm($credit) === $wantArtist
            || ($wantSet !== [] && ($wantSet === $asSet($creditedNames) || $wantSet === $asSet($canonicalNames)));
        $exact = $norm((string)($c['title'] ?? '')) === $wantTitle && $sameArtists;

        // Loose searches (approximate, or by title alone) bring back many unrelated releases: only plausible ones are kept.
        if ($loose || $reviewOnly) {
            $shared = $sameArtists || ($wantSet !== [] && array_intersect($wantSet, array_merge($creditedNames, $canonicalNames)) !== []);
            if ($reviewOnly) {
                // Title alone: the same title, and the release's artist in the credit, a Various Artists compilation, or a title long enough to be distinctive.
                $various = in_array('various artists', $canonicalNames, true) || in_array('various artists', $creditedNames, true);
                $words = count(preg_split('/[^\\p{L}\\p{N}]+/u', $wantTitle, -1, PREG_SPLIT_NO_EMPTY) ?: []);
                $sameTitle = $norm((string)($c['title'] ?? '')) === $wantTitle || $norm(release_title_bare((string)($c['title'] ?? ''))) === $wantTitle;
                if (!$sameTitle || !($shared || $various || $words >= 5)) continue;
            } elseif (!$shared) {
                continue;   // approximate search: at least one of the release's artists must be credited
            }
        }

        $cands[] = release_candidate_row($c, $exact);
    }

    if (!$cands) {
        return ['mbid' => null, 'candidates' => [], 'note' => 'no search results'];
    }

    $exactOnes = array_values(array_filter($cands, static fn(array $c): bool => $c['exact']));
    if (count($exactOnes) === 1 && !$reviewOnly) {   // $reviewOnly: a search too loose to take anything by itself
        return ['mbid' => $exactOnes[0]['mbid'], 'candidates' => [], 'note' => ''];
    }

    // Ambiguous: same title and artists first, official releases before bootlegs/promos, then by MusicBrainz score.
    usort($cands, static fn(array $x, array $y): int =>
        ((int)$y['exact'] <=> (int)$x['exact'])
        ?: (((int)($y['status'] === 'Official')) <=> ((int)($x['status'] === 'Official')))
        ?: ($y['score'] <=> $x['score']));

    // 'sure': every result with the same title and artists, for release_pick_edition (none from a search too loose).
    return ['mbid' => null, 'candidates' => array_slice($cands, 0, 5), 'note' => count($cands) . ' possible matches',
        'sure' => $reviewOnly ? [] : $exactOnes];
}

/** A MusicBrainz release (search or browse result) as a candidate row: what the review list shows of it. */
function release_candidate_row(array $c, bool $exact): array
{
    $credit = '';
    foreach (($c['artist-credit'] ?? []) as $ac) {
        if (is_array($ac)) $credit .= (string)($ac['name'] ?? $ac['artist']['name'] ?? '') . (string)($ac['joinphrase'] ?? '');
    }
    $formats = [];
    $tracks = 0;
    foreach (($c['media'] ?? []) as $medium) {
        if (!is_array($medium)) continue;
        if (!empty($medium['format'])) $formats[(string)$medium['format']] = true;
        $tracks += (int)($medium['track-count'] ?? 0);
    }
    if ($tracks === 0) $tracks = (int)($c['track-count'] ?? 0);

    return [
        'mbid' => (string)$c['id'],
        'title' => (string)($c['title'] ?? ''),
        'artist' => $credit,
        'date' => (string)($c['date'] ?? ''),
        'country' => (string)($c['country'] ?? ''),
        'status' => (string)($c['status'] ?? ''),
        'format' => implode(' + ', array_keys($formats)),
        'tracks' => $tracks,
        'group' => (string)($c['release-group']['primary-type'] ?? ''),
        'group_mbid' => (string)($c['release-group']['id'] ?? ''),
        'score' => (int)($c['score'] ?? 0),
        'exact' => $exact,
    ];
}

/**
 * Several sure matches (same title, right artists) that are all editions of one album (one release group): no need to ask, one
 * is taken. Official editions first, then the number of tracks closest to the tracks scrobbled from the release ($tracks), then
 * the earliest. Matches from more than one album are left for review.
 */
function release_pick_edition(array $match, int $tracks): array
{
    $sure = $match['sure'] ?? [];
    if ($match['mbid'] !== null || count($sure) < 2) return $match;
    $groups = array_unique(array_map(static fn(array $c): string => (string)$c['group_mbid'], $sure));
    if (count($groups) !== 1 || reset($groups) === '') return $match;

    $gap = static fn(array $c): int => $tracks > 0 && (int)$c['tracks'] > 0 ? abs((int)$c['tracks'] - $tracks) : PHP_INT_MAX;
    $date = static fn(array $c): string => $c['date'] !== '' ? $c['date'] : '9999';
    usort($sure, static fn(array $x, array $y): int =>
        (((int)($y['status'] === 'Official')) <=> ((int)($x['status'] === 'Official')))
        ?: ($gap($x) <=> $gap($y))
        ?: strcmp($date($x), $date($y))
        ?: ($y['score'] <=> $x['score']));
    $c = $sure[0];
    $about = array_filter([$c['status'] !== '' ? strtolower($c['status']) : '', (int)$c['tracks'] > 0 ? $c['tracks'] . ' tracks' : '', $c['date'], $c['country'], $c['format']]);

    return ['mbid' => $c['mbid'], 'candidates' => [], 'note' => 'edition picked among ' . count($sure) . ': ' . implode(', ', $about)];
}

/** How many different tracks of a release have been scrobbled: what release_pick_edition compares editions with. */
function release_scrobbled_tracks(PDO $db, int $rid): int
{
    $q = $db->prepare('SELECT COUNT(DISTINCT track_id) FROM listens WHERE release_id = ? AND track_id IS NOT NULL');
    $q->execute([$rid]);

    return (int)$q->fetchColumn();
}

function release_save_candidates(PDO $db, int $rid, array $cands): void {
    $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$rid]);
    $ins = $db->prepare('INSERT OR REPLACE INTO release_candidates (release_id,mbid,title,artist_credit,release_date,country,status,format,track_count,group_type,group_mbid,score,rank,fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach (array_values($cands) as $i => $c) {
        $ins->execute([$rid, $c['mbid'], $c['title'], $c['artist'], $c['date'], $c['country'], $c['status'], $c['format'], $c['tracks'], $c['group'], (string)($c['group_mbid'] ?? ''), $c['score'], $i, time()]);
    }
}

/**
 * A title too common to say which release it is ("Self Titled", "Demo", "Greatest Hits"…, or the artist's own name): one
 * release's MBID is never given to the others with that title.
 */
function release_title_generic(string $title, string $artist): bool
{
    $key = release_loose_key($title);
    if (mb_strlen(str_replace(' ', '', $key), 'UTF-8') < 4 || $key === release_loose_key($artist)) return true;
    if (in_array($key, ['s t', 'st', 'self titled', 'selftitled', 'untitled', 'no title', 'album', 'the album', 'ep', 'lp', 'demo',
        'demos', 'single', 'singles', 'split', 'live', 'promo', 'rehearsal', 'mixtape', 'compilation', 'unknown', 'unknown album',
        'greatest hits', 'best of', 'the best of', 'hits', 'the hits', 'collection', 'the collection', 'anthology', 'various',
        'misc', 'miscellaneous', 'other', 'divers', 'various artists', 'va', 'v a', 'bonus', 'remixes', 'b sides', 'rarities', 'soundtrack', 'ost'], true)) return true;
    // "Demo 2005", "Split 7"", "EP 2", "Live 1998": a generic word with only a number or format words around it.
    return preg_match('~^(?:s t|self titled|demo|split|ep|lp|live|promo|rehearsal|untitled|album)(?: \d+)*$~', release_stripped_key($title, $artist) ?: $key) === 1;
}

/** A title as release_same_title_without_mbid compares it: lowercase, without spaces or punctuation (accents are kept). */
function release_title_compact(string $title): string
{
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title, 'UTF-8')) ?? '';
}

/**
 * The other releases of the library with the same title (any artist; case, spaces and punctuation ignored: "Vol.1" is "Vol. 1",
 * "Pt. I" is not "Pt. II") that have no MBID and are played: the same compilation scrobbled under the artist of each track
 * ("Wounds of Love, Pt. I" by ten singers). Empty for a generic title.
 * @return list<array{id:int,artist:string}>
 */
function release_same_title_without_mbid(PDO $db, int $uid, int $rid): array
{
    $q = $db->prepare('SELECT r.title, COALESCE(a.name, \'\') AS artist FROM releases r LEFT JOIN artists a ON a.id = r.artist_id WHERE r.id = ?');
    $q->execute([$rid]);
    $r = $q->fetch();
    if (!$r || trim((string)$r['title']) === '' || release_title_generic((string)$r['title'], (string)$r['artist'])) return [];
    $key = release_title_compact((string)$r['title']);
    if ($key === '') return [];
    static $registered = [];
    if (!isset($registered[spl_object_id($db)])) {
        \App\Database\Database::addFunction($db, 'title_compact', static fn($t): string => release_title_compact((string)$t), 1, true);
        $registered[spl_object_id($db)] = true;
    }
    $q = $db->prepare("SELECT r.id, COALESCE(a.name, '') AS artist FROM releases r LEFT JOIN artists a ON a.id = r.artist_id
                       WHERE (r.mbid IS NULL OR r.mbid = '') AND r.mbid_locked = 0 AND r.id <> ? AND title_compact(r.title) = ?
                         AND EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id AND l.user_id = ?)
                       ORDER BY (SELECT COUNT(*) FROM listens l WHERE l.release_id = r.id AND l.user_id = ?) DESC");
    $q->execute([$rid, $key, $uid, $uid]);

    return array_map(static fn(array $x): array => ['id' => (int)$x['id'], 'artist' => (string)$x['artist']], $q->fetchAll());
}

/** A MusicBrainz artist credit that is "Various Artists" (a compilation). */
function release_credit_various(string $credit): bool
{
    return release_loose_key($credit) === 'various artists';
}

/**
 * Whether a MusicBrainz release is credited to Various Artists, for "…and merge them, marked as Various Artists": from what is
 * already known (the suggestion it came from, else its cached details), else from MusicBrainz (one request). Null when unknown.
 */
function release_mbid_various(PDO $db, string $mbid, ?string $knownCredit = null): ?bool
{
    if ($knownCredit !== null && $knownCredit !== '') return release_credit_various($knownCredit);
    $q = $db->prepare('SELECT artist_credit FROM release_cache WHERE release_mbid = ?');
    $q->execute([$mbid]);
    $cached = (string)$q->fetchColumn();
    if ($cached !== '') return release_credit_various($cached);
    try {
        batch_started();
        $r = mb_get('https://musicbrainz.org/ws/2/release/' . rawurlencode($mbid) . '?inc=artist-credits&fmt=json');
        if ($r['body'] === false || $r['status'] !== 200) return null;
        $d = json_decode((string)$r['body'], true);
        $credit = '';
        foreach (($d['artist-credit'] ?? []) as $ac) if (is_array($ac)) $credit .= (string)($ac['name'] ?? '') . (string)($ac['joinphrase'] ?? '');
        return $credit !== '' ? release_credit_various($credit) : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Gives release $rid the MBID $newMbid chosen by hand (Edit › MBID, or another edition picked on a label page): it is no longer locked,
 * its suggestions go, and the old MBID's cached data and cover are dropped when no other release uses it. The caller fetches the new one.
 */
function release_mbid_replace(PDO $db, int $rid, string $newMbid): void {
    $q = $db->prepare('SELECT mbid FROM releases WHERE id=?'); $q->execute([$rid]); $oldMbid = strtolower((string)$q->fetchColumn()); $q->closeCursor();
    $db->prepare('UPDATE releases SET mbid=?, last_error=NULL, looked_up_at=?, mbid_locked=0 WHERE id=?')->execute([$newMbid, time(), $rid]);
    $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$rid]);
    $q = $db->prepare('SELECT COUNT(*) FROM releases WHERE mbid=? AND id<>?'); $q->execute([$oldMbid, $rid]); $oldShared = (int)$q->fetchColumn() > 0; $q->closeCursor();
    if ($oldMbid && $oldMbid !== $newMbid && !$oldShared) {   // no other release uses the old MBID: drop its cached data and cover
        $q = $db->prepare('SELECT artwork_file FROM release_cache WHERE release_mbid=?'); $q->execute([$oldMbid]); $oldFile = $q->fetchColumn(); $q->closeCursor();
        if ($oldFile) { \App\Shards::delete(\App\Config::storage() . '/artwork', basename((string)$oldFile)); artwork_full_forget(pathinfo((string)$oldFile, PATHINFO_FILENAME)); }
        $db->prepare('DELETE FROM release_cache WHERE release_mbid=?')->execute([$oldMbid]);
        $db->prepare('DELETE FROM metadata_jobs WHERE release_mbid=?')->execute([$oldMbid]);   // fetched again if it is ever used again
    }
}

/**
 * What a label page's "Editions…" window shows of a MusicBrainz release (a release-group browse result): its date, country, formats,
 * catalog numbers, number of tracks and labels.
 * @return array{mbid:string,title:string,status:string,date:string,country:string,format:string,tracks:int,catno:string,labels:list<array{name:string,mbid:?string}>}
 */
function label_edition_brief(array $r): array {
    $tracks = 0; $formats = [];
    foreach ((array)($r['media'] ?? []) as $m) {
        if (!is_array($m)) continue;
        $tracks += (int)($m['track-count'] ?? 0);
        $f = trim((string)($m['format'] ?? ''));
        if ($f !== '') $formats[$f] = ($formats[$f] ?? 0) + 1;
    }
    $labels = []; $catnos = [];
    foreach ((array)($r['label-info'] ?? []) as $info) {
        if (!is_array($info)) continue;
        $c = trim((string)($info['catalog-number'] ?? ''));
        if ($c !== '' && strcasecmp($c, '[none]') !== 0) $catnos[$c] = true;
        $l = is_array($info['label'] ?? null) ? $info['label'] : null;
        $name = trim((string)($l['name'] ?? ''));
        if ($name === '' || strcasecmp($name, '[no label]') === 0) continue;
        $id = is_string($l['id'] ?? null) && preg_match('/^[a-f0-9-]{36}$/', $l['id']) ? $l['id'] : null;
        $labels[$id ?? mb_strtolower($name)] = ['name' => $name, 'mbid' => $id];
    }
    $format = implode(' + ', array_map(static fn(string $f, int $n): string => ($n > 1 ? $n . '×' : '') . $f, array_keys($formats), $formats));
    return [
        'mbid' => (string)($r['id'] ?? ''), 'title' => (string)($r['title'] ?? ''), 'status' => (string)($r['status'] ?? ''),
        'date' => (string)($r['date'] ?? ''), 'country' => (string)($r['country'] ?? ''), 'format' => $format, 'tracks' => $tracks,
        'catno' => implode(', ', array_keys($catnos)), 'labels' => array_values($labels),
    ];
}

/**
 * Every edition of the album (MusicBrainz release group) of release $mbid, from one MusicBrainz request (two when the release group is
 * not known yet, more for a release group with hundreds of editions: at most 500 are read). A timeout or a busy answer throws
 * UpstreamThrottled (ask again later); a release MusicBrainz no longer has throws PermanentFailure.
 * @return list<array> label_edition_brief() of each edition
 */
function release_group_editions(PDO $db, string $mbid): array {
    $q = $db->prepare('SELECT release_group_mbid FROM release_cache WHERE release_mbid=?');
    $q->execute([$mbid]);
    $rg = (string)$q->fetchColumn();
    $q->closeCursor();
    if (!preg_match('/^[a-f0-9-]{36}$/', $rg)) {
        try {
            $rg = (string)(metadata_mb_release($mbid)['rgid'] ?? '');
        } catch (PermanentFailure $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new UpstreamThrottled($e->getMessage());   // no answer: asked again
        }
    }
    if ($rg === '') throw new PermanentFailure('MusicBrainz gives no release group for this edition.');

    $editions = [];
    for ($offset = 0, $total = 1; $offset < $total && $offset < 500; $offset += 100) {
        $r = mb_get('https://musicbrainz.org/ws/2/release?release-group=' . rawurlencode($rg) . '&inc=labels+media&fmt=json&limit=100&offset=' . $offset);
        if ($r['status'] === 503 || $r['status'] === 429) throw new UpstreamThrottled('MusicBrainz HTTP ' . $r['status']);
        if ($r['body'] === false) throw new UpstreamThrottled($r['error'] ?: 'no answer');   // a timeout: asked again
        if ($r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
        $data = json_decode((string)$r['body'], true);
        if (!is_array($data)) throw new RuntimeException('MusicBrainz returned an unexpected payload.');
        $total = (int)($data['release-count'] ?? 0);
        foreach ((array)($data['releases'] ?? []) as $one) if (is_array($one)) $editions[] = label_edition_brief($one);
        if (empty($data['releases'])) break;
    }
    return $editions;
}

/**
 * Orders editions as both edition windows do: official first, then the same format as $format (CD…), then the earliest. A date
 * known only to the year or month comes after the precise ones of that year or month ("2002" is not before "2002-01-21").
 */
function editions_sort(array &$editions, string $format): void {
    $date = static fn(array $ed): string => $ed['date'] !== '' ? $ed['date'] . substr('-99-99', strlen($ed['date']) - 4) : '9999';
    usort($editions, static fn(array $x, array $y): int =>
        ((int)($y['status'] === 'Official') <=> (int)($x['status'] === 'Official'))
        ?: ((int)($y['format'] === $format) <=> (int)($x['format'] === $format))
        ?: strcmp($date($x), $date($y)));
}

/**
 * The edition of a release on another label: among the editions of its release group (release_group_editions()), one that lists the
 * label $labelMbid and has as many tracks as the current edition, in editions_sort() order.
 * @return array{status:'found'|'none',current:?array,edition:?array,note:string}
 */
function label_edition_find(PDO $db, string $mbid, string $labelMbid): array {
    $editions = release_group_editions($db, $mbid);
    $current = null;
    foreach ($editions as $ed) if ($ed['mbid'] === $mbid) $current = $ed;
    $onLabel = array_values(array_filter($editions, static fn(array $ed): bool =>
        $ed['mbid'] !== $mbid && in_array($labelMbid, array_column($ed['labels'], 'mbid'), true)));
    if ($onLabel === []) return ['status' => 'none', 'current' => $current, 'edition' => null, 'note' => 'No edition on that label in MusicBrainz.'];
    $want = (int)($current['tracks'] ?? 0);
    $same = $want > 0 ? array_values(array_filter($onLabel, static fn(array $ed): bool => $ed['tracks'] === $want)) : $onLabel;
    if ($same === []) {
        $counts = array_unique(array_column($onLabel, 'tracks'));
        sort($counts);
        return ['status' => 'none', 'current' => $current, 'edition' => null,
            'note' => count($onLabel) . ' ' . (count($onLabel) === 1 ? 'edition' : 'editions') . ' on that label, with ' . implode(' or ', $counts) . ' tracks instead of ' . $want . '.'];
    }
    editions_sort($same, (string)($current['format'] ?? ''));
    $n = count($same);
    return ['status' => 'found', 'current' => $current, 'edition' => $same[0],
        'note' => ($want > 0 ? '' : 'Track count not compared: the current edition is not in its release group any more. ')
            . ($n > 1 ? 'Picked among ' . $n . ' editions on that label: official first, then the same format, then the earliest.' : '')];
}

/** Fetch the details and covers of several releases after the response is sent (the label page's edition switch): as many as fit. */
function metadata_fetch_many_after_response(PDO $db, array $mbids): void {
    if ($mbids === []) return;
    $add = $db->prepare("INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status='pending', attempts=0, available_at=unixepoch(), last_error=NULL");
    foreach ($mbids as $m) $add->execute([$m]);
    after_response(static function () use ($mbids): void {
        @set_time_limit(180);
        $db = \App\Database\Database::open();
        if (!batch_lock('musicbrainz', true)) return;
        if (batch_cooldown_active()) return;
        batch_limits(['budget' => 90.0, 'hard' => 120.0]);
        batch_started();
        $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status='pending' AND release_mbid IN (" . implode(',', array_fill(0, count($mbids), '?')) . ')');
        $q->execute(array_values($mbids));
        $jobs = $q->fetchAll();
        if ($jobs && metadata_run_batch($db, $jobs, \App\Config::storage() . '/artwork')['backoff']) batch_cooldown_set(120);
    }, 'release metadata');
}

/** Store a release MBID and queue its cover/metadata job. */
function release_set_mbid(PDO $db, int $rid, string $mbid): void {
    $db->prepare('UPDATE releases SET mbid=?, last_error=NULL, looked_up_at=? WHERE id=?')->execute([$mbid, time(), $rid]);
    $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$rid]);
    $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)')->execute([$mbid]);
}

/**
 * Find MBIDs for releases that have none: first from the MBID their own scrobbles carried (free), then by a MusicBrainz search.
 * @param list<array{id:mixed,title:mixed,artist_name:mixed}> $releases
 * @return array{lines:array,ok:int,failed:int,review:int,backoff:bool,cursor:?int}
 */
function release_run_batch(PDO $db, array $releases): array {
    $lines = []; $ok = 0; $failed = 0; $review = 0; $attempted = 0; $backoff = false; $cursor = null;
    foreach ($releases as $row) {
        if ($attempted > 0 && batch_elapsed() > batch_limits()['budget']) break;
        $attempted++;
        $rid = (int)$row['id'];
        $title = (string)$row['title'];
        $artist = (string)($row['artist_name'] ?? '');
        $label = $artist !== '' ? $artist . ' - ' . $title : $title;
        $href = null;
        try {
            $known = \App\Services\Library::scrobbledReleaseMbid($db, $rid);
            if ($known !== '') {
                release_set_mbid($db, $rid, $known);
                $ok++;
                $lines[] = ['level' => 'ok', 'label' => $label, 'href' => 'https://musicbrainz.org/release/' . $known, 'text' => ' (MBID taken from the scrobbles)'];
            } else {
                $mbids = release_artist_mbids($db, (int)($row['artist_id'] ?? 0));
                $match = release_pick_edition(release_lookup($title, $artist, $mbids), release_scrobbled_tracks($db, $rid));
                // Nothing: the artist's own releases, compared loosely (as Unmatched releases does), when this request has the time
                // (a big discography takes several requests). Otherwise the release waits for the Unmatched releases job.
                $deep = false;
                if ($match['mbid'] === null && !$match['candidates'] && $mbids !== [] && batch_limits()['hard'] - batch_elapsed() > 10.0) {
                    $match = release_pick_edition(release_deep_lookup($title, $artist, $mbids), release_scrobbled_tracks($db, $rid));
                    $deep = true;
                    $db->prepare('UPDATE releases SET deep_looked_up_at=? WHERE id=?')->execute([time(), $rid]);
                }
                if ($match['mbid'] !== null) {
                    release_set_mbid($db, $rid, $match['mbid']);
                    $ok++;
                    $lines[] = ['level' => 'ok', 'label' => $label, 'href' => 'https://musicbrainz.org/release/' . $match['mbid'], 'text' => ($match['note'] ?? '') !== '' ? ' (' . $match['note'] . ')' : ''];
                } elseif ($match['candidates']) {
                    release_save_candidates($db, $rid, $match['candidates']);
                    $msg = 'Needs review: ' . count($match['candidates']) . ' possible MusicBrainz releases' . (!empty($match['fuzzy']) ? ' (approximate search)' : '') . ', pick one on the release page';
                    $db->prepare('UPDATE releases SET last_error=?, looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
                    $review++;
                    $lines[] = ['level' => 'warn', 'label' => $label, 'href' => purl('/release/' . (int)($row['artist_id'] ?? 0) . slug_tail($artist) . '/' . $rid . slug_tail($title)), 'text' => ': ' . $msg . '.'];
                } else {
                    $msg = RELEASE_NO_MATCH . ($deep ? ', also among the releases of the artist' : '');
                    $db->prepare('UPDATE releases SET last_error=?, looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
                    $failed++;
                    $lines[] = ['level' => 'error', 'label' => $label, 'text' => ': ' . $msg];
                }
            }
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; "' . $label . '" was not counted as a failure.'];
            break;
        } catch (Throwable $e) {
            // Out of time: a later item is left for the next request. Not the first one (the next request would run out of
            // time on it again, for ever): it is marked failed instead, for "Retry" to try again later.
            if ($e instanceof DeadlineReached && $attempted > 1) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $msg = $e instanceof DeadlineReached ? 'MusicBrainz answered too slowly (time limit of the request reached); try again later' : substr($e->getMessage(), 0, 1000);
            $db->prepare('UPDATE releases SET last_error=?, looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
            $failed++;
            $lines[] = ['level' => 'error', 'label' => $label, 'text' => ': ' . $msg];
        }
        $cursor = $rid;
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'review' => $review, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** Releases that still need an MBID lookup (never tried, played at least once). */
function release_pending_sql(string $order, string $extra = ''): string {
    return "SELECT r.id, r.title, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id
            WHERE (r.mbid IS NULL OR r.mbid = '') AND r.looked_up_at IS NULL AND r.title IS NOT NULL AND r.title <> ''
              AND EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id) {$extra} ORDER BY r.id {$order} LIMIT ?";
}

function release_stats(PDO $db): array {
    $r = $db->query("SELECT COUNT(*),
        SUM(CASE WHEN mbid IS NOT NULL AND mbid <> '' THEN 1 ELSE 0 END),
        SUM(CASE WHEN mbid IS NULL OR mbid = '' THEN 1 ELSE 0 END),
        SUM(CASE WHEN last_error IS NOT NULL AND (mbid IS NULL OR mbid = '') THEN 1 ELSE 0 END),
        SUM(CASE WHEN (mbid IS NULL OR mbid = '') AND looked_up_at IS NULL AND title IS NOT NULL AND title <> '' THEN 1 ELSE 0 END)
        FROM releases r WHERE EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id)")->fetch(PDO::FETCH_NUM);
    $review = (int)$db->query("SELECT COUNT(*) FROM releases r WHERE (r.mbid IS NULL OR r.mbid = '') AND EXISTS (SELECT 1 FROM release_candidates c WHERE c.release_id = r.id) AND EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id)")->fetchColumn();
    return ['total' => (int)$r[0], 'with_mbid' => (int)$r[1], 'without' => (int)$r[2], 'errors' => (int)$r[3], 'needs_review' => $review, 'pending' => (int)$r[4]];
}

/* ---- Unmatched releases: a second, looser search for the releases that Release MBIDs could not find ---- */

const RELEASE_NO_MATCH = 'No MusicBrainz match found';
const RELEASE_BROWSE_PAGES = 4;   // pages of 100 releases fetched per artist (release artist); half as many for track artist

/** A title for loose comparisons: lowercase, without accents, "&" read as "and", punctuation dropped. */
function release_loose_key(string $s, bool $search = false): string
{
    static $accents = ['à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','æ'=>'ae','ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e',
        'ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','œ'=>'oe','ù'=>'u','ú'=>'u',
        'û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y','ß'=>'ss','č'=>'c','ć'=>'c','š'=>'s','ž'=>'z','đ'=>'d','ł'=>'l','ń'=>'n','ś'=>'s','ź'=>'z',
        'ż'=>'z','ř'=>'r','ě'=>'e','ů'=>'u','ő'=>'o','ű'=>'u','ğ'=>'g','ı'=>'i','ş'=>'s','’'=>"'"];
    $s = strtr(mb_strtolower($s, 'UTF-8'), $accents);
    // For a search the apostrophes inside words stay (MusicBrainz indexes "don't" as such): mb_search_words.
    if ($search) return implode(' ', mb_search_words(str_replace('&', ' and ', $s)));
    $s = str_replace(["'", '&'], ['', ' and '], $s);

    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s);
}

/**
 * The keys a release title is compared by, loosest last: as written, cleaned (release_title_clean), and without the format words
 * scrobblers add anywhere in a title (7", 4x7", 5 inch, LP, E.P., CD-R, flexi, cassette, tape, split, a final "demo"). A title that
 * says the release is self-titled ("s/t", "ST", "Self Titled") also gets the artist's name; "Artist - Title" also gets "Title".
 * @return list<string>
 */
function release_loose_keys(string $title, string $artist, bool $search = false): array
{
    $keys = [release_loose_key($title, $search), release_loose_key(release_title_clean($title), $search)];
    $k = release_stripped_key($title, $artist, $search);
    $keys[] = $k;
    if (in_array($k, ['s t', 'st', 'self titled', 'selftitled', 'self title', 'untitled'], true)) $keys[] = release_loose_key($artist, $search);
    elseif (preg_match('~(?:^| )self titled(?: |$)~', $k) && ($a = release_loose_key($artist, $search)) !== '') {
        $keys[] = trim(preg_replace('~(?:^| )self titled(?= |$)~', ' ' . $a, $k) ?? $k);   // "Self Titled-Back With a Bong": both albums on one CD
    }

    return array_values(array_unique(array_filter($keys, static fn(string $x): bool => $x !== '')));
}

/** The loosest key of release_loose_keys: without the artist prefix and the format words; '' when nothing else is left. */
function release_stripped_key(string $title, string $artist, bool $search = false): string
{
    $t = release_title_clean($title);
    $artistKey = release_loose_key($artist);
    if ($artistKey !== '' && preg_match('~^(.+?)\s+[-–—:]\s+(.+)$~u', $t, $m) && release_loose_key($m[1]) === $artistKey) {
        $t = $m[2];   // "RJD2 - The Horror"
    }
    $t = preg_replace('~\b\d+\s*x\s*\d{1,2}\s*(?:"|\'\'|”|″|-?\s*inch(?:es)?\b)~iu', ' ', $t) ?? $t;   // 4x7"
    $t = preg_replace('~(?<![\p{L}\p{N}])\d{1,2}\s*(?:"|\'\'|”|″|-?\s*inch(?:es)?\b)~iu', ' ', $t) ?? $t;   // 7", 7'', 5 inch, 5inch
    $k = ' ' . release_loose_key($t, $search) . ' ';
    $k = preg_replace('~ e p ~', ' ', $k) ?? $k;   // "E.P."
    $k = preg_replace('~ (?:lp|ep|cd|cdr|cd r|mc|tape|cassette|flexi|flexidisc|vinyl|split|single|promo)(?= )~', '', $k) ?? $k;
    $k = trim(preg_replace('~\s+~', ' ', $k) ?? $k);
    if (substr_count($k, ' ') >= 2) $k = preg_replace('~ demo$~', '', $k) ?? $k;   // "Total Mangel Product demo"

    return $k;
}

/** The words of a key as a set, without "and"/"vs": the two sides of a split in either order give the same set. */
function release_key_set(string $key): string
{
    $w = array_diff(array_unique(explode(' ', $key)), ['and', 'vs', 'v', 'with', 'the']);
    sort($w);

    return count($w) >= 2 ? implode(' ', $w) : '';
}

/**
 * Compare a release title with MusicBrainz releases, loosely (release_loose_keys). Sure matches: a shared key, the same words in
 * another order (splits), or a title cut off by the scrobbler (20+ letters, the start of the MusicBrainz title). Exactly one sure
 * match is taken; several, or only close titles (80 % alike), are offered for review.
 * @param list<array> $releases MusicBrainz release objects, all by the right artist
 * @return array{mbid:?string,candidates:list<array>,note:string}
 */
function release_loose_match(string $title, string $artist, array $releases): array
{
    $want = release_loose_keys($title, $artist);
    $artistKey = release_loose_key($artist);
    $stripped = release_stripped_key($title, $artist);
    $splitOnly = $artistKey !== '' && preg_match('~\bsplit\b~', $want[0] ?? '') === 1 && ($stripped === '' || $stripped === $artistKey);
    if ($splitOnly) $want = array_values(array_diff($want, [$artistKey]));   // "X Split" is not X's self-titled release
    if ($want === []) $want = [release_loose_key($title)];
    $wantSets = array_filter(array_map('release_key_set', $want));
    $sure = [];
    $close = [];
    foreach ($releases as $c) {
        if (!is_array($c) || !is_string($c['id'] ?? null) || !preg_match('/^[a-f0-9-]{36}$/', $c['id'])) continue;
        if (isset($sure[$c['id']]) || isset($close[$c['id']])) continue;
        $have = release_loose_keys((string)($c['title'] ?? ''), $artist);
        $match = array_intersect($want, $have) !== [] || array_intersect($wantSets, array_filter(array_map('release_key_set', $have))) !== [];
        if (!$match) {
            foreach ($want as $w) {
                // Cut off in the middle of a word ("…Wasteland Blu" for "…Blues"). Cut after a whole word, it is another, longer title
                // ("Tomorrow Will Be Worse" is not "Tomorrow Will Be Worse Volume 2").
                if (mb_strlen($w, 'UTF-8') >= 20 && str_starts_with($have[0], $w) && strlen($have[0]) > strlen($w) && $have[0][strlen($w)] !== ' ') { $match = true; break; }
            }
        }
        if ($match) { $sure[$c['id']] = release_candidate_row($c, true); continue; }
        $best = 0.0;
        foreach ($want as $w) {
            foreach ($have as $h) {
                $len = max(strlen($w), strlen($h));
                if (min(strlen($w), strlen($h)) < 4) continue;
                $best = max($best, 1 - levenshtein($w, $h) / $len);
            }
        }
        // Just "Split": the artist's splits ("Bite Down / Other Band") are offered for review.
        if ($best < 0.8 && $splitOnly && str_contains((string)($c['title'] ?? ''), '/') && str_contains(' ' . $have[0] . ' ', ' ' . $artistKey . ' ')) $best = 0.8;
        if ($best >= 0.8) $close[$c['id']] = release_candidate_row($c, false) + ['similar' => $best];
    }

    if (count($sure) === 1) return ['mbid' => (string)array_key_first($sure), 'candidates' => [], 'note' => ''];
    $byQuality = static fn(array $x, array $y): int =>
        (((int)($y['status'] === 'Official')) <=> ((int)($x['status'] === 'Official'))) ?: strcmp($x['date'], $y['date']);
    if ($sure) {
        $cands = array_values($sure);
        usort($cands, $byQuality);
    } else {
        $cands = array_values($close);
        usort($cands, static fn(array $x, array $y): int => ($y['similar'] <=> $x['similar']) ?: $byQuality($x, $y));
        $cands = array_map(static function (array $c): array { $c['score'] = (int)round($c['similar'] * 100); unset($c['similar']); return $c; }, $cands);
    }

    return ['mbid' => null, 'candidates' => array_slice($cands, 0, 5), 'note' => $cands ? count($cands) . ' possible matches' : 'no match',
        'sure' => array_values($sure)];
}

/**
 * Every release of a MusicBrainz artist, $by = 'artist' (credited as the release artist) or 'track_artist' (only on some of its
 * tracks: splits, compilations), up to $pages pages of 100. Kept for the rest of the request: an artist often has several.
 * @return list<array>
 */
function release_browse(string $artistMbid, string $by, int $pages): array
{
    static $cache = [];
    $key = $by . ':' . $artistMbid;
    if (isset($cache[$key])) return $cache[$key];
    $out = [];
    for ($page = 0; $page < $pages; $page++) {
        $r = mb_get('https://musicbrainz.org/ws/2/release?' . $by . '=' . rawurlencode($artistMbid)
            . '&inc=artist-credits%2Bmedia%2Brelease-groups&limit=100&offset=' . ($page * 100) . '&fmt=json');
        if ($r['status'] === 404) break;   // the artist MBID no longer exists
        if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
        $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
        $list = is_array($data['releases'] ?? null) ? $data['releases'] : [];
        array_push($out, ...$list);
        if (count($list) < 100 || count($out) >= (int)($data['release-count'] ?? 0)) break;
    }

    return $cache[$key] = $out;
}

/**
 * The looser search. With the artist's MBIDs: their releases on MusicBrainz, then the releases they only appear on, compared by
 * title with release_loose_match. Without: an approximate search by the title without format words and the artist's name, whose
 * results credited to that artist are compared the same way.
 * @return array{mbid:?string,candidates:list<array>,note:string}
 */
function release_deep_lookup(string $title, string $artist, array $artistMbids): array
{
    $none = ['mbid' => null, 'candidates' => [], 'note' => 'no match'];
    if ($artistMbids !== []) {
        foreach (['artist' => RELEASE_BROWSE_PAGES, 'track_artist' => intdiv(RELEASE_BROWSE_PAGES, 2)] as $by => $pages) {
            $releases = [];
            foreach (array_slice($artistMbids, 0, 3) as $mbid) array_push($releases, ...release_browse($mbid, $by, $pages));
            $res = release_loose_match($title, $artist, $releases);
            if ($res['mbid'] !== null || $res['candidates']) return $res;
        }
        return $none;
    }

    $keys = release_loose_keys($title, $artist, true);
    $stripped = end($keys);
    if ($stripped === release_loose_key(release_title_clean($title), true)) return $none;   // the first search already tried this title
    $q = mb_fuzzy_field('release', $stripped);
    $a = mb_fuzzy_field('artist', $artist);
    if ($q === '' || $a === '') return $none;
    $r = mb_get('https://musicbrainz.org/ws/2/release/?query=' . rawurlencode($q . ' AND ' . $a) . '&fmt=json&limit=25');
    if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
    $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
    $artistKey = release_loose_key($artist);
    $byArtist = array_values(array_filter(is_array($data['releases'] ?? null) ? $data['releases'] : [], static function ($c) use ($artistKey): bool {
        foreach (($c['artist-credit'] ?? []) as $ac) {
            if (is_array($ac) && (release_loose_key((string)($ac['name'] ?? '')) === $artistKey || release_loose_key((string)($ac['artist']['name'] ?? '')) === $artistKey)) return true;
        }
        return false;
    }));

    return release_loose_match($title, $artist, $byArtist);
}

/** Releases waiting for the looser search: no MBID, an error from Release MBIDs, nothing to review, not tried by this job yet. */
function release_retry_pending_sql(string $extra = ''): string {
    return "SELECT r.id, r.title, r.artist_id, r.last_error, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id
            WHERE (r.mbid IS NULL OR r.mbid = '') AND r.last_error IS NOT NULL AND r.deep_looked_up_at IS NULL AND r.title IS NOT NULL AND r.title <> ''
              AND NOT EXISTS (SELECT 1 FROM release_candidates c WHERE c.release_id = r.id)
              AND EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id) {$extra} ORDER BY r.id ASC LIMIT ?";
}

function release_retry_stats(PDO $db): array {
    $r = $db->query("SELECT
        SUM(CASE WHEN (mbid IS NULL OR mbid = '') AND last_error IS NOT NULL AND deep_looked_up_at IS NULL AND title IS NOT NULL AND title <> '' AND NOT has_cands THEN 1 ELSE 0 END),
        SUM(CASE WHEN mbid IS NOT NULL AND mbid <> '' AND deep_looked_up_at IS NOT NULL THEN 1 ELSE 0 END),
        SUM(CASE WHEN (mbid IS NULL OR mbid = '') AND deep_looked_up_at IS NOT NULL AND has_cands THEN 1 ELSE 0 END),
        SUM(CASE WHEN (mbid IS NULL OR mbid = '') AND deep_looked_up_at IS NOT NULL AND last_error IS NOT NULL AND NOT has_cands THEN 1 ELSE 0 END)
        FROM (SELECT r.*, EXISTS (SELECT 1 FROM release_candidates c WHERE c.release_id = r.id) AS has_cands FROM releases r
              WHERE EXISTS (SELECT 1 FROM listens l WHERE l.release_id = r.id))")->fetch(PDO::FETCH_NUM);

    return ['pending' => (int)$r[0], 'found' => (int)$r[1], 'review' => (int)$r[2], 'not_found' => (int)$r[3]];
}

/**
 * One chunk of the Unmatched releases job. A release that failed for another reason than "no match" (time out, MusicBrainz down)
 * first gets the usual search again; then the looser one. Every release handled is marked (deep_looked_up_at), found or not.
 * @param list<array{id:mixed,title:mixed,artist_name:mixed,artist_id:mixed,last_error:mixed}> $releases
 * @return array{lines:array,ok:int,failed:int,review:int,backoff:bool,cursor:?int}
 */
function release_retry_batch(PDO $db, array $releases): array {
    $lines = []; $ok = 0; $failed = 0; $review = 0; $attempted = 0; $backoff = false; $cursor = null;
    foreach ($releases as $row) {
        if ($attempted > 0 && batch_elapsed() > batch_limits()['budget']) break;
        $attempted++;
        $rid = (int)$row['id'];
        $title = (string)$row['title'];
        $artist = (string)($row['artist_name'] ?? '');
        $label = $artist !== '' ? $artist . ' - ' . $title : $title;
        try {
            $mbids = release_artist_mbids($db, (int)($row['artist_id'] ?? 0));
            $match = ['mbid' => null, 'candidates' => []];
            if (!str_starts_with((string)$row['last_error'], RELEASE_NO_MATCH)) {
                $known = \App\Services\Library::scrobbledReleaseMbid($db, $rid);
                $match = $known !== '' ? ['mbid' => $known, 'candidates' => []] : release_lookup($title, $artist, $mbids);
            }
            $match = release_pick_edition($match, $tracks = release_scrobbled_tracks($db, $rid));
            if ($match['mbid'] === null && !$match['candidates']) $match = release_pick_edition(release_deep_lookup($title, $artist, $mbids), $tracks);
            if ($match['mbid'] !== null) {
                release_set_mbid($db, $rid, $match['mbid']);
                $db->prepare('UPDATE releases SET deep_looked_up_at=? WHERE id=?')->execute([time(), $rid]);
                $ok++;
                $lines[] = ['level' => 'ok', 'label' => $label, 'href' => 'https://musicbrainz.org/release/' . $match['mbid'], 'text' => ($match['note'] ?? '') !== '' ? ' (' . $match['note'] . ')' : ''];
            } elseif ($match['candidates']) {
                release_save_candidates($db, $rid, $match['candidates']);
                $msg = 'Needs review: ' . count($match['candidates']) . ' possible MusicBrainz releases, pick one on the release page';
                $db->prepare('UPDATE releases SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
                $review++;
                $lines[] = ['level' => 'warn', 'label' => $label, 'href' => purl('/release/' . (int)($row['artist_id'] ?? 0) . slug_tail($artist) . '/' . $rid . slug_tail($title)), 'text' => ': ' . $msg . '.'];
            } else {
                $msg = RELEASE_NO_MATCH . ($mbids !== [] ? ', also among the releases of the artist' : ', also with a looser search');
                $db->prepare('UPDATE releases SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
                $failed++;
                $lines[] = ['level' => 'error', 'label' => $label, 'text' => ': ' . $msg];
            }
        } catch (UpstreamThrottled $e) {
            $backoff = true;
            $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; "' . $label . '" was not counted as a failure.'];
            break;
        } catch (Throwable $e) {
            // Out of time on a later release: left for the next request. On the first one it is marked, as in release_run_batch.
            if ($e instanceof DeadlineReached && $attempted > 1) {
                $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                break;
            }
            $msg = $e instanceof DeadlineReached ? 'MusicBrainz answered too slowly (time limit of the request reached); try again later' : substr($e->getMessage(), 0, 1000);
            $db->prepare('UPDATE releases SET last_error=?, deep_looked_up_at=? WHERE id=?')->execute([$msg, time(), $rid]);
            $failed++;
            $lines[] = ['level' => 'error', 'label' => $label, 'text' => ': ' . $msg];
        }
        $cursor = $rid;
    }
    return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'review' => $review, 'backoff' => $backoff, 'cursor' => $cursor];
}

/** What the Overview's "Now playing" card shows, or null. */
function now_playing_for(PDO $db, int $uid): ?array {
    $q = $db->prepare('SELECT artist_name, track_name, release_name, metadata_json, updated_at FROM playing_now WHERE user_id=?');
    $q->execute([$uid]);
    $p = $q->fetch();
    if (!$p) return null;
    $meta = json_decode((string)($p['metadata_json'] ?? ''), true) ?: [];
    // A "now playing" does not last for ever: it ends with the track when the player says how long it is, else after 10 minutes.
    $info = isset($meta['additional_info']) && is_array($meta['additional_info']) ? $meta['additional_info'] : [];
    $ms = $info['duration_ms'] ?? $meta['duration_ms'] ?? null;
    $sec = $info['duration'] ?? $meta['duration'] ?? null;
    $length = is_numeric($ms) ? (float)$ms / 1000 : (is_numeric($sec) ? (float)$sec : 0.0);
    $lifetime = $length > 0 ? min(3 * 3600, $length + 30) : 600;
    if (time() - (int)$p['updated_at'] > $lifetime) return null;
    $p['artwork_url'] = \App\Services\Library::artworkUrlForNames($db, $uid, (string)$p['artist_name'], $p['release_name'] !== null ? (string)$p['release_name'] : null, $meta);
    unset($p['metadata_json'], $p['updated_at']);
    return $p;
}

/** Human readable reason for a failed file upload. */
function artwork_upload_error(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows (upload_max_filesize is ' . ini_get('upload_max_filesize') . ').',
        UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
        UPLOAD_ERR_NO_FILE => 'No file was received.',
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not store the upload (check the PHP temp directory).',
        default => 'The upload failed (error ' . $code . ').',
    };
}

function artwork_release_exists(PDO $db, int $releaseId): bool
{
    $q = $db->prepare('SELECT 1 FROM releases WHERE id = ?');
    $q->execute([$releaseId]);

    return (bool)$q->fetchColumn();
}


/** The metadata job of a release MBID (status, attempts, last_error, available_at), or null when there is none. */
function release_metadata_job(PDO $db, string $mbid): ?array {
    $q = $db->prepare('SELECT status, attempts, last_error, available_at FROM metadata_jobs WHERE release_mbid=?');
    $q->execute([strtolower($mbid)]);
    $row = $q->fetch() ?: null;
    $q->closeCursor();
    return $row;
}

/**
 * The line under a release's MBID that says where the fetch of its details and cover stands ('' once it is done). A failed attempt
 * that will be tried again shows as under way (is-waiting: the page asks less often meanwhile); the error shows once all 5 failed.
 */
function release_metadata_line(?array $job): string {
    if ($job === null || $job['status'] === 'done') return '';
    $error = trim((string)($job['last_error'] ?? ''));
    $attempts = (int)$job['attempts'];
    if ($job['status'] === 'failed') {
        return '<p class="meta-status is-error">' . e(t('Details and cover could not be fetched from MusicBrainz (5 attempts): {error}. Use Refresh to try again.', ['error' => $error !== '' ? $error : t('unknown error')])) . '</p>';
    }
    $waiting = $attempts > 0 && (int)$job['available_at'] > time();
    return '<p class="meta-status is-busy' . ($waiting ? ' is-waiting' : '') . '"><span class="meta-spinner" aria-hidden="true"></span>' . e(t('Fetching details and cover from MusicBrainz… The page updates when they arrive.')) . '</p>';
}
/**
 * The release with this MusicBrainz MBID, for assigning tracks to it: the one already known, else a new release read from
 * MusicBrainz (title and artist credit). It goes to $artistId when the credit is that artist's name, otherwise to the artist of
 * that name (created when missing). A release of the same title and artist without an MBID gets this one instead of a twin.
 */
function release_for_mbid(PDO $db, int $uid, string $mbid, int $artistId): int {
    $q = $db->prepare('SELECT id FROM releases WHERE mbid=? ORDER BY id LIMIT 1');
    $q->execute([$mbid]);
    $known = $q->fetchColumn();
    $q->closeCursor();
    if ($known !== false) return \App\Services\Library::alias($db, $uid, 'release', (int)$known);

    // MusicBrainz, paced and in turn with the jobs; the session is released meanwhile, the lock right after.
    session_write_close();
    batch_lock('musicbrainz', true);
    try {
        $meta = metadata_mb_release($mbid);
    } finally {
        batch_unlock();
        session_reopen();
    }
    $title = trim((string)($meta['title'] ?? ''));
    if ($title === '') throw new RuntimeException('MusicBrainz has no title for this release.');

    $q = $db->prepare('SELECT name FROM artists WHERE id=?');
    $q->execute([$artistId]);
    $pageArtist = (string)$q->fetchColumn();
    $q->closeCursor();
    $credit = trim((string)($meta['artist'] ?? ''));
    if ($artistId < 1 || ($credit !== '' && !\App\Services\NameMatcher::same($credit, $pageArtist))) {
        $artistId = \App\Services\Library::artist($db, $credit !== '' ? $credit : 'Unknown artist', $uid);
    }

    $id = \App\Services\Library::releaseIdFor($db, $uid, $title, $artistId);
    if ($id !== null) {
        $q = $db->prepare('SELECT mbid FROM releases WHERE id=?');
        $q->execute([$id]);
        $has = strtolower(trim((string)$q->fetchColumn()));
        $q->closeCursor();
        if ($has === '') {
            $db->prepare('UPDATE releases SET mbid=?, last_error=NULL, looked_up_at=?, mbid_locked=0 WHERE id=?')->execute([$mbid, time(), $id]);
            $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$id]);
            return $id;
        }
        if ($has === $mbid) return $id;
    }
    $db->prepare('INSERT INTO releases (title, artist_id, mbid, looked_up_at) VALUES (?,?,?,?)')->execute([$title, $artistId, $mbid, time()]);
    return (int)$db->lastInsertId();
}