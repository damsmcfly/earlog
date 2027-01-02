<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Database\Database;
use App\Services\SecretBox;
require_once dirname(__DIR__) . '/app/Services/SecretBox.php';
require_once dirname(__DIR__) . '/app/workers.php';
require_once dirname(__DIR__) . '/app/api.php';

function json_response(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function request_json(): array {
    $value = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($value)) json_response(['error' => 'Invalid JSON body'], 400);
    return $value;
}
function api_user(PDO $db): ?array {
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization']
            ?? $headers['authorization']
            ?? '';
    }

    if (!preg_match('/^Token\s+(.+)$/i', trim($header), $m)) {
        return null;
    }

    $token = trim($m[1]);

    $stmt = $db->query(
        'SELECT id, username, token_hash FROM users'
    );

    foreach ($stmt->fetchAll() as $row) {
        if (
            !empty($row['token_hash']) &&
            password_verify($token, $row['token_hash'])
        ) {
            return $row;
        }
    }

    return null;
}
/** Whether the request carried an Authorization header at all, as PHP received it (to tell a wrong token from a lost header). */
function api_token_sent(): bool {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    return trim((string)$header) !== '';
}
/** The artists chosen in the shared artists modal, in order: an existing artist (id) or a new one (name + optional MBID or link). */
function artist_entries(): array {
    $ids = (array)($_POST['a_id'] ?? []);
    $names = (array)($_POST['a_name'] ?? []);
    $mbids = (array)($_POST['a_mbid'] ?? []);
    $out = [];
    foreach ($ids as $i => $rawId) {
        $id = (int)$rawId;
        $name = trim(preg_replace('/\s+/u', ' ', (string)($names[$i] ?? '')) ?? '');
        if ($id > 0) {
            $out[] = ['id' => $id, 'name' => '', 'mbid' => ''];
        } elseif ($name !== '') {
            $out[] = ['id' => null, 'name' => mb_substr($name, 0, 255, 'UTF-8'), 'mbid' => trim((string)($mbids[$i] ?? ''))];
        }
    }
    return $out;
}
/** The latest listens of the Overview with their covers and every artist to show (also used by the automatic refresh, /recent). */
function dashboard_recent(PDO $db, int $uid): array {
    $q = $db->prepare('SELECT artist_name,track_name,release_name,listened_at,metadata_json,artist_id,release_id,track_id FROM listens WHERE user_id=? ORDER BY listened_at DESC, id DESC LIMIT 10');
    $q->execute([$uid]);
    $rows = $q->fetchAll();
    foreach ($rows as &$r) {
        $r['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, $r['release_id'] !== null ? (int)$r['release_id'] : null, json_decode($r['metadata_json'] ?? '', true) ?: []);
        unset($r['metadata_json']);
    }
    unset($r);
    return \App\Services\Library::withArtistLists($db, $uid, $rows);
}
/**
 * The period of an Overview block ('top' | 'disc'): the one asked for ($key, from the dropdown), which is then remembered for that
 * block in a cookie (ov_top / ov_disc, a year), else the remembered one, else the block's default. Discoveries have no "all time".
 */
function overview_period(string $block, mixed $key = null, mixed $from = null, mixed $to = null): array {
    $fallback = $block === 'top' ? 'this-year' : 'this-month';
    $cookie = 'ov_' . $block;
    if (is_string($key) && $key !== '') {
        $p = \App\Services\Dashboard::period($key, $from, $to, $fallback);
        if ($block === 'disc' && $p['key'] === 'all') $p = \App\Services\Dashboard::period($fallback);
        $value = $p['key'] === 'custom' ? 'custom|' . $p['fromDate'] . '|' . $p['toDate'] : $p['key'];
        if (($_COOKIE[$cookie] ?? null) !== $value) {
            setcookie($cookie, $value, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        }
        return $p;
    }
    $saved = is_string($_COOKIE[$cookie] ?? null) ? explode('|', $_COOKIE[$cookie]) : [];
    $p = \App\Services\Dashboard::period($saved[0] ?? $fallback, $saved[1] ?? null, $saved[2] ?? null, $fallback);
    return ($block === 'disc' && $p['key'] === 'all') ? \App\Services\Dashboard::period($fallback) : $p;
}
/** Top artists ('top') or discoveries ('disc') of an Overview period (see App\Services\Dashboard), served as saved while only scrobbles came in since. */
function overview_block(PDO $db, int $uid, string $block, array $period) {
    $key = 'ov4-' . $block . ':' . profile_base() . ':' . $period['from'] . ':' . $period['to'];
    return \App\Services\ResultCache::remember($db, $uid, $key, $block === 'top'
        ? static fn() => \App\Services\Dashboard::topArtists($db, $uid, $period['from'], $period['to'])
        : static fn() => \App\Services\Dashboard::discoveries($db, $uid, $period['from'], $period['to']), null, true);
}
/**
 * The all-time hour / day / month charts and the growth chart (Timeline::overviewCharts()), served as saved while only scrobbles
 * came in since, like the all-time page. The Overview shows them all; the all-time page and the year pages show its growth chart.
 */
function overview_charts(PDO $db, int $uid): array {
    return \App\Services\ResultCache::remember($db, $uid, 'overview-charts', static fn() => \App\Services\Timeline::overviewCharts($db, $uid), null, true);
}
/**
 * A period page (all-time, YYYY, YYYY-MM, YYYY-MM-DD) as built by Timeline::build, from the cache. The all-time page and this year's
 * page change with every scrobble: they are served as saved and built again in the background (the newest listens on them are
 * read fresh anyway, see Timeline::refreshListens). A period that is over (a past year, month or day) only reads listens from before
 * its end: new scrobbles keep its saved page (see ResultCache::remember()'s $until); a change you make still builds it again.
 */
function timeline_cached(PDO $db, int $uid, string $period, int $pageNum): ?array {
    $until = null;
    if (preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/', $period, $pm)) {   // the period's end, in the server's time zone like Timeline::build
        $start = mktime(0, 0, 0, isset($pm[2]) && $pm[2] !== '' ? (int)$pm[2] : 1, isset($pm[3]) && $pm[3] !== '' ? (int)$pm[3] : 1, (int)$pm[1]);
        $end = isset($pm[3]) && $pm[3] !== '' ? strtotime('+1 day', $start) : (isset($pm[2]) && $pm[2] !== '' ? strtotime('+1 month', $start) : strtotime('+1 year', $start));
        if ($end !== false && $end <= time()) $until = $end;
    }
    // the profile prefix is in the key because the cached links carry it
    return \App\Services\ResultCache::remember($db, $uid, 'timeline9:' . profile_base() . ':' . $period . ':' . $pageNum,
        static fn() => \App\Services\Timeline::build($db, $uid, $period, $pageNum), null, $period === 'all-time' || $period === date('Y'), $until);
}

/**
 * library_rows() of one page of My Library's Artists, Releases or Tracks tab, from the cache: served as saved while only scrobbles
 * came in since and built again once the answer has left (so plays and order can be one visit behind, like Top); a change you make
 * builds it again. A period that is over (last month, last year, a past custom range) only reads listens from before its end: new
 * scrobbles keep it (see ResultCache::remember()'s $until). Asks for $perPage + 1 rows, to know whether there is a next page.
 */
function library_cached(PDO $db, int $uid, string $kind, int $perPage, int $pageNum, int $from, int $to, string $sort): array {
    return \App\Services\ResultCache::remember($db, $uid, 'library1:' . $kind . ':' . profile_base() . ':' . $pageNum . ':' . $sort . ':' . $from . '-' . $to,
        static fn(): array => library_rows($db, $uid, $kind, $perPage + 1, ($pageNum - 1) * $perPage, $from, $to, $sort), null, true, $to <= time() ? $to : null);
}

/** One page of My Library's Labels tab (Labels::library(), $perPage + 1 rows), from the cache like library_cached(); its key also has
 * the version of the label data, which the metadata jobs change without a form. */
function labels_cached(PDO $db, int $uid, int $perPage, int $pageNum, int $from, int $to, string $sort): array {
    return \App\Services\ResultCache::remember($db, $uid, 'labels2:' . profile_base() . ':' . $pageNum . ':' . $sort . ':' . $from . '-' . $to . ':' . \App\Services\Labels::dataVersion($db),
        static fn() => \App\Services\Labels::library($db, $uid, $perPage + 1, ($pageNum - 1) * $perPage, $from, $to, $sort), null, true);
}

/** The rows of My Library's Artists, Releases or Tracks tab ($kind: artists, releases, tracks), most played first, with their pictures and MBIDs. */
/** My Library's Period and Sort menus, from the query string: [sort key (Timeline::SORTS), period (Dashboard::period(), all time by default)]. */
function library_choice(): array {
    $sort = is_string($_GET['sort'] ?? null) && isset(\App\Services\Timeline::SORTS[$_GET['sort']]) ? $_GET['sort'] : 'plays';
    return [$sort, \App\Services\Dashboard::period($_GET['period'] ?? 'all', $_GET['from'] ?? null, $_GET['to'] ?? null, 'all')];
}

/**
 * The listens that may count for an artist through a credit, as an SQL table (id, listened_at, artist_id; binds :u): tracks and
 * releases credited to it or to a combination that includes it ("A & B" counts for A and for B), and listens scrobbled under such a
 * combination (unless that track's artists were edited). Those scrobbled under another artist are its credited plays (WHERE
 * artist_id IS NOT :a); with its own (artist_id = :a), every listen its page counts.
 */
function artist_credited_from(PDO $db, int $uid, int $aid): string {
    $comboIds = array_map(static fn(array $c): int => (int)$c['id'], \App\Services\ArtistCredits::combinedFor($db, $aid));
    $creditIn = implode(',', array_merge([$aid], $comboIds));   // integers only
    // A Various Artists release ignores its hand-made artist list (its tracks keep their own artists), here too.
    $variousIds = array_keys(\App\Services\Library::variousSet($db, $uid));
    $notVarious = $variousIds === [] ? '' : ' AND release_id NOT IN (' . implode(',', array_map('intval', $variousIds)) . ')';
    $comboListens = $comboIds === [] ? '' : ' UNION SELECT id, listened_at, artist_id FROM listens c WHERE c.user_id=:u AND c.artist_id IN (' . implode(',', $comboIds) . ')
                           AND NOT EXISTS (SELECT 1 FROM user_track_artists y WHERE y.user_id=:u AND y.track_id=c.track_id)';
    return '(
                           SELECT id, listened_at, artist_id FROM listens WHERE user_id=:u AND track_id IN (SELECT track_id FROM user_track_artists WHERE user_id=:u AND artist_id IN (' . $creditIn . '))
                           UNION SELECT id, listened_at, artist_id FROM listens WHERE user_id=:u AND release_id IN (SELECT release_id FROM user_release_artists WHERE user_id=:u AND artist_id IN (' . $creditIn . ')' . $notVarious . ')'
                           . $comboListens . '
                       )';
}

/**
 * The numbers of artists, releases and tracks of the Overview's cards (a few passes over the listens), served as saved while only
 * scrobbles came in since. @return array{0:int,1:int,2:int}
 */
function overview_counts(PDO $db, int $uid): array {
    return \App\Services\ResultCache::remember($db, $uid, 'ov-counts', static function () use ($db, $uid): array {
        $q = $db->prepare('SELECT COUNT(DISTINCT artist_name) FROM listens WHERE user_id=?'); $q->execute([$uid]); $artists = (int)$q->fetchColumn();
        // Counted on ids (index only); items scrobbled without an id are counted by name (an index seek finds out whether there are any).
        $q = $db->prepare('SELECT COUNT(DISTINCT release_id) FROM listens WHERE user_id=? AND release_id IS NOT NULL'); $q->execute([$uid]); $releases = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT COUNT(DISTINCT release_name) FROM listens WHERE user_id=? AND release_id IS NULL AND release_name IS NOT NULL AND release_name <> ''"); $q->execute([$uid]); $releases += (int)$q->fetchColumn();
        $q = $db->prepare('SELECT COUNT(DISTINCT track_id) FROM listens WHERE user_id=? AND track_id IS NOT NULL'); $q->execute([$uid]); $tracks = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT COUNT(DISTINCT track_name || char(0) || artist_name) FROM listens WHERE user_id=? AND track_id IS NULL"); $q->execute([$uid]); $tracks += (int)$q->fetchColumn();
        return [$artists, $releases, $tracks];
    }, null, true);
}
/** The number of labels with listens (the Overview's card), kept 10 minutes (new releases bring new labels with their details). */
function overview_label_count(PDO $db, int $uid): int {
    return \App\Services\ResultCache::remember($db, $uid, 'ov-labels', static fn(): int => \App\Services\Labels::count($db, $uid), 600);
}

/** $save false: the credited plays of the period are worked out, not saved in the cache (a period the pages do not show, see api_top()). */
function library_rows(PDO $db, int $uid, string $kind, int $limit, int $offset, int $from = 0, int $to = 4102444800, string $sort = 'plays', bool $save = true): array {
        $rows = \App\Services\Timeline::topRows($db, $uid, $from, $to, rtrim($kind, 's'), $limit, $offset, $sort);
        if ($kind === 'releases') {
            // Various Artists, or an artist list edited by hand, replaces the single artist.
            $labels = \App\Services\Library::releaseLabels($db, $uid);
            foreach ($rows as &$row) {
                if (!empty($row['release_id']) && isset($labels[(int)$row['release_id']])) {
                    $row['artist_name'] = $labels[(int)$row['release_id']]['label'];
                    $row['artist_id'] = $labels[(int)$row['release_id']]['artist_id'];
                }
            }
            unset($row);
        }
        if ($kind === 'tracks') {
            // Tracks whose artists the user edited show those artists.
            $trackLabels = \App\Services\Library::trackLabels($db, $uid);
            foreach ($rows as &$row) {
                if (!empty($row['track_id']) && isset($trackLabels[(int)$row['track_id']])) {
                    $row['artist_name'] = $trackLabels[(int)$row['track_id']]['label'];
                    $row['artist_id'] = $trackLabels[(int)$row['track_id']]['artist_id'];
                }
            }
            unset($row);
        }
        if ($kind !== 'artists') {
            foreach ($rows as &$row) {
                $row['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, !empty($row['release_id']) ? (int)$row['release_id'] : null, json_decode((string)($row['metadata_json'] ?? ''), true) ?: []);
                unset($row['metadata_json']);
            }
            unset($row);
        }
        if ($kind === 'artists') {
            // Cover of the artist's most-played release (as on the Overview and Timeline pages).
            foreach ($rows as &$row) {
                $row['artwork_url'] = \App\Services\Timeline::artistCover($db, $uid, (string)$row['name'], $from, $to, !empty($row['artist_id']) ? (int)$row['artist_id'] : null);
            }
            unset($row);
            // "+ N credited", as on the artist page: listens of the period that count for a combination it is part of ("A & B"
            // counts for A and for B). The rank stays on its own plays.
            $credited = $save ? \App\Services\CreditedArtists::playsCached($db, $uid, $from, $to)
                : array_map(static fn(array $s): int => $s['plays'], \App\Services\CreditedArtists::period($db, $uid, $from, $to));
            foreach ($rows as &$row) {
                $id = !empty($row['artist_id']) ? (int)$row['artist_id'] : 0;
                $row['credited_plays'] = max(0, (int)($credited[$id] ?? 0) - (int)$row['plays']);
            }
            unset($row);
        }
        if ($kind !== 'tracks') {
            // MBIDs for the MusicBrainz icons: of the artist (artists; the release's single artist) and of the release.
            $ids = static fn(string $col): array => array_values(array_unique(array_map('intval', array_filter(array_column($rows, $col)))));
            $mbids = static function (string $table, array $ids) use ($db): array {
                if ($ids === []) return [];
                return $db->query('SELECT id, mbid FROM ' . $table . ' WHERE mbid IS NOT NULL AND mbid <> \'\' AND id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
            };
            $artistMbids = $mbids('artists', $ids('artist_id'));
            $releaseMbids = $kind === 'releases' ? $mbids('releases', $ids('release_id')) : [];
            foreach ($rows as &$row) {
                $row['artist_mbid'] = (string)($artistMbids[(int)($row['artist_id'] ?? 0)] ?? '');
                $row['release_mbid'] = (string)($releaseMbids[(int)($row['release_id'] ?? 0)] ?? '');
            }
            unset($row);
        }
        return $rows;
}

/** Top or Discovery (or another whole-history page), from the cache; served as saved while only scrobbles came in since. */
function overview_cached(PDO $db, int $uid, string $page): ?array {
    // The pages built on release dates are built again once 100 more original dates have been fetched (they come with each release's details).
    $dates = in_array($page, ['decades', 'fresh-or-old'], true)
        ? ':' . intdiv((int)$db->query("SELECT COUNT(*) FROM release_groups WHERE first_date IS NOT NULL AND first_date <> ''")->fetchColumn(), 100) : '';
    return \App\Services\ResultCache::remember($db, $uid, 'overview11:' . profile_base() . ':' . $page . $dates . (['every-year' => ':4', 'comebacks' => ':4'][$page] ?? ''),   // every-year :4 the Tracks tab; comebacks :4 the Gaps order, the Tracks tab, the release of a track
        static fn() => \App\Services\Overviews::build($db, $uid, $page), null, in_array($page, ['top', 'discovery', 'monthly-top', 'lifespans', 'binges', 'comebacks', 'on-repeat', 'listening-clock', 'curiosity', 'decades', 'fresh-or-old', 'every-year', 'weird-stats'], true));
}

/** After a change, the slowest pages are built again in the background so the next visit does not wait for them. */
function warm_pages(PDO $db, int $uid): void {
    for ($i = 0; $i < 3; $i++) {
        $rev = \App\Services\ResultCache::revision();
        foreach (['all-time', date('Y')] as $period) timeline_cached($db, $uid, $period, 1);
        overview_charts($db, $uid);   // their growth chart (and the Overview's charts)
        [$libSort, $libPeriod] = ['plays', \App\Services\Dashboard::period('all')];   // My Library as it opens (library_choice()'s defaults)
        foreach (['artists', 'releases', 'tracks'] as $kind) library_cached($db, $uid, $kind, 100, 1, $libPeriod['from'], $libPeriod['to'], $libSort);
        labels_cached($db, $uid, 100, 1, $libPeriod['from'], $libPeriod['to'], $libSort);
        foreach (['top', 'discovery'] as $page) overview_cached($db, $uid, $page);
        if (\App\Services\ResultCache::revision() === $rev) break;   // no other change meanwhile: the pages are stored
    }
}

/**
 * Sends a picture file the browser may keep ($cacheControl), with a validator so a reload asks "changed?" and gets a short
 * 304 instead of the whole file again.
 */
function send_image(string $file, string $mime, string $cacheControl): never {
    $mtime = (int)filemtime($file);
    $etag = '"' . dechex($mtime) . '-' . dechex((int)filesize($file)) . '"';
    header_remove('Pragma');
    header_remove('Expires');
    header('Cache-Control: ' . $cacheControl);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    $match = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    $since = strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
    if (($match !== '' && in_array($etag, array_map('trim', explode(',', $match)), true)) || ($match === '' && $since !== false && $since >= $mtime)) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

function layout_page(string $title, string $view, array $vars = []): void {
    extract($vars, EXTR_SKIP);
    page($title, $view, $vars);
}

$db = Database::connection();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/1/')) {
    // API answers are read by programs: a PHP notice printed into one (a host that displays errors, a newer PHP that deprecates
    // something) would make the JSON unreadable and the scrobbler send the listen again. Notices still go to the error log.
    ini_set('display_errors', '0');
}

/* The user guide: the static pages of docs/, their screenshots (docs/assets/img/) and fonts (docs/assets/fonts/), readable by anyone (they hold nothing about the accounts of this server). */
if ($method === 'GET' && ($path === '/docs' || str_starts_with($path, '/docs/'))) {
    if ($path === '/docs') redirect('/docs/');
    $name = substr($path, 6);
    if ($name === '') $name = 'index.html';
    $types = ['html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'woff2' => 'font/woff2'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $file = dirname(__DIR__) . '/docs/' . $name;
    if (preg_match('#^(?:assets/(?:img/)?)?[a-z0-9-]+\.(html|css|js|svg|webp)$|^assets/fonts/[a-z0-9-]+\.woff2$#', $name) !== 1 || !is_file($file)) {
        http_response_code(404); page('Not found', 'not-found'); exit;
    }
    header('Content-Type: ' . $types[$ext]);
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($file);
    exit;
}

/* Profile URLs: every page of a profile lives under /u/<username>/… and anyone can read it, signed in or not. The prefix is removed
 * here and the rest is routed as before, with $uid = the profile's owner. Only GET pages (and the two live feeds of a page) live under
 * a profile; the editing endpoints (forms, modals, JSON) are not prefixed and always act on the signed-in account. */
$viewer = current_user();
$profileOwner = null;
$solo = solo_owner($db);
$feeds = ['/now-playing', '/recent', '/overview-block', '/artist-race.json'];
if ($solo !== null) {
    /* One account and registration closed: its pages live at the root of the site (/top.html, /artist/…). Links to /u/<name>/…
     * (any name: a former one too) lead to the same page without the prefix. */
    if (preg_match('#^/u/([^/]+)(/.*)?$#', $path, $pm)) {
        if ($method !== 'GET') { http_response_code(404); page('Not found', 'not-found'); exit; }
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        header('Location: ' . (($pm[2] ?? '') === '' ? '/' : $pm[2]) . ($qs !== '' ? '?' . $qs : ''), true, 302);
        exit;
    }
    $isOwner = $viewer !== null && (int)$viewer['id'] === (int)$solo['id'];
    if ($method === 'GET' && (is_page_path($path) || in_array($path, $feeds, true))) {
        if (!(int)$solo['public'] && !$isOwner) {   // a private profile: visitors are asked to sign in on the home page, the rest does not exist
            if ($path === '/') to_sign_in();
            http_response_code(404); page('Not found', 'not-found'); exit;
        }
        $profileOwner = $solo;
        profile_owner(['id' => (int)$solo['id'], 'username' => (string)$solo['username'], 'solo' => true]);
    }
    can_edit($isOwner);
} elseif (preg_match('#^/u/([^/]+)(/.*)?$#', $path, $pm)) {
    $askedName = rawurldecode($pm[1]);
    $q = $db->prepare('SELECT id, username, public FROM users WHERE username = ? COLLATE NOCASE ORDER BY username = ? DESC LIMIT 1');
    $q->execute([$askedName, $askedName]);
    $profileOwner = $q->fetch() ?: null;
    $q->closeCursor();
    $rest = $pm[2] ?? '';
    if ($profileOwner === null && $method === 'GET') {   // a former username: on to the account's current one
        $q = $db->prepare('SELECT u.username FROM username_history h JOIN users u ON u.id = h.user_id WHERE h.old_username = ?');
        $q->execute([$askedName]);
        $current = $q->fetchColumn();
        if ($current !== false) {
            $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
            redirect('/u/' . rawurlencode((string)$current) . ($rest === '' ? '/' : $rest) . ($qs !== '' ? '?' . $qs : ''));
        }
    }
    if ($profileOwner !== null && !(int)$profileOwner['public'] && ($viewer === null || (int)$viewer['id'] !== (int)$profileOwner['id'])) {
        $profileOwner = null;   // a private profile: only its owner sees it; anyone else gets the same 404 as for an unknown name
    }
    if ($profileOwner === null || $method !== 'GET' || ($rest !== '' && !is_page_path($rest) && !in_array($rest, $feeds, true))) {
        $profileOwner = null;
        http_response_code(404); page('Not found', 'not-found'); exit;
    }
    profile_base('/u/' . rawurlencode((string)$profileOwner['username']));
    profile_owner(['id' => (int)$profileOwner['id'], 'username' => (string)$profileOwner['username']]);
    can_edit($viewer !== null && (int)$viewer['id'] === (int)$profileOwner['id']);
    if ($rest === '' || $askedName !== $profileOwner['username']) {   // "/u/name" → "/u/name/", and the name as it is spelled
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        redirect(purl($rest === '' ? '/' : $rest) . ($qs !== '' ? '?' . $qs : ''));
    }
    $path = $rest;
} elseif ($viewer !== null) {
    profile_base('/u/' . rawurlencode((string)$viewer['username']));   // links from the account's own pages (settings…) go to its profile
    can_edit(true);
    if ($method === 'GET' && is_page_path($path)) {   // pages only exist under /u/<name>: on to the signed-in account's own
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        redirect($path . ($qs !== '' ? '?' . $qs : ''));
    }
}

/* Theme: a profile is shown with its owner's theme, the account's own pages (settings) with the account's. A visitor (not signed in)
   who picked another one in the sidebar's menu sees that one: only in their browser, nothing is stored on the server. */
$themeUid = $profileOwner !== null ? (int)$profileOwner['id'] : ($viewer !== null ? (int)$viewer['id'] : 0);
if ($themeUid > 0) {
    $q = $db->prepare('SELECT theme FROM users WHERE id = ?');
    $q->execute([$themeUid]);
    $savedTheme = \App\Services\Theme::decode((string)$q->fetchColumn());
    if ($viewer === null && ($picked = visitor_theme()) !== '') {
        $savedTheme = \App\Services\Theme::forVisitor($picked) ?? $savedTheme;
    }
    user_theme_css(\App\Services\Theme::css($savedTheme));
    page_scheme(\App\Services\Theme::scheme($savedTheme));
    tab_icon($savedTheme);   // the browser tab's icon in the theme's colours
    $q->closeCursor();   // a half-read query would keep an old snapshot, and later writes of this request could fail as "database is locked"
}

/* Language of the pages: the signed-in account's choice, else the browser's (a visitor sees a profile in their own language). */
$langChoice = '';
if ($viewer !== null) {
    $q = $db->prepare('SELECT language FROM users WHERE id = ?');
    $q->execute([(int)$viewer['id']]);
    $langChoice = (string)$q->fetchColumn();
    $q->closeCursor();
}
\App\I18n::set($langChoice !== '' ? $langChoice : \App\I18n::fromBrowser((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));

/* API endpoints */
if ($method === 'GET' && $path === '/health') json_response(['status' => 'ok', 'app' => 'earlog', 'version' => \App\Config::VERSION]);

/* ListenBrainz-compatible token validation */
if ($method === 'GET' && $path === '/1/validate-token') {
    $user = api_user($db);

    if (!$user) {
        json_response([
            'code' => 200,
            'message' => api_token_sent() ? 'Token invalid.' : 'No token received: send it as "Authorization: Token <your token>". If you did, the web server did not pass the header on (see public/.htaccess).',
            'valid' => false
        ]);
    }

    json_response([
        'code' => 200,
        'message' => 'Token valid.',
        'valid' => true,
        'user_name' => $user['username']
    ]);
}

if ($method === 'POST' && $path === '/1/submit-listens') {
    $user = api_user($db);
    if (!$user) json_response(['error' => 'Unauthorized'], 401);
    $body = request_json();
    $type = $body['listen_type'] ?? '';
    $payload = $body['payload'] ?? null;
    if (!in_array($type, ['single', 'import', 'playing_now'], true) || !is_array($payload) || count($payload) < 1 || count($payload) > 1000) {
        json_response(['error' => 'Invalid listen_type or payload'], 400);
    }
    if (($type === 'single' || $type === 'playing_now') && count($payload) !== 1) {
        json_response(['error' => 'This listen_type requires exactly one listen'], 400);
    }
    $insert = $db->prepare('INSERT INTO listens (user_id,listened_at,artist_name,track_name,release_name,metadata_json,artist_id,release_id,track_id) VALUES (?,?,?,?,?,?,?,?,?)');
    $playing = $db->prepare('INSERT INTO playing_now (user_id,artist_name,track_name,release_name,metadata_json,updated_at) VALUES (?,?,?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET artist_name=excluded.artist_name,track_name=excluded.track_name,release_name=excluded.release_name,metadata_json=excluded.metadata_json,updated_at=excluded.updated_at');
    $same = $db->prepare("SELECT 1 FROM listens WHERE user_id = ? AND listened_at = ? AND trim(json_extract(metadata_json, '$.artist_name')) = ? AND trim(json_extract(metadata_json, '$.track_name')) = ? LIMIT 1");
    $newMbids = [];
    foreach ($payload as $listen) {
        $meta = $listen['track_metadata'] ?? [];
        $artist = trim((string)($meta['artist_name'] ?? ''));
        $track = trim((string)($meta['track_name'] ?? ''));
        $release = isset($meta['release_name']) ? (string)$meta['release_name'] : null;
        if ($artist === '' || $track === '') json_response(['error' => 'artist_name and track_name are required'], 400);
        $encoded = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($type === 'playing_now') {
            $playing->execute([$user['id'], $artist, $track, $release, $encoded, time()]);
            $rm = '';
            $cands = [$meta];
            if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $cands[] = $meta['additional_info'];
            foreach ($cands as $c) {
                foreach (['release_mbid','release_mbid_id'] as $key) {
                    if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $rm = strtolower(trim($c[$key])); break 2; }
                }
            }
            if (preg_match('/^[a-f0-9-]{36}$/', $rm) && !\App\Services\Library::deadReleaseMbid($db, $rm)) {
                $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)')->execute([$rm]);
                $af = $db->prepare('SELECT artwork_file FROM release_cache WHERE release_mbid=?');
                $af->execute([$rm]);
                if (!$af->fetchColumn()) $newMbids[$rm] = true;
                $af->closeCursor();   // a half-read query would keep an old snapshot of the database during the lookups after the response
            }
        } else {
            $ts = filter_var($listen['listened_at'] ?? null, FILTER_VALIDATE_INT);
            if (!$ts || $ts < 1) json_response(['error' => 'A valid listened_at timestamp is required'], 400);
            // A listen already stored with the same second, artist and track as sent is the same scrobble sent again (a client
            // that retried because the answer was slow or lost): it is accepted and not stored twice, as ListenBrainz does.
            $same->execute([$user['id'], $ts, $artist, $track]);
            $already = $same->fetchColumn() !== false;
            $same->closeCursor();
            if ($already) continue;
            $ids = \App\Services\Library::resolve($db, (int)$user['id'], $artist, $track, $release, $meta);
            \App\Services\Library::applyScrobbleMbids($db, $ids, $meta);
            $ids = \App\Services\UserNames::decorate($db, (int)$user['id'], $ids);
            $insert->execute([$user['id'], $ts, $ids['artist_name'], $ids['track_name'], $ids['release_name'], $encoded, $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
            $listenId = (int)$db->lastInsertId();
            $relay = $db->prepare('SELECT enabled FROM relay_settings WHERE user_id=?');
            $relay->execute([$user['id']]);
            $relayOn = (int)$relay->fetchColumn() === 1;
            $relay->closeCursor();   // as above
            if ($relayOn) {
                $db->prepare('INSERT OR IGNORE INTO relay_jobs (user_id,listen_id) VALUES (?,?)')->execute([$user['id'], $listenId]);
            }
$releaseMbid = '';
$candidates = [$meta];
if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $candidates[] = $meta['additional_info'];
if (isset($meta['track_metadata']) && is_array($meta['track_metadata'])) $candidates[] = $meta['track_metadata'];
foreach ($candidates as $c) {
    foreach (['release_mbid','release_mbid_id','release_group_mbid','release_group_mbid_id'] as $key) {
        if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $releaseMbid = trim($c[$key]); break 2; }
    }
}
$releaseMbid = strtolower($releaseMbid);
if (preg_match('/^[a-f0-9-]{36}$/', $releaseMbid) && !\App\Services\Library::deadReleaseMbid($db, $releaseMbid)) {
    $st = $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)');
    $st->execute([$releaseMbid]);
    if ($st->rowCount() > 0) $newMbids[$releaseMbid] = true;
}
        }
    }
    // New release MBIDs are queued above; the lookups run right after the response (see auto_metadata_tick), paced and locked.
    auto_metadata_schedule();
    json_response(['status' => 'ok']);
}

/* The read API for other programs and websites: listens, now playing, the most played of a period (app/api.php). */
api_read_routes($db, $method, $path);


/*
 * The large version of a downloaded cover, for the zoom window. Covers are downloaded at 250 px; the first time one is opened large,
 * its 1200 px version (else 500 px) is fetched from the Cover Art Archive (the release's, else its release group's, as for the small one) and kept
 * in storage/artwork/full/. When there is none (or the Archive fails), the small one is sent and the Archive is not asked again for a day.
 */
if ($method === 'GET' && preg_match('#^/artwork/([a-fA-F0-9-]{36})/full$#', $path, $m)) {
    $mbid = strtolower($m[1]);
    $q = $db->prepare('SELECT artwork_file, release_group_mbid FROM release_cache WHERE release_mbid=?');
    $q->execute([$mbid]);
    $row = $q->fetch();
    $small = $row && $row['artwork_file'] ? \App\Shards::file(\App\Config::storage() . '/artwork', basename((string)$row['artwork_file'])) : '';
    if ($small === '' || !is_file($small)) { http_response_code(404); exit; }
    $dir = \App\Config::storage() . '/artwork/full';
    $found = array_values(array_filter(array_map(static fn(string $x): string => \App\Shards::file($dir, $mbid . '.' . $x), ['jpg', 'png', 'webp']), 'is_file'));
    $miss = \App\Shards::file($dir, $mbid . '.none', true);
    if ($found === [] && !(is_file($miss) && filemtime($miss) > time() - 86400)) {
        @set_time_limit(40);
        $urls = ['https://coverartarchive.org/release/' . $mbid . '/front-1200', 'https://coverartarchive.org/release/' . $mbid . '/front-500'];
        $rg = (string)($row['release_group_mbid'] ?? '');
        if (preg_match('/^[a-f0-9-]{36}$/', $rg) === 1) {
            $urls[] = 'https://coverartarchive.org/release-group/' . $rg . '/front-1200';
            $urls[] = 'https://coverartarchive.org/release-group/' . $rg . '/front-500';
        }
        foreach ($urls as $u) {
            try { $res = cover_fetch_parallel([$u])[0]; } catch (Throwable $e) { break; }
            [$img, $mime] = cover_classify($res, 'cover');
            if ($img !== null && @getimagesizefromstring($img) !== false) {
                $ext = str_contains($mime, 'png') ? 'png' : (str_contains($mime, 'webp') ? 'webp' : 'jpg');
                $to = \App\Shards::file($dir, $mbid . '.' . $ext, true);
                if (@file_put_contents($to, $img, LOCK_EX) !== false) $found = [$to];
                break;
            }
            if ($res['status'] !== 404) break;   // an error, not "no cover there": do not try the release group's
        }
        if ($found === []) @touch($miss); else @unlink($miss);
    }
    $file = $found[0] ?? $small;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
    if (!str_starts_with($mime, 'image/')) { http_response_code(404); exit; }
    send_image($file, $mime, $found !== [] ? 'public, max-age=2592000' : 'no-cache');
}

/* Locally cached release artwork. Only UUID-like MusicBrainz IDs are accepted. */
if ($method === 'GET' && preg_match('#^/artwork/([a-fA-F0-9-]{36})$#', $path, $m)) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // many covers load at once: do not make them wait for each other
    $q = $db->prepare('SELECT artwork_file, fetched_at FROM release_cache WHERE release_mbid=?');
    $q->execute([strtolower($m[1])]);
    $row = $q->fetch();
    $file = $row ? $row['artwork_file'] : null;
    $full = $file ? \App\Shards::file(\App\Config::storage() . '/artwork', basename((string)$file)) : '';
    if (!$file || !is_file($full)) { http_response_code(404); exit; }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($full) ?: 'application/octet-stream';
    if (!str_starts_with($mime, 'image/')) { http_response_code(404); exit; }
    // The address carries the cover's version (Library::coverVersion()): a cover fetched again gets a new one, so this one is kept a
    // year. Without it, or with an older one (a page saved before), a week, then "changed?".
    $current = isset($_GET['v']) && (string)$_GET['v'] === \App\Services\Library::coverVersion($row['fetched_at']);
    send_image($full, $mime, $current ? 'public, max-age=31536000, immutable' : 'public, max-age=604800');
}

if ($method === 'POST' && !preg_match('#-batch$#', $path) && $path !== login_path() && $path !== '/logout') {
    // Every change a person makes invalidates the saved timeline pages (once the request has finished writing); signing in or out
    // changes no data. Once the answer has been sent, the slowest pages are built again so the next visit does not wait for them.
    register_shutdown_function(static function () use ($db, $viewer): void {
        \App\Services\ResultCache::bump();
        if ($viewer !== null) {
            \App\Services\ResultCache::later(static fn() => warm_pages($db, (int)$viewer['id']));   // runs last: after every other shutdown write
        }
    });
}
/* Artist pictures added by hand (the gallery): the file name is random and never reused, so the browser may keep them for good. */
if ($method === 'GET' && preg_match('#^/artist-image/g/(\d+-[a-f0-9]{12})(/full)?$#', $path, $m)) {
    $file = \App\Services\ArtistImages::galleryPath($m[1], !empty($m[2]));
    if ($file === null) { http_response_code(404); exit; }
    send_image($file, 'image/jpeg', 'public, max-age=31536000, immutable');
}
if ($method === 'GET' && preg_match('#^/artist-image/([a-f0-9]{16})(/full)?$#', $path, $m)) {
    // Cached artist pictures, for everyone (profiles are public). A missing picture is a plain 404. The large one of a Deezer picture
    // is replaced by Deezer's 1000 px version the first time it is asked for (the zoom window), see ArtistImages::upgradeFull().
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (!empty($m[2])) {
        @set_time_limit(40);
        \App\Services\ArtistImages::upgradeFull($m[1]);
    }
    $file = \App\Services\ArtistImages::imagePathForKey($m[1], !empty($m[2]));
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    // The small picture's address carries the file's date (?v=, ArtistImages::deezerUrl()): a picture fetched again gets a new one,
    // so this one is kept a year. Otherwise (the large one, an older address) 30 days, then "changed?".
    $current = empty($m[2]) && isset($_GET['v']) && (string)$_GET['v'] === (string)(int)@filemtime($file);
    send_image($file, 'image/jpeg', $current ? 'public, max-age=31536000, immutable' : 'public, max-age=2592000');
}
/* A label's logo (App\Services\LabelLogos): one PNG, its URL carries the version (?v=hash). */
if ($method === 'GET' && preg_match('#^/label-logo/(\d+)$#', $path, $m)) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $logo = \App\Services\LabelLogos::forLabel($db, (int)$m[1]);
    $file = $logo !== null ? \App\Services\LabelLogos::path((int)$m[1], $logo['hash']) : '';
    if ($logo === null || !is_file($file)) { http_response_code(404); exit; }
    send_image($file, 'image/png', 'public, max-age=31536000, immutable');
}
/* Custom release artwork: thumbnail by default, "/full" for the big one, ?download=1 to save it (for a MusicBrainz upload). */
if ($method === 'GET' && preg_match('#^/artwork/release/(\d+)(/full)?$#', $path, $m)) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();   // many covers load at once: do not make them wait for each other
    }

    $releaseId = (int)$m[1];
    $isFull = !empty($m[2]);
    $row = \App\Services\Artwork::forRelease($db, $releaseId);   // for everyone: profiles are public
    $file = $row !== null ? \App\Services\Artwork::path($releaseId, $row['hash'], $isFull) : '';

    if ($row === null || !is_file($file)) {
        http_response_code(404);
        exit;
    }

    if (isset($_GET['download'])) {
        header('Content-Disposition: attachment; filename="cover-' . $releaseId . '.jpg"');
        send_image($file, 'image/jpeg', 'private, no-store');
    }
    send_image($file, 'image/jpeg', 'public, max-age=31536000, immutable');   // the URL carries the version (?v=hash)
}

/* Web application */
if ($method === 'GET' && $path === login_path()) {
    if (current_user()) redirect('/');
    page('Sign in', 'auth', ['mode' => 'login', 'registration' => registration_open($db)]);
    exit;
}
if ($method === 'POST' && $path === login_path()) {
    verify_csrf();
    $login = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (($wait = \App\Services\LoginThrottle::wait($db, $ip, $login)) > 0) {
        flash('error', t('Too many failed sign-ins. Try again in {time}.', ['time' => \App\Services\LoginThrottle::describe($wait)]));
        redirect(login_path());
    }
    $q = $db->prepare('SELECT * FROM users WHERE username = :login COLLATE NOCASE OR email = :email ORDER BY username = :login DESC LIMIT 1');
    $q->execute([':login' => $login, ':email' => strtolower($login)]);
    $user = $q->fetch();
    if (!$user || !password_check($password, (string)$user['password_hash'])) {
        \App\Services\LoginThrottle::failed($db, $ip, $login);
        flash('error', t('Invalid username/email or password.'));
        redirect(login_path());
    }
    \App\Services\LoginThrottle::succeeded($db, $ip, $login);
    if (password_outdated((string)$user['password_hash'])) {   // e.g. an older bcrypt hash: store the current kind now that we have the password
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_make($password), (int)$user['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => (int)$user['id'], 'username' => $user['username'], 'email' => $user['email']];
    redirect('/');
}
if ($method === 'GET' && $path === '/register') {
    if (current_user()) redirect('/');
    if (!registration_open($db)) {
        if (login_hidden()) to_sign_in();   // nothing leads to a hidden sign-in page
        flash('error', t('New accounts cannot be created on this server.'));
        redirect('/login');
    }
    page('Create account', 'auth', ['mode' => 'register', 'registration' => true]);
    exit;
}
if ($method === 'POST' && $path === '/register') {
    verify_csrf();
    if (!registration_open($db)) {
        if (login_hidden()) to_sign_in();   // nothing leads to a hidden sign-in page
        flash('error', t('New accounts cannot be created on this server.'));
        redirect('/login');
    }
    $username = trim((string)($_POST['username'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    if (!valid_username($username)) {
        flash('error', t(USERNAME_RULE));
        redirect('/register');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', t('Enter a valid email address.'));
        redirect('/register');
    }
    if (($problem = password_problem($password)) !== null) {
        flash('error', t($problem));
        redirect('/register');
    }
    if (username_taken($db, $username)) {
        flash('error', t('That username is already taken (usernames are the same whatever their case).'));
        redirect('/register');
    }
    $token = bin2hex(random_bytes(24));
    try {
        $q = $db->prepare('INSERT INTO users (username,email,password_hash,token_hash,created_at) VALUES (?,?,?,?,?)');
        $q->execute([$username, $email, password_make($password), password_hash($token, PASSWORD_DEFAULT), time()]);
    } catch (PDOException $e) {
        flash('error', t('That username or email is already registered.'));
        redirect('/register');
    }
    $id = (int)$db->lastInsertId();
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $id, 'username' => $username, 'email' => $email];
    $_SESSION['new_api_token'] = $token;
    redirect('/settings');
}
if ($method === 'POST' && $path === '/logout') {
    verify_csrf();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    redirect(login_path());   // the person signing out may know the hidden address
}

if ($method === 'GET' && $path === '/albums') redirect('/releases');   // old bookmarks
if ($method === 'GET' && $path === '/library') redirect('/artists');    // My Library opens on its first tab
$user = current_user();
if (!$user && $profileOwner === null) {   // a visitor outside any profile: the home page and settings ask to sign in, the rest does not exist
    if (in_array($path, ['/', '/settings'], true)) to_sign_in();
    http_response_code(404); page('Not found', 'not-found'); exit;
}
if ($user || $profileOwner !== null) {
    $uid = $profileOwner !== null ? (int)$profileOwner['id'] : (int)$user['id'];   // on a profile, everything shown is its owner's
    \App\Services\ArtistBadges::boot($db, $uid);   // badges next to artist names, loaded on first use
    \App\Services\ArtistImages::setViewer($uid);   // artist pictures: this profile's picks (the gallery)
    /* Listening history: the page of the newest day with listens (today's page as soon as there is one) */
    if ($method === 'GET' && $path === '/today.html') {
        $q = $db->prepare('SELECT MAX(listened_at) FROM listens WHERE user_id = ? AND listened_at < ?');
        $q->execute([$uid, strtotime('tomorrow')]);   // a listen dated in the future does not count
        $last = $q->fetchColumn();
        redirect($last ? '/' . date('Y-m-d', (int)$last) . '.html' : '/all-time.html');
    }
    /* Whole-history pages: top.html, discovery.html, pixel-grid.html, year-to-year.html */
    if ($method === 'GET' && preg_match('#^/(top|discovery|pixel-grid|year-to-year|monthly-top|lifespans|binges|comebacks|on-repeat|listening-clock|curiosity|decades|fresh-or-old|every-year|weird-stats)\.html$#', $path, $m)) {
        @set_time_limit(120);
        if (isset($_GET['profile'])) \App\Services\Profile::enable();
        $built = overview_cached($db, $uid, $m[1]);
        if ($built === null) { http_response_code(404); page('Not found', 'not-found'); exit; }
        $built[1]['pageTitle'] = ['top' => t_key('Top'), 'discovery' => t_key('Discovery'), 'pixel-grid' => t_key('Pixel Grid'), 'year-to-year' => t_key('Year-to-Year'), 'monthly-top' => t_key('Artist of the month'), 'lifespans' => t_key('Lifespans'), 'binges' => t_key('Binges'), 'comebacks' => t_key('Comebacks'), 'on-repeat' => t_key('On repeat'), 'listening-clock' => t_key('Listening clock'), 'curiosity' => t_key('Curiosity meter'), 'decades' => t_key('Release decades'), 'fresh-or-old' => t_key('Fresh or old'), 'every-year' => t_key('Every year'), 'weird-stats' => t_key('Weird stats')][$m[1]];
        page('Timeline', $built[0], $built[1]);
        exit;
    }
    /* Weird stats' lists: the days behind the Eddington number, and the artists, releases or tracks behind the cut-over point (as in My Library) */
    if ($method === 'GET' && $path === '/eddington.html') {
        $ed = \App\Services\ResultCache::remember($db, $uid, 'eddington:' . profile_base(), static fn() => \App\Services\WeirdStats::eddingtonDays($db, $uid));
        page('Timeline', 'eddington', ['nav' => 'weird', 'pageTitle' => t_key('Eddington number'), 'e' => $ed['e'], 'days' => $ed['days']]);
        exit;
    }
    if ($method === 'GET' && $path === '/cut-over.html') {
        $kind = in_array($_GET['kind'] ?? '', ['releases', 'tracks'], true) ? (string)$_GET['kind'] : 'artists';
        $cut = \App\Services\WeirdStats::cutOver($db, $uid, rtrim($kind, 's'));
        $rows = $cut > 0 ? library_rows($db, $uid, $kind, $cut, 0) : [];
        $pageNum = 1; $hasNext = false; $offset = 0; $perPage = $cut;
        $cutSub = ['artists' => [t_key('{n} artist with at least {n} listen each'), t_key('{n} artists with at least {n} listens each')],
            'releases' => [t_key('{n} release with at least {n} listen each'), t_key('{n} releases with at least {n} listens each')],
            'tracks' => [t_key('{n} track with at least {n} listen each'), t_key('{n} tracks with at least {n} listens each')]][$kind];
        $plainList = ['heading' => t('Cut-over point'), 'headSub' => tn($cut, $cutSub[0], $cutSub[1]),
            'crumbs' => [[t('Nerd corner'), purl('/nerd-corner.html')], [t('Weird stats'), purl('/weird-stats.html') . ($kind !== 'artists' ? '?kind=' . $kind : '')], [t('Cut-over point'), null]]];
        page('Timeline', 'stats', ['nav' => 'weird', 'pageTitle' => t_key('Cut-over point'), 'kind' => $kind, 'rows' => $rows, 'pageNum' => 1, 'perPage' => $perPage, 'hasNext' => false, 'offset' => 0, 'plainList' => $plainList]);
        exit;
    }
    /* Nerd corner: a card for each of the whole-history charts (views/nerd-corner.php), the sidebar's one link to them. */
    if ($method === 'GET' && $path === '/nerd-corner.html') {
        page('Timeline', 'nerd-corner', ['nav' => 'nerd', 'pageTitle' => t_key('Nerd corner')]);
        exit;
    }
    /* Artist race: the most played artists to pick from (saved, served as saved while only scrobbles came in since), and the listens
     * per day of the ones picked, for the chart (assets/race.js). */
    if ($method === 'GET' && $path === '/artist-race.html') {
        $candidates = \App\Services\ResultCache::remember($db, $uid, 'race-list', static fn() => \App\Services\ArtistRace::candidates($db, $uid), null, true);
        page('Timeline', 'artist-race', ['candidates' => $candidates, 'nav' => 'race', 'pageTitle' => t_key('Artist race'),
            'maxShown' => \App\Services\ArtistRace::MAX_SHOWN, 'seriesUrl' => purl('/artist-race.json')]);
        exit;
    }
    if ($method === 'GET' && $path === '/artist-race.json') {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))), static fn(int $i): bool => $i > 0));
        header('Cache-Control: private, max-age=60');
        json_response(\App\Services\ArtistRace::series($db, $uid, $ids));
    }
    /* Period pages: all-time.html, YYYY.html, YYYY-MM.html, YYYY-MM-DD.html */
    if ($method === 'GET' && preg_match('#^/(all-time|\d{4}(?:-\d{2}){0,2})\.html$#', $path, $m)) {
        if (isset($_GET['profile'])) \App\Services\Profile::enable();
        $pageNum = max(1, (int)($_GET['listens'] ?? $_GET['page'] ?? 1));   // ?listens=N, the list's pager (?page=N: older links)
        $built = timeline_cached($db, $uid, $m[1], $pageNum);
        if ($built === null) { http_response_code(404); page('Not found', 'not-found'); exit; }
        if ($built[0] === 'timeline' && ($m[1] === 'all-time' || $m[1] === date('Y'))) {
            $built[1] = \App\Services\Timeline::refreshListens($db, $uid, $built[1], $m[1], $pageNum);   // the newest listens are never from the cache
        }
        if (array_key_exists('growthYear', $built[1])) {   // the all-time and year pages: the growth chart, shared with the Overview
            $built[1]['growth'] = overview_charts($db, $uid)['growth'];
            \App\Services\Profile::lap('growth chart');
        }
        $built[1]['pageTitle'] = $m[1] === 'all-time' ? 'All-time' : $m[1];
        page('Timeline', $built[0], $built[1]);
        exit;
    }
    if ($method === 'GET' && $path === '/') {
        // The numbers of artists, releases and tracks (a few passes over the listens), served as saved while only scrobbles came in since.
        // The listen count is read each time (one quick pass on an index): it moves with every scrobble.
        $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id=?'); $q->execute([$uid]); $total = (int)$q->fetchColumn();
        [$artists, $releases, $tracks] = overview_counts($db, $uid);
        $labelCount = overview_label_count($db, $uid);
        $recent = dashboard_recent($db, $uid);
        // Top artists and discoveries of the chosen periods (?top=… / ?disc=…, the dropdowns' no-JavaScript fallback; see /overview-block).
        $topPeriod = overview_period('top', $_GET['top'] ?? null, $_GET['top_from'] ?? null, $_GET['top_to'] ?? null);
        $discPeriod = overview_period('disc', $_GET['disc'] ?? null, $_GET['disc_from'] ?? null, $_GET['disc_to'] ?? null);
        $ovTop = overview_block($db, $uid, 'top', $topPeriod);
        $ovDisc = overview_block($db, $uid, 'disc', $discPeriod);
        // Day-based blocks, keyed by date. Heatmap and stat strip: served as saved while only scrobbles came in since (a full pass over
        // the listens); on this day only reads previous years, which new scrobbles do not change: kept for the day.
        $day = date('Y-m-d');
        $days = $total > 0 ? \App\Services\ResultCache::remember($db, $uid, 'ov-days4:' . profile_base() . ':' . $day, static fn() => \App\Services\Dashboard::days($db, $uid), null, true) : null;
        $onThisDay = $total > 0 ? \App\Services\ResultCache::remember($db, $uid, 'ov-otd2:' . profile_base() . ':' . $day, static fn() => \App\Services\Dashboard::onThisDay($db, $uid), 86400) : ['years' => 0, 'days' => []];
        $playing = now_playing_for($db, $uid);
        // The all-time charts (hours, days, months, growth), served as saved while only scrobbles came in since, like the all-time page.
        $overviewCharts = $total > 0 ? overview_charts($db, $uid) : ['charts' => [], 'growth' => null];
        $charts = $overviewCharts['charts'];
        $growth = $overviewCharts['growth'];
        page('Overview', 'dashboard', compact('total','artists','releases','tracks','labelCount','recent','playing','charts','growth','topPeriod','discPeriod','ovTop','ovDisc','days','onThisDay'));
        exit;
    }
    /* One block of the Overview for another period (Top artists, Recent discoveries), for the period dropdowns. */
    if ($method === 'GET' && $path === '/overview-block') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $block = (string)($_GET['block'] ?? '');
        if (!in_array($block, ['top', 'disc'], true)) json_response(['ok' => false, 'error' => 'Unknown block.'], 400);
        $ovPeriod = overview_period($block, $_GET['period'] ?? null, $_GET['from'] ?? null, $_GET['to'] ?? null);   // remembered for the block
        if ($block === 'top') $ovTop = overview_block($db, $uid, 'top', $ovPeriod);
        else $ovDisc = overview_block($db, $uid, 'disc', $ovPeriod);
        ob_start();
        require dirname(__DIR__) . '/views/partials/' . ($block === 'top' ? 'ov-top-artists.php' : 'ov-discoveries.php');
        json_response(['ok' => true, 'html' => (string)ob_get_clean()]);
    }
    /* The "Recently played" list of the Overview, for its automatic refresh. */
    if ($method === 'GET' && $path === '/recent') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Cache-Control: no-store');
        $recent = dashboard_recent($db, $uid);
        ob_start();
        require dirname(__DIR__) . '/views/partials/recent-list.php';
        $html = (string)ob_get_clean();
        json_response(['ok' => true, 'stamp' => md5($html), 'html' => $html]);
    }
    /* Delete listens of THIS user, then remove what nothing uses any more (see ListenCleanup for the exact rules). */
    if ($method === 'POST' && $path === '/history/delete') {
        verify_csrf();
        $search = trim((string)($_POST['q'] ?? ''));
        $pageNum = max(1, (int)($_POST['page'] ?? 1));
        $back = listens_back((string)($_POST['back'] ?? ''));   // a day page or an entity's Listens tab deletes too and goes back to itself
        $historyUrl = static function (int $page) use ($search, $back): string {
            if ($back !== '') return $back;
            $params = array_filter(['q' => $search, 'type' => $search !== '' ? 'listens' : null, 'page' => $page > 1 ? $page : null], static fn($v): bool => $v !== null && $v !== '');
            return '/history' . ($params ? '?' . http_build_query($params) : '');
        };
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['listen_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        if ($ids === []) { flash('error', t('Select at least one listen to delete.')); redirect($historyUrl($pageNum)); }
        if (count($ids) > 500) { flash('error', t('Select at most {n} listens at a time.', ['n' => num(500)])); redirect($historyUrl($pageNum)); }
        try {
            $res = \App\Services\ListenCleanup::delete($db, $uid, $ids);
        } catch (Throwable $e) {
            flash('error', t('Nothing was deleted: {error}', ['error' => $e->getMessage()]));
            redirect($historyUrl($pageNum));
        }
        // stay on a page that still exists
        [$where, $args] = $search !== '' ? \App\Services\Library::searchCondition($db, $uid, $search) : ['user_id = ?', [$uid]];
        $q = $db->prepare("SELECT COUNT(*) FROM listens WHERE $where"); $q->execute($args);
        $pageNum = min($pageNum, max(1, (int)ceil((int)$q->fetchColumn() / 30)));
        $removed = [];
        foreach (['tracks' => ['{n} track', '{n} tracks'], 'releases' => ['{n} release', '{n} releases'], 'artists' => ['{n} artist', '{n} artists']] as $key => $words) {
            if ($res[$key] > 0) $removed[] = tn($res[$key], $words[0], $words[1]);
        }
        flash('success', tn($res['listens'], 'Deleted {n} listen.', 'Deleted {n} listens.') . ($removed ? ' ' . t('Also removed {list} that nothing uses any more.', ['list' => implode(', ', $removed)]) : ''));
        redirect($historyUrl($pageNum));
    }
    /* Move listens of THIS user to another release (day pages, listen searches): past listens only, no rule for later scrobbles.
       To a release of the library, or to a new one (same title or another, optional MBID). Undone in Settings › Merges. */
    if ($method === 'POST' && $path === '/history/move-listens') {
        verify_csrf();
        $search = trim((string)($_POST['q'] ?? ''));
        $pageNum = max(1, (int)($_POST['page'] ?? 1));
        $back = listens_back((string)($_POST['back'] ?? ''));
        $back = $back !== '' ? $back
            : '/history?' . http_build_query(array_filter(['q' => $search, 'type' => 'listens', 'page' => $pageNum > 1 ? $pageNum : null], static fn($v): bool => $v !== null && $v !== ''));
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['listen_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        if ($ids === []) { flash('error', t('Select at least one listen to move.')); redirect($back); }
        if (count($ids) > \App\Services\ListenMoves::MAX) { flash('error', t('Select at most {n} listens at a time.', ['n' => num(\App\Services\ListenMoves::MAX)])); redirect($back); }

        $created = false;
        if (($_POST['dest'] ?? 'existing') === 'new') {
            $newTitle = trim(preg_replace('/\s+/u', ' ', (string)($_POST['new_title'] ?? '')) ?? '');
            if ($newTitle === '') { flash('error', t('Enter a title for the new release.')); redirect($back); }
            if (mb_strlen($newTitle, 'UTF-8') > 255) { flash('error', t('The title is too long (255 characters at most).')); redirect($back); }
            $rawMbid = trim((string)($_POST['new_mbid'] ?? ''));
            $newMbid = $rawMbid === '' ? '' : mbid_from_input($rawMbid, 'release');
            if ($rawMbid !== '' && $newMbid === '') { flash('error', t('Enter a release MBID or a MusicBrainz release link, or leave it empty.')); redirect($back); }
            // The new release belongs to the artist most of the listens are by (their track's artist).
            $in = implode(',', array_fill(0, count($ids), '?'));
            $q = $db->prepare("SELECT COALESCE(t.artist_id, l.artist_id) AS a, COUNT(*) AS n FROM listens l LEFT JOIN tracks t ON t.id = l.track_id
                               WHERE l.user_id = ? AND l.id IN ($in) AND COALESCE(t.artist_id, l.artist_id) IS NOT NULL GROUP BY a ORDER BY n DESC LIMIT 1");
            $q->execute(array_merge([$uid], $ids));
            $newArtist = $q->fetchColumn(); $q->closeCursor();
            if ($newArtist === false) { flash('error', t('None of the selected listens could be moved.')); redirect($back); }
            [$to, $created] = \App\Services\Merger::newDestination($db, $uid, $newTitle, (int)$newArtist, $newMbid);
        } else {
            $to = (int)($_POST['dest_release_id'] ?? 0);
            if ($to < 1 || \App\Services\Merger::find($db, 'release', $to) === null || !\App\Services\Merger::inLibrary($db, $uid, 'release', $to)) {
                flash('error', t('Pick one of your releases to move the listens to.'));
                redirect($back);
            }
        }
        try {
            $res = \App\Services\ListenMoves::move($db, $uid, $ids, $to);
        } catch (Throwable $e) {
            if ($created) $db->prepare('DELETE FROM releases WHERE id=?')->execute([$to]);
            flash('error', t('Nothing was moved: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        if ($res['moved'] === 0) {
            if ($created) $db->prepare('DELETE FROM releases WHERE id=?')->execute([$to]);
            flash('error', t('Nothing was moved: the selected listens are already on that release.'));
            redirect($back);
        }
        $dq = $db->prepare('SELECT title FROM releases WHERE id=?'); $dq->execute([$to]); $destTitle = (string)$dq->fetchColumn(); $dq->closeCursor();
        $n = $res['moved'];
        flash('success', ($created ? tn($n, 'Moved {n} listen to “{title}” (a new release with its own page).', 'Moved {n} listens to “{title}” (a new release with its own page).', ['title' => $destTitle])
                                    : tn($n, 'Moved {n} listen to “{title}”.', 'Moved {n} listens to “{title}”.', ['title' => $destTitle]))
            . ' ' . t('Later scrobbles are not affected. You can undo this in Settings › Merges.'));
        redirect($back);
    }
    /* Undo a move of listens (Settings › Merges): they go back where they were. */
    if ($method === 'POST' && preg_match('#^/listen-moves/(\d+)/undo$#', $path, $m)) {
        verify_csrf();
        try {
            $res = \App\Services\ListenMoves::undo($db, $uid, (int)$m[1]);
        } catch (Throwable $e) {
            flash('error', 'Undo failed, nothing was changed: ' . $e->getMessage());
            redirect('/settings#merges');
        }
        $n = $res['listens'];
        flash('success', $n > 0 ? 'Move undone: ' . number_format($n) . ($n === 1 ? ' listen is' : ' listens are') . ' back where ' . ($n === 1 ? 'it was' : 'they were') . '.' : 'Move removed: none of its listens were still where it put them.');
        redirect('/settings#merges');
    }
    if ($method === 'GET' && $path === '/history') {
        $search = trim((string)($_GET['q'] ?? ''));
        if ($search === '') redirect('/today.html');   // without a search, the listening history is the day pages
        $type = (string)($_GET['type'] ?? '');
        if ($type !== 'listens') {
            // Results by kind: artists, releases and tracks whose name contains the term (a few of each, or one kind in full, 100 a page).
            $pageTitle = t('Search: {q}', ['q' => $search]);
            $sections = [];
            if (in_array($type, \App\Services\Search::KINDS, true)) {
                $pageNum = max(1, min(1000, (int)($_GET['page'] ?? 1)));
                $perPage = 100;
                $sections[$type] = \App\Services\Search::find($db, $uid, $type, $search, $perPage, ($pageNum - 1) * $perPage);
            } else {
                $type = '';
                $pageNum = 1;
                $perPage = 0;
                foreach (['artists' => 12, 'releases' => 12, 'tracks' => 20] as $kind => $few) {
                    $sections[$kind] = \App\Services\Search::find($db, $uid, $kind, $search, $few);
                }
            }
            [$where, $args] = \App\Services\Library::searchCondition($db, $uid, $search);
            $q = $db->prepare("SELECT COUNT(*) FROM listens WHERE $where"); $q->execute($args); $listenCount = (int)$q->fetchColumn();
            page('Search', 'search', compact('pageTitle', 'search', 'type', 'sections', 'pageNum', 'perPage', 'listenCount'));
            exit;
        }
        $pageNum = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 30; $offset = ($pageNum - 1) * $perPage;
        [$where, $args] = \App\Services\Library::searchCondition($db, $uid, $search);
        $q = $db->prepare("SELECT COUNT(*) FROM listens WHERE $where"); $q->execute($args); $count = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT id,artist_name,track_name,release_name,listened_at,metadata_json,artist_id,release_id,track_id FROM listens WHERE $where ORDER BY listened_at DESC, id DESC LIMIT $perPage OFFSET $offset"); $q->execute($args); $rows = $q->fetchAll();
        foreach ($rows as &$row) {
            $row['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, $row['release_id'] !== null ? (int)$row['release_id'] : null, json_decode($row['metadata_json'] ?? '', true) ?: []);
        }
        unset($row);
        $rows = \App\Services\Library::withArtistLists($db, $uid, $rows);
        $pageTitle = $search !== '' ? t('Search: {q}', ['q' => $search]) : null;
        page('Listening history', 'history', compact('pageTitle', 'rows','search','pageNum','perPage','count'));
        exit;
    }
    /* My Library's Labels tab: labels by plays or another order, over a period (App\Services\Labels::library()), 100 a page. */
    if ($method === 'GET' && $path === '/labels') {
        $kind = 'labels';
        $perPage = 100;
        $pageNum = max(1, min(1000, (int)($_GET['page'] ?? 1)));
        $offset = ($pageNum - 1) * $perPage;
        [$libSort, $libPeriod] = library_choice();
        $rows = labels_cached($db, $uid, $perPage, $pageNum, $libPeriod['from'], $libPeriod['to'], $libSort);
        $hasNext = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);
        $pageTitle = 'Labels';
        page('My Library', 'stats', compact('pageTitle', 'kind', 'rows', 'pageNum', 'perPage', 'hasNext', 'offset', 'libSort', 'libPeriod'));
        exit;
    }
    if ($method === 'GET' && in_array($path, ['/artists','/releases','/tracks'], true)) {
        $kind = substr($path, 1);
        // Counted on ids (answered from an index, no listen rows read); only the listed items are then read for their names.
        // One page is 100 items; one more is asked for to know whether there is a next page. Saved: see library_cached().
        $perPage = 100;
        $pageNum = max(1, min(1000, (int)($_GET['page'] ?? 1)));
        $offset = ($pageNum - 1) * $perPage;
        [$libSort, $libPeriod] = library_choice();
        $rows = library_cached($db, $uid, $kind, $perPage, $pageNum, $libPeriod['from'], $libPeriod['to'], $libSort);
        $hasNext = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);
        $pageTitle = ucfirst($kind);
        page('My Library', 'stats', compact('pageTitle', 'kind', 'rows', 'pageNum', 'perPage', 'hasNext', 'offset', 'libSort', 'libPeriod'));
        exit;
    }
    if ($method === 'POST' && preg_match('#^/release/(\d+)/mbid$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        if (!empty($_POST['dismiss_candidates'])) {
            $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$rid]);
            $db->prepare('UPDATE releases SET last_error=NULL WHERE id=?')->execute([$rid]);
            flash('success', t('Suggestions dismissed.'));
            review_continue($db, $uid, 'releases');
            redirect('/release/' . $rid);
        }
        if (!empty($_POST['delete'])) {
            $q = $db->prepare('SELECT mbid FROM releases WHERE id=?'); $q->execute([$rid]); $oldMbid = strtolower(trim((string)$q->fetchColumn()));
            // NULL + "looked up now" + lock: the workers do not search it again, scrobbles and their MBIDs do not put one back.
            $db->prepare('UPDATE releases SET mbid=NULL, last_error=NULL, looked_up_at=?, mbid_locked=1 WHERE id=?')->execute([time(), $rid]);
            $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$rid]);
            if ($oldMbid !== '') {
                $q = $db->prepare('SELECT COUNT(*) FROM releases WHERE mbid=? AND id<>?'); $q->execute([$oldMbid, $rid]);
                if ((int)$q->fetchColumn() === 0) {   // no other release uses this MBID: drop its cached cover too
                    $q = $db->prepare('SELECT artwork_file FROM release_cache WHERE release_mbid=?'); $q->execute([$oldMbid]); $oldFile = $q->fetchColumn();
                    if ($oldFile) { \App\Shards::delete(\App\Config::storage() . '/artwork', basename((string)$oldFile)); artwork_full_forget(pathinfo((string)$oldFile, PATHINFO_FILENAME)); }
                    $db->prepare('DELETE FROM release_cache WHERE release_mbid=?')->execute([$oldMbid]);
                    $db->prepare('DELETE FROM metadata_jobs WHERE release_mbid=?')->execute([$oldMbid]);   // fetched again if it is ever used again
                }
            }
            flash('success', t('Release MBID deleted. Scrobbles and the workers will not fill it in again; use Refresh or Edit MBID to set one.'));
            review_continue($db, $uid, 'releases');
            redirect('/release/' . $rid);
        }
        $newMbid = mbid_from_input((string)($_POST['mbid'] ?? ''), 'release');
        if ($newMbid === '') {
            flash('error', t('Enter a release MBID or a MusicBrainz release link (https://musicbrainz.org/release/...).'));
            redirect('/release/' . $rid);
        }
        $q = $db->prepare('SELECT title, artist_id FROM releases WHERE id=?'); $q->execute([$rid]); $rinfo = $q->fetch();
        // The credit of the chosen suggestion, if it is one (read before the suggestions are cleared): tells a Various Artists release.
        $q = $db->prepare('SELECT artist_credit FROM release_candidates WHERE release_id=? AND mbid=?'); $q->execute([$rid, $newMbid]); $chosenCredit = $q->fetchColumn(); $q->closeCursor();
        release_mbid_replace($db, $rid, $newMbid);
        // "Also for the other releases with this title": the same compilation, scrobbled under the artist of each track.
        $alsoN = 0;
        $alsoIds = [];
        if (!empty($_POST['same_title'])) {
            foreach (release_same_title_without_mbid($db, $uid, $rid) as $other) {
                $db->prepare('UPDATE releases SET mbid=?, last_error=NULL, looked_up_at=?, mbid_locked=0 WHERE id=?')->execute([$newMbid, time(), $other['id']]);
                $db->prepare('DELETE FROM release_candidates WHERE release_id=?')->execute([$other['id']]);
                $alsoIds[] = $other['id'];
                $alsoN++;
            }
        }
        // "…and merge them into this release, marked as Various Artists": the same merge as the merge window's (all or nothing,
        // each one undoable from the merged release's page).
        // Only for a release credited to Various Artists (checked here: an MBID entered by hand says nothing about its credit).
        $mergedN = 0;
        $mergeError = '';
        if ($alsoIds !== [] && !empty($_POST['merge_various']) && \App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) {
            $isVarious = release_mbid_various($db, $newMbid, $chosenCredit !== false ? (string)$chosenCredit : null);
            if ($isVarious === true) {
                try {
                    $mergedN = \App\Services\Merger::mergeMany($db, $uid, 'release', $rid, $alsoIds, true);
                } catch (Throwable $e) {
                    $mergeError = $e->getMessage();
                }
            } else {
                $mergeError = $isVarious === false ? t('on MusicBrainz this release is not credited to Various Artists') : t('MusicBrainz could not say whether this release is credited to Various Artists, try again later');
            }
        }
        // Metadata and cover are fetched once the page has its answer: MusicBrainz and the Cover Art Archive can take a while.
        metadata_fetch_after_response($db, $newMbid);
        if ($mergedN > 0) {
            flash('success', tn($mergedN, 'Release MBID updated, and the {n} other release with this title merged into this one, marked as Various Artists. Its tracks keep their own artists.', 'Release MBID updated, and the {n} other releases with this title merged into this one, marked as Various Artists. Its tracks keep their own artists.'));
        } else {
            flash('success', ($alsoN > 0 ? tn($alsoN, 'Release MBID updated, also for {n} other release with this title.', 'Release MBID updated, also for {n} other releases with this title.') : t('Release MBID updated.'))
                . ($mergeError !== '' ? ' ' . t('They were not merged, nothing was changed there: {reason}', ['reason' => $mergeError]) : ''));
        }
        review_continue($db, $uid, 'releases');
        redirect('/release/' . $rid);
    }
    /* "Editions" on a release page: every edition of its album on MusicBrainz, the current one first, then those with as many tracks
       (official first, then the same format, then the earliest), then the others. Picking one posts it to Edit MBID above. */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/editions$#', $path, $m)) {
        batch_begin();
        try {
            $q = $db->prepare('SELECT mbid FROM releases WHERE id = ?');
            $q->execute([(int)$m[1]]);
            $mbid = strtolower(trim((string)$q->fetchColumn()));
            $q->closeCursor();
            if (!preg_match('/^[a-f0-9-]{36}$/', $mbid)) batch_respond(['ok' => false, 'error' => t('This release has no MusicBrainz ID yet.')]);
            try {
                $editions = release_group_editions($db, $mbid);
            } catch (PermanentFailure $e) {
                batch_respond(['ok' => false, 'error' => $e->getMessage()]);
            }
            $current = null;
            foreach ($editions as $ed) if ($ed['mbid'] === $mbid) $current = $ed;
            $tracks = (int)($current['tracks'] ?? 0);
            $others = array_values(array_filter($editions, static fn(array $ed): bool => $ed['mbid'] !== $mbid));
            $same = array_values(array_filter($others, static fn(array $ed): bool => $tracks > 0 && $ed['tracks'] === $tracks));
            $rest = array_values(array_filter($others, static fn(array $ed): bool => !($tracks > 0 && $ed['tracks'] === $tracks)));
            editions_sort($same, (string)($current['format'] ?? ''));
            editions_sort($rest, (string)($current['format'] ?? ''));
            foreach ($same as &$ed) $ed['same'] = true;
            unset($ed);
            batch_respond(['ok' => true, 'current' => $current, 'mbid' => $mbid, 'tracks' => $tracks, 'editions' => array_merge($same, $rest)]);
        } catch (UpstreamThrottled $e) {
            batch_respond(['ok' => false, 'backoff' => true, 'error' => 'No answer from MusicBrainz: ' . $e->getMessage()]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    if ($method === 'POST' && preg_match('#^/release/(?:[^/]+/)?(\d+)/refresh$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        // resolve mbid
        $q = $db->prepare('SELECT mbid, title, mbid_locked FROM releases WHERE id=?'); $q->execute([$rid]); $rinfo = $q->fetch();
        // Close it before the slow MusicBrainz calls: a half-read query keeps an old snapshot of the database, and once anyone else
        // writes meanwhile (a job, a scrobble), every write of this request fails at once with "database is locked".
        $q->closeCursor();
        $mbid = strtolower(trim((string)($rinfo['mbid'] ?? '')));
        if ($mbid === '' && empty($rinfo['mbid_locked'])) {
            $mq = $db->prepare("SELECT metadata_json FROM listens WHERE release_id=? LIMIT 1");
            $mq->execute([$rid]);
            $meta = json_decode((string)$mq->fetchColumn(), true) ?: [];
            $mq->closeCursor();
            $cands = [$meta];
            if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $cands[] = $meta['additional_info'];
            foreach ($cands as $c) {
                foreach (['release_mbid','release_mbid_id'] as $key) {
                    if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $mbid = strtolower(trim($c[$key])); break 2; }
                }
            }
            if (\App\Services\Library::deadReleaseMbid($db, $mbid)) $mbid = '';   // MusicBrainz has no such release: looked up by title instead
        }
        // MusicBrainz is called below: let this account's other tabs go on meanwhile (the session is reopened for the message), and
        // wait for the turn of this request among the MusicBrainz workers (a job's batch lasts about 12 seconds).
        session_write_close();
        batch_lock('musicbrainz', true);
        if (!preg_match('/^[a-f0-9-]{36}$/', $mbid)) {
            // No MBID known yet: look one up on MusicBrainz (or list candidates to pick from) instead of refreshing.
            $ri = $db->prepare('SELECT r.title, r.artist_id, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id=r.artist_id WHERE r.id=?');
            $ri->execute([$rid]);
            $rrow = $ri->fetch();
            $ri->closeCursor();
            $res = release_run_batch($db, [['id' => $rid, 'title' => (string)($rrow['title'] ?? ''), 'artist_id' => (int)($rrow['artist_id'] ?? 0), 'artist_name' => (string)($rrow['artist_name'] ?? '')]]);
            session_reopen();
            $line = $res['lines'][0] ?? null;
            if ($res['ok']) flash('success', t('Release MBID found.'));
            elseif ($res['review']) flash('success', t('Several possible releases found on MusicBrainz. Pick the right one in the list below.'));
            elseif ($res['backoff']) flash('error', t('MusicBrainz is rate limiting requests right now. Try again in a minute.'));
            else flash('error', t('{reason}. You can set the MBID by hand with Edit MBID.', ['reason' => trim(ltrim((string)($line['text'] ?? t('Lookup failed')), ': '))]));
            redirect('/release/' . $rid);
        }
        // Through the worker code (paced, retried, one MusicBrainz worker at a time): wait for a job's current batch to finish
        // rather than calling MusicBrainz alongside it, which gets HTTP 503 answers.
        $db->prepare("INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status='pending', attempts=0, available_at=unixepoch(), last_error=NULL")->execute([$mbid]);
        $q = $db->prepare('SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE release_mbid=?'); $q->execute([$mbid]); $jobs = $q->fetchAll();
        $res = metadata_run_batch($db, $jobs, \App\Config::storage() . '/artwork');
        session_reopen();
        if ($res['ok'] < 1) {
            $line = $res['lines'][0] ?? null;
            flash('error', t('Refresh failed: {error}', ['error' => $res['backoff'] ? t('MusicBrainz is rate limiting requests right now. Try again in a minute.') : trim(ltrim((string)($line['text'] ?? t('unknown error')), ': '))]));
            redirect('/release/' . $rid);
        }
        $db->prepare('UPDATE releases SET mbid=? WHERE id=? AND (mbid IS NULL OR mbid=?)')->execute([$mbid, $rid, '']);   // an MBID found in the scrobbles
        $q = $db->prepare('SELECT * FROM release_cache WHERE release_mbid=?'); $q->execute([$mbid]); $c = $q->fetch() ?: []; $q->closeCursor();
        $info = t('Release refreshed:') . "\n";
        $info .= t('MBID:') . ' ' . $mbid . "\n";
        $info .= t('Title:') . ' ' . ($c['release_title'] ?? '') . "\n";
        $info .= t('Artist:') . ' ' . ($c['artist_credit'] ?? '') . "\n";
        $info .= t('Date:') . ' ' . ($c['release_date'] ?? '') . "\n";
        $info .= t('Release group MBID:') . ' ' . ($c['release_group_mbid'] ?? '') . "\n";
        $info .= t('Artwork file:') . ' ' . (string)($c['artwork_file'] ?? '') . "\n";
        flash('success',$info);
        redirect('/release/' . $rid);
    }
    if ($method === 'POST' && preg_match('#^/artist/(?:[^/]+/)?(\d+)/mbid$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        if (!empty($_POST['dismiss_candidates'])) {
            $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
            $db->prepare("UPDATE artists SET last_error=NULL WHERE id=? AND (mbid IS NULL OR mbid='')")->execute([$aid]);
            flash('success', t('Suggestions dismissed.'));
            review_continue($db, $uid, 'artists');
            redirect('/artist/' . $aid);
        }
        $rawMbid = trim((string)($_POST['mbid'] ?? ''));
        if (!empty($_POST['delete']) || $rawMbid === '') {
            // '' (not NULL) means "looked up, nothing": the workers do not search it again. The lock stops scrobbles from putting one back.
            $db->prepare("UPDATE artists SET mbid='', last_error=NULL, mbid_locked=1 WHERE id=?")->execute([$aid]);
            $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
            flash('success', t('Artist MBID deleted. Scrobbles and the workers will not fill it in again; use Refresh or Edit MBID to set one.'));
            review_continue($db, $uid, 'artists');
            redirect('/artist/' . $aid);
        }
        $newMbid = mbid_from_input($rawMbid, 'artist');
        if ($newMbid === '') {
            flash('error', t('Enter an artist MBID or a MusicBrainz artist link (https://musicbrainz.org/artist/...).'));
            redirect('/artist/' . $aid);
        }
        // A left-over row that nothing uses, or one merged into this artist, gives the MBID up; another artist keeps it.
        $holder = \App\Services\Merger::freeMbid($db, $newMbid, $aid) ?? false;
        if ($holder !== false) {
            $hq = $db->prepare('SELECT name FROM artists WHERE id=?');
            $hq->execute([(int)$holder]);
            $holderName = (string)$hq->fetchColumn();
            $hq->closeCursor();
            flash('error_html', e(t('That MBID already belongs to another artist:')) . ' <a href="' . e(artist_href((int)$holder, $holderName)) . '">'
                . e($holderName !== '' ? $holderName : t('artist')) . ' (#' . (int)$holder . ')</a>. ' . e(t('They are the same artist. Merge the two artists, or enter another MBID.')));
            redirect('/artist/' . $aid);
        }
        $db->prepare('UPDATE artists SET mbid=?, last_error=NULL, mbid_locked=0 WHERE id=?')->execute([$newMbid, $aid]);
        $db->prepare('DELETE FROM artist_candidates WHERE artist_id=?')->execute([$aid]);
        flash('success', t('Artist MBID updated.'));
        review_continue($db, $uid, 'artists');
        redirect('/artist/' . $aid);
    }
    /* Artist refresh: look the MBID up when missing, otherwise check the stored one on MusicBrainz (never overwrites a set MBID). */
    if ($method === 'POST' && preg_match('#^/artist/(?:[^/]+/)?(\d+)/refresh$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        $q = $db->prepare('SELECT name, mbid FROM artists WHERE id=?'); $q->execute([$aid]); $row = $q->fetch();
        // Close it before the slow MusicBrainz calls: a half-read query keeps an old snapshot of the database, and once anyone else
        // writes meanwhile (a job, a scrobble), every write of this request fails at once with "database is locked".
        $q->closeCursor();
        if (!$row) { flash('error', t('Artist not found.')); redirect('/artists'); }
        $mbid = strtolower(trim((string)($row['mbid'] ?? '')));
        try {
            if (preg_match('/^[a-f0-9-]{36}$/', $mbid)) {
                $r = mb_get('https://musicbrainz.org/ws/2/artist/' . rawurlencode($mbid) . '?fmt=json');
                if ($r['status'] === 404) throw new RuntimeException('MusicBrainz does not know the MBID ' . $mbid . '.');
                if ($r['body'] === false || $r['status'] !== 200) throw new RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
                $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
                $db->prepare('UPDATE artists SET last_error=NULL WHERE id=?')->execute([$aid]);
                $info = t('Artist checked on MusicBrainz (MBID unchanged):') . "\n";
                $info .= t('MBID:') . ' ' . $mbid . "\n";
                $info .= t('Name:') . ' ' . (string)($data['name'] ?? '') . "\n";
                if (!empty($data['disambiguation'])) $info .= t('Disambiguation:') . ' ' . (string)$data['disambiguation'] . "\n";
                if (!empty($data['type'])) $info .= t('Type:') . ' ' . (string)$data['type'] . "\n";
                if (!empty($data['country'])) $info .= t('Country:') . ' ' . (string)$data['country'] . "\n";
                flash('success', $info);
            } else {
                // No single MBID yet: look it up (a combined credit "A & B" is split and every artist is looked up).
                $res = artist_run_batch($db, [['id' => $aid, 'name' => (string)$row['name']]]);
                $line = $res['lines'][0] ?? null;

                if ($res['ok'] > 0) {
                    flash('success', t('Found on MusicBrainz.'));
                } elseif ($res['review'] > 0) {
                    flash('success', t('Several MusicBrainz artists could match. Pick the right one in the list below.'));
                } elseif ($res['backoff']) {
                    flash('error', t('MusicBrainz is rate limiting requests right now. Try again in a minute.'));
                } else {
                    flash('error', t('{reason}. You can set the MBID by hand with Edit MBID.', ['reason' => trim(ltrim((string)($line['text'] ?? t('Lookup failed')), ': '))]));
                }
            }
        } catch (UpstreamThrottled $e) {
            flash('error', t('MusicBrainz is rate limiting requests right now. Try again in a minute.'));
        } catch (Throwable $e) {
            flash('error', t('Refresh failed: {error}', ['error' => $e->getMessage()]));
        }
        redirect('/artist/' . $aid);
    }
    /* One artist of a combined credit ("A & B"): pick its MusicBrainz artist, enter it by hand, or dismiss the suggestions. */
    if ($method === 'POST' && preg_match('#^/artist/(?:[^/]+/)?(\\d+)/credit/(\\d+)/mbid$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        $position = (int)$m[2];

        $q = $db->prepare('SELECT 1 FROM artist_credits WHERE artist_id = ? AND position = ?');
        $q->execute([$aid, $position]);
        if (!$q->fetchColumn()) {
            flash('error', t('That credited artist no longer exists.'));
            redirect('/artist/' . $aid);
        }

        if (!empty($_POST['dismiss_candidates'])) {
            $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ? AND position = ?')->execute([$aid, $position]);
            \App\Services\ArtistCredits::setError($db, $aid, $position, 'No match chosen');
            \App\Services\ArtistCredits::refreshStatus($db, $aid);
            flash('success', t('Suggestions dismissed.'));
            review_continue($db, $uid, 'artists');
            redirect('/artist/' . $aid);
        }

        if (!empty($_POST['none'])) {
            \App\Services\ArtistCredits::deleteMbid($db, $aid, $position, 'Not on MusicBrainz');
            \App\Services\ArtistCredits::refreshStatus($db, $aid);
            flash('success', t('Marked as not on MusicBrainz. It is not looked up; use Set to enter an MBID.'));
            redirect('/artist/' . $aid);
        }
        if (!empty($_POST['delete'])) {
            \App\Services\ArtistCredits::deleteMbid($db, $aid, $position);
            \App\Services\ArtistCredits::refreshStatus($db, $aid);
            flash('success', t('MBID deleted. It is not looked up again for this credited artist; use Set to enter one.'));
            redirect('/artist/' . $aid);
        }

        $mbid = mbid_from_input((string)($_POST['mbid'] ?? ''), 'artist');
        if ($mbid === '') {
            flash('error', t('Enter an artist MBID or a MusicBrainz artist link (https://musicbrainz.org/artist/...).'));
            redirect('/artist/' . $aid);
        }

        \App\Services\ArtistCredits::setMbid($db, $aid, $position, $mbid);
        \App\Services\ArtistCredits::refreshStatus($db, $aid);
        flash('success', t('Artist MBID saved.'));
        review_continue($db, $uid, 'artists');
        redirect('/artist/' . $aid);
    }
    /* Where the background fetch of a release's details and cover stands, for the line under its MBID (polled while it runs). */
    if ($method === 'GET' && preg_match('#^/release/(\d+)/metadata-status$#', $path, $m)) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Cache-Control: no-store');
        $q = $db->prepare('SELECT mbid FROM releases WHERE id=?'); $q->execute([(int)$m[1]]); $mb = strtolower(trim((string)$q->fetchColumn())); $q->closeCursor();
        $job = $mb !== '' ? release_metadata_job($db, $mb) : null;
        // Due and waiting (nothing runs jobs between scrobbles): someone is looking at the page, so fetch it now.
        if (($job['status'] ?? '') === 'pending' && (int)$job['available_at'] <= time()) metadata_fetch_after_response($db, $mb, false);
        json_response(['ok' => true, 'status' => $job['status'] ?? 'none', 'html' => release_metadata_line($job)]);
    }
    /* Merge search: candidates from the user's own library; an empty query lists names close to the current item. */
    if ($method === 'GET' && $path === '/merge/search') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $kind = (string)($_GET['kind'] ?? '');
        $cid = (int)($_GET['id'] ?? 0);
        if ((!in_array($kind, \App\Services\Merger::KINDS, true) && $kind !== 'label') || $cid < 1) json_response(['ok' => false, 'error' => t('Bad request.')], 400);
        try {
            if ($kind === 'label') json_response(['ok' => true, 'results' => \App\Services\Labels::mergeSearch($db, $uid, $cid, (string)($_GET['q'] ?? ''), 10)]);
            json_response(['ok' => true, 'results' => \App\Services\Merger::search($db, $uid, $kind, $cid, (string)($_GET['q'] ?? ''), $kind === 'release' ? 100 : 10)]);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Edit a name for THIS user only. The shared artist/release/track rows are never touched. */
    if ($method === 'POST' && preg_match('#^/(artist|release|track)/(\d+)/name$#', $path, $m)) {
        verify_csrf();
        $kind = $m[1]; $id = (int)$m[2];
        $back = \App\Services\Merger::url($db, $kind, $id, $uid) ?? '/' . $kind . 's';
        // Resetting only deletes this user's own rename, so it is allowed even once the item has left the history (e.g. after a merge).
        if (empty($_POST['reset']) && !\App\Services\Merger::inLibrary($db, $uid, $kind, $id)) {
            flash('error', t('You can only rename items from your own listening history.'));
            redirect($back);
        }
        try {
            if (!empty($_POST['reset'])) {
                \App\Services\UserNames::reset($db, $uid, $kind, $id);
                flash('success', t('Name restored to the original.'));
            } else {
                \App\Services\UserNames::set($db, $uid, $kind, $id, (string)($_POST['name'] ?? ''));
                flash('success', t('Name saved. It only changes in your library.'));
            }
        } catch (InvalidArgumentException $e) {
            flash('error', $e->getMessage());
        }
        redirect($back);
    }
    /* Pickers of the "assign tracks" and "edit release artists" modals: the user's own library only. */
    if ($method === 'GET' && $path === '/release-search') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        json_response(['ok' => true, 'results' => \App\Services\Library::searchReleases($db, $uid, (string)($_GET['q'] ?? ''), (int)($_GET['artist_id'] ?? 0) ?: null)]);
    }
    if ($method === 'GET' && $path === '/artist-search') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        json_response(['ok' => true, 'results' => \App\Services\Library::searchArtists($db, $uid, (string)($_GET['q'] ?? ''))]);
    }
    /* Assign tracks that are on no release to an existing release (this user's library only), then open that release. */
    if ($method === 'POST' && $path === '/tracks/assign') {
        verify_csrf();
        $fromArtist = (int)($_POST['artist_id'] ?? 0);
        $back = ($fromArtist > 0 ? \App\Services\Merger::url($db, 'artist', $fromArtist) : null) ?? '/artists';
        $rid = (int)($_POST['release_id'] ?? 0);
        $trackIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['track_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        if ($trackIds === []) { flash('error', t('Select at least one track.')); redirect($back); }
        // A MusicBrainz release instead of one of the library: the release with that MBID, or a new one read from MusicBrainz.
        $newMbid = '';
        if ($rid === 0 && trim((string)($_POST['release_mbid'] ?? '')) !== '') {
            $newMbid = mbid_from_input((string)$_POST['release_mbid'], 'release');
            if ($newMbid === '') { flash('error', t('That is not a MusicBrainz release MBID or link (https://musicbrainz.org/release/...).')); redirect($back); }
            try {
                $rid = release_for_mbid($db, $uid, $newMbid, $fromArtist);
            } catch (Throwable $e) {
                flash('error', t('Nothing was assigned: {error}', ['error' => $e->getMessage()]));
                redirect($back);
            }
        }
        $release = $rid > 0 ? \App\Services\Merger::find($db, 'release', $rid) : null;
        if (!$release || ($newMbid === '' && !\App\Services\Merger::inLibrary($db, $uid, 'release', $rid))) {
            flash('error', t('Pick one of your releases to assign the tracks to.'));
            redirect($back);
        }
        try {
            $res = \App\Services\Merger::assignTracks($db, $uid, $trackIds, $rid);
        } catch (Throwable $e) {
            flash('error', t('Assigning failed, nothing was changed: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        if ($res['tracks'] === 0) {
            flash('error', t('None of the selected tracks could be assigned (they may already be on a release).'));
            redirect($back);
        }
        $note = '';
        if (!\App\Services\Library::isVarious($db, $uid, $rid)) {
            $credited = array_column(\App\Services\Library::releaseArtists($db, $uid, $rid), 'id');
            if (array_diff($res['artist_ids'], $credited) !== []) {
                $note = ' ' . t('Some of these tracks are by artists this release is not credited to: use "Edit artists" on the release page, or mark it as Various Artists if it is a compilation.');
            }
        }
        flash('success', tn($res['tracks'], '{n} track assigned to "{release}". Each keeps its own artist.', '{n} tracks assigned to "{release}". Each keeps its own artist.', ['release' => $release['label']]) . $note);
        if ($newMbid !== '') {   // its details and cover, in the background, unless they are already there
            $q = $db->prepare('SELECT 1 FROM release_cache WHERE release_mbid=?'); $q->execute([$newMbid]); $cached = $q->fetchColumn(); $q->closeCursor();
            if (!$cached) metadata_fetch_after_response($db, $newMbid);
        }
        redirect(\App\Services\Merger::url($db, 'release', $rid, $uid) ?? $back);
    }
    /* Edit the artists of one or more tracks (this user only): their listens count for that artist from now on (ArtistEdits).
       Two or more artists are saved as one credited artist ("A & B"). The release and its artists are not touched. */
    if ($method === 'POST' && $path === '/tracks/artists') {
        verify_csrf();
        $trackIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['track_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        $fromRelease = (int)($_POST['release_id'] ?? 0);
        $back = ($fromRelease > 0
            ? \App\Services\Merger::url($db, 'release', $fromRelease, $uid)
            : ($trackIds !== [] ? \App\Services\Merger::url($db, 'track', $trackIds[0], $uid) : null)) ?? '/tracks';
        if ($trackIds === []) { flash('error', t('Select at least one track.')); redirect($back); }
        foreach ($trackIds as $tid) {
            if (\App\Services\Merger::find($db, 'track', $tid) === null || !\App\Services\Merger::inLibrary($db, $uid, 'track', $tid)) {
                flash('error', t('One of the tracks is not in your library.'));
                redirect($back);
            }
        }
        if (!empty($_POST['reset'])) {
            \App\Services\Library::resetTrackArtists($db, $uid, $trackIds);
            \App\Services\ArtistEdits::sync($db, $uid, null, $trackIds);   // their listens go back to the track's own artist
            flash('success', tn(count($trackIds), 'Artists of {n} track restored to the original artist.', 'Artists of {n} tracks restored to the original artist.'));
            redirect($back);
        }
        $mode = ($_POST['mode'] ?? 'set') === 'add' ? 'add' : 'set';
        $entries = artist_entries();
        if ($entries === []) { flash('error', t('A track needs at least one artist.')); redirect($back); }
        $current = \App\Services\Library::trackArtists($db, $uid, $trackIds);
        foreach ($entries as $en) {   // check everything before creating anything
            if ($en['id'] !== null) {
                $onEveryTrack = true;
                foreach ($trackIds as $tid) {
                    if (!in_array($en['id'], array_column($current[$tid] ?? [], 'id'), true)) { $onEveryTrack = false; break; }
                }
                if (\App\Services\Merger::find($db, 'artist', $en['id']) === null || (!$onEveryTrack && !\App\Services\Library::artistUsable($db, $uid, $en['id']))) {
                    flash('error', t('One of the artists is not in your library.'));
                    redirect($back);
                }
            } elseif ($en['mbid'] !== '' && mbid_from_input($en['mbid'], 'artist') === '') {
                flash('error', t('The MBID of "{name}" is not a MusicBrainz artist MBID or link.', ['name' => $en['name']]));
                redirect($back);
            }
        }
        $ids = [];
        foreach ($entries as $en) {
            $id = $en['id'] ?? \App\Services\Library::artistFromEntry($db, $uid, $en['name'], $en['mbid'] === '' ? '' : mbid_from_input($en['mbid'], 'artist'));
            if (!in_array($id, $ids, true)) $ids[] = $id;
        }
        // The list each track ends with ("add" extends each one's own list), and the tracks that share it.
        $lists = [];
        foreach ($trackIds as $tid) {
            $list = $ids;
            if ($mode === 'add') {
                $list = array_column($current[$tid] ?? [], 'id');
                foreach ($ids as $c) if (!in_array($c, $list, true)) $list[] = $c;
            }
            $lists[implode(',', $list)] ??= ['ids' => $list, 'tracks' => []];
            $lists[implode(',', $list)]['tracks'][] = $tid;
        }
        foreach ($lists as &$group) {   // two or more artists: one credited artist, A & B (the name given is for a list set as it is)
            if (count($group['ids']) < 2) continue;
            try {
                $group['ids'] = [\App\Services\Library::combinedArtist($db, $group['ids'], $mode === 'set' ? (string)($_POST['combine_name'] ?? '') : '')];
            } catch (InvalidArgumentException $e) {
                flash('error', $e->getMessage());
                redirect($back);
            }
        }
        unset($group);
        $changed = 0;
        foreach ($lists as $group) $changed += \App\Services\Library::setTrackArtists($db, $uid, $group['tracks'], $group['ids'], 'set');
        \App\Services\ArtistEdits::sync($db, $uid, null, $trackIds);   // their listens count for that artist now
        flash('success', $mode === 'add' ? tn($changed, 'Artists added to {n} track, with its listens. The artists of its release are unchanged.', 'Artists added to {n} tracks, with their listens. The artists of their releases are unchanged.') : tn($changed, 'Artists saved on {n} track, with its listens. The artists of its release are unchanged.', 'Artists saved on {n} tracks, with their listens. The artists of their releases are unchanged.'));
        redirect($back);
    }
    /* Edit the artists a release is credited to (this user only): its listens count for that artist from now on (ArtistEdits),
       except those of tracks whose own artists were edited. Two or more artists are saved as one credited artist ("A & B"). */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/artists$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        $back = \App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases';
        if (!\App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) {
            flash('error', t('You can only change releases from your own listening history.'));
            redirect($back);
        }
        if (\App\Services\Library::isVarious($db, $uid, $rid)) {
            flash('error', t('This release is marked as Various Artists: its artists are the artists of its tracks. Unmark it first to choose its artists by hand.'));
            redirect($back);
        }
        if (!empty($_POST['reset'])) {
            \App\Services\Library::resetReleaseArtists($db, $uid, $rid);
            \App\Services\ArtistEdits::sync($db, $uid, [$rid]);   // its listens go back to their tracks' own artists
            flash('success', t('Release artists restored to the original artist.'));
            redirect($back);
        }
        $entries = artist_entries();
        if ($entries === []) {
            flash('error', t('A release needs at least one artist. For a compilation, mark it as Various Artists instead.'));
            redirect($back);
        }
        $current = array_column(\App\Services\Library::releaseArtists($db, $uid, $rid), 'id');
        foreach ($entries as $en) {   // check everything before creating anything
            if ($en['id'] !== null) {
                if (\App\Services\Merger::find($db, 'artist', $en['id']) === null || (!in_array($en['id'], $current, true) && !\App\Services\Library::artistUsable($db, $uid, $en['id']))) {
                    flash('error', t('One of the artists is not in your library.'));
                    redirect($back);
                }
            } elseif ($en['mbid'] !== '' && mbid_from_input($en['mbid'], 'artist') === '') {
                flash('error', t('The MBID of "{name}" is not a MusicBrainz artist MBID or link.', ['name' => $en['name']]));
                redirect($back);
            }
        }
        $ids = [];
        foreach ($entries as $en) {
            $id = $en['id'] ?? \App\Services\Library::artistFromEntry($db, $uid, $en['name'], $en['mbid'] === '' ? '' : mbid_from_input($en['mbid'], 'artist'));
            if (!in_array($id, $ids, true)) $ids[] = $id;
        }
        if (count($ids) >= 2) {   // two or more artists: one credited artist, A & B
            try {
                $ids = [\App\Services\Library::combinedArtist($db, $ids, (string)($_POST['combine_name'] ?? ''))];
            } catch (InvalidArgumentException $e) {
                flash('error', $e->getMessage());
                redirect($back);
            }
        }
        \App\Services\Library::setReleaseArtists($db, $uid, $rid, $ids);
        \App\Services\ArtistEdits::sync($db, $uid, [$rid]);   // its listens count for that artist now
        flash('success', t('Release artists saved, with its listens. Tracks whose artists you edited keep theirs.'));
        redirect($back);
    }
    /* Credited artists defined by hand: "Pedro Lima E Os Leonenses" => Pedro Lima + Os Leonenses, whatever the name looks like. */
    if ($method === 'POST' && preg_match('#^/artist/(\d+)/credits$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        $back = '/artist/' . $aid;
        if (\App\Services\Merger::find($db, 'artist', $aid) === null) { flash('error', t('Artist not found.')); redirect('/artists'); }
        if (!empty($_POST['remove'])) {
            \App\Services\ArtistCredits::clear($db, $aid);
            flash('success', t('Credited artists removed. The name is parsed automatically again.'));
            redirect($back);
        }
        $parts = [];
        $seen = [];
        $wasLocked = [];   // credited artists already without an MBID by choice keep that mark when the list is saved again
        foreach (\App\Services\ArtistCredits::forArtist($db, $aid) as $old) {
            if (!empty($old['locked']) && empty($old['mbid'])) $wasLocked[\App\Services\Library::lookupKey((string)$old['name'])] = (string)($old['last_error'] ?? '');
        }
        $entries = artist_entries();
        foreach ($entries as $en) {
            if ($en['id'] !== null) {   // an artist of the library: its name and MBID
                $q = $db->prepare('SELECT name, mbid FROM artists WHERE id=?'); $q->execute([$en['id']]); $row = $q->fetch();
                if (!$row) continue;
                $creditName = (string)$row['name'];
                $creditMbid = preg_match('/^[a-f0-9-]{36}$/', strtolower(trim((string)$row['mbid']))) === 1 ? strtolower(trim((string)$row['mbid'])) : '';
            } else {
                $creditName = $en['name'];
                $creditNone = strtolower($en['mbid']) === 'none';   // "Not on MusicBrainz" ticked
                $creditMbid = $en['mbid'] === '' || $creditNone ? '' : mbid_from_input($en['mbid'], 'artist');
                if ($en['mbid'] !== '' && !$creditNone && $creditMbid === '') {
                    flash('error', t('The MBID of "{name}" is not a MusicBrainz artist MBID or link.', ['name' => $creditName]));
                    redirect($back);
                }
            }
            if (mb_strlen($creditName, 'UTF-8') > 255) { flash('error', t('A name is too long (255 characters at most).')); redirect($back); }
            $key = \App\Services\Library::lookupKey($creditName);
            if (isset($seen[$key])) continue;   // the same artist twice counts once
            $seen[$key] = true;
            $part = ['name' => $creditName, 'join' => ' & ', 'mbid' => $creditMbid !== '' ? $creditMbid : null];
            if ($creditMbid === '' && (!empty($creditNone) || isset($wasLocked[$key]))) {
                $part['locked'] = 1;
                $part['note'] = !empty($creditNone) ? 'Not on MusicBrainz' : ($wasLocked[$key] !== '' ? $wasLocked[$key] : 'MBID removed');
            }
            $parts[] = $part;
            unset($creditNone);
        }
        if (count($parts) < 2) { flash('error', t('List at least two different artists.')); redirect($back); }
        $parts = \App\Services\Library::listJoins($parts);   // "A, B & C"
        \App\Services\ArtistCredits::saveManual($db, $aid, $parts);
        flash('success', t('Credited artists saved. Use "Look up" on the credited artists card to find the missing MusicBrainz artists, or enter their MBIDs.'));
        redirect($back);
    }
    if ($method === 'POST' && preg_match('#^/artist/(\d+)/credits/lookup$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        $back = '/artist/' . $aid;
        $q = $db->prepare('SELECT name FROM artists WHERE id=?'); $q->execute([$aid]); $creditedName = $q->fetchColumn();
        if ($creditedName === false) { flash('error', t('Artist not found.')); redirect('/artists'); }
        if (\App\Services\ArtistCredits::forArtist($db, $aid) === []) { flash('error', t('This artist has no credited artists yet.')); redirect($back); }
        try {
            batch_started(true);
            artist_credit_run($db, $aid, (string)$creditedName);
            \App\Services\ArtistCredits::refreshStatus($db, $aid);
            flash('success', t('Credited artists looked up on MusicBrainz.'));
        } catch (UpstreamThrottled $e) {
            flash('error', t('MusicBrainz is rate limiting requests right now. Try again in a minute.'));
        } catch (Throwable $e) {
            flash('error', t('Lookup failed: {error}', ['error' => $e->getMessage()]));
        }
        redirect($back);
    }
    /* "This is one artist, not a combination": hide its credited artists and stop splitting its name. */
    if ($method === 'POST' && preg_match('#^/artist/(\d+)/credits/hide$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        if (\App\Services\Merger::find($db, 'artist', $aid) === null) { flash('error', t('Artist not found.')); redirect('/artists'); }
        \App\Services\ArtistCredits::hide($db, $aid);
        flash('success', t('Credited artists hidden: this is treated as a single artist now. Use "Credited artists" to define some again.'));
        redirect('/artist/' . $aid);
    }
    /* Artists that share a name: which one name-only scrobbles go to for THIS user (default: the oldest). */
    if ($method === 'POST' && preg_match('#^/artist/(\d+)/default-name$#', $path, $m)) {
        verify_csrf();
        $aid = (int)$m[1];
        $back = '/artist/' . $aid;
        $q = $db->prepare('SELECT name FROM artists WHERE id=?'); $q->execute([$aid]); $sharedName = $q->fetchColumn();
        if ($sharedName === false || !\App\Services\Merger::inLibrary($db, $uid, 'artist', $aid)) {
            flash('error', t('You can only choose among artists of your own listening history.'));
            redirect($back);
        }
        if (!empty($_POST['clear'])) {
            $db->prepare('DELETE FROM user_artist_defaults WHERE user_id=? AND name=?')->execute([$uid, (string)$sharedName]);
            flash('success', t('Scrobbles named "{name}" without an MBID go to the oldest artist of that name again.', ['name' => $sharedName]));
        } else {
            $db->prepare('INSERT INTO user_artist_defaults (user_id, name, artist_id) VALUES (?,?,?) ON CONFLICT(user_id, name) DO UPDATE SET artist_id = excluded.artist_id')->execute([$uid, (string)$sharedName, $aid]);
            flash('success', t('New scrobbles named "{name}" without an MBID now go to this artist. Scrobbles that carry an MBID always go to the artist that has it.', ['name' => $sharedName]));
        }
        redirect($back);
    }
    /* Move releases / tracks of an artist to another artist (a same-name artist, or a new one): separates artists that share a name. */
    if ($method === 'POST' && preg_match('#^/artist/(\d+)/move$#', $path, $m)) {
        verify_csrf();
        $from = (int)$m[1];
        $back = \App\Services\Merger::url($db, 'artist', $from) ?? '/artists';
        $releaseIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['release_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        $trackIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['track_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        if ($releaseIds === [] && $trackIds === []) { flash('error', t('Select at least one release or track.')); redirect($back); }
        if (!\App\Services\Merger::inLibrary($db, $uid, 'artist', $from)) { flash('error', t('You can only move items of your own listening history.')); redirect($back); }

        $created = false;
        if (($_POST['dest'] ?? 'existing') === 'new') {
            $q = $db->prepare('SELECT name FROM artists WHERE id=?'); $q->execute([$from]); $sharedName = (string)$q->fetchColumn();
            $newName = trim(preg_replace('/\s+/u', ' ', (string)($_POST['new_name'] ?? '')) ?? '');
            if ($newName === '') $newName = $sharedName;
            if (mb_strlen($newName, 'UTF-8') > 255) { flash('error', t('The name is too long (255 characters at most).')); redirect($back); }
            $rawMbid = trim((string)($_POST['new_mbid'] ?? ''));
            $newMbid = $rawMbid === '' ? '' : mbid_from_input($rawMbid, 'artist');
            if ($rawMbid !== '' && $newMbid === '') { flash('error', t('Enter an artist MBID or a MusicBrainz artist link, or leave it empty.')); redirect($back); }
            $to = null;
            if ($newMbid !== '') {   // that MBID is already an artist here: it is the same artist
                $q = $db->prepare('SELECT id FROM artists WHERE mbid=? ORDER BY id LIMIT 1'); $q->execute([$newMbid]);
                $found = $q->fetchColumn();
                if ($found !== false) $to = (int)$found;
            }
            if ($to === null) {
                $db->prepare('INSERT INTO artists (name, mbid) VALUES (?, ?)')->execute([$newName, $newMbid !== '' ? $newMbid : null]);
                $to = (int)$db->lastInsertId();
                $created = true;
            }
        } else {
            $to = (int)($_POST['dest_artist_id'] ?? 0);
            if ($to < 1 || \App\Services\Merger::find($db, 'artist', $to) === null || !\App\Services\Merger::inLibrary($db, $uid, 'artist', $to)) {
                flash('error', t('Pick one of your artists to move the selection to.'));
                redirect($back);
            }
        }
        if ($to === $from) { flash('error', t('Pick a different artist than the one you are on.')); redirect($back); }

        try {
            $res = \App\Services\Merger::moveToArtist($db, $uid, $from, $to, $releaseIds, $trackIds);
        } catch (Throwable $e) {
            if ($created) $db->prepare('DELETE FROM artists WHERE id=?')->execute([$to]);   // nothing moved: do not leave an empty artist behind
            flash('error', t('Nothing was moved: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        if ($res['releases'] + $res['tracks'] === 0) {
            if ($created) $db->prepare('DELETE FROM artists WHERE id=?')->execute([$to]);
            flash('error', t('None of the selected items could be moved.'));
            redirect($back);
        }
        $parts = [];
        if ($res['releases'] > 0) $parts[] = tn($res['releases'], '{n} release', '{n} releases');
        if ($res['tracks'] > 0) $parts[] = tn($res['tracks'], '{n} track', '{n} tracks');
        $dq = $db->prepare('SELECT name, mbid FROM artists WHERE id=?'); $dq->execute([$to]); $dest = $dq->fetch();
        $moved = count($parts) === 2 ? t('{a} and {b}', ['a' => $parts[0], 'b' => $parts[1]]) : (string)($parts[0] ?? '');
        $movedVars = ['items' => $moved, 'name' => (string)($dest['name'] ?? '')];
        flash('success', !$created ? t('Moved {items} to "{name}". Your listening history follows; later scrobbles of the moved items go there too.', $movedVars)
            : (empty($dest['mbid']) ? t('Moved {items} to "{name}" (a new artist with its own page, no MBID yet). Your listening history follows; later scrobbles of the moved items go there too.', $movedVars)
            : t('Moved {items} to "{name}" (a new artist with its own page). Your listening history follows; later scrobbles of the moved items go there too.', $movedVars)));
        redirect(\App\Services\Merger::url($db, 'artist', $to) ?? $back);
    }
    /* Releases that share a title: which one name-only scrobbles go to for THIS user (default: the oldest). */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/default-name$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        $back = \App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases';
        $q = $db->prepare('SELECT title, COALESCE(artist_id, 0) AS artist_id FROM releases WHERE id=?'); $q->execute([$rid]); $rr = $q->fetch();
        if (!$rr || !\App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) {
            flash('error', t('You can only choose among releases of your own listening history.'));
            redirect($back);
        }
        if (!empty($_POST['clear'])) {
            $db->prepare('DELETE FROM user_release_defaults WHERE user_id=? AND artist_id=? AND title=?')->execute([$uid, (int)$rr['artist_id'], (string)$rr['title']]);
            flash('success', t('Scrobbles of "{title}" go to the oldest release of that title again.', ['title' => $rr['title']]));
        } else {
            $db->prepare('INSERT INTO user_release_defaults (user_id, artist_id, title, release_id) VALUES (?,?,?,?) ON CONFLICT(user_id, artist_id, title) DO UPDATE SET release_id = excluded.release_id')->execute([$uid, (int)$rr['artist_id'], (string)$rr['title'], $rid]);
            flash('success', t('New scrobbles of "{title}" without an MBID now go to this release. Scrobbles that carry a release MBID go to the release that has it.', ['title' => $rr['title']]));
        }
        redirect($back);
    }
    /* Move tracks of a release to another release (a same-title one, or a new one): separates releases that share a title. */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/delete-empty$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        try {
            $res = \App\Services\ListenCleanup::deleteEmptyRelease($db, $uid, $rid);
        } catch (Throwable $e) {
            flash('error', t('Nothing was deleted: {error}', ['error' => $e->getMessage()]));
            redirect(\App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases');
        }
        if ($res === null) { flash('error', t('This release has listens, so it cannot be deleted here. Delete its listens from the history, or merge it.')); redirect(\App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases'); }
        if ($res['releases'] === 0) { flash('error', t('The release was kept: {reason}.', ['reason' => implode('; ', \App\Services\ListenCleanup::releaseBlockers($db, $uid, $rid)) ?: t('something still references it')])); redirect(\App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases'); }
        flash('success', t('Deleted the empty release ({tracks} empty track(s) and {artists} unused artist(s) removed with it).', ['tracks' => num($res['tracks']), 'artists' => num($res['artists'])]));
        redirect('/releases');
    }
    if ($method === 'POST' && preg_match('#^/release/(\d+)/move-tracks$#', $path, $m)) {
        verify_csrf();
        $from = (int)$m[1];
        $back = \App\Services\Merger::url($db, 'release', $from, $uid) ?? '/releases';
        $trackIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['track_ids'] ?? [])), static fn(int $v): bool => $v > 0)));
        if ($trackIds === []) { flash('error', t('Select at least one track.')); redirect($back); }
        if (!\App\Services\Merger::inLibrary($db, $uid, 'release', $from)) { flash('error', t('You can only move tracks of your own listening history.')); redirect($back); }

        $created = false;
        if (($_POST['dest'] ?? 'existing') === 'new') {
            $q = $db->prepare('SELECT title, artist_id FROM releases WHERE id=?'); $q->execute([$from]); $src = $q->fetch();
            if (!$src) { flash('error', t('Release not found.')); redirect('/releases'); }
            $newTitle = trim(preg_replace('/\s+/u', ' ', (string)($_POST['new_title'] ?? '')) ?? '');
            if ($newTitle === '') $newTitle = (string)$src['title'];
            if (mb_strlen($newTitle, 'UTF-8') > 255) { flash('error', t('The title is too long (255 characters at most).')); redirect($back); }
            $rawMbid = trim((string)($_POST['new_mbid'] ?? ''));
            $newMbid = $rawMbid === '' ? '' : mbid_from_input($rawMbid, 'release');
            if ($rawMbid !== '' && $newMbid === '') { flash('error', t('Enter a release MBID or a MusicBrainz release link, or leave it empty.')); redirect($back); }
            /* The new release belongs to the moved tracks' artist when they all share one; only a mix of artists keeps the
               artist of the release they come from (a compilation's stored artist is just one of its many). */
            $in = implode(',', array_fill(0, count($trackIds), '?'));
            $q = $db->prepare("SELECT DISTINCT artist_id FROM tracks WHERE release_id=? AND id IN ($in)"); $q->execute(array_merge([$from], $trackIds));
            $artistIds = $q->fetchAll(PDO::FETCH_COLUMN); $q->closeCursor();
            $newArtist = count($artistIds) === 1 && $artistIds[0] !== null ? (int)$artistIds[0] : $src['artist_id'];
            // That MBID already a release here: it is the same release (unless this user merged it away). Otherwise a new row.
            [$to, $created] = \App\Services\Merger::newDestination($db, $uid, $newTitle, $newArtist !== null ? (int)$newArtist : null, $newMbid);
        } else {
            $to = (int)($_POST['dest_release_id'] ?? 0);
            if ($to < 1 || \App\Services\Merger::find($db, 'release', $to) === null || !\App\Services\Merger::inLibrary($db, $uid, 'release', $to)) {
                flash('error', t('Pick one of your releases to move the tracks to.'));
                redirect($back);
            }
        }
        if ($to === $from) { flash('error', t('Pick a different release than the one you are on.')); redirect($back); }

        try {
            $n = \App\Services\Merger::moveTracksToRelease($db, $uid, $trackIds, $from, $to);
        } catch (Throwable $e) {
            if ($created) $db->prepare('DELETE FROM releases WHERE id=?')->execute([$to]);
            flash('error', t('Nothing was moved: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        if ($n === 0) {
            if ($created) $db->prepare('DELETE FROM releases WHERE id=?')->execute([$to]);
            flash('error', t('None of the selected tracks could be moved.'));
            redirect($back);
        }
        $dq = $db->prepare('SELECT title, mbid FROM releases WHERE id=?'); $dq->execute([$to]); $dest = $dq->fetch();
        $movedVars = ['items' => tn($n, '{n} track', '{n} tracks'), 'title' => (string)($dest['title'] ?? '')];
        flash('success', !$created ? t('Moved {items} to "{title}". Each keeps its own artist; later scrobbles of these tracks go there too.', $movedVars)
            : (empty($dest['mbid']) ? t('Moved {items} to "{title}" (a new release with its own page, no MBID yet). Each keeps its own artist; later scrobbles of these tracks go there too.', $movedVars)
            : t('Moved {items} to "{title}" (a new release with its own page). Each keeps its own artist; later scrobbles of these tracks go there too.', $movedVars)));
        redirect(\App\Services\Merger::url($db, 'release', $to, $uid) ?? $back);
    }
    /* Mark a release as Various Artists (a compilation) for THIS user, or take the mark off again. */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/various$#', $path, $m)) {
        verify_csrf();
        $rid = (int)$m[1];
        $back = \App\Services\Merger::url($db, 'release', $rid, $uid) ?? '/releases';
        if (!\App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) {
            flash('error', t('You can only change releases from your own listening history.'));
            redirect($back);
        }
        $on = !empty($_POST['various']);
        \App\Services\Library::setVarious($db, $uid, $rid, $on);
        \App\Services\ArtistEdits::sync($db, $uid, [$rid]);   // a Various Artists release ignores its edited artists: so do its listens
        flash('success', $on ? t('Marked as Various Artists. Its tracks keep their own artists.') : t('No longer marked as Various Artists.'));
        redirect(\App\Services\Merger::url($db, 'release', $rid, $uid) ?? $back);
    }
    /* Merge: the page you are on is kept unless "reverse" is ticked. Several releases can be merged into this one at once, all or
       nothing: everything is checked before anything changes, and each id counts once. */
    /* Merge two labels for THIS user only: the merged label's releases are listed under the kept one (Settings › Merges undoes it). */
    if ($method === 'POST' && preg_match('#^/label/(\d+)/merge$#', $path, $m)) {
        verify_csrf();
        $cur = (int)$m[1];
        $other = (int)($_POST['other_id'] ?? (((array)($_POST['other_ids'] ?? []))[0] ?? 0));
        $pageItem = \App\Services\Labels::find($db, $cur);
        $back = $pageItem ? label_href($cur, (string)$pageItem['name']) : '/labels';
        $otherItem = $other > 0 && $other !== $cur ? \App\Services\Labels::find($db, $other) : null;
        if (!$pageItem || !$otherItem) { flash('error', t('Pick a different label to merge with.')); redirect($back); }
        $problems = [];
        if (!\App\Services\Labels::inLibrary($db, $uid, $cur)) $problems[] = 'this label is not in your listening history';
        if (!\App\Services\Labels::inLibrary($db, $uid, $other)) $problems[] = '"' . $otherItem['name'] . '" is not in your listening history';
        if ($problems !== []) { flash('error', t('Nothing was merged: {problems}.', ['problems' => implode('; ', $problems)])); redirect($back); }
        $reverse = !empty($_POST['reverse']);
        $keep = $reverse ? $otherItem : $pageItem;
        $gone = $reverse ? $pageItem : $otherItem;
        try {
            \App\Services\Labels::merge($db, $uid, (int)$keep['id'], (int)$gone['id']);
        } catch (Throwable $e) {
            flash('error', t('Merge failed, nothing was changed: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        flash('success', t('Merged "{gone}" into "{keep}".', ['gone' => $gone['name'], 'keep' => $keep['name']]));
        redirect(label_href((int)$keep['id'], (string)$keep['name']) ?? $back);
    }
    /* "Editions…" on a label page: move its releases to editions on another label (same release group, same number of tracks). The
       window asks for the releases to check, then checks them one by one (MusicBrainz, paced like the jobs), then sends the chosen ones. */
    if ($method === 'GET' && preg_match('#^/label/(\d+)/editions$#', $path, $m)) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (!can_edit()) json_response(['ok' => false, 'error' => t('Sign in to change editions.')], 403);
        $lid = (int)$m[1];
        $target = \App\Services\Labels::find($db, (int)($_GET['target'] ?? 0));
        if (\App\Services\Labels::find($db, $lid) === null || $target === null) json_response(['ok' => false, 'error' => t('That label no longer exists.')], 404);
        if (empty($target['mbid'])) json_response(['ok' => false, 'error' => t('“{name}” has no MusicBrainz ID, so its editions cannot be looked for.', ['name' => $target['name']])]);
        // Already on it as MusicBrainz says (a label merged into it does not count: moving those releases to it for real is the point).
        $on = $db->prepare('SELECT 1 FROM release_labels WHERE release_mbid = ? AND label_id = ? LIMIT 1');
        $out = []; $already = 0; $noMbid = 0;
        foreach (\App\Services\Labels::page($db, $uid, $lid)['releases'] as $r) {
            if ($r['mbid'] === '') { $noMbid++; continue; }
            $on->execute([$r['mbid'], (int)$target['id']]);
            $is = (bool)$on->fetchColumn();
            $on->closeCursor();
            if ($is) { $already++; continue; }
            $out[] = ['id' => (int)$r['release_id'], 'title' => $r['title'], 'artist' => $r['artist_name'], 'art' => $r['artwork_url'],
                'href' => release_href($r['artist_id'], $r['artist_name'], (int)$r['release_id'], $r['title'])];
        }
        json_response(['ok' => true, 'target' => ['id' => (int)$target['id'], 'name' => (string)$target['name']], 'releases' => $out, 'already' => $already, 'no_mbid' => $noMbid]);
    }
    if ($method === 'POST' && preg_match('#^/label/(\d+)/editions/find$#', $path, $m)) {
        batch_begin();
        try {
            $rid = (int)($_POST['release_id'] ?? 0);
            $target = \App\Services\Labels::find($db, (int)($_POST['target'] ?? 0));
            if ($target === null || empty($target['mbid'])) batch_respond(['ok' => false, 'error' => t('That label no longer exists, or has no MusicBrainz ID.')], 400);
            $q = $db->prepare('SELECT mbid FROM releases WHERE id = ?');
            $q->execute([$rid]);
            $mbid = strtolower(trim((string)$q->fetchColumn()));
            $q->closeCursor();
            if (!preg_match('/^[a-f0-9-]{36}$/', $mbid) || !\App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) {
                batch_respond(['ok' => true, 'status' => 'none', 'current' => null, 'edition' => null, 'note' => t('This release has no MusicBrainz ID, or is not in your library.')]);
            }
            try {
                $res = label_edition_find($db, $mbid, (string)$target['mbid']);
            } catch (PermanentFailure $e) {
                $res = ['status' => 'none', 'current' => null, 'edition' => null, 'note' => $e->getMessage()];
            }
            // The labels of the edition found are kept now, so a switched release is listed under its new label at once.
            if ($res['status'] === 'found') \App\Services\Labels::save($db, $res['edition']['mbid'], $res['edition']['labels']);
            batch_respond(['ok' => true] + $res);
        } catch (UpstreamThrottled $e) {
            batch_respond(['ok' => false, 'backoff' => true, 'error' => 'No answer from MusicBrainz: ' . $e->getMessage()]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    if ($method === 'POST' && preg_match('#^/label/(\d+)/editions$#', $path, $m)) {
        verify_csrf();
        $page = \App\Services\Labels::find($db, (int)$m[1]);
        $target = \App\Services\Labels::find($db, (int)($_POST['target'] ?? 0));
        $back = $page ? (string)label_href((int)$page['id'], (string)$page['name']) : '/labels';
        $switched = [];
        foreach ((array)($_POST['switch'] ?? []) as $rid => $newMbid) {
            $rid = (int)$rid;
            $newMbid = strtolower(trim((string)$newMbid));
            if ($rid < 1 || !preg_match('/^[a-f0-9-]{36}$/', $newMbid) || !\App\Services\Merger::inLibrary($db, $uid, 'release', $rid)) continue;
            release_mbid_replace($db, $rid, $newMbid);
            $switched[$newMbid] = true;
        }
        if ($switched === []) { flash('error', t('No release was switched.')); redirect($back); }
        metadata_fetch_many_after_response($db, array_keys($switched));
        $n = count($switched);
        flash('success', $target ? tn($n, 'Switched {n} release to its edition on “{label}”. Their covers and details are being fetched from MusicBrainz.', 'Switched {n} releases to their editions on “{label}”. Their covers and details are being fetched from MusicBrainz.', ['label' => $target['name']])
            : tn($n, 'Switched {n} release to its edition. Their covers and details are being fetched from MusicBrainz.', 'Switched {n} releases to their editions. Their covers and details are being fetched from MusicBrainz.'));
        redirect($target ? (string)label_href((int)$target['id'], (string)$target['name']) : $back);
    }
    if ($method === 'POST' && preg_match('#^/(artist|release|track)/(\d+)/merge$#', $path, $m)) {
        verify_csrf();
        $kind = $m[1];
        $cur = (int)$m[2];
        $reverse = !empty($_POST['reverse']);
        $picked = (array)($_POST['other_ids'] ?? []);
        if (isset($_POST['other_id'])) $picked[] = $_POST['other_id'];
        $others = [];
        foreach ($picked as $v) {
            $v = (int)$v;
            if ($v > 0 && $v !== $cur && !in_array($v, $others, true)) $others[] = $v;
        }
        $back = \App\Services\Merger::url($db, $kind, $cur, $uid) ?? '/' . $kind . 's';
        $pageItem = \App\Services\Merger::find($db, $kind, $cur);
        if (!$pageItem || $others === []) { flash('error', t('Pick a different item to merge with.')); redirect($back); }
        if (count($others) > 1 && $reverse) {
            flash('error', t('Several items can only be merged into the one you are on, not the other way round.'));
            redirect($back);
        }
        $problems = [];
        if (!\App\Services\Merger::inLibrary($db, $uid, $kind, $cur)) $problems[] = 'this page is not in your listening history';
        $items = [];
        foreach ($others as $o) {
            $it = \App\Services\Merger::find($db, $kind, $o);
            if (!$it) $problems[] = '#' . $o . ' no longer exists';
            elseif (!\App\Services\Merger::inLibrary($db, $uid, $kind, $o)) $problems[] = '"' . $it['label'] . '" is not in your listening history';
            else $items[] = $it;
        }
        if ($problems !== []) { flash('error', t('Nothing was merged: {problems}.', ['problems' => implode('; ', $problems)])); redirect($back); }

        if (count($items) > 1) {
            try {
                $n = \App\Services\Merger::mergeMany($db, $uid, $kind, $cur, $others, $kind === 'release' && !empty($_POST['various']));
            } catch (Throwable $e) {
                flash('error', t('Merge failed, nothing was changed: {error}', ['error' => $e->getMessage()]));
                redirect($back);
            }
            $names = array_map(static fn(array $it): string => (string)$it['label'], $items);
            $note = $kind === 'release' && \App\Services\Library::isVarious($db, $uid, $cur) ? ' ' . t('The release is marked as Various Artists; its tracks keep their own artists.') : '';
            $args = ['n' => num($n), 'keep' => $pageItem['label'], 'names' => implode(', ', array_slice($names, 0, 6)) . (count($names) > 6 ? t(' and {n} more', ['n' => num(count($names) - 6)]) : '')];
            flash('success', match ($kind) {
                'artist' => t('Merged {n} artists into "{keep}": {names}.', $args),
                'track' => t('Merged {n} tracks into "{keep}": {names}.', $args),
                default => t('Merged {n} releases into "{keep}": {names}.', $args),
            } . $note);
            redirect(\App\Services\Merger::url($db, $kind, $cur, $uid) ?? $back);
        }

        $other = $others[0];
        $otherItem = $items[0];
        $primary = $reverse ? $other : $cur;
        $secondary = $reverse ? $cur : $other;
        $keepItem = $reverse ? $otherItem : $pageItem;
        $goneItem = $reverse ? $pageItem : $otherItem;
        try {
            \App\Services\Merger::merge($db, $uid, $kind, $primary, $secondary, $kind === 'release' && !empty($_POST['various']));
        } catch (Throwable $e) {
            flash('error', t('Merge failed, nothing was changed: {error}', ['error' => $e->getMessage()]));
            redirect($back);
        }
        $nowVarious = $kind === 'release' && \App\Services\Library::isVarious($db, $uid, $primary);
        flash('success', t('Merged "{gone}" into "{keep}".', ['gone' => $goneItem['label'], 'keep' => $keepItem['label']]) . ($nowVarious ? ' ' . t('The release is marked as Various Artists; its tracks keep their own artists.') : ''));
        redirect(\App\Services\Merger::url($db, $kind, $primary, $uid) ?? $back);
    }
    /* ---- Custom release artwork (shared by all accounts) ---- */
    if ($method === 'GET' && preg_match('#^/release/(\d+)/artwork/suggestions$#', $path, $m)) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            json_response(['ok' => true] + \App\Services\Artwork::suggest($db, (int)$m[1], \App\Services\Library::isVarious($db, $uid, (int)$m[1])));
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /* Label logos picked by hand (the Logo window of a label page): suggestions (its logo on Wikidata, its MusicBrainz logo link), an
       upload, a link, or removing it. Shared by every account, like release artwork. */
    if (preg_match('#^/label/(\d+)/logo(/suggestions|/url|/remove|/invert)?$#', $path, $m)) {
        $labelId = (int)$m[1];
        $action = $m[2] ?? '';
        $label = \App\Services\Labels::find($db, $labelId);
        if ($label === null) json_response(['ok' => false, 'error' => t('Label not found.')], 404);
        if ($method === 'GET' && $action === '/suggestions') {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $groups = []; $notes = [];
            if (empty($label['mbid'])) {
                $notes[] = t('This label has no MusicBrainz id, so there is no logo to suggest. You can still upload an image or paste a link.');
            } else {
                try {
                    batch_service('musicbrainz');
                    batch_started(true);
                    $src = label_logo_sources((string)$label['mbid']);
                    if ($src['wikidata'] !== null) {
                        $thumb = label_logo_commons_thumb($src['wikidata']);
                        $groups[] = ['title' => 'Wikidata', 'items' => [['label' => $src['wikidata'], 'thumb' => $thumb, 'full' => $thumb, 'source' => 'wikidata']]];
                    }
                    if ($src['musicbrainz'] !== null) {
                        $groups[] = ['title' => t('MusicBrainz logo link'), 'items' => [['label' => (string)parse_url($src['musicbrainz'], PHP_URL_HOST), 'thumb' => $src['musicbrainz'], 'full' => $src['musicbrainz'], 'source' => 'musicbrainz']]];
                    }
                    if ($groups === []) $notes[] = t('Neither Wikidata nor MusicBrainz has a logo for this label.');
                } catch (UpstreamThrottled $e) {
                    $notes[] = t('MusicBrainz or Wikimedia is busy right now ({error}). Close and open this window again in a minute.', ['error' => $e->getMessage()]);
                } catch (Throwable $e) {
                    $notes[] = t('The logo could not be looked up: {error}', ['error' => $e->getMessage()]);
                }
            }
            json_response(['ok' => true, 'groups' => $groups, 'notes' => $notes]);
        }
        if ($method === 'POST') {
            if ($action === '' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                json_response(['ok' => false, 'error' => t('The upload is larger than the server allows (post_max_size is {size}).', ['size' => ini_get('post_max_size')])], 413);
            }
            verify_csrf();
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            try {
                if ($action === '/remove') {
                    json_response(['ok' => true, 'removed' => \App\Services\LabelLogos::remove($db, $labelId)]);
                }
                if ($action === '/invert') {   // the negative of the current logo
                    $inv = \App\Services\LabelLogos::invert($db, $labelId);
                    json_response(['ok' => true, 'artwork_url' => \App\Services\LabelLogos::url($labelId, $inv['hash'])]);
                }
                if ($action === '/url') {
                    @set_time_limit(60);
                    $url = trim((string)($_POST['url'] ?? ''));
                    $source = in_array((string)($_POST['source'] ?? ''), ['wikidata', 'musicbrainz'], true) ? (string)$_POST['source'] : 'url';
                    $stored = \App\Services\LabelLogos::store($db, $labelId, \App\Services\Artwork::fetchRemote($url), $source, $url);
                    if (!empty($_POST['invert'])) $stored['hash'] = \App\Services\LabelLogos::invert($db, $labelId)['hash'];   // "Invert colours" was on
                } else {
                    $file = $_FILES['image'] ?? null;
                    $code = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    if ($code !== UPLOAD_ERR_OK) json_response(['ok' => false, 'error' => artwork_upload_error($code)], 400);
                    if ((int)$file['size'] > \App\Services\Artwork::MAX_DOWNLOAD_BYTES) json_response(['ok' => false, 'error' => t('The image is larger than 15 MB.')], 413);
                    $stored = \App\Services\LabelLogos::store($db, $labelId, (string)file_get_contents((string)$file['tmp_name']), 'upload', null);
                    if (!empty($_POST['invert'])) $stored['hash'] = \App\Services\LabelLogos::invert($db, $labelId)['hash'];   // "Invert colours" was on
                }
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
            }
            json_response(['ok' => true] + $stored + ['artwork_url' => \App\Services\LabelLogos::url($labelId, $stored['hash'])]);
        }
    }

    /* Upload from the browser (already resized there; the server checks and re-encodes it anyway). */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/artwork$#', $path, $m)) {
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            json_response(['ok' => false, 'error' => t('The upload is larger than the server allows (post_max_size is {size}).', ['size' => ini_get('post_max_size')])], 413);
        }

        verify_csrf();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $releaseId = (int)$m[1];
        if (!artwork_release_exists($db, $releaseId)) {
            json_response(['ok' => false, 'error' => t('Release not found.')], 404);
        }

        $file = $_FILES['image'] ?? null;
        $code = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($code !== UPLOAD_ERR_OK) {
            json_response(['ok' => false, 'error' => artwork_upload_error($code)], 400);
        }
        if ((int)$file['size'] > \App\Services\Artwork::MAX_DOWNLOAD_BYTES) {
            json_response(['ok' => false, 'error' => t('The image is larger than 15 MB.')], 413);
        }

        try {
            $bytes = (string)file_get_contents((string)$file['tmp_name']);
            $stored = \App\Services\Artwork::store($db, $releaseId, (int)$user['id'], $bytes, 'upload', null);
        } catch (RuntimeException $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }

        json_response(['ok' => true] + $stored + ['artwork_url' => \App\Services\Artwork::url($releaseId, $stored['hash'])]);
    }

    /* From a URL (any public server, or a suggestion): downloaded and resized on the server only. */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/artwork/url$#', $path, $m)) {
        verify_csrf();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // the download can take a while
        }
        @set_time_limit(60);

        $releaseId = (int)$m[1];
        if (!artwork_release_exists($db, $releaseId)) {
            json_response(['ok' => false, 'error' => t('Release not found.')], 404);
        }

        $url = trim((string)($_POST['url'] ?? ''));
        $source = (string)($_POST['source'] ?? 'url');
        if (!in_array($source, ['url', 'caa', 'itunes', 'deezer'], true)) {
            $source = 'url';
        }

        try {
            $bytes = \App\Services\Artwork::fetchRemote($url);
            $stored = \App\Services\Artwork::store($db, $releaseId, (int)$user['id'], $bytes, $source, $url);
        } catch (RuntimeException $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }

        json_response(['ok' => true] + $stored + ['artwork_url' => \App\Services\Artwork::url($releaseId, $stored['hash'])]);
    }

    /* Artist pictures: the gallery (pictures added by hand, shared by every account) and each account's pick. Adding a picture (upload,
     * link, suggestion) makes it the pick of the account that added it. */
    if (preg_match('#^/artist/(\d+)/image(/full|/suggestions|/url|/remove|/pick)?$#', $path, $m)) {
        $artistRow = $db->prepare('SELECT name FROM artists WHERE id=?');
        $artistRow->execute([(int)$m[1]]);
        $artistName = (string)$artistRow->fetchColumn();
        $act = $m[2] ?? '';

        if ($method === 'GET' && $act === '/full') {
            $file = $artistName !== '' ? \App\Services\ArtistImages::shownFile($db, $artistName, (int)$m[1]) : null;
            if ($file === null) { http_response_code(404); exit; }
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($file));
            header('X-Content-Type-Options: nosniff');
            if (!empty($_GET['download'])) {
                header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $artistName) . '.jpg"');
            }
            readfile($file);
            exit;
        }

        if ($method === 'GET' && $act === '/suggestions') {
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            if ($artistName === '') { json_response(['ok' => false, 'error' => t('Artist not found.')], 404); }
            try {
                json_response(['ok' => true] + \App\Services\ArtistImages::suggest($artistName));
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 500);
            }
        }

        if ($method === 'POST') {
            if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                json_response(['ok' => false, 'error' => t('The upload is larger than the server allows (post_max_size is {size}).', ['size' => ini_get('post_max_size')])], 413);
            }
            verify_csrf();
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            @set_time_limit(60);
            if ($artistName === '') { json_response(['ok' => false, 'error' => t('Artist not found.')], 404); }
            if (!$user) { json_response(['ok' => false, 'error' => t('Sign in first.')], 403); }
            $me = (int)$user['id'];

            try {
                if ($act === '') {
                    $file = $_FILES['image'] ?? null;
                    $code = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    if ($code !== UPLOAD_ERR_OK) { json_response(['ok' => false, 'error' => artwork_upload_error($code)], 400); }
                    if ((int)$file['size'] > \App\Services\Artwork::MAX_DOWNLOAD_BYTES) { json_response(['ok' => false, 'error' => t('The image is larger than 15 MB.')], 413); }
                    $saved = \App\Services\ArtistImages::addPicture($db, (int)$m[1], $me, (string)file_get_contents((string)$file['tmp_name']), 'upload');
                    json_response(['ok' => true] + $saved);
                }
                if ($act === '/url') {
                    $bytes = \App\Services\Artwork::fetchRemote(trim((string)($_POST['url'] ?? '')));
                    $saved = \App\Services\ArtistImages::addPicture($db, (int)$m[1], $me, $bytes, ($_POST['source'] ?? '') === 'deezer' ? 'deezer' : 'url');
                    json_response(['ok' => true] + $saved);
                }
                // picture: a gallery id, "deezer", or "" (pick: none, the most picked one shows)
                $picture = (string)($_POST['picture'] ?? '');
                if ($act === '/remove') {
                    if ($picture === 'deezer') {
                        json_response(['ok' => true, 'removed' => \App\Services\ArtistImages::removeDeezer($db, $artistName, (int)$m[1])]);
                    }
                    \App\Services\ArtistImages::removeGalleryPicture($db, (int)$picture, $me);
                    json_response(['ok' => true, 'removed' => true]);
                }
                if ($act === '/pick') {
                    \App\Services\ArtistImages::setPick($db, $me, (int)$m[1], $picture === '' ? null : ($picture === 'deezer' ? 0 : (int)$picture));
                    json_response(['ok' => true]);
                }
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
            }
        }
    }

    /* Back to the MusicBrainz cover. */
    if ($method === 'POST' && preg_match('#^/release/(\d+)/artwork/remove$#', $path, $m)) {
        verify_csrf();

        try {
            $removed = \App\Services\Artwork::remove($db, (int)$m[1]);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }

        json_response(['ok' => true, 'removed' => $removed]);
    }

    /* Now-playing card on the Overview: polled so the cover appears as soon as it has been fetched. */
    if ($method === 'GET' && $path === '/now-playing') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Cache-Control: no-store');
        json_response(['ok' => true, 'playing' => now_playing_for($db, $uid)]);
    }
    /* Batched release MBID worker: one bounded chunk per request, the JS driver loops with the returned cursor (releases.id). */
    if ($method === 'POST' && $path === '/settings/release-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec("UPDATE releases SET looked_up_at=NULL, last_error=NULL WHERE last_error IS NOT NULL AND (mbid IS NULL OR mbid = '')");
            }
            $q = $db->prepare(release_pending_sql('ASC', 'AND r.id > ?'));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, ARTIST_BATCH_MAX, PDO::PARAM_INT);
            $q->execute();
            $rows = $q->fetchAll();
            $q->closeCursor();
            metadata_jobs_interleave($db);   // covers of releases already found (this job queues them) don't wait for the job to end
            $res = release_run_batch($db, $rows);
            if ($res['cursor'] !== null) $cursor = $res['cursor'];
            $q = $db->prepare(str_replace('SELECT r.id, r.title, r.artist_id, a.name AS artist_name', 'SELECT COUNT(*)', release_pending_sql('ASC', 'AND r.id > ?')));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, 1000000, PDO::PARAM_INT);
            $q->execute();
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'] + $res['review'], 'succeeded' => $res['ok'], 'failed' => $res['failed'], 'review' => $res['review'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => release_stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Unmatched releases: the looser search for the releases Release MBIDs could not find (same driver, cursor = releases.id). */
    if ($method === 'POST' && $path === '/settings/release-retry-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec("UPDATE releases SET deep_looked_up_at=NULL WHERE deep_looked_up_at IS NOT NULL AND last_error IS NOT NULL AND (mbid IS NULL OR mbid = '')
                           AND NOT EXISTS (SELECT 1 FROM release_candidates c WHERE c.release_id = releases.id)");
            }
            $q = $db->prepare(release_retry_pending_sql('AND r.id > ?'));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, ARTIST_BATCH_MAX, PDO::PARAM_INT);
            $q->execute();
            $rows = $q->fetchAll();
            $q->closeCursor();
            metadata_jobs_interleave($db);   // covers of the releases found
            $res = release_retry_batch($db, $rows);
            if ($res['cursor'] !== null) $cursor = $res['cursor'];
            $q = $db->prepare(str_replace('SELECT r.id, r.title, r.artist_id, r.last_error, a.name AS artist_name', 'SELECT COUNT(*)', release_retry_pending_sql('AND r.id > ?')));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, 1000000, PDO::PARAM_INT);
            $q->execute();
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'] + $res['review'], 'succeeded' => $res['ok'], 'failed' => $res['failed'], 'review' => $res['review'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => release_retry_stats($db) + ['needs_review' => release_stats($db)['needs_review']],   // the To review tab's count
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Artist images (Deezer): settings, and the job (one step per request, the JS driver loops and waits for wait_ms). */
    if ($method === 'POST' && $path === '/settings/artist-images') {
        verify_csrf();
        \App\Services\ArtistImages::saveSettings($db, isset($_POST['artist_images_enabled']), (int)($_POST['artist_images_pause'] ?? 5), (int)($_POST['artist_images_daily_limit'] ?? 500));
        flash('success', isset($_POST['artist_images_enabled']) ? t('Artist images are on. Use “Run” below to look the pictures up; new scrobbles get theirs automatically.') : t('Artist images settings saved (the feature is off).'));
        redirect('/settings#metadata-artists-pictures');
    }
    if ($method === 'POST' && $path === '/settings/artist-images-batch') {
        batch_begin('deezer');   // Deezer only: does not wait for the MusicBrainz jobs
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) \App\Services\ArtistImages::clearErrors($db, $uid);
            batch_respond(\App\Services\ArtistImages::step($db, $uid, $cursor));
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Batched artist MBID worker: one bounded chunk per request, the JS driver loops with the returned cursor (artists.id). */
    if ($method === 'POST' && $path === '/settings/artist-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            // "Run" only looks up artists never tried before; the ones it could not find go to Unmatched artists.
            // Artists nobody sees (every listen credited to other artists) are left out.
            $q = $db->prepare("SELECT id, name FROM artists WHERE mbid IS NULL AND id > ? AND " . \App\Services\Merger::notHiddenSql($db, 'id') . " ORDER BY id LIMIT ?");
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, ARTIST_BATCH_MAX, PDO::PARAM_INT);
            $q->execute();
            $artists = $q->fetchAll();
            $q->closeCursor();
            metadata_jobs_interleave($db);   // covers waiting for the MusicBrainz lock don't wait for the job to end

            $res = artist_run_batch($db, $artists);
            if ($res['cursor'] !== null) $cursor = $res['cursor'];
            $lines = $res['lines']; $ok = $res['ok']; $failed = $res['failed']; $review = $res['review']; $backoff = $res['backoff'];

            $q = $db->prepare("SELECT COUNT(*) FROM artists WHERE mbid IS NULL AND id > ? AND " . \App\Services\Merger::notHiddenSql($db, 'id'));
            $q->execute([$cursor]);
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $ok + $failed + $review, 'succeeded' => $ok, 'failed' => $failed, 'review' => $review,
                'remaining' => $remaining, 'backoff' => $backoff, 'done' => !$backoff && $remaining === 0,
                'lines' => $lines, 'stats' => artist_stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Unmatched artists: the looser search for the artists Artist MBIDs could not find (same driver, cursor = artists.id). */
    if ($method === 'POST' && $path === '/settings/artist-retry-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec("UPDATE artists SET deep_looked_up_at=NULL WHERE deep_looked_up_at IS NOT NULL AND last_error IS NOT NULL AND mbid = ''
                           AND NOT EXISTS (SELECT 1 FROM artist_candidates c WHERE c.artist_id = artists.id)
                           AND NOT EXISTS (SELECT 1 FROM artist_credit_candidates cc WHERE cc.artist_id = artists.id)");
            }
            $q = $db->prepare(artist_retry_pending_sql($db));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, ARTIST_BATCH_MAX, PDO::PARAM_INT);
            $q->execute();
            $rows = $q->fetchAll();
            $q->closeCursor();
            metadata_jobs_interleave($db);
            $res = artist_retry_batch($db, $rows);
            if ($res['cursor'] !== null) $cursor = $res['cursor'];
            $q = $db->prepare(artist_retry_pending_sql($db, 'COUNT(*)'));
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, 1000000, PDO::PARAM_INT);
            $q->execute();
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'] + $res['review'], 'succeeded' => $res['ok'], 'failed' => $res['failed'], 'review' => $res['review'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => artist_retry_stats($db) + ['needs_review' => artist_stats($db)['needs_review']],   // the To review tab's count
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    /* Artist MBIDs read from the MusicBrainz artist credits of releases that already have an MBID. */
    if ($method === 'POST' && $path === '/settings/artist-from-releases-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) \App\Services\ArtistFromReleases::retry($db);
            metadata_jobs_interleave($db);   // covers waiting for the MusicBrainz lock don't wait for the job to end
            $res = \App\Services\ArtistFromReleases::run($db, \App\Services\ArtistFromReleases::queue($db, $cursor, ARTIST_BATCH_MAX));
            if ($res['cursor'] !== null) $cursor = $res['cursor'];
            $remaining = \App\Services\ArtistFromReleases::remaining($db, $cursor);
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'] + $res['review'], 'succeeded' => $res['ok'], 'failed' => $res['failed'], 'review' => $res['review'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => \App\Services\ArtistFromReleases::stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
    if ($method === 'GET' && $path === '/settings') {
        $token = $_SESSION['new_api_token'] ?? null;
        unset($_SESSION['new_api_token']);
        $q = $db->prepare('SELECT enabled, token_ciphertext FROM relay_settings WHERE user_id=?');
        $q->execute([$uid]);
        $relaySettings = $q->fetch() ?: ['enabled' => 0, 'token_ciphertext' => null];
        $relayConfigured = !empty($relaySettings['token_ciphertext']);
        $q = $db->prepare('SELECT EXISTS (SELECT 1 FROM listens WHERE user_id=?)'); $q->execute([$uid]); $hasScrobbles = (int)$q->fetchColumn();   // only "any at all?" is shown
        $jobStats = metadata_stats($db);
        $logoStats = label_logo_stats($db);
        $commonsStats = artist_commons_stats($db);
        $jobErrorTotal = (int)$db->query("SELECT COUNT(*) FROM metadata_jobs WHERE last_error IS NOT NULL")->fetchColumn();
        $recentErrors = $db->query("SELECT release_mbid,last_error,attempts,status FROM metadata_jobs WHERE last_error IS NOT NULL ORDER BY rowid DESC LIMIT 50")->fetchAll();
        $artistErrorWhere = "last_error IS NOT NULL AND last_error NOT LIKE 'Needs review%' AND " . \App\Services\Merger::notHiddenSql($db, 'id');
        $recentArtistErrors = $db->query("SELECT id,name,last_error FROM artists WHERE {$artistErrorWhere} ORDER BY id DESC LIMIT 50")->fetchAll();
        $artistErrorTotal = (int)$db->query("SELECT COUNT(*) FROM artists WHERE {$artistErrorWhere}")->fetchColumn();
        $artistStats = artist_stats($db);
        $artistRetryStats = artist_retry_stats($db);
        $fromReleaseStats = \App\Services\ArtistFromReleases::stats($db);
        $imageSettings = \App\Services\ArtistImages::settings($db);
        $imageStats = \App\Services\ArtistImages::stats($db, $uid);
        $releaseStats = release_stats($db);
        $releaseRetryStats = release_retry_stats($db);
        $autoStatus = auto_metadata_status();
        // The review queues (most played first, skipped ones last): listed here, opened one after the other by "Start reviewing".
        $reviewReleases = \App\Services\ReviewQueue::items($db, $uid, 'releases');
        $reviewArtists = \App\Services\ReviewQueue::items($db, $uid, 'artists');
        // The export files waiting in the import folder (Last.fm, ListenBrainz), listed before an import.
        $importFiles = is_dir(\App\Services\HistoryImport::folder()) ? \App\Services\HistoryImport::files(\App\Services\HistoryImport::folder()) : [];
        $lastImports = \App\Services\HistoryImport::lastImports($db, $uid);
        $importSource = (string)(flash('import_source') ?? '');   // the source of the last Check or Import, chosen again after the reload
        $exports = \App\Services\HistoryExport::all($uid);   // the exports ready for download (kept 24 hours), by kind
        $q = $db->prepare('SELECT public, theme, language FROM users WHERE id = ?'); $q->execute([$uid]); $acc = $q->fetch() ?: [];
        $profilePublic = (bool)($acc['public'] ?? true);
        $languageSaved = (string)($acc['language'] ?? '');
        $themeSaved = \App\Services\Theme::decode((string)($acc['theme'] ?? ''));
        $themeFields = \App\Services\Theme::fields($themeSaved);
        $themeScheme = \App\Services\Theme::scheme($themeSaved);
        $themePresets = \App\Services\Theme::presets();
        $themePreset = \App\Services\Theme::presetName($themeSaved);
        page('Settings', 'settings', compact('profilePublic', 'languageSaved', 'themeFields', 'themeScheme', 'themePresets', 'themePreset', 'importFiles','lastImports','importSource','exports','imageSettings','imageStats','token','relaySettings','relayConfigured','jobStats','logoStats','commonsStats','jobErrorTotal','recentErrors','recentArtistErrors','artistErrorTotal','hasScrobbles','artistStats','artistRetryStats','fromReleaseStats','reviewArtists','releaseStats','releaseRetryStats','reviewReleases','autoStatus'));
        exit;
    }
    if ($method === 'POST' && $path === '/settings/relay') {
        verify_csrf();
        $enabled = isset($_POST['relay_enabled']) ? 1 : 0;
        $relayToken = trim((string)($_POST['listenbrainz_token'] ?? ''));
        $q = $db->prepare('SELECT token_ciphertext FROM relay_settings WHERE user_id=?');
        $q->execute([$uid]);
        $existing = $q->fetchColumn();
        try {
            if ($relayToken !== '') {
                if (strlen($relayToken) < 12 || strlen($relayToken) > 512) {
                    flash('error', t('The ListenBrainz token format looks invalid.'));
                    redirect('/settings');
                }
                $cipher = SecretBox::encrypt($relayToken);
            } else {
                $cipher = $existing ?: null;
            }
            if ($enabled && !$cipher) {
                flash('error', t('Add a ListenBrainz token before enabling the relay.'));
                redirect('/settings');
            }
            $db->prepare('INSERT INTO relay_settings (user_id,enabled,token_ciphertext,updated_at) VALUES (?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET enabled=excluded.enabled, token_ciphertext=excluded.token_ciphertext, updated_at=excluded.updated_at')
               ->execute([$uid,$enabled,$cipher,time()]);
            flash('success', $enabled ? t('ListenBrainz relay enabled.') : t('Relay settings saved.'));
        } catch (Throwable $e) {
            flash('error', t('Could not save relay settings: {error}', ['error' => $e->getMessage()]));
        }
        redirect('/settings');
    }
    if ($method === 'POST' && $path === '/settings/token') {
        verify_csrf();
        $token = bin2hex(random_bytes(24));
        $q = $db->prepare('UPDATE users SET token_hash=? WHERE id=?');
        $q->execute([password_hash($token, PASSWORD_DEFAULT), $uid]);
        $_SESSION['new_api_token'] = $token;
        flash('success', t('Your API token has been regenerated. Update your music clients.'));
        redirect('/settings');
    }
    /* Account tab: username and email, then password. Both ask for the current password; same rules as registration. */
    /* Review queue (Settings › Metadata): open the first item waiting for a pick, most played first. */
    if ($method === 'GET' && preg_match('#^/review/(releases|artists)$#', $path, $m)) {
        $next = \App\Services\ReviewQueue::next($db, $uid, $m[1]);
        if ($next === null) { flash('success', $m[1] === 'releases' ? t('Nothing to review in releases.') : t('Nothing to review in artists.')); redirect('/settings#metadata-' . $m[1] . '-review'); }
        redirect($next);
    }
    /* Skip: the item goes to the end of the queue, and the next one opens. */
    if ($method === 'POST' && preg_match('#^/review/(releases|artists)/(\d+)/skip$#', $path, $m)) {
        verify_csrf();
        \App\Services\ReviewQueue::skip($db, $uid, $m[1], (int)$m[2]);
        $next = \App\Services\ReviewQueue::next($db, $uid, $m[1], (int)$m[2]);
        if ($next === null) { flash('success', $m[1] === 'releases' ? t('Nothing else to review in releases.') : t('Nothing else to review in artists.')); redirect('/settings#metadata-' . $m[1] . '-review'); }
        redirect($next);
    }
    /* Merges (Settings › Merges): the list, loaded when the tab opens (it can be long). */
    if ($method === 'GET' && $path === '/merges') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $merges = \App\Services\MergeUndo::listing($db, $uid);
        $listenMoves = \App\Services\ListenMoves::listing($db, $uid);
        require dirname(__DIR__) . '/views/partials/merges.php';
        exit;
    }
    /* Undo a merge: first what it would change (a dry run, rolled back), then the undo itself. */
    if (preg_match('#^/merges/(\d+)/undo$#', $path, $m)) {
        $ruleId = (int)$m[1];
        if (\App\Services\MergeUndo::find($db, $uid, $ruleId) === null) { flash('error', t('That merge no longer exists (already undone?).')); redirect('/settings#merges'); }
        if ($method === 'POST') {
            verify_csrf();
            try {
                $res = \App\Services\MergeUndo::run($db, $uid, $ruleId, true);
            } catch (Throwable $e) {
                flash('error', t('Undo failed, nothing was changed: {error}', ['error' => $e->getMessage()]));
                redirect('/merges/' . $ruleId . '/undo');
            }
            $mg = $res['merge'];
            $gone = $mg['source_label'];
            flash('success', $res['listens'] > 0
                ? tn((int)$res['listens'], 'Merge undone: “{name}” is separate from “{target}” again, with its {n} listen.', 'Merge undone: “{name}” is separate from “{target}” again, with its {n} listens.', ['name' => $gone, 'target' => $mg['target_label']])
                : t('Merge undone: “{name}” is separate from “{target}” again.', ['name' => $gone, 'target' => $mg['target_label']]));
            redirect(\App\Services\Merger::url($db, $mg['kind'], $mg['source'], $uid) ?? '/settings#merges');
        }
        if ($method === 'GET') {
            try {
                $preview = \App\Services\MergeUndo::run($db, $uid, $ruleId, false);
            } catch (Throwable $e) {
                flash('error', t('Could not prepare the undo: {error}', ['error' => $e->getMessage()]));
                redirect('/settings#merges');
            }
            $back = (string)($_SERVER['HTTP_REFERER'] ?? '');
            $back = ($back !== '' && parse_url($back, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '')) ? $back : '/settings#merges';
            $pageTitle = 'Undo merge';
            page('Settings', 'merge-undo', compact('preview', 'ruleId', 'back', 'pageTitle'));
        }
    }
    /* Theme: save the variables that differ from the defaults, or reset them all. */
    if ($method === 'POST' && $path === '/settings/theme') {
        verify_csrf();
        $vars = !empty($_POST['reset']) ? [] : \App\Services\Theme::clean((array)($_POST['vars'] ?? []));
        $db->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$vars ? json_encode($vars) : '', $uid]);
        flash('success', !empty($_POST['reset']) ? t('Theme reset to the defaults.') : ($vars ? tn(count(array_diff_key($vars, ['preset' => 1])), 'Theme saved ({n} value changed from the defaults).', 'Theme saved ({n} values changed from the defaults).') : t('Theme saved: everything is at its default.')));
        redirect('/settings#theme');
    }
    /* Language of the pages, for this account ('' = the browser's). */
    if ($method === 'POST' && $path === '/settings/language') {
        verify_csrf();
        $lang = (string)($_POST['language'] ?? '');
        if ($lang !== '' && !\App\I18n::isLanguage($lang)) $lang = '';
        $db->prepare('UPDATE users SET language = ? WHERE id = ?')->execute([$lang, $uid]);
        \App\I18n::set($lang !== '' ? $lang : \App\I18n::fromBrowser((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
        flash('success', t('Language saved.'));
        redirect('/settings#account');
    }
    /* Profile visibility: public (anyone with the link) or private (only the owner). */
    if ($method === 'POST' && $path === '/settings/visibility') {
        verify_csrf();
        $public = !empty($_POST['public']) ? 1 : 0;
        $db->prepare('UPDATE users SET public = ? WHERE id = ?')->execute([$public, $uid]);
        flash('success', $public ? t('Your profile is public: anyone with the link can see it.') : t('Your profile is private: only you can see it.'));
        redirect('/settings#account');
    }
    if ($method === 'POST' && ($path === '/settings/profile' || $path === '/settings/password')) {
        verify_csrf();
        $back = '/settings#account';
        $q = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $q->execute([$uid]);
        $hash = (string)$q->fetchColumn();
        if (!password_check((string)($_POST['current_password'] ?? ''), $hash)) {
            flash('error', t('Your current password is not correct. Nothing was changed.'));
            redirect($back);
        }
        if ($path === '/settings/profile') {
            $username = trim((string)($_POST['username'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            if (!valid_username($username)) {
                flash('error', t(USERNAME_RULE));
                redirect($back);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('error', t('Enter a valid email address.'));
                redirect($back);
            }
            if ($username === $user['username'] && $email === $user['email']) {
                flash('success', t('Nothing to change.'));
                redirect($back);
            }
            if (username_taken($db, $username, $uid)) {
                flash('error', t('That username is already taken by another account (usernames are the same whatever their case).'));
                redirect($back);
            }
            try {
                $db->prepare('UPDATE users SET username = ?, email = ? WHERE id = ?')->execute([$username, $email, $uid]);
                if (strcasecmp($username, (string)$user['username']) !== 0) {   // links to the old /u/<name> keep working (a change of case alone needs none)
                    $db->prepare('INSERT OR REPLACE INTO username_history (old_username, user_id, changed_at) VALUES (?, ?, ?)')->execute([$user['username'], $uid, time()]);
                }
            } catch (PDOException $e) {
                flash('error', t('That username or email is already used by another account.'));
                redirect($back);
            }
            $_SESSION['user']['username'] = $username;
            $_SESSION['user']['email'] = $email;
            flash('success', t('Account details saved.'));
            redirect($back);
        }
        $password = (string)($_POST['new_password'] ?? '');
        if (($problem = password_problem($password)) !== null) {
            flash('error', t('New password: {problem} Nothing was changed.', ['problem' => lcfirst(t($problem))]));
            redirect($back);
        }
        if (!hash_equals($password, (string)($_POST['new_password_confirm'] ?? ''))) {
            flash('error', t('The two new passwords are not the same. Nothing was changed.'));
            redirect($back);
        }
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_make($password), $uid]);
        session_regenerate_id(true);
        flash('success', t('Password changed.'));
        redirect($back);
    }
    if ($method === 'POST' && $path === '/settings/backfill') {
        verify_csrf();
        $q = $db->prepare('SELECT metadata_json FROM listens WHERE user_id=?');
        $q->execute([$uid]);
        $queued = 0;
        $seen = [];
        foreach ($q->fetchAll() as $row) {
            $meta = json_decode((string)$row['metadata_json'], true) ?: [];
            $mbid = '';
            $cands = [$meta];
            if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $cands[] = $meta['additional_info'];
            foreach ($cands as $c) {
                foreach (['release_mbid','release_mbid_id'] as $key) {
                    if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $mbid = strtolower(trim($c[$key])); break 2; }
                }
            }
            if (preg_match('/^[a-f0-9-]{36}$/', $mbid) && !isset($seen[$mbid]) && !\App\Services\Library::deadReleaseMbid($db, $mbid)) {
                $seen[$mbid] = true;
                $stmt = $db->prepare('INSERT INTO metadata_jobs (release_mbid) VALUES (?) ON CONFLICT(release_mbid) DO UPDATE SET status=\'pending\', attempts=0, available_at=unixepoch(), last_error=NULL WHERE metadata_jobs.status=\'done\' AND NOT EXISTS (SELECT 1 FROM release_cache c WHERE c.release_mbid=metadata_jobs.release_mbid)');
                $stmt->execute([$mbid]);
                if ($stmt->rowCount() > 0) $queued++;
            }
        }
        flash('success', "Queued {$queued} metadata backfill jobs. Run the metadata worker to fetch artwork.");
        redirect('/settings');
    }
    if ($method === 'POST' && $path === '/settings/import') {
        verify_csrf();
        @set_time_limit(0);
        ini_set('memory_limit', '1G');
        $dryRun = isset($_POST['check']);
        $source = (string)($_POST['source'] ?? '');
        if (!isset(\App\Services\HistoryImport::SOURCES[$source])) {
            flash('error', t('Choose where the history comes from: ListenBrainz, Last.fm, Spotify, Maloja, Koito, Rockbox or Earlog.'));
            redirect('/settings#data');
        }
        $label = \App\Services\HistoryImport::SOURCES[$source];
        flash('import_source', $source);
        // Only the files of the chosen source: an import never mixes the two.
        $files = array_column(array_filter(is_dir(\App\Services\HistoryImport::folder()) ? \App\Services\HistoryImport::files(\App\Services\HistoryImport::folder()) : [], static fn(array $f): bool => $f['format'] === $label), 'path');
        if ($files === []) {
            flash('error', t('No {source} file in the “import” folder.', ['source' => $label]));
            redirect('/settings#data');
        }
        if ($source === 'earlog') {
            // A whole account, from another Earlog (AccountImport): one file at a time, all or nothing.
            if (count($files) > 1) {
                flash('error', t('There are {n} Earlog files in the “import” folder: keep only the one to import.', ['n' => count($files)]));
                redirect('/settings#data');
            }
            try {
                $c = \App\Services\AccountImport::run($db, $uid, $files[0], $dryRun);
            } catch (Throwable $e) {
                flash('error', t('Import stopped: {error}. Nothing was written.', ['error' => $e->getMessage()]));
                redirect('/settings#data');
            }
            if ($dryRun) {
                flash('success', tn((int)$c['listens'], 'Check (Earlog, {file}): {n} new listen to import with “Import”.', 'Check (Earlog, {file}): {n} new listens to import with “Import”.', ['file' => basename($files[0])]) . "\n" . \App\Services\AccountImport::summary($c) . ' ' . t('Nothing was written.'));
            } else {
                auto_metadata_schedule();
                flash('success', tn((int)$c['listens'], 'Imported {n} listen from Earlog ({file}).', 'Imported {n} listens from Earlog ({file}).', ['file' => basename($files[0])]) . "\n" . \App\Services\AccountImport::summary($c));
            }
            redirect('/settings#data');
        }
        try {
            $c = \App\Services\HistoryImport::run($db, $uid, $files, ['dry_run' => $dryRun, 'source' => $source]);
        } catch (Throwable $e) {
            flash('error', $dryRun ? t('Import stopped: {error}', ['error' => $e->getMessage()]) : t('Import stopped: {error}. The listens read before the problem are saved; importing again skips them.', ['error' => $e->getMessage()]));
            redirect('/settings#data');
        }
        // On a second line: what was not imported.
        $rest = ($c['files'] === 1
                ? tn((int)$c['duplicates'], '{n} listen of this file is already in your history', '{n} listens of this file are already in your history')
                : tn((int)$c['duplicates'], '{n} listen of these files is already in your history', '{n} listens of these files are already in your history'))
            . ($c['deleted'] > 0 ? ', ' . tn((int)$c['deleted'], '{n} listen you deleted is skipped', '{n} listens you deleted are skipped') : '')
            . ($c['ignored'] > 0 ? ', ' . tn((int)$c['ignored'], '{n} entry is skipped (not listens: never played, now playing, or no date, artist or title)', '{n} entries are skipped (not listens: never played, now playing, or no date, artist or title)') : '') . '.';
        $fileCount = tn((int)$c['files'], '{n} file', '{n} files');
        if ($dryRun) {
            flash('success', tn((int)$c['imported'], 'Check ({source}, {files}): {n} new listen to import with “Import”.', 'Check ({source}, {files}): {n} new listens to import with “Import”.', ['source' => $label, 'files' => $fileCount]) . "\n" . $rest . ' ' . t('Nothing was written.'));
        } else {
            if ($c['imported'] > 0) auto_metadata_schedule();
            flash('success', tn((int)$c['imported'], 'Imported {n} listen from {source} ({files}).', 'Imported {n} listens from {source} ({files}).', ['source' => $label, 'files' => $fileCount]) . "\n" . $rest);
        }
        redirect('/settings#data');
    }
    if ($method === 'POST' && $path === '/settings/export') {
        verify_csrf();
        @set_time_limit(0);
        ini_set('memory_limit', '1G');
        $kind = (string)($_POST['kind'] ?? 'listenbrainz') === 'earlog' ? 'earlog' : 'listenbrainz';
        try {
            $x = $kind === 'earlog'
                ? \App\Services\AccountExport::run($db, $uid, !empty($_POST['pictures']))
                : \App\Services\HistoryExport::run($db, $uid);
        } catch (Throwable $e) {
            flash('error', t('Export stopped: {error}', ['error' => $e->getMessage()]));
            redirect('/settings#data');
        }
        flash('success', $kind === 'earlog'
            ? tn((int)$x['listens'], 'Exported your account with {n} listen for another Earlog. Download it below: the file is kept for 24 hours.', 'Exported your account with {n} listens for another Earlog. Download it below: the file is kept for 24 hours.')
            : tn((int)$x['listens'], 'Exported {n} listen for another platform. Download it below: the file is kept for 24 hours.', 'Exported {n} listens for another platform. Download it below: the file is kept for 24 hours.'));
        redirect('/settings#data');
    }
    if ($method === 'GET' && $path === '/settings/export/download') {
        $x = \App\Services\HistoryExport::latest($uid, (string)($_GET['kind'] ?? '') === 'earlog' ? 'earlog' : 'listenbrainz');
        if ($x === null) {
            flash('error', t('No export to download: export your history again.'));
            redirect('/settings#data');
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Content-Type: application/zip');
        header('Content-Length: ' . $x['size']);
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $x['name']) . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        // Sent piece by piece, outside any output buffer: an account export with its pictures is bigger than PHP's memory limit.
        while (ob_get_level() > 0) ob_end_clean();
        @set_time_limit(0);
        $fh = fopen($x['path'], 'rb');
        while ($fh !== false && !feof($fh) && !connection_aborted()) {
            echo fread($fh, 1048576);
            flush();
        }
        if ($fh !== false) fclose($fh);
        exit;
    }
    if ($method === 'POST' && $path === '/settings/delete-scrobbles') {
        verify_csrf();
        // The danger zone asks to type DELETE: checked here too, so nothing is deleted without it (even without JavaScript).
        if (trim((string)($_POST['confirm'] ?? '')) !== 'DELETE') {
            flash('error', t('Nothing was deleted: type DELETE in the box to confirm.'));
            redirect('/settings#data');
        }

        // Only this account's data. Artists, releases, tracks, covers and metadata caches are shared with the other accounts.
        $db->prepare('DELETE FROM relay_jobs WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM playing_now WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM merge_rules WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM merge_log WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM listen_moves WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM history_imports WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM deleted_listens WHERE user_id = ?')->execute([$uid]);   // a fresh start: an import may bring everything back
        $db->prepare('DELETE FROM user_names WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM user_various_releases WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM user_release_artists WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM user_track_artists WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM user_artist_defaults WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM user_release_defaults WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM listens WHERE user_id = ?')->execute([$uid]);

        flash('success', t('All your scrobbles were deleted.'));
        redirect('/settings');
    }
    /* Batched label logos worker: the labels whose logo was never looked for on Wikidata, one bounded chunk per request; the JS
       driver loops with the returned cursor (labels.id). */
    if ($method === 'POST' && $path === '/settings/label-logos-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec('UPDATE labels SET logo_attempts = 0 WHERE logo_checked_at IS NULL');
            }
            $q = $db->prepare(label_logo_pending_sql() . ' LIMIT ' . METADATA_BATCH_MAX);
            $q->execute([$cursor]);
            $res = label_logo_run_batch($db, $q->fetchAll());
            if ($res['cursor'] !== null) $cursor = $res['cursor'];

            $q = $db->prepare('SELECT COUNT(*) FROM (' . label_logo_pending_sql() . ')');
            $q->execute([$cursor]);
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'], 'succeeded' => $res['ok'], 'failed' => $res['failed'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => label_logo_stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }

    /* Batched Commons pictures worker: the artists whose picture was never looked for on Wikimedia Commons (with their current MBID),
       one bounded chunk per request; the JS driver loops with the returned cursor (artists.id). Only while artist images are on. */
    if ($method === 'POST' && $path === '/settings/artist-commons-batch') {
        batch_begin();
        try {
            if (!\App\Services\ArtistImages::settings($db)['enabled']) {
                batch_respond(['ok' => false, 'error' => 'Artist images are off (Settings › Metadata › Artists › Pictures).'], 409);
            }
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec('UPDATE artist_commons SET attempts = 0 WHERE checked_at IS NULL');
            }
            $q = $db->prepare(artist_commons_pending_sql($db) . ' LIMIT ' . METADATA_BATCH_MAX);
            $q->execute([$cursor]);
            $res = artist_commons_run_batch($db, $q->fetchAll());
            if ($res['cursor'] !== null) $cursor = $res['cursor'];

            $q = $db->prepare('SELECT COUNT(*) FROM (' . artist_commons_pending_sql($db) . ')');
            $q->execute([$cursor]);
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'], 'succeeded' => $res['ok'], 'failed' => $res['failed'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => artist_commons_stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }

    /* Batched metadata worker: one bounded chunk per request, the JS driver loops with the returned cursor (metadata_jobs.rowid). */
    if ($method === 'POST' && $path === '/settings/metadata-batch') {
        batch_begin();
        try {
            $cursor = batch_cursor();
            if ($cursor === 0 && !empty($_POST['retry'])) {
                $db->exec("UPDATE metadata_jobs SET status='pending', attempts=0 WHERE status='failed'");
            }
            // "Run" only touches pending jobs; permanently failed ones are retried only on request ("Retry failed").
            $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status='pending' AND rowid > ? ORDER BY rowid LIMIT ?");
            $q->bindValue(1, $cursor, PDO::PARAM_INT);
            $q->bindValue(2, METADATA_BATCH_MAX, PDO::PARAM_INT);
            $q->execute();
            $res = metadata_run_batch($db, $q->fetchAll(), \App\Config::storage() . '/artwork');
            if ($res['cursor'] !== null) $cursor = $res['cursor'];

            $q = $db->prepare("SELECT COUNT(*) FROM metadata_jobs WHERE status='pending' AND rowid > ?");
            $q->execute([$cursor]);
            $remaining = (int)$q->fetchColumn();
            batch_respond([
                'ok' => true, 'cursor' => $cursor, 'processed' => $res['ok'] + $res['failed'], 'succeeded' => $res['ok'], 'failed' => $res['failed'],
                'remaining' => $remaining, 'backoff' => $res['backoff'], 'done' => !$res['backoff'] && $remaining === 0,
                'lines' => $res['lines'], 'stats' => metadata_stats($db),
            ]);
        } catch (Throwable $e) {
            batch_respond(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()], 500);
        }
    }
}

/* What comes next after an artist or a release: the list alone, loaded into its page's window when it is opened (App\Services\NextUp). */
if ($method === 'GET' && preg_match('#^/(artist|release)/(\d+)/next$#', $path, $m)) {
    $nextUp = \App\Services\NextUp::build($db, $uid, $m[1], (int)$m[2]);
    header('Content-Type: text/html; charset=utf-8');
    require dirname(__DIR__) . '/views/partials/next-up.php';
    exit;
}

/* Listening over time of an artist, release, track or label (App\Services\OverTime): loaded into its page's window when that is
   opened (X-Earlog-Part), or a page of its own (a new tab, no JavaScript). */
if ($method === 'GET' && preg_match('#^/(artist|release|track|label)/(\d+)/over-time$#', $path, $m)) {
    $otName = \App\Services\OverTime::name($db, $uid, $m[1], (int)$m[2]);
    if ($otName === null) { http_response_code(404); page('Not found', 'not-found'); exit; }
    $otDetail = \App\Services\OverTime::detail($db, $uid, $m[1], (int)$m[2]);
    if (($_SERVER['HTTP_X_EARLOG_PART'] ?? '') === '1') {
        header('Content-Type: text/html; charset=utf-8');
        header('Vary: X-Earlog-Part');
        require dirname(__DIR__) . '/views/partials/over-time.php';
        exit;
    }
    $otBack = ['artist' => '/artist/', 'release' => '/release/', 'label' => '/label/'][$m[1]] ?? null;
    page(ucfirst($m[1]), 'over-time', ['otName' => $otName, 'otDetail' => $otDetail, 'otKind' => $m[1], 'otBack' => $otBack !== null ? purl($otBack . (int)$m[2]) : null,
        'pageTitle' => $otName . ' · ' . t('Listening over time')]);
    exit;
}

/* Detail pages by ID */
if ($method === 'GET' && preg_match('#^/artist/(\d+)#', $path, $m)) {
    $aid = (int)$m[1];
    redirect_if_merged($db, $uid, 'artist', $aid);
    $q = $db->prepare('SELECT name, mbid FROM artists WHERE id=?'); $q->execute([$aid]); $r = $q->fetch();
    $originalName = (string)($r['name'] ?? ''); $mbid = (string)($r['mbid'] ?? '');
    if ($originalName === '') { http_response_code(404); page('Not found','not-found'); exit; }
    $name = (string)\App\Services\UserNames::name($db, $uid, 'artist', $aid, $originalName);
    // Plays of the page, in two parts that never overlap: the listens that count for this artist (scrobbled under it, or moved to it by
    // Edit artists or a release credited to it: what My Library counts and ranks, and what renaming, merging and moving act on), and
    // the "credited plays": listens that count for a combination it is part of ("A & B" counts for A and for B).
    $q = $db->prepare('SELECT COUNT(*), MIN(listened_at) FROM listens WHERE user_id=? AND artist_id=?'); $q->execute([$uid,$aid]);
    [$ownPlays, $ownFirst] = $q->fetch(PDO::FETCH_NUM);
    $ownPlays = (int)$ownPlays;
    // Credits reach this artist directly, or through a combination that includes it ("A & B" counts for A and for B): tracks and
    // releases credited to either, and listens scrobbled under the combination itself (unless that track's artists were edited).
    $comboIds = array_map(static fn(array $c): int => (int)$c['id'], \App\Services\ArtistCredits::combinedFor($db, $aid));
    $creditIn = implode(',', array_merge([$aid], $comboIds));   // integers only
    // A Various Artists release ignores its hand-made artist list (its tracks keep their own artists), here too.
    $variousIds = array_keys(\App\Services\Library::variousSet($db, $uid));
    $notVarious = static fn(string $col): string => $variousIds === [] ? '' : ' AND ' . $col . ' NOT IN (' . implode(',', array_map('intval', $variousIds)) . ')';
    $creditedFrom = artist_credited_from($db, $uid, $aid);
    $q = $db->prepare('SELECT COUNT(*), MIN(listened_at) FROM ' . $creditedFrom . ' WHERE artist_id IS NOT :a');
    $q->execute([':u' => $uid, ':a' => $aid]);
    [$creditedPlays, $creditedFirst] = $q->fetch(PDO::FETCH_NUM);
    $creditedPlays = (int)$creditedPlays;
    $plays = $ownPlays + $creditedPlays;
    $firsts = array_filter([$ownFirst, $creditedFirst], static fn($t): bool => $t !== null);
    $firstHeard = $firsts !== [] ? (int)min($firsts) : null;
    $rank = $ownPlays > 0 ? \App\Services\Ranks::rank($db, $uid, 'artist', $ownPlays) : null;   // My Library's Artists list
    // Releases of this artist: those it has listens on, plus those the user credited it on by hand (Edit artists on the release).
    $q = $db->prepare("SELECT r.id AS release_id, r.title AS title, COUNT(*) AS plays, MAX(l.listened_at) AS last_played FROM listens l JOIN releases r ON r.id=l.release_id WHERE l.user_id=? AND l.artist_id=? GROUP BY r.id"); $q->execute([$uid,$aid]); $releases=$q->fetchAll();
    $listed = [];
    foreach ($releases as $x) $listed[(int)$x['release_id']] = true;
    $q = $db->prepare('SELECT r.id AS release_id, r.title AS title FROM user_release_artists u JOIN releases r ON r.id=u.release_id WHERE u.user_id=? AND u.artist_id=?' . $notVarious('u.release_id')); $q->execute([$uid,$aid]);
    foreach ($q->fetchAll() as $x) {
        if (!isset($listed[(int)$x['release_id']])) { $releases[] = ['release_id' => $x['release_id'], 'title' => $x['title'], 'plays' => 0, 'last_played' => null]; $listed[(int)$x['release_id']] = true; }
    }
    // A release whose artists the user set to a combination that includes this artist ("A & B"), and not to this artist itself, goes to
    // Credited releases below, even when its listens were scrobbled under this artist: the edit says whose release it is.
    if ($comboIds !== []) {
        $q = $db->prepare('SELECT DISTINCT u.release_id FROM user_release_artists u WHERE u.user_id = ? AND u.artist_id IN (' . implode(',', $comboIds) . ')' . $notVarious('u.release_id') . '
                           AND NOT EXISTS (SELECT 1 FROM user_release_artists x WHERE x.user_id = u.user_id AND x.release_id = u.release_id AND x.artist_id = ?)');
        $q->execute([$uid, $aid]);
        $toCredited = array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), true);
        if ($toCredited !== []) $releases = array_values(array_filter($releases, static fn(array $x): bool => !isset($toCredited[(int)$x['release_id']])));
    }
    // A release credited to this artist by hand (Edit artists) counts ALL its plays here, not only the listens scrobbled under this artist.
    $q = $db->prepare('SELECT release_id FROM user_release_artists WHERE user_id=:u AND artist_id=:a' . $notVarious('release_id')); $q->execute([':u' => $uid, ':a' => $aid]);
    $creditedIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if ($creditedIds) {
        $q = $db->prepare('SELECT release_id, COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE user_id=? AND release_id IN (' . implode(',', array_fill(0, count($creditedIds), '?')) . ') GROUP BY release_id');
        $q->execute(array_merge([$uid], $creditedIds));
        $totals = [];
        foreach ($q->fetchAll() as $x) $totals[(int)$x['release_id']] = $x;
        foreach ($releases as &$rx) {
            $key = (int)($rx['release_id'] ?? 0);
            if (isset($totals[$key])) {
                $rx['own_plays'] = (int)$rx['plays'];   // what was scrobbled under this artist itself (only those can be moved)
                $rx['plays'] = (int)$totals[$key]['plays'];
                $rx['last_played'] = $totals[$key]['last_played'];
            }
        }
        unset($rx);
    }
    // A release of this artist that also has listens scrobbled under a combination it is part of ("A & B") counts those too, as the
    // header's credited plays do: Credited releases below leaves out a release already listed here, so they would show nowhere else.
    // A release credited to this artist by hand already counts all its plays (own_plays set above).
    if ($comboIds !== []) {
        $open = array_values(array_filter(array_map(static fn(array $x): int => isset($x['own_plays']) ? 0 : (int)($x['release_id'] ?? 0), $releases)));
        if ($open !== []) {
            $q = $db->prepare('SELECT release_id, COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE user_id=? AND artist_id IN (' . implode(',', $comboIds) . ')
                               AND release_id IN (' . implode(',', $open) . ') GROUP BY release_id');   // integers only
            $q->execute([$uid]);
            $viaCombo = [];
            foreach ($q->fetchAll() as $x) $viaCombo[(int)$x['release_id']] = $x;
            foreach ($releases as &$rx) {
                $key = (int)($rx['release_id'] ?? 0);
                if (!isset($rx['own_plays']) && isset($viaCombo[$key])) {
                    $rx['own_plays'] = (int)$rx['plays'];   // only those can be moved
                    $rx['plays'] = (int)$rx['plays'] + (int)$viaCombo[$key]['plays'];
                    $rx['last_played'] = max((int)$rx['last_played'], (int)$viaCombo[$key]['last_played']);
                }
            }
            unset($rx);
        }
    }
    foreach ($releases as &$a) {
        $rel = !empty($a['release_id']) ? (int)$a['release_id'] : null;
        $a['title'] = (string)\App\Services\UserNames::name($db, $uid, 'release', $rel, (string)$a['title']);
        $a['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, $rel);
    }
    unset($a);
    $gallery = can_edit() && $user ? \App\Services\ArtistImages::galleryFor($db, (string)$originalName, $aid, (int)$user['id']) : null;   // the picture window
    $artistImage = \App\Services\ArtistImages::url($db, (string)$originalName, $aid) ?? \App\Services\ArtistImages::url($db, (string)$name, $aid);
    $zoomSet = $artistImage !== null ? \App\Services\ArtistImages::zoomSet($db, (string)$originalName, $aid) : [];   // the zoom window's arrows
    usort($releases, static fn(array $x, array $y): int => ((int)$y['plays'] <=> (int)$x['plays']) ?: strcasecmp((string)$x['title'], (string)$y['title']));
    $relHints = \App\Services\Library::releaseHints($db, array_map(static fn(array $x): int => (int)($x['release_id'] ?? 0), $releases));   // same-title releases are told apart
    // Tracks of this artist that are on no release: they can be selected and assigned to a release.
    $q = $db->prepare('SELECT t.id AS track_id, t.name AS track_name, COUNT(*) AS plays, MAX(l.listened_at) AS last_played FROM listens l JOIN tracks t ON t.id=l.track_id WHERE l.user_id=? AND l.artist_id=? AND l.release_id IS NULL
                       AND (NOT EXISTS (SELECT 1 FROM user_track_artists x WHERE x.user_id=l.user_id AND x.track_id=l.track_id) OR EXISTS (SELECT 1 FROM user_track_artists y WHERE y.user_id=l.user_id AND y.track_id=l.track_id AND y.artist_id=?))
                       GROUP BY t.id ORDER BY plays DESC, track_name'); $q->execute([$uid,$aid,$aid]); $unassigned=$q->fetchAll();
    foreach ($unassigned as &$u) {
        $u['track_name'] = (string)\App\Services\UserNames::name($db, $uid, 'track', (int)$u['track_id'], (string)$u['track_name']);
    }
    unset($u);
    // Tracks of this artist: the ones scrobbled as this artist (unless the user edited their artists and removed it), the ones the user
    // credited to it by hand, and those of the releases credited to it by hand (as the Releases block counts them). One row per track,
    // each listen counted once.
    $q = $db->prepare('SELECT t.id AS track_id, t.name AS track_name, t.release_id, r.title AS release_title, COUNT(*) AS plays, MAX(l.listened_at) AS last_played,
                              SUM(l.artist_id = :a) AS own_plays   -- scrobbled under this artist: only those can be moved to another one
                       FROM listens l JOIN tracks t ON t.id=l.track_id LEFT JOIN releases r ON r.id=t.release_id
                       WHERE l.id IN (SELECT id FROM listens x WHERE x.user_id=:u AND x.artist_id=:a AND NOT EXISTS (SELECT 1 FROM user_track_artists y WHERE y.user_id=:u AND y.track_id=x.track_id)
                                      UNION SELECT id FROM listens WHERE user_id=:u AND track_id IN (SELECT track_id FROM user_track_artists WHERE user_id=:u AND artist_id IN (' . $creditIn . '))
                                      UNION SELECT id FROM listens WHERE user_id=:u AND release_id IN (SELECT release_id FROM user_release_artists WHERE user_id=:u AND artist_id IN (' . $creditIn . ')' . $notVarious('release_id') . ')'
                                      . ($comboIds === [] ? '' : ' UNION SELECT id FROM listens c WHERE c.user_id=:u AND c.artist_id IN (' . implode(',', $comboIds) . ')
                                      AND NOT EXISTS (SELECT 1 FROM user_track_artists y WHERE y.user_id=:u AND y.track_id=c.track_id)') . ')
                       GROUP BY t.id');
    $q->execute([':u' => $uid, ':a' => $aid]); $tracks = $q->fetchAll();
    // Every track of the artist (no limit), most played first.
    usort($tracks, static fn(array $x, array $y): int => ((int)$y['plays'] <=> (int)$x['plays']) ?: strnatcasecmp((string)$x['track_name'], (string)$y['track_name']));
    $artByRelease = [];   // tracks of one release share its cover: look it up once
    foreach ($tracks as &$t) {
        $rel = !empty($t['release_id']) ? (int)$t['release_id'] : null;
        $meta = [];
        if ($rel === null) {
            $mq = $db->prepare("SELECT metadata_json FROM listens WHERE user_id=? AND track_id=? LIMIT 1");
            $mq->execute([$uid,$t['track_id']]);
            $meta = json_decode((string)$mq->fetchColumn(), true) ?: [];
        }
        $t['track_name'] = (string)\App\Services\UserNames::name($db, $uid, 'track', (int)$t['track_id'], (string)$t['track_name']);
        $t['release_title'] = (string)\App\Services\UserNames::name($db, $uid, 'release', $rel, (string)($t['release_title'] ?? ''));
        $t['artwork_url'] = $rel !== null
            ? ($artByRelease[$rel] ??= \App\Services\Library::artworkUrl($db, $uid, $rel, $meta))
            : \App\Services\Library::artworkUrl($db, $uid, $rel, $meta);
    }
    unset($t);
    // Other artists of your library that share this name (told apart by their id and MBID), and which one name-only scrobbles go to.
    $q = $db->prepare('SELECT a.id, a.mbid, COUNT(l.id) AS plays FROM artists a JOIN listens l ON l.artist_id = a.id AND l.user_id = ? WHERE a.name = ? AND a.id <> ? GROUP BY a.id ORDER BY plays DESC');
    $q->execute([$uid, $originalName, $aid]);
    $sameName = $q->fetchAll();
    $nameDefaultId = \App\Services\Library::artistIdForName($db, $uid, $originalName);
    $q = $db->prepare('SELECT 1 FROM user_artist_defaults WHERE user_id = ? AND name = ?');
    $q->execute([$uid, $originalName]);
    $nameOverride = (bool)$q->fetchColumn();
    $mergeSub = '';
    $candidates = [];
    if ($mbid === '') {
        $cq = $db->prepare('SELECT mbid, name, disambiguation, type, country, begin_year, score FROM artist_candidates WHERE artist_id=? ORDER BY rank');
        $cq->execute([$aid]);
        $candidates = $cq->fetchAll();
    }
    $credits = \App\Services\ArtistCredits::forArtist($db, $aid);
    $creditCandidates = [];
    if ($credits !== []) {
        $cq = $db->prepare('SELECT position, mbid, name, disambiguation, type, country, begin_year, score FROM artist_credit_candidates WHERE artist_id=? ORDER BY position, rank');
        $cq->execute([$aid]);
        foreach ($cq->fetchAll() as $creditCandidate) {
            $creditCandidates[(int)$creditCandidate['position']][] = $creditCandidate;
        }
    }
    // The artist pages of the credited artists of a combined credit ("A & B"), to link their names.
    $creditPages = []; $creditPictures = [];
    foreach ($credits as $credit) {
        $creditPages[(int)$credit['position']] = \App\Services\ArtistCredits::artistFor($db, (string)$credit['name'], (string)($credit['mbid'] ?? ''), $aid, !empty($credit['locked']));
        $creditPictures[(int)$credit['position']] = \App\Services\ArtistImages::url($db, (string)$credit['name'], $creditPages[(int)$credit['position']]);   // cached pictures only
    }
    // Releases credited to a combination that includes this artist: "A & B" shows on the pages of A and of B.
    // The release stays on the combined artist; nothing is duplicated or reassigned.
    $creditedReleases = [];
    $combined = \App\Services\ArtistCredits::combinedFor($db, $aid);
    if ($combined !== []) {
        $combinedIds = array_map(static fn(array $c): int => (int)$c['id'], $combined);
        $in = implode(',', array_fill(0, count($combinedIds), '?'));
        $q = $db->prepare("SELECT l.artist_id AS credit_id, r.id AS release_id, r.title AS title, COUNT(*) AS plays, MAX(l.listened_at) AS last_played
                           FROM listens l JOIN releases r ON r.id = l.release_id
                           WHERE l.user_id = ? AND l.artist_id IN ($in)
                             AND NOT EXISTS (SELECT 1 FROM user_release_artists x WHERE x.user_id = l.user_id AND x.release_id = r.id)   -- the user's list replaces the scrobbled credit
                           GROUP BY l.artist_id, r.id ORDER BY plays DESC, title");
        $q->execute(array_merge([$uid], $combinedIds));
        $combinedNames = array_column($combined, 'name', 'id');
        foreach ($q->fetchAll() as $c) {
            $c['title'] = (string)\App\Services\UserNames::name($db, $uid, 'release', (int)$c['release_id'], (string)$c['title']);
            $c['credit_name'] = (string)\App\Services\UserNames::name($db, $uid, 'artist', (int)$c['credit_id'], (string)($combinedNames[$c['credit_id']] ?? ''));
            $c['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, (int)$c['release_id']);
            $creditedReleases[] = $c;
        }
        // Releases the user credited to the combined artist by hand, even without listens under that artist id.
        $seen = [];
        foreach ($creditedReleases as $c) $seen[$c['credit_id'] . ':' . $c['release_id']] = true;
        $q = $db->prepare("SELECT u.artist_id AS credit_id, r.id AS release_id, r.title AS title FROM user_release_artists u JOIN releases r ON r.id = u.release_id WHERE u.user_id = ? AND u.artist_id IN ($in)" . $notVarious('u.release_id'));
        $q->execute(array_merge([$uid], $combinedIds));
        foreach ($q->fetchAll() as $c) {
            if (isset($seen[$c['credit_id'] . ':' . $c['release_id']])) continue;
            $tq = $db->prepare('SELECT COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE user_id=? AND release_id=?');
            $tq->execute([$uid, (int)$c['release_id']]);
            $tot = $tq->fetch();
            $c['plays'] = (int)($tot['plays'] ?? 0);
            $c['last_played'] = $tot['last_played'] ?? null;
            $c['title'] = (string)\App\Services\UserNames::name($db, $uid, 'release', (int)$c['release_id'], (string)$c['title']);
            $c['credit_name'] = (string)\App\Services\UserNames::name($db, $uid, 'artist', (int)$c['credit_id'], (string)($combinedNames[$c['credit_id']] ?? ''));
            $c['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, (int)$c['release_id']);
            $creditedReleases[] = $c;
            $seen[$c['credit_id'] . ':' . $c['release_id']] = true;
        }
        // Releases whose tracks (not the release itself) the user credited to the combined artist.
        $q = $db->prepare("SELECT u.artist_id AS credit_id, r.id AS release_id, r.title AS title FROM user_track_artists u JOIN tracks t ON t.id = u.track_id JOIN releases r ON r.id = t.release_id WHERE u.user_id = ? AND u.artist_id IN ($in) GROUP BY u.artist_id, r.id");
        $q->execute(array_merge([$uid], $combinedIds));
        foreach ($q->fetchAll() as $c) {
            if (isset($seen[$c['credit_id'] . ':' . $c['release_id']])) continue;
            $seen[$c['credit_id'] . ':' . $c['release_id']] = true;
            $tq = $db->prepare('SELECT COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE user_id=? AND release_id=?');
            $tq->execute([$uid, (int)$c['release_id']]);
            $tot = $tq->fetch();
            $c['plays'] = (int)($tot['plays'] ?? 0);
            $c['last_played'] = $tot['last_played'] ?? null;
            $c['title'] = (string)\App\Services\UserNames::name($db, $uid, 'release', (int)$c['release_id'], (string)$c['title']);
            $c['credit_name'] = (string)\App\Services\UserNames::name($db, $uid, 'artist', (int)$c['credit_id'], (string)($combinedNames[$c['credit_id']] ?? ''));
            $c['artwork_url'] = \App\Services\Library::artworkUrl($db, $uid, (int)$c['release_id']);
            $creditedReleases[] = $c;
        }
        // One order for the whole list (the three sources above are appended one after the other): most played first, then by title.
        usort($creditedReleases, static fn(array $a, array $b): int
            => ((int)$b['plays'] <=> (int)$a['plays']) ?: strnatcasecmp((string)$a['title'], (string)$b['title']));
        // A release already in the Releases block (scrobbled under this artist, or credited to it) is not listed a second time here.
        $ownReleaseIds = [];
        foreach ($releases as $r) if (!empty($r['release_id'])) $ownReleaseIds[(int)$r['release_id']] = true;
        $creditedReleases = array_values(array_filter($creditedReleases, static fn(array $c): bool => !isset($ownReleaseIds[(int)$c['release_id']])));
    }
    // MusicBrainz release ids of both release lists (one query), shown as a MusicBrainz link under each title.
    $releaseMbids = [];
    $listedIds = array_values(array_unique(array_filter(array_map(static fn(array $x): int => (int)($x['release_id'] ?? 0), array_merge($releases, $creditedReleases ?? [])))));
    if ($listedIds !== []) {
        foreach ($db->query('SELECT id, mbid FROM releases WHERE mbid IS NOT NULL AND mbid <> \'\' AND id IN (' . implode(',', $listedIds) . ')')->fetchAll() as $x) $releaseMbids[(int)$x['id']] = (string)$x['mbid'];
    }
    $pageTitle = $name;
    $review = can_edit() && review_kind() === 'artists' ? \App\Services\ReviewQueue::state($db, $uid, 'artists', (int)$aid) : null;   // review run: its place in the queue
    $mergeInfo = merge_info($db, $uid, 'artist', $aid); $mergeKind = 'artist';
    // Merge and Edit name are offered whenever they would be accepted: listens of its own, or only credited ones (a member of a combination).
    $canMerge = $ownPlays > 0 || \App\Services\Merger::inLibrary($db, $uid, 'artist', $aid);
    $nextHabit = $ownPlays > 1 && \App\Services\NextUp::hasHabit($db, $uid, 'artist', $aid);   // the "What comes next" link, when some artist followed it twice
    $overTime = \App\Services\OverTime::years($db, $uid, 'artist', $aid); $otKind = 'artist'; $otId = $aid; $otName = $name;   // the small chart of the heading
    // The lists of the page, one tab each (/artist/12-name/tracks): Releases (credited ones under them), Tracks (those without a
    // release first), Listens (its own and its credited ones, as the plays in the header count them; listed only when open).
    [$tabItems, $activeTab] = entity_tabs((string)artist_href($aid, $name), [
        'releases' => [t('Releases'), count($releases) + count($creditedReleases)],
        'tracks' => [t('Tracks'), max(count($tracks), count($unassigned))],
        'listens' => [t('Listens'), $plays],
    ], entity_tab_asked($path));
    $elRows = []; $elPg = null;
    if ($activeTab === 'listens') {
        $elPg = list_page($plays, 'listens');
        $elRows = \App\Services\Timeline::listensOf($db, $uid, 'SELECT id FROM listens WHERE user_id=:u AND artist_id=:a UNION SELECT id FROM ' . $creditedFrom . ' WHERE artist_id IS NOT :a',
            [':u' => $uid, ':a' => $aid], $elPg, $aid);
    }
    page('Artist', 'artist', compact('canMerge','tabItems','activeTab','elRows','elPg','overTime','otKind','otId','otName','nextHabit','mergeInfo','mergeKind','review','pageTitle','rank','firstHeard','ownPlays','creditedPlays','artistImage','zoomSet','gallery','aid','name','originalName','mbid','plays','releases','tracks','mergeSub','candidates','credits','creditCandidates','creditPages','creditPictures','creditedReleases','unassigned','sameName','nameDefaultId','nameOverride','relHints','releaseMbids'));
    exit;
}
/* A label's page: the releases of the library it put out (as MusicBrainz lists them) and their artists. */
if ($method === 'GET' && preg_match('#^/label/(\d+)(?:-[^/]*)?(?:/(?:artists|releases|tracks|listens))?$#', $path, $m)) {
    $label = \App\Services\Labels::find($db, (int)$m[1]);
    if ($label === null) { http_response_code(404); page('Not found', 'not-found'); exit; }
    if (($to = \App\Services\Labels::alias($db, $uid, (int)$label['id'])) !== (int)$label['id'] && ($kept = \App\Services\Labels::find($db, $to)) !== null) {
        redirect_moved((string)label_href($to, (string)$kept['name']), ['merged_from' => (string)$label['id']]);   // merged into another label
    }
    $data = \App\Services\ResultCache::remember($db, $uid, 'label:' . profile_base() . ':' . (int)$label['id'] . ':' . \App\Services\Labels::dataVersion($db),
        static fn() => \App\Services\Labels::page($db, $uid, (int)$label['id']), null, true);
    $lid = (int)$label['id']; $name = $label['name']; $mbid = (string)($label['mbid'] ?? '');
    $plays = $data['plays']; $firstHeard = $data['first']; $releases = $data['releases']; $artists = $data['artists']; $tracks = $data['tracks'];
    $logoUrl = !empty($label['logo_hash']) ? \App\Services\LabelLogos::url($lid, (string)$label['logo_hash']) : null;
    $logoSource = $label['logo_source'] ?? null;
    $cover = $releases[0]['artwork_url'] ?? null;   // without a logo: the cover of its most played release
    $relHints = \App\Services\Library::releaseHints($db, array_column($releases, 'release_id'));
    $pageTitle = $name;
    $mergeInfo = merge_info($db, $uid, 'label', $lid);
    $overTime = \App\Services\OverTime::years($db, $uid, 'label', $lid); $otKind = 'label'; $otId = $lid; $otName = $name;   // the small chart of the heading
    // The lists of the page, one tab each (/label/12-name/releases; ?tab=releases of older links too): Artists, Releases, Tracks, Listens.
    [$tabItems, $activeTab] = entity_tabs((string)label_href($lid, $name), [
        'artists' => [t('Artists'), count($artists)],
        'releases' => [t('Releases'), count($releases)],
        'tracks' => [t('Tracks'), count($tracks)],
        'listens' => [t('Listens'), (int)$plays],
    ], entity_tab_asked($path) ?? (isset($_GET['tab']) ? (string)$_GET['tab'] : null));
    $elRows = []; $elPg = null;
    if ($activeTab === 'listens') {
        $elPg = list_page((int)$plays, 'listens');
        $elRows = \App\Services\Timeline::listensOf($db, $uid, 'SELECT id FROM listens WHERE user_id = :u AND release_id IN (' . \App\Services\Labels::releaseIdsSql() . ')',
            [':u' => $uid, ':label' => $lid], $elPg);
    }
    page('Label', 'label', compact('tabItems', 'activeTab', 'elRows', 'elPg', 'overTime', 'otKind', 'otId', 'otName', 'mergeInfo', 'pageTitle', 'lid', 'name', 'mbid', 'plays', 'firstHeard', 'releases', 'artists', 'tracks', 'cover', 'relHints', 'logoUrl', 'logoSource'));
    exit;
}
if ($method === 'GET' && preg_match('#^/release/(?:[^/]+/)?(\d+)#', $path, $m)) {
    $rid = (int)$m[1];
    redirect_if_merged($db, $uid, 'release', $rid);
    $q = $db->prepare('SELECT r.title, r.mbid, r.mbid_locked, a.name AS artist_name, a.id AS artist_id FROM releases r LEFT JOIN artists a ON a.id=r.artist_id WHERE r.id=?'); $q->execute([$rid]); $r=$q->fetch();
    if (!$r) { http_response_code(404); page('Not found','not-found'); exit; }
    $originalName = (string)($r['title'] ?? 'Unknown release'); $artist=(string)($r['artist_name'] ?? ''); $aid=(int)($r['artist_id'] ?? 0);
    $name = (string)\App\Services\UserNames::name($db, $uid, 'release', $rid, $originalName);
    $artist = (string)\App\Services\UserNames::name($db, $uid, 'artist', $aid, $artist);
    $various = \App\Services\Library::isVarious($db, $uid, $rid);
    $releaseArtists = [];
    if ($various) {
        $artist = \App\Services\Library::VARIOUS_LABEL;
        $aid = 0;
    } else {
        // The artists of this release in your library: its own artist unless you edited the list. Tracks keep their own artists.
        $releaseArtists = \App\Services\Library::releaseArtists($db, $uid, $rid);
        foreach ($releaseArtists as &$ra) {
            $ra['sub'] = implode(' + ', array_column(\App\Services\ArtistCredits::forArtist($db, (int)$ra['id']), 'name'));   // who a combined credit combines
        }
        unset($ra);
        $artist = \App\Services\Library::joinNames(array_column($releaseArtists, 'name'));
        $aid = $releaseArtists ? (int)$releaseArtists[0]['id'] : 0;
    }
    // The artist part of the address is only a label: when that artist was merged into another (or is gone), the page moves to the
    // release's own address, so it does not seem to live under an artist that no longer exists.
    if (preg_match('#^/release/(\d+)(?:-[^/]*)?/' . $rid . '(?:-|$)#', $path, $am) && stale_link_part($db, $uid, 'artist', (int)$am[1])
        && ($to = \App\Services\Merger::url($db, 'release', $rid, $uid)) !== null) redirect_moved($to);
    $releaseArtistsEdited = \App\Services\Library::explicitArtistIds($db, $uid, $rid) !== [];
    $releaseDefaultArtist = (string)\App\Services\UserNames::name($db, $uid, 'artist', (int)($r['artist_id'] ?? 0), (string)($r['artist_name'] ?? ''));
    $mbid = (string)($r['mbid'] ?? '');
    if ($mbid === '' && empty($r['mbid_locked'])) {
        $mq = $db->prepare("SELECT metadata_json FROM listens WHERE release_id=? LIMIT 1");
        $mq->execute([$rid]);
        $meta = json_decode((string)$mq->fetchColumn(), true) ?: [];
        $cands = [$meta];
        if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $cands[] = $meta['additional_info'];
        foreach ($cands as $c) {
            foreach (['release_mbid','release_mbid_id'] as $key) {
                if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $mbid = strtolower(trim($c[$key])); break 2; }
            }
        }
        if (\App\Services\Library::deadReleaseMbid($db, $mbid)) $mbid = '';   // MusicBrainz has no such release
    }
    $artwork_url = \App\Services\Library::artworkUrl($db, $uid, $rid, $mbid !== '' ? ['release_mbid' => $mbid] : []);
    $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id=? AND release_id=?'); $q->execute([$uid,$rid]); $plays=(int)$q->fetchColumn();
    $rank = \App\Services\Ranks::rank($db, $uid, 'release', $plays);   // all-time, as in My Library
    $firstHeard = $plays > 0 ? \App\Services\Ranks::firstHeard($db, $uid, 'release', (int)$rid) : null;
    $q = $db->prepare('SELECT t.name AS track_name, t.id AS track_id, a.id AS artist_id, a.name AS artist_name, COUNT(*) AS plays, MAX(l.listened_at) AS last_played FROM listens l LEFT JOIN tracks t ON t.id=l.track_id LEFT JOIN artists a ON a.id=t.artist_id WHERE l.user_id=? AND l.release_id=? GROUP BY t.id ORDER BY plays DESC'); $q->execute([$uid,$rid]); $tracks=$q->fetchAll();
    foreach ($tracks as &$t) {
        $t['track_name'] = (string)\App\Services\UserNames::name($db, $uid, 'track', !empty($t['track_id']) ? (int)$t['track_id'] : null, (string)$t['track_name']);
        $t['artist_name'] = (string)\App\Services\UserNames::name($db, $uid, 'artist', !empty($t['artist_id']) ? (int)$t['artist_id'] : null, (string)$t['artist_name']);
    }
    unset($t);
    // The artists of each track, as they are credited: the user's edited list, else the release's edited list (not for Various
    // Artists), else the track's own artist.
    $trackArtistMap = \App\Services\Library::trackArtists($db, $uid, array_map(static fn(array $x): int => (int)$x['track_id'], array_filter($tracks, static fn(array $x): bool => !empty($x['track_id']))));
    $releaseTrackArtists = (!$various && $releaseArtistsEdited)
        ? array_map(static fn(array $a): array => ['id' => (int)$a['id'], 'name' => (string)$a['name']], $releaseArtists)
        : [];
    $editedTrackIds = [];
    if ($releaseTrackArtists !== []) {
        $q = $db->prepare('SELECT DISTINCT u.track_id FROM user_track_artists u JOIN listens l ON l.track_id = u.track_id AND l.user_id = u.user_id WHERE u.user_id = ? AND l.release_id = ?');
        $q->execute([$uid, $rid]);
        $editedTrackIds = array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), true);
    }
    foreach ($tracks as &$t) {
        $tid = !empty($t['track_id']) ? (int)$t['track_id'] : 0;
        if ($releaseTrackArtists !== [] && !isset($editedTrackIds[$tid])) {
            $t['artists'] = $releaseTrackArtists;
        } elseif ($tid > 0 && isset($trackArtistMap[$tid])) {
            $t['artists'] = $trackArtistMap[$tid];
        } elseif ((string)$t['artist_name'] !== '') {
            $t['artists'] = [['id' => !empty($t['artist_id']) ? (int)$t['artist_id'] : 0, 'name' => (string)$t['artist_name']]];
        } else {
            $t['artists'] = [];
        }
        // Display only: a combined artist is shown as its members, each linking to its own page.
        $t['links'] = array_map(static fn(array $a): array => $a + ['members' => \App\Services\ArtistCredits::members($db, $uid, (int)$a['id'])], $t['artists']);
    }
    unset($t);
    foreach ($releaseArtists as &$ra) $ra['members'] = \App\Services\ArtistCredits::members($db, $uid, (int)$ra['id']);
    unset($ra);
    $mergeSub = $artist;
    // Other releases of your library with the same title and artist (told apart by id and MBID), and which one name-only scrobbles go to.
    $q = $db->prepare('SELECT r.id, r.mbid, COUNT(l.id) AS plays FROM releases r JOIN listens l ON l.release_id = r.id AND l.user_id = ? WHERE r.title = ? AND r.artist_id IS ? AND r.id <> ? GROUP BY r.id ORDER BY plays DESC');
    $q->execute([$uid, $r['title'], $r['artist_id'], $rid]);
    $sameTitle = $q->fetchAll();
    $titleDefaultId = \App\Services\Library::releaseIdFor($db, $uid, (string)$r['title'], (int)($r['artist_id'] ?? 0));
    $q = $db->prepare('SELECT 1 FROM user_release_defaults WHERE user_id = ? AND artist_id = ? AND title = ?');
    $q->execute([$uid, (int)($r['artist_id'] ?? 0), (string)$r['title']]);
    $titleOverride = (bool)$q->fetchColumn();
    // Every artist with at least one track on a compilation (one entry per artist, however many tracks).
    $participants = [];
    if ($various) {
        // The artists of its tracks (hand-edited track artists included), each listed once.
        $pq = $db->prepare('SELECT track_id, MAX(artist_id) AS artist_id, MAX(artist_name) AS artist_name, COUNT(*) AS plays FROM listens
                            WHERE user_id = ? AND release_id = ? GROUP BY COALESCE(track_id, track_name || char(0) || artist_name)');
        $pq->execute([$uid, $rid]);
        $trackRows = $pq->fetchAll();
        $byTrack = \App\Services\Library::trackArtists($db, $uid, array_map(static fn(array $x): int => (int)$x['track_id'], array_filter($trackRows, static fn(array $x): bool => !empty($x['track_id']))));
        $agg = [];
        foreach ($trackRows as $x) {
            $list = !empty($x['track_id']) && isset($byTrack[(int)$x['track_id']]) ? $byTrack[(int)$x['track_id']] : [['id' => !empty($x['artist_id']) ? (int)$x['artist_id'] : 0, 'name' => (string)$x['artist_name']]];
            foreach ($list as $pa) {
                $key = $pa['id'] > 0 ? 'id' . $pa['id'] : 'n' . $pa['name'];
                $agg[$key] ??= ['artist_id' => $pa['id'] > 0 ? $pa['id'] : null, 'name' => $pa['name'], 'tracks' => 0, 'plays' => 0, 'mbid' => null, 'last_error' => null];
                $agg[$key]['tracks']++;
                $agg[$key]['plays'] += (int)$x['plays'];
            }
        }
        $artistIds = array_values(array_filter(array_column($agg, 'artist_id')));
        if ($artistIds !== []) {
            $aq = $db->prepare('SELECT id, mbid, last_error FROM artists WHERE id IN (' . implode(',', array_fill(0, count($artistIds), '?')) . ')');
            $aq->execute($artistIds);
            $meta = [];
            foreach ($aq->fetchAll() as $x) $meta[(int)$x['id']] = $x;
            foreach ($agg as $key => $pa) {
                if ($pa['artist_id'] !== null && isset($meta[$pa['artist_id']])) {
                    $agg[$key]['mbid'] = $meta[$pa['artist_id']]['mbid'];
                    $agg[$key]['last_error'] = $meta[$pa['artist_id']]['last_error'];
                }
            }
        }
        foreach ($agg as $key => $pa) {
            $agg[$key]['picture'] = \App\Services\ArtistImages::url($db, (string)$pa['name'], $pa['artist_id']);   // cached pictures only: no network here
        }
        uasort($agg, static fn(array $x, array $y): int => ($y['plays'] <=> $x['plays']) ?: strcasecmp($x['name'], $y['name']));
        $participants = array_values($agg);
    }
    $candidates = [];
    if ($mbid === '') {
        $cq = $db->prepare('SELECT mbid, title, artist_credit, release_date, country, status, format, track_count, group_type, group_mbid, score FROM release_candidates WHERE release_id=? ORDER BY rank');
        $cq->execute([$rid]);
        $candidates = $cq->fetchAll();
    }
    $sameTitleOthers = can_edit() ? release_same_title_without_mbid($db, $uid, $rid) : [];   // offered the same choice
    $customArtwork = \App\Services\Artwork::forRelease($db, $rid);
    $metaJob = $mbid !== '' ? release_metadata_job($db, $mbid) : null;   // the background fetch of its details and cover
    // When MusicBrainz told us: the original release date (of the release group: the first edition, not a reissue) and the labels.
    $originalDate = null; $labels = [];
    if ($mbid !== '') {
        $iq = $db->prepare('SELECT g.first_date, c.labels FROM release_cache c LEFT JOIN release_groups g ON g.mbid = c.release_group_mbid WHERE c.release_mbid = ?');
        $iq->execute([$mbid]);
        $info = $iq->fetch() ?: [];
        $iq->closeCursor();
        $originalDate = ($info['first_date'] ?? '') !== '' ? (string)$info['first_date'] : null;
        $labels = \App\Services\Labels::forRelease($db, $mbid, $uid);   // each links to its label page
    }
    $releaseEmpty = \App\Services\ListenCleanup::releaseHasNoListens($db, (int)$rid);
    $pageTitle = $name;
    // Review run: where this release stands in the queue; the names it goes by, for the "does it fit?" markers of its matches.
    $review = can_edit() && review_kind() === 'releases' ? \App\Services\ReviewQueue::state($db, $uid, 'releases', (int)$rid) : null;
    $fitArtists = array_values(array_unique(array_filter(array_merge([(string)($r['artist_name'] ?? ''), $artist], array_column($releaseArtists, 'name')))));
    $mergeInfo = merge_info($db, $uid, 'release', $rid); $mergeKind = 'release';
    $nextHabit = $plays > 1 && \App\Services\NextUp::hasHabit($db, $uid, 'release', $rid);   // the "What comes next" link, when some release followed it twice
    $overTime = \App\Services\OverTime::years($db, $uid, 'release', $rid); $otKind = 'release'; $otId = $rid; $otName = $name;   // the small chart of the heading
    // The lists of the page, one tab each (/release/12-artist/34-title/listens): Tracks, the artists of a compilation, Listens.
    // A compilation (Various Artists) opens on its artists.
    $releaseTabs = ['tracks' => [t('Tracks'), count($tracks)], 'artists' => [t('Artists'), count($participants)]];
    if ($various) $releaseTabs = array_reverse($releaseTabs, true);
    [$tabItems, $activeTab] = entity_tabs((string)release_href($aid, $artist, $rid, $name), $releaseTabs + [
        'listens' => [t('Listens'), $plays],
    ], entity_tab_asked($path));
    $elRows = []; $elPg = null;
    if ($activeTab === 'listens') {
        $elPg = list_page($plays, 'listens');
        $elRows = \App\Services\Timeline::listensOf($db, $uid, 'SELECT id FROM listens WHERE user_id=:u AND release_id=:r', [':u' => $uid, ':r' => $rid], $elPg);
    }
    $mergeEdit = can_edit() ? \App\Services\Merger::releaseEdits($db, $uid, [(int)$rid])[(int)$rid] : null;   // the merge window's warning
    page('Release', 'release', compact('mergeEdit','tabItems','activeTab','elRows','elPg','overTime','otKind','otId','otName','originalDate','labels','nextHabit','mergeInfo','mergeKind','review','fitArtists','pageTitle','rank','firstHeard','releaseEmpty','rid','aid','name','originalName','artist','plays','tracks','artwork_url','mbid','mergeSub','candidates','customArtwork','metaJob','various','participants','releaseArtists','releaseArtistsEdited','releaseDefaultArtist','sameTitle','titleDefaultId','titleOverride','sameTitleOthers'));
    exit;
}
if ($method === 'GET' && preg_match('#^/track/[^/]+/[^/]+/(\d+)#', $path, $m)) {
    $tid = (int)$m[1];
    redirect_if_merged($db, $uid, 'track', $tid);
    $q = $db->prepare('SELECT t.name, a.name AS artist_name, a.id AS artist_id, t.release_id FROM tracks t LEFT JOIN artists a ON a.id=t.artist_id WHERE t.id=?'); $q->execute([$tid]); $r=$q->fetch();
    if (!$r) { http_response_code(404); page('Not found','not-found'); exit; }
    $originalName = (string)$r['name']; $aid=(int)($r['artist_id'] ?? 0); $rid=(int)($r['release_id'] ?? 0);
    $name = (string)\App\Services\UserNames::name($db, $uid, 'track', $tid, $originalName);
    $artist = (string)\App\Services\UserNames::name($db, $uid, 'artist', $aid, (string)($r['artist_name'] ?? ''));
    $trackDefaultArtist = $artist;
    // The artists of this track in your library: its own artist unless you edited them (independent of the release's artists).
    $trackArtists = \App\Services\Library::trackArtists($db, $uid, [$tid])[$tid] ?? [];
    foreach ($trackArtists as &$ta) {
        $ta['sub'] = implode(' + ', array_column(\App\Services\ArtistCredits::forArtist($db, (int)$ta['id']), 'name'));
        $mq = $db->prepare('SELECT mbid FROM artists WHERE id=?'); $mq->execute([(int)$ta['id']]);
        $ta['mbid'] = (string)($mq->fetchColumn() ?: '');   // the heading's MusicBrainz icon
        $ta['members'] = \App\Services\ArtistCredits::members($db, $uid, (int)$ta['id']);
    }
    unset($ta);
    $trackArtistsEdited = \App\Services\Library::explicitTrackArtistIds($db, $uid, $tid) !== [];
    if ($trackArtists) { $artist = \App\Services\Library::joinNames(array_column($trackArtists, 'name')); $aid = (int)$trackArtists[0]['id']; }
    // An address whose artist or release part was merged into another (or is gone) leads to the track's own address.
    if (preg_match('#^/track/(\d+)(?:-[^/]*)?/(\d+)(?:-[^/]*)?/' . $tid . '(?:-|$)#', $path, $tm)
        && (stale_link_part($db, $uid, 'artist', (int)$tm[1]) || stale_link_part($db, $uid, 'release', (int)$tm[2]))
        && ($to = \App\Services\Merger::url($db, 'track', $tid, $uid)) !== null) redirect_moved($to);
    $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id=? AND track_id=?'); $q->execute([$uid,$tid]); $plays=(int)$q->fetchColumn();
    $rank = \App\Services\Ranks::rank($db, $uid, 'track', $plays);   // all-time, as in My Library
    $firstHeard = $plays > 0 ? \App\Services\Ranks::firstHeard($db, $uid, 'track', (int)$tid) : null;
    // Every listen of the track, newest first, 100 per page (?listens=N, as the lists of the other pages; ?page=N of older links too).
    $pg = list_page($plays, 'listens', isset($_GET['page']) && !isset($_GET['listens']) ? (int)$_GET['page'] : null);
    $q = $db->prepare('SELECT artist_id, artist_name, release_id, release_name, track_id, listened_at FROM listens WHERE user_id=? AND track_id=? ORDER BY listened_at DESC, id DESC LIMIT ' . $pg['per'] . ' OFFSET ' . $pg['offset']);
    $q->execute([$uid,$tid]); $recent=$q->fetchAll();
    // The cover of the track's release, shown in the header like on the release page (without a release: the scrobble's MBID).
    $mq = $db->prepare('SELECT metadata_json FROM listens WHERE user_id=? AND track_id=? ORDER BY listened_at DESC LIMIT 1');
    $mq->execute([$uid, $tid]);
    $artwork_url = \App\Services\Library::artworkUrl($db, $uid, $rid > 0 ? $rid : null, json_decode((string)$mq->fetchColumn(), true) ?: []);
    // Every artist to show per listen, each with its own page (the track's edited artists, else the release's, else the scrobbled one).
    $recent = \App\Services\Library::withArtistLists($db, $uid, $recent);
    $mergeSub = (string)(\App\Services\Merger::find($db, 'track', $tid)['sub'] ?? '');
    $pageTitle = $name;
    $mergeInfo = merge_info($db, $uid, 'track', $tid); $mergeKind = 'track';
    $overTime = \App\Services\OverTime::years($db, $uid, 'track', $tid); $otKind = 'track'; $otId = $tid; $otName = $name;   // the small chart of the heading
    page('Track', 'track', compact('overTime','otKind','otId','otName','mergeInfo','mergeKind','pageTitle','rank','firstHeard','tid','aid','rid','name','originalName','artist','plays','recent','pg','artwork_url','mergeSub','trackArtists','trackArtistsEdited','trackDefaultArtist'));
    exit;
}

http_response_code(404);
page('Not found', 'not-found');
