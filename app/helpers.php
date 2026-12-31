<?php
declare(strict_types=1);

function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
/**
 * The readable part of a page address: "Björk" → "bjork", "ｆｎｔｓｙｂｔｓ" (full-width) → "fntsybts", "Sigur Rós" → "sigur-ros".
 * Other scripts stay as they are ("ビョーク", "кино"): browsers show them as such. A name of symbols only gives "" (see slug_tail()).
 */
function slugify(?string $value): string {
    $value = (string)$value;
    if (preg_match('//u', $value) !== 1) {   // not UTF-8: ASCII only, as before
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
    }
    if (function_exists('mb_convert_kana')) {
        $value = mb_convert_kana($value, 'as', 'UTF-8');   // full-width letters, digits and spaces → ordinary ones
    }
    $ascii = class_exists('Transliterator') ? \Transliterator::create('Latin-ASCII') : null;
    $value = $ascii !== null ? (string)$ascii->transliterate($value) : strtr($value, SLUG_LATIN);   // accents off Latin letters
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    $value = preg_replace('/[^\p{L}\p{N}]+/u', '-', $value) ?? '';
    return trim($value, '-');
}
/**
 * The Earlog mark: five bars, like the lines of a log or a level meter, drawing a lower-case e. Drawn on a 31-pixel grid, the size of
 * the sidebar's tile, so the bars fall on whole pixels; the tile is the element's background (the theme's accent).
 */
function brand_mark(): string {
    return '<span class="brand-mark"><svg viewBox="0 0 31 31" aria-hidden="true" focusable="false" fill="currentColor">'
        . '<rect x="11" y="6" width="10" height="3" rx="1.5"/><rect x="7" y="10" width="17" height="3" rx="1.5"/>'
        . '<rect x="7" y="14" width="17" height="3" rx="1.5"/><rect x="7" y="18" width="7" height="3" rx="1.5"/>'
        . '<rect x="11" y="22" width="11" height="3" rx="1.5"/></svg></span>';
}
/**
 * "-" and the slug of a name, to follow an id in an address; nothing when the name gives no slug ("/artist/12", not "/artist/12-").
 * Encoded for the address ("ビョーク" → "%E3%83%93…"): the browser shows it decoded.
 */
function slug_tail(?string $value): string {
    $slug = slugify($value);
    return $slug === '' ? '' : '-' . rawurlencode($slug);
}
/** Latin letters with accents and the like → ASCII, for slugify() when PHP's intl extension is missing. */
const SLUG_LATIN = [
    'À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','Ā'=>'A','Ă'=>'A','Ą'=>'A','Æ'=>'AE','Ç'=>'C','Ć'=>'C','Č'=>'C','Ď'=>'D','Đ'=>'D','Ð'=>'D',
    'È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E','Ē'=>'E','Ė'=>'E','Ę'=>'E','Ě'=>'E','Ğ'=>'G','Ì'=>'I','Í'=>'I','Î'=>'I','Ï'=>'I','Ī'=>'I','İ'=>'I','Ł'=>'L',
    'Ñ'=>'N','Ń'=>'N','Ň'=>'N','Ò'=>'O','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ø'=>'O','Ō'=>'O','Ő'=>'O','Œ'=>'OE','Ř'=>'R','Ś'=>'S','Š'=>'S','Ş'=>'S','Ș'=>'S',
    'Ť'=>'T','Ţ'=>'T','Ț'=>'T','Þ'=>'TH','Ù'=>'U','Ú'=>'U','Û'=>'U','Ü'=>'U','Ū'=>'U','Ů'=>'U','Ű'=>'U','Ý'=>'Y','Ÿ'=>'Y','µ'=>'u','Ź'=>'Z','Ż'=>'Z','Ž'=>'Z',
    'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ā'=>'a','ă'=>'a','ą'=>'a','æ'=>'ae','ç'=>'c','ć'=>'c','č'=>'c','ď'=>'d','đ'=>'d','ð'=>'d',
    'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ē'=>'e','ė'=>'e','ę'=>'e','ě'=>'e','ğ'=>'g','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ī'=>'i','ı'=>'i','ł'=>'l',
    'ñ'=>'n','ń'=>'n','ň'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ō'=>'o','ő'=>'o','œ'=>'oe','ř'=>'r','ś'=>'s','š'=>'s','ş'=>'s','ș'=>'s',
    'ß'=>'ss','ť'=>'t','ţ'=>'t','ț'=>'t','þ'=>'th','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ū'=>'u','ů'=>'u','ű'=>'u','ý'=>'y','ÿ'=>'y','ź'=>'z','ż'=>'z','ž'=>'z',
];
function redirect(string $path): never {
    header('Location: ' . purl($path), true, 303);   // a page path gets the profile prefix; anything else is left as it is
    exit;
}

/* ---- passwords ---- */
const PASSWORD_MIN = 10;    // characters
const PASSWORD_MAX = 128;   // characters
/** null when the new password is acceptable, else the reason. Counted in characters, so "é" counts once. */
function password_problem(string $password): ?string {
    $n = mb_strlen($password, 'UTF-8');
    if ($n < PASSWORD_MIN) return 'The password must be at least ' . PASSWORD_MIN . ' characters.';
    if ($n > PASSWORD_MAX) return 'The password must be at most ' . PASSWORD_MAX . ' characters.';
    return null;
}

/**
 * Password hashes. bcrypt (PHP's default) only uses the first 72 bytes of a password, so new hashes use Argon2id, which has no
 * such limit. Where PHP is built without Argon2, bcrypt is given a SHA-384 of the password instead (64 base64 characters, well
 * under 72 bytes and never a NUL byte), marked "sha384$" so it is checked the same way. Older plain bcrypt hashes still verify
 * and are replaced by the current kind at the next successful login (password_outdated()).
 */
const PASSWORD_PREHASH_PREFIX = 'sha384$';
function password_prehash(string $password): string {
    return base64_encode(hash('sha384', $password, true));
}
function password_make(string $password): string {
    if (defined('PASSWORD_ARGON2ID')) return password_hash($password, PASSWORD_ARGON2ID);
    return PASSWORD_PREHASH_PREFIX . password_hash(password_prehash($password), PASSWORD_BCRYPT);
}
function password_check(string $password, string $hash): bool {
    if ($hash === '') return false;
    if (str_starts_with($hash, PASSWORD_PREHASH_PREFIX)) {
        return password_verify(password_prehash($password), substr($hash, strlen(PASSWORD_PREHASH_PREFIX)));
    }
    return password_verify($password, $hash);
}
/** Whether a hash is of an older kind (or older settings) than password_make() would produce now. */
function password_outdated(string $hash): bool {
    if (defined('PASSWORD_ARGON2ID')) return !str_starts_with($hash, '$argon2id$') || password_needs_rehash($hash, PASSWORD_ARGON2ID);
    return !str_starts_with($hash, PASSWORD_PREHASH_PREFIX);
}

/* ---- usernames ---- */
/** What a username may contain, as told to people (sign-up form, Settings, error messages). */
const USERNAME_RULE = 'Username: 2 to 32 characters, only unaccented letters (a–z, A–Z), digits (0–9), dot, dash and underscore. No spaces.';
/** The same rule for the pattern attribute of the username inputs (checked again on the server by valid_username()). */
const USERNAME_PATTERN = '[a-zA-Z0-9_.\\-]{2,32}';
/** A–Z, a–z, 0–9, "." "-" "_", 2 to 32 characters, and not dots only (that would break the /u/<name> URLs). */
function valid_username(string $name): bool {
    return preg_match('/^[a-zA-Z0-9_.-]{2,32}$/D', $name) === 1 && trim($name, '.') !== '';
}

/** Whether another account already has this username, whatever the case ("Dams" = "dams"). */
function username_taken(PDO $db, string $name, int $exceptUserId = 0): bool {
    $q = $db->prepare('SELECT 1 FROM users WHERE username = ? COLLATE NOCASE AND id <> ? LIMIT 1');
    $q->execute([$name, $exceptUserId]);
    return (bool)$q->fetchColumn();
}

/* ---- profile URLs: every page of a profile lives under /u/<username> ---- */

/** The prefix of the profile being shown ("/u/name"), or "" outside any profile. Set once by the router. */
function profile_base(?string $set = null): string {
    static $base = '';
    if ($set !== null) $base = $set;
    return $base;
}

/** The account whose profile is shown (['id' => …, 'username' => …]), or null outside any profile. Set once by the router. */
function profile_owner(?array $set = null): ?array {
    static $owner = null;
    if ($set !== null) $owner = $set;
    return $owner;
}

/** Whether the person looking may change what is shown: true on their own profile and on their own pages (settings), false for a visitor. */
function can_edit(?bool $set = null): bool {
    static $can = false;
    if ($set !== null) $can = $set;
    return $can;
}

/** Text about the profile's owner: "Your music" as it is for the owner, "dams's music" for a visitor (also YOUR → DAMS'S). */
function your(string $text): string {
    $owner = profile_owner();
    if (can_edit() || $owner === null) return $text;
    if (!empty($owner['solo'])) {
        // the only account of the server: no name at all, the wording becomes neutral ("Search listens…", "Latest listens…")
        if (strcasecmp($text, 'your') === 0 || strcasecmp($text, 'your own') === 0) return 'the';
        $out = preg_replace_callback('/(^|(?<=[.!?]\s))Your (\w)/u', static fn(array $m): string => $m[1] . mb_strtoupper($m[2]), $text) ?? $text;
        return trim((string)preg_replace(['/\bYOUR\s+/', '/\byour\s+/i'], '', $out));
    }
    $name = (string)$owner['username'];
    $poss = $name . (str_ends_with(strtolower($name), 's') ? "'" : "'s");
    return preg_replace_callback('/\b(your|Your|YOUR)\b/', static fn(array $m): string => $m[1] === 'YOUR' ? mb_strtoupper($poss) : $poss, $text) ?? $text;
}

/* ---- Translation (App\I18n): the English text is written in the code and is the key of its translations (app/lang/<code>.php). ---- */

/** A translated text, {placeholders} filled in: t('Hello {name}', ['name' => $n]). */
function t(string $en, array $vars = []): string {
    return \App\I18n::text($en, $vars);
}
/** "{n} listen" / "{n} listens" by the language's plural rule, {n} written as a number of the language. */
function tn(int|float $n, string $one, string $many, array $vars = []): string {
    return \App\I18n::plural($n, $one, $many, $vars);
}
/**
 * A translated sentence as HTML, with markup inside it: the text is escaped and each {key} becomes the HTML given for it,
 * th('Run {cmd} on the server', ['cmd' => '<code>php x.php</code>']). The HTML is inserted as it is: escape what it holds.
 */
function th(string $en, array $html = []): string {
    $out = e(\App\I18n::text($en));
    foreach ($html as $key => $fragment) $out = str_replace('{' . $key . '}', (string)$fragment, $out);
    return $out;
}
/** An English text kept to be translated later (by t(), tn() or th() on a variable): returns it as it is; the translation test reads it like t(). */
function t_key(string $en): string {
    return $en;
}
/** th() with a plural: tn($n, $one, $many) as HTML, each {key} of $html put in as it is. */
function thn(int|float $n, string $one, string $many, array $html = []): string {
    $out = e(\App\I18n::plural($n, $one, $many));
    foreach ($html as $key => $fragment) $out = str_replace('{' . $key . '}', (string)$fragment, $out);
    return $out;
}
/** A CSS string ("Last played "), for content: in a custom property; any character but plain ASCII is escaped the CSS way. */
function css_string(string $s): string {
    return '"' . preg_replace_callback('/[^\x20-\x7e]|["\\\\<>]/u', static fn(array $m): string => '\\' . dechex(mb_ord($m[0])) . ' ', $s) . '"';
}
/** A rounded number as PHP writes it (3, 2.5, <0.1), with the language's decimal mark (2,5 in French). */
function num_plain(int|float|string $v): string {
    return \App\I18n::decimalMark((string)$v);
}
/** A number written the language's way (1,234.5 / 1 234,5). */
function num(int|float $n, int $decimals = 0): string {
    return \App\I18n::number($n, $decimals);
}
/** date() in the language: its order ("M j, Y" => "j M Y") and its month and day names. */
function ldate(string $format, ?int $ts = null): string {
    return \App\I18n::date($format, $ts);
}
/**
 * your() for a translated text. In English, your() as always. In another language the entry gives the wordings: 'own' (your own
 * pages), 'other' (someone's profile, with {name}) and 'solo' (the profile of a single-account server, no name); a plain string is used
 * as it is.
 */
function your_t(string $en, array $vars = []): string {
    $entry = \App\I18n::entry($en);
    if (!is_array($entry)) {
        return $entry === null ? your($vars === [] ? $en : \App\I18n::fill($en, $vars)) : \App\I18n::fill((string)$entry, $vars);
    }
    $owner = profile_owner();
    $form = can_edit() || $owner === null ? 'own' : (!empty($owner['solo']) ? 'solo' : 'other');
    $name = (string)($owner['username'] ?? '');
    return \App\I18n::fill((string)($entry[$form] ?? $entry['own'] ?? $en), $vars + ['name' => $en === mb_strtoupper($en) ? mb_strtoupper($name) : $name]);   // a heading in capitals has the name in capitals too
}

/**
 * The colour scheme of the page being shown ('dark', app.css's own, or 'light' for a light theme), for the color-scheme meta tag:
 * the browser paints the empty page in it before the stylesheet arrives, so a light theme does not flash dark between pages.
 * Set once by the router.
 */
function page_scheme(?string $set = null): string {
    static $scheme = 'dark';
    if ($set !== null) $scheme = $set === 'light' ? 'light' : 'dark';
    return $scheme;
}

/** The theme of the page being shown, as a ready :root rule ('' = the defaults of app.css). Set once by the router. */
function user_theme_css(?string $set = null): string {
    static $css = '';
    if ($set !== null) $css = $set;
    return $css;
}

/**
 * The address of the browser tab's icon: public/assets/favicon.svg, or, when the theme changes the accent or the "Text on red" colour,
 * the same drawing in those colours (a data: address, so nothing more to load). Set once per request with the account's theme.
 * @param array<string, string>|null $theme the theme's overrides (Theme::decode(): only validated values)
 */
function tab_icon(?array $theme = null): string {
    static $href = null;
    if ($theme !== null) {
        $href = null;
        $accent = $theme['--accent'] ?? null;
        $bars = $theme['--white'] ?? null;
        $svg = ($accent !== null || $bars !== null) ? @file_get_contents(dirname(__DIR__) . '/public/assets/favicon.svg') : false;
        if (is_string($svg) && $svg !== '') {
            // the file's two colours, replaced by the theme's (#rrggbb, as Theme::validate() keeps colours)
            $svg = str_replace(['#AB3A3A', '#f2f2f2'], [$accent ?? '#AB3A3A', $bars ?? '#f2f2f2'], $svg);
            $svg = trim((string)preg_replace(['/<!--.*?-->/s', '/\n/'], '', $svg));   // shorter in the page
            $href = 'data:image/svg+xml,' . rawurlencode($svg);
        }
    }
    return $href ?? asset('favicon.svg');
}

/** Whether a path (query string ignored) is a profile page: overview, history, library, timeline or entity page. */
function is_page_path(string $path): bool {
    $p = (string)parse_url($path, PHP_URL_PATH);
    return preg_match('#^/(today\.html|history|artists|releases|tracks|labels|library|albums)?$#', $p) === 1
        || preg_match('#^/(all-time|top|discovery|pixel-grid|year-to-year|artist-race|monthly-top|lifespans|binges|comebacks|on-repeat|listening-clock|curiosity|decades|fresh-or-old|every-year|weird-stats|eddington|cut-over|nerd-corner|\d{4}(?:-\d{2}){0,2})\.html$#', $p) === 1
        || preg_match('#^/artist/\d+(-[^/]*)?(/(releases|tracks|listens))?$#', $p) === 1   // with its tab (entity_tabs())
        || preg_match('#^/label/\d+(-[^/]*)?(/(artists|releases|tracks|listens))?$#', $p) === 1
        || preg_match('#^/(artist|release)/\d+/next$#', $p) === 1   // What comes next, loaded into the artist or release page's window
        || preg_match('#^/(artist|release|track|label)/\d+/over-time$#', $p) === 1   // Listening over time: its window, or its page
        || preg_match('#^/release/(?:[^/]+/)?\d+(-[^/]*)?(/(artists|tracks|listens))?$#', $p) === 1
        || preg_match('#^/track/[^/]+/[^/]+/\d+(-[^/]*)?$#', $p) === 1;
}

/**
 * The one account of a server whose registration is closed (['id', 'username', 'public']), or null. Its pages are then served
 * at the root of the site, without the /u/<name> prefix that tells several profiles apart.
 */
function solo_owner(PDO $db): ?array {
    if (registration_open($db)) return null;
    $rows = $db->query('SELECT id, username, public FROM users ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

/** A page path inside the current profile: "/2024.html" → "/u/name/2024.html". Other paths (and already prefixed ones) are unchanged. */
function purl(string $path): string {
    $base = profile_base();
    if ($base === '' || !str_starts_with($path, '/') || str_starts_with($path, '/u/') || !is_page_path($path)) return $path;
    return $base . ($path === '/' ? '/' : $path);
}
function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf'];
}
function verify_csrf(): void {
    $sent = $_POST['_csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);   // a standard code (Apache turns an unknown one, such as 419, into a 500)
        exit('Your form session expired. Go back and try again.');
    }
}
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}
function require_login(): array {
    $user = current_user();
    if (!$user) to_sign_in();
    return $user;
}
/**
 * The address of the sign-in page: EARLOG_LOGIN_PATH (one path segment of letters, digits and . _ ~ -, such as /my-door),
 * else /login. A value that is not valid, or that another page of the site already uses, is ignored, so a typo never locks the
 * owner out: the page is then at /login.
 */
function login_path(): string {
    static $path = null;
    return $path ??= login_path_for((string)\App\Config::env('LOGIN_PATH'));
}

/** The sign-in address an EARLOG_LOGIN_PATH value gives: that path when it is valid and free, else /login. */
function login_path_for(string $set): string {
    $set = trim($set);
    if ($set !== '' && $set[0] !== '/') $set = '/' . $set;
    $set = rtrim($set, '/');
    $reserved = ['login', 'logout', 'register', 'settings', 'health', 'history', 'library', 'albums', 'artists', 'releases', 'tracks',
        'artist', 'release', 'track', 'artist-search', 'release-search', 'artist-image', 'artwork', 'merges', 'review', 'now-playing',
        'recent', 'overview-block', 'today.html', 'u', '1', 'assets', 'robots.txt', 'index.php', 'favicon.ico', 'docs'];
    $ok = preg_match('#^/[A-Za-z0-9._~-]{1,64}$#', $set) === 1 && !in_array(strtolower(substr($set, 1)), $reserved, true)
        && !is_page_path($set) && trim($set, '/.') !== '';
    return $ok ? $set : '/login';
}

/** Whether the sign-in page has an address of its own (EARLOG_LOGIN_PATH): then nothing on the site links or leads to it. */
/**
 * The theme a visitor (not signed in) picked in the sidebar's menu, from its cookie: a ready-made theme's name, or
 * Theme::VISITOR_ORIGINAL; '' when none was picked (the profile's own theme). Only the visitor's browser keeps it.
 */
function visitor_theme(): string {
    $name = $_COOKIE['earlog_theme'] ?? '';
    return is_string($name) && ($name === \App\Services\Theme::VISITOR_ORIGINAL || isset(\App\Services\Theme::presets()[$name])) ? $name : '';
}

function login_hidden(): bool {
    return login_path() !== '/login';
}

/** A visitor who must sign in first: to the sign-in page, or, when its address is hidden, the same 404 as for an unknown page. */
function to_sign_in(): never {
    if (!login_hidden()) redirect('/login');
    http_response_code(404);
    page('Not found', 'not-found');
    exit;
}

/**
 * Whether new accounts can be created. EARLOG_REGISTRATION=open: by anyone. Otherwise (closed, the default): only while
 * the server has no account yet, so the first person to open a fresh install creates it and nobody else can sign up afterwards.
 */
function registration_open(PDO $db): bool {
    if (strtolower(trim((string)\App\Config::env('REGISTRATION'))) === 'open') return true;
    return $db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn() === false;
}

function flash(string $key, ?string $value = null): ?string {
    if ($value !== null) {
        $_SESSION['_flash'][$key] = $value;
        return null;
    }
    $message = $_SESSION['_flash'][$key] ?? null;
    unset($_SESSION['_flash'][$key]);
    return $message;
}
function page(string $title, string $view, array $data = []): void {
    extract($data, EXTR_SKIP);
    $user = current_user();

    $viewFile = dirname(__DIR__) . '/views/' . $view . '.php';

    if (!is_file($viewFile)) {
        http_response_code(500);
        exit('View not found: ' . htmlspecialchars($view));
    }

    ob_start();
    require $viewFile;
    $content = ob_get_clean();

    require dirname(__DIR__) . '/views/layout.php';
}

/**
 * The credit of a picture from Wikimedia Commons, as its licence asks: "Photo: <author> · <licence> · Wikimedia Commons", the author
 * linking to the file's page on Commons and the licence to its text. Empty for no credit.
 * @param array{author:string,license:string,license_url:string,page:string}|null $c
 */
function picture_credit(?array $c, string $class = ''): string {
    if ($c === null) return '';
    $author = $c['author'] !== '' ? $c['author'] : t('unknown author');
    $license = $c['license'] === '' ? '' : ($c['license_url'] !== ''
        ? ' · <a href="' . e($c['license_url']) . '" target="_blank" rel="noopener noreferrer">' . e($c['license']) . '</a>'
        : ' · ' . e($c['license']));
    return '<span class="picture-credit' . ($class !== '' ? ' ' . e($class) : '') . '">' . e(t('Photo:')) . ' <a href="' . e($c['page']) . '" target="_blank" rel="noopener noreferrer" title="' . e(t('{author} on Wikimedia Commons', ['author' => $author])) . '">'
        . e($author) . '</a>' . $license . ' · Wikimedia Commons</span>';
}

/** Link targets for entities; null when the row has no id (it then renders as plain text). */
function artist_href(?int $id, ?string $name): ?string {
    return $id ? purl('/artist/' . $id . slug_tail($name)) : null;
}
function release_href(?int $artistId, ?string $artistName, ?int $id, ?string $title): ?string {
    return $id ? purl('/release/' . (int)$artistId . slug_tail($artistName) . '/' . $id . slug_tail($title)) : null;
}
function label_href(?int $id, ?string $name): ?string {
    return $id ? purl('/label/' . $id . slug_tail($name)) : null;
}
function track_href(?int $artistId, ?string $artistName, ?int $releaseId, ?string $releaseTitle, ?int $id, ?string $name): ?string {
    return $id ? purl('/track/' . (int)$artistId . slug_tail($artistName) . '/' . (int)$releaseId . slug_tail($releaseTitle) . '/' . $id . slug_tail($name)) : null;
}
/**
 * The tabs of an artist, release or label page (Releases, Tracks, Listens…), for partials/tabs.php. Each tab is an address of its
 * own: the page's address (with its name) and the tab's word (/artist/12-name/listens); the first tab's is the page's own address.
 * A tab without rows is left out. $asked: the tab the address names (entity_tab_asked()); another one, or none, opens the first.
 * @param array<string, array{0:string,1:int}> $tabs key => [label, number of rows], in their order, the default tab first
 * @return array{0:array<string, array{0:string,1:string,2:int}>,1:string} the tab items and the open tab ('' without any)
 */
function entity_tabs(string $base, array $tabs, ?string $asked): array {
    $tabs = array_filter($tabs, static fn(array $t): bool => $t[1] > 0);
    if ($tabs === []) return [[], ''];
    $first = (string)array_key_first($tabs);
    $items = [];
    foreach ($tabs as $key => [$label, $n]) $items[$key] = [$base . ($key === $first ? '' : '/' . $key), $label, $n];
    return [$items, $asked !== null && isset($tabs[$asked]) ? $asked : $first];
}
/** The tab an artist, release or label page's address names (/artist/12-name/listens → 'listens'), or null. */
function entity_tab_asked(string $path): ?string {
    return preg_match('#/\d+(?:-[^/]*)?/(artists|releases|tracks|listens)/?$#', $path, $m) === 1 ? $m[1] : null;
}
/**
 * Where deleting or moving listens comes back to: a day page, or the Listens tab of an artist, release or label page (with its page
 * of the list); '' for anything else.
 */
function listens_back(string $back): string {
    if (str_contains($back, '//')) return '';
    return preg_match('#^(/u/[^/?\#]+)?/\d{4}-\d{2}-\d{2}\.html$#', $back) === 1
        || preg_match('#^(/u/[^/?\#]+)?/(artist|release|label)/\d[A-Za-z0-9%._~/-]*(\?listens=\d+)?$#', $back) === 1 ? $back : '';
}
/** Every-Year Artist and #1-artist badges of an artist, as HTML (see App\Services\ArtistBadges); empty when it has none. */
function artist_badges(?int $artistId): string {
    return \App\Services\ArtistBadges::html($artistId);
}
/** "1 Release", "16 Releases": a section title with its number of items. */
function count_title(int $n, string $singular, string $plural): string {
    return number_format($n) . ' ' . ($n === 1 ? $singular : $plural);
}
/**
 * Paging of one list of a page (label, artist, release, track and period pages): LIST_PER_PAGE rows a page, the page number in the query
 * string under $param (?tracks=3), so the lists of one page are paged each on its own. $page overrides the query string.
 * The panel is marked with list_panel_attrs(); its rows and pager are wrapped in [data-pg-body], its range in the heading by
 * list_range(). assets/pager.js swaps a list's rows in place when another of its pages is picked.
 * @return array{param:string,page:int,pages:int,total:int,per:int,offset:int}
 */
const LIST_PER_PAGE = 100;
function list_page(int $total, string $param, ?int $page = null, int $per = LIST_PER_PAGE): array {
    $pages = max(1, (int)ceil($total / $per));
    $page = min($pages, max(1, $page ?? (int)($_GET[$param] ?? 1)));
    return ['param' => $param, 'page' => $page, 'pages' => $pages, 'total' => $total, 'per' => $per, 'offset' => ($page - 1) * $per];
}
/** The rows of the current page of a list given whole. */
function list_slice(array $rows, array $pg): array {
    return $pg['pages'] > 1 ? array_slice($rows, $pg['offset'], $pg['per']) : $rows;
}
/** This page's address with page $n of the list (page 1: no parameter); the other lists keep their page. */
function list_page_url(array $pg, int $n): string {
    $q = $_GET;
    unset($q['page']);   // the track page's former ?page=N
    if ($n > 1) $q[$pg['param']] = $n; else unset($q[$pg['param']]);
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    return $path . ($q !== [] ? '?' . http_build_query($q) : '');
}
/** Attributes of a paged list's panel: its anchor (#list-tracks) and its name for pager.js. */
function list_panel_attrs(array $pg): string {
    return ' id="list-' . e($pg['param']) . '" data-pg="' . e($pg['param']) . '"';
}
/** " · 101–200", after the count in the panel's title, when the list has more than one page; its data-page / data-pages feed the compact bar (app.js). */
function list_range(array $pg): string {
    if ($pg['pages'] <= 1) return '<span data-pg-range data-page="1" data-pages="1"></span>';
    return '<span class="pg-range" data-pg-range data-page="' . $pg['page'] . '" data-pages="' . $pg['pages'] . '"> · ' . number_format($pg['offset'] + 1) . '–' . number_format(min($pg['total'], $pg['offset'] + $pg['per'])) . '</span>';
}
/**
 * The pager below a list: ‹ 1 … 4 5 [6] 7 8 … 34 ›, with "101–200 of 3,303". Links work without JavaScript: they open the page at
 * the list (#list-tracks). Nothing when the list fits on one page.
 */
function list_pager(array $pg): string {
    if ($pg['pages'] <= 1) return '';
    $cur = $pg['page']; $last = $pg['pages'];
    $show = [1, $last];
    for ($i = $cur - 2; $i <= $cur + 2; $i++) if ($i >= 1 && $i <= $last) $show[] = $i;
    if ($cur <= 4) for ($i = 2; $i <= min($last, 5); $i++) $show[] = $i;           // near an end: no "…" for a single hidden page
    if ($cur >= $last - 3) for ($i = max(1, $last - 4); $i < $last; $i++) $show[] = $i;
    $show = array_values(array_unique($show)); sort($show);
    $link = static function (int $n, string $text, string $label, string $cls = '', string $rel = '') use ($pg): string {
        return '<a class="pg-link' . $cls . '" href="' . e(list_page_url($pg, $n)) . '#list-' . e($pg['param']) . '" data-pg-link'
            . ($rel !== '' ? ' rel="' . $rel . '" title="' . e(t($rel === 'prev' ? 'Keyboard shortcut: Left arrow' : 'Keyboard shortcut: Right arrow')) . '"' : '')
            . ' aria-label="' . e($label) . '">' . $text . '</a>';
    };
    $out = '<nav class="list-pager" aria-label="' . e(t('Pages of the list')) . '"><span class="pg-info">'
        . e(t('{from}–{to} of {total}', ['from' => num($pg['offset'] + 1), 'to' => num(min($pg['total'], $pg['offset'] + $pg['per'])), 'total' => num($pg['total'])])) . '</span><div class="pg-links">';
    $out .= $cur > 1 ? $link($cur - 1, '‹', t('Previous page'), ' pg-step', 'prev') : '<span class="pg-link pg-step is-off" aria-hidden="true">‹</span>';
    $prev = 0;
    foreach ($show as $n) {
        if ($n - $prev > 1) $out .= '<span class="pg-gap" aria-hidden="true">…</span>';
        $out .= $n === $cur ? '<span class="pg-link is-current" aria-current="page">' . $n . '</span>' : $link($n, (string)$n, t('Page {n}', ['n' => $n]));
        $prev = $n;
    }
    $out .= $cur < $last ? $link($cur + 1, '›', t('Next page'), ' pg-step', 'next') : '<span class="pg-link pg-step is-off" aria-hidden="true">›</span>';
    return $out . '</div></nav>';
}
function link_or_text(?string $href, ?string $text): string {
    return $href ? '<a href="' . e($href) . '">' . e($text) . '</a>' : e($text);
}
/**
 * A small inline SVG icon for the action buttons of artist, release and track pages. Drawn in currentColor on a transparent
 * background, so it follows the button's text colour and every theme. Logos are simplified silhouettes that still read at 14px.
 * Decorative: the button carries the aria-label.
 */
function icon(string $name): string {
    static $n = 0;
    $n++;
    $m = 'icm' . $n;   // unique mask id per icon on the page
    $open = '<svg class="icon" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false">';
    switch ($name) {
        case 'refresh':
            return $open . '<g fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">'
                . '<path d="M4 3.5V9h5.5"/><path d="M4.6 9A8.5 8.5 0 1 1 7 18.6"/></g></svg>';
        case 'merge':
            return $open . '<g fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">'
                . '<path d="M2.5 5H6c1.6 0 2.5.7 3.5 2.2L12 12l-2.5 4.8C8.5 18.3 7.6 19 6 19H2.5"/><path d="M12 12h9"/><path d="M17.5 8.5 21 12l-3.5 3.5"/></g></svg>';
        case 'musicbrainz':   // hexagon split in two halves, in MusicBrainz's purple and orange
            return $open . '<path fill="#BA478F" d="M11.2 1.2v21.6L1.8 17.3V6.7z"/><path fill="#EB743B" d="M12.8 1.2l9.4 5.5v10.6l-9.4 5.5z"/></svg>';
        case 'discogs':   // a record cut by two wedge-shaped gaps (narrow at the centre), with its label hole and spindle dot
            return $open . '<defs><mask id="' . $m . '"><rect width="24" height="24" fill="#fff"/>'
                . '<path fill="#000" d="M12.0 12.0 22.5 3.7 17.4 -0.2zM12.0 12.0 1.5 20.3 6.6 24.2z"/><circle cx="12" cy="12" r="3.4" fill="#000"/></mask></defs>'
                . '<circle cx="12" cy="12" r="11" fill="currentColor" mask="url(#' . $m . ')"/><circle cx="12" cy="12" r="1.2" fill="currentColor"/></svg>';
        case 'various':   // "VA" cut out of a disc
            return $open . '<defs><mask id="' . $m . '"><rect width="24" height="24" fill="#fff"/>'
                . '<path fill="#000" d="M3.8 7.4h2.7l1.9 6.4 1.9-6.4H13l-3.2 9.2H7z"/>'
                . '<path fill="#000" fill-rule="evenodd" d="M15.1 7.4h2.6l3.1 9.2h-2.6l-.5-1.7h-2.8l-.5 1.7h-2.5zm1.3 2.9-.9 2.8h1.8z"/>'
                . '</mask></defs><circle cx="12" cy="12" r="11" fill="currentColor" mask="url(#' . $m . ')"/></svg>';
    }
    return '';
}

/**
 * An artist link. For a combined artist ($members from ArtistCredits::members()), each member links to its own page and a
 * small ⧉ after them links to the page of the combination.
 *
 * @param list<array{id:?int,name:string,join:string}> $members
 */
function artist_credit_links(int $id, string $name, array $members = [], ?string $mbid = null): string {
    // $mbid (release and track page headings): the MusicBrainz icon before each name that has one; a combined credit's members carry theirs.
    $withMb = $mbid !== null;
    if (count($members) < 2) return ($withMb ? artist_mb_anchor($mbid) : '') . link_or_text(artist_href($id > 0 ? $id : null, $name), $name);
    $html = '';
    foreach ($members as $mb) {
        $html .= ($withMb ? artist_mb_anchor($mb['mbid'] ?? null) : '') . link_or_text(artist_href($mb['id'], $mb['name']), $mb['name']) . e($mb['join']);
    }
    $href = artist_href($id > 0 ? $id : null, $name);
    if ($href !== null) {
        $html .= ' <a class="combo-link" href="' . e($href) . '" title="' . e(t('Page of the credited artist “{name}”', ['name' => $name])) . '" aria-label="' . e(t('Page of the credited artist “{name}”', ['name' => $name])) . '">⧉</a>';
    }
    return $html;
}

/** data-* attributes of a day square (pixel grid, year to year): read by the shared tooltip script (assets/tooltip.js). */
function day_cell_attrs(array $cell): string {
    $attrs = ' data-tip="' . e($cell['label']) . '" data-n="' . (int)$cell['n'] . '"';
    if (!empty($cell['ms'])) {
        $m = $cell['ms'];
        $attrs .= ' data-tip-milestone="' . e(num($m['n'])) . '" data-tip-extra="' . e($m['artist'] . ' — ' . $m['track']) . '"';
        if (!empty($m['art'])) {
            $attrs .= ' data-tip-art="' . e($m['art']) . '"';
        }
    }
    return $attrs;
}

/** The words of a text for a MusicBrainz search: letters and digits, with the apostrophes inside a word kept (’ written '). */
function mb_search_words(string $text): array
{
    $text = str_replace(['’', '‘', 'ʼ'], "'", $text);
    $words = [];
    foreach (preg_split("/[^\p{L}\p{N}']+/u", $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        $w = trim($w, "'");
        if ($w !== '') $words[] = $w;
    }
    return $words;
}

/**
 * MusicBrainz "advanced" (Lucene) query for a field, fuzzy: every word of the text becomes word~0.8 (words under 4 characters stay exact,
 * a fuzzy term makes no sense for them), e.g. mb_fuzzy_field('release', 'Dark Side of the Moon') = release:(dark~0.8 AND side~0.8 AND of AND the AND moon~0.8).
 * Punctuation is dropped (it would be query syntax), except an apostrophe inside a word: MusicBrainz indexes "don't" and "Murphy's" as
 * such ("dont", or "Murphy" + "s", find nothing). Such a word stays exact: a fuzzy term skips the index's handling of the apostrophe.
 * Returns '' when the text holds no word.
 */
function mb_fuzzy_field(string $field, string $text): string
{
    $terms = [];
    foreach (array_slice(mb_search_words($text), 0, 12) as $w) {
        $terms[] = mb_strlen($w, 'UTF-8') >= 4 && !str_contains($w, "'") ? $w . '~0.8' : $w;
    }

    return $terms === [] ? '' : $field . ':(' . implode(' AND ', $terms) . ')';
}

/**
 * A "last played" date: "Dec 13, 2026" on wide screens; on mobile "12-13" this year, "2025-12-13" before (CSS picks one).
 * Hovering it shows the date and time of the play (title attribute).
 */
function played_date(int $ts): string {
    $short = date('Y', $ts) === date('Y') ? date('m-d', $ts) : date('Y-m-d', $ts);
    return '<span class="played-date" title="' . e(play_moment($ts)) . '"><span class="date-full">' . e(ldate('M j, Y', $ts))
        . '</span><span class="date-short">' . e($short) . '</span></span>';
}

/** The date and time of a play, for tooltips: "Dec 13, 2026 · 21:35". */
function play_moment(int $ts): string {
    return ldate('M j, Y', $ts) . ' · ' . date('H:i', $ts);
}

/**
 * A cover (or the ♪ placeholder) linking to its page. The title next to it is the real link: this one is skipped by the keyboard
 * and hidden from screen readers, so each item is announced and tabbed to once.
 */
function art_link(?string $href, ?string $art, string $placeholder = '♪'): string {
    $inner = !empty($art) ? '<img src="' . e($art) . '" alt="" loading="lazy">' : e($placeholder);
    return $href ? '<a class="art-link" href="' . e($href) . '" tabindex="-1" aria-hidden="true">' . $inner . '</a>' : $inner;
}

/** "#12" after an artist / release / track name: its all-time rank, linking to the My Library page (100 per page) that lists it. */
function rank_badge(string $kind, ?int $rank): string {
    if ($rank === null) return '';
    $page = intdiv($rank - 1, 100) + 1;
    $href = purl('/' . $kind . 's') . ($page > 1 ? '?page=' . $page : '');
    $title = your_t(['artist' => '#{rank} of your most played artists', 'release' => '#{rank} of your most played releases', 'track' => '#{rank} of your most played tracks'][$kind] ?? '#{rank} of your most played tracks', ['rank' => num($rank)]);
    return ' <a class="entity-rank" href="' . e($href) . '" title="' . e($title) . '">#' . num($rank) . '</a>';
}

/** The same rank as a line of its own under the plays ("Rank: #4,334"): shown on phones instead of the badge in the title. */
function rank_line(string $kind, ?int $rank): string {
    if ($rank === null) return '';
    return '<p class="muted rank-line">' . e(t('Rank:')) . rank_badge($kind, $rank) . '</p>';
}

/** A MusicBrainz date as far as it is known: "May 12, 1997", "May 1997" or "1997" (null when it is not a date). */
function mb_date_text(?string $date): ?string {
    if ($date === null || !preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', trim($date), $m)) return null;
    if (empty($m[2])) return $m[1];
    $ts = mktime(12, 0, 0, (int)$m[2], empty($m[3]) ? 1 : (int)$m[3], (int)$m[1]);
    return ldate(empty($m[3]) ? 'F Y' : 'M j, Y', $ts);
}

/** " · first heard Mar 3, 2014" after a play count, the date linking to that day. */
function first_heard(?int $ts): string {
    if ($ts === null) return '';
    $link = '<a class="first-heard" href="' . e(purl('/' . date('Y-m-d', $ts) . '.html')) . '">' . e(ldate('M j, Y', $ts)) . '</a>';
    return ' · ' . str_replace('{date}', $link, e(t('first heard {date}')));
}

/** Header of a plays column: the word on wide screens, a music-note icon on phones (narrower, so names keep more room). */
function plays_head(): string {
    return '<span class="plays-head-text">' . e(t('PLAYS')) . '</span><span class="plays-head-icon" title="' . e(t('Plays')) . '" aria-label="' . e(t('Plays')) . '">'
        . '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M6 12V3.5l7-1.5v8.5"/><circle cx="4" cy="12" r="2"/><circle cx="11" cy="10.5" r="2"/></svg></span>';
}

/** A play count with a bar scaled to $max (the most played row of the table = full width). */
function plays_bar(int $plays, int $max): string {
    $pct = $max > 0 ? round(min(1, $plays / $max) * 100, 2) : 0;
    return '<span class="plays-bar"><span class="plays-fill" style="width:' . $pct . '%"></span></span><span class="plays-num">' . num($plays) . '</span>';
}

/** The largest 'plays' value over one or more lists of rows. */
function max_plays(array ...$lists): int {
    $max = 0;
    foreach ($lists as $rows) foreach ($rows as $r) $max = max($max, (int)($r['plays'] ?? 0));
    return $max;
}


/** URL of a file under public/assets with its modification time appended, so browsers fetch it again after an update. */
function asset(string $file): string {
    $path = dirname(__DIR__) . '/public/assets/' . $file;
    return '/assets/' . $file . (is_file($path) ? '?v=' . filemtime($path) : '');
}

/**
 * A "last played" date (played_date()) linking to the page of that day.
 */
function played_date_link(int $ts): string {
    return '<a class="played-link" href="' . e(purl('/' . date('Y-m-d', $ts) . '.html')) . '">' . played_date($ts) . '</a>';
}

/** The MusicBrainz icon linking to an artist, for artist and release lists ('' without an MBID): shown before the name in Covers view only. */
function artist_mb_link(?string $mbid): string {
    $a = artist_mb_anchor($mbid);
    return $a === '' ? '' : '<span class="mb-line">' . $a . '</span>';
}
/** The MusicBrainz icon linking to a release, for release lists ('' without an MBID): shown before the title in Covers view only. */
function release_mb_link(?string $mbid): string {
    $a = release_mb_anchor($mbid);
    return $a === '' ? '' : '<span class="mb-line">' . $a . '</span>';
}
/** The MusicBrainz icon linking to an artist MBID ('' without one), followed by a space: it goes before the name. */
function artist_mb_anchor(?string $mbid): string {
    if ($mbid === null || $mbid === '') return '';
    return '<a href="https://musicbrainz.org/artist/' . e($mbid) . '" target="_blank" rel="noopener noreferrer" class="mb-link" aria-label="' . e(t('View in MusicBrainz')) . '" data-tip="' . e(t('View in MusicBrainz')) . '">' . icon('musicbrainz') . '</a>';
}
/** The MusicBrainz icon linking to a label MBID ('' without one). */
function label_mb_anchor(?string $mbid): string {
    if ($mbid === null || $mbid === '') return '';
    return '<a href="https://musicbrainz.org/label/' . e($mbid) . '" target="_blank" rel="noopener noreferrer" class="mb-link" aria-label="' . e(t('View in MusicBrainz')) . '" data-tip="' . e(t('View in MusicBrainz')) . '">' . icon('musicbrainz') . '</a>';
}
/** The MusicBrainz icon linking to a release MBID ('' without one). */
function release_mb_anchor(?string $mbid): string {
    if ($mbid === null || $mbid === '') return '';
    return '<a href="https://musicbrainz.org/release/' . e($mbid) . '" target="_blank" rel="noopener noreferrer" class="mb-link" aria-label="' . e(t('View in MusicBrainz')) . '" data-tip="' . e(t('View in MusicBrainz')) . '">' . icon('musicbrainz') . '</a>';
}

/** Start the session again after session_write_close() (to leave a flash message once slow work is done). */
function session_reopen(): void {
    if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) @session_start();
}

/**
 * The page of an artist, release or track that was merged into another (this profile's merge rules) leads to the kept one's page,
 * so old links and bookmarks keep working. Only when no listen of the profile is left on the old item, as after any merge.
 */
function redirect_if_merged(PDO $db, int $uid, string $kind, int $id): void {
    $to = \App\Services\Library::alias($db, $uid, $kind, $id);
    if ($to === $id) return;
    $col = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
    $q = $db->prepare("SELECT 1 FROM listens WHERE user_id=? AND {$col}=? LIMIT 1");
    $q->execute([$uid, $id]);
    $left = (bool)$q->fetchColumn();
    $q->closeCursor();
    if ($left || ($url = \App\Services\Merger::url($db, $kind, $to, $uid)) === null) return;
    redirect_moved($url, ['merged_from' => (string)$id]);   // the kept page says what was merged into it, with Undo
}

/**
 * 302 to $url, keeping the query string of the request (plus $add); nothing when $url is the page asked for (no redirect loop).
 * Not a 301: browsers keep those, and a merge can be undone.
 */
function redirect_moved(string $url, array $add = []): void {
    if (rawurldecode((string)parse_url($url, PHP_URL_PATH)) === rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH))) return;
    $qs = http_build_query(array_merge($_GET, $add));
    header('Location: ' . $url . ($qs !== '' ? '?' . $qs : ''), true, 302);
    exit;
}

/** A part of a page address (the artist or release in front of a release or track) that was merged into another, or no longer exists. */
function stale_link_part(PDO $db, int $uid, string $kind, int $id): bool {
    if ($id <= 0) return false;   // 0-various-artists, or no release
    if (\App\Services\Library::alias($db, $uid, $kind, $id) !== $id) return true;
    $q = $db->prepare($kind === 'artist' ? 'SELECT 1 FROM artists WHERE id=?' : 'SELECT 1 FROM releases WHERE id=?');
    $q->execute([$id]);
    $exists = (bool)$q->fetchColumn();
    $q->closeCursor();
    return !$exists;
}

/* ---- review queue (Settings › Metadata › "Start reviewing"): pages of items with several MusicBrainz matches, one after the other ---- */
/** 'releases' or 'artists' when this request is part of a review run (?review= on the page, a hidden field in its forms), else null. */
function review_kind(): ?string {
    $k = (string)($_POST['review'] ?? $_GET['review'] ?? '');
    return in_array($k, \App\Services\ReviewQueue::KINDS, true) ? $k : null;
}
/** The hidden field that keeps a form of a reviewed page in the review run ('' outside one). */
function review_field(): string {
    $k = review_kind();
    return $k !== null ? '<input type="hidden" name="review" value="' . e($k) . '">' : '';
}
/** After a pick or a dismissal made during a review run: on to the next item (or back to Settings once none is left). */
function review_continue(PDO $db, int $uid, string $kind): void {
    if (review_kind() !== $kind) return;
    $next = \App\Services\ReviewQueue::next($db, $uid, $kind);
    if ($next === null) {
        flash('success', 'Nothing left to review in ' . $kind . '.');
        redirect('/settings#metadata-' . $kind . '-review');
    }
    redirect($next);
}
/** A "does it fit?" marker of a MusicBrainz match: $state ok, maybe or bad. */
function fit_chip(string $state, string $text): string {
    $mark = ['ok' => '✓', 'maybe' => '≈', 'bad' => '✗'][$state] ?? '';
    return '<span class="fit fit-' . e($state) . '">' . $mark . ' ' . e($text) . '</span>';
}
/**
 * How a release match compares with the release in the library: title, artist and track count.
 * @param list<string> $artists the names the release goes by here (scrobbled, renamed, credited)
 */
function release_candidate_fit(array $c, string $title, array $artists, bool $various, int $tracks): string {
    $same = static fn(string $a, string $b): bool => \App\Services\NameMatcher::same($a, $b);
    $out = [];
    if ($same((string)$c['title'], $title)) $out[] = fit_chip('ok', t('same title'));
    elseif ($same(release_title_bare((string)$c['title']), release_title_bare($title))) $out[] = fit_chip('maybe', t('same title apart from (…)'));
    else $out[] = fit_chip('bad', t('other title'));
    $credit = (string)($c['artist_credit'] ?? '');
    if ($credit !== '') {
        if ($various) $out[] = $same($credit, 'Various Artists') ? fit_chip('ok', t('Various Artists')) : fit_chip('bad', t('not Various Artists'));
        else {
            $key = \App\Services\NameMatcher::normalize($credit);
            $state = 'bad';
            foreach ($artists as $a) {
                $n = \App\Services\NameMatcher::normalize((string)$a);
                if ($n === '') continue;
                if ($n === $key) { $state = 'ok'; break; }
                if (str_contains($key, $n) || str_contains($n, $key)) $state = 'maybe';
            }
            $out[] = fit_chip($state, t(['ok' => 'same artist', 'maybe' => 'shares an artist', 'bad' => 'other artist'][$state]));
        }
    }
    $tc = (int)($c['track_count'] ?? 0);
    if ($tc > 0 && $tracks > 0) {
        if ($tc === $tracks) $out[] = fit_chip('ok', tn($tc, '{n} track, as here', '{n} tracks, as here'));
        elseif ($tc > $tracks) $out[] = fit_chip('maybe', t('{n} tracks, {played} played here', ['n' => num($tc), 'played' => num($tracks)]));
        else $out[] = fit_chip('bad', tn($tc, 'only {n} track, {played} played here', 'only {n} tracks, {played} played here', ['played' => num($tracks)]));
    }
    return '<span class="candidate-fit">' . implode('', $out) . '</span>';
}
/**
 * How an artist match's name compares with the name in the library. Shown only when it tells the matches apart: namesakes all
 * have the same name, and there the disambiguation, type and country above are what decide.
 * @param list<array> $all every match of that name
 */
function artist_candidate_fit(array $c, string $name, array $all): string {
    $same = static fn(array $x): bool => \App\Services\NameMatcher::same((string)$x['name'], $name);
    if (count(array_filter($all, $same)) === count($all)) return '';
    return '<span class="candidate-fit">' . ($same($c) ? fit_chip('ok', t('same name')) : fit_chip('bad', t('other name'))) . '</span>';
}

/* ---- undo a merge (Settings › Merges, artist / release / track pages) ---- */
/**
 * What an item's page says about merges, for its owner: the merges into it (first 5, rule id => merged item, and the total) and,
 * when a link to a merged item was redirected here (?merged_from=), that merge. A Various Artists release (often dozens of merged
 * releases) only gets the count, and its page links to its group in Settings › Merges ('anchor').
 * @return array{here:array<int,string>,total:int,from:?array{rule:int,label:string},anchor:?string}
 */
function merge_info(PDO $db, int $uid, string $kind, int $id): array {
    $none = ['here' => [], 'total' => 0, 'from' => null, 'anchor' => null];
    if (!can_edit()) return $none;
    $various = $kind === 'release' && \App\Services\Library::isVarious($db, $uid, $id);
    $into = \App\Services\MergeUndo::into($db, $uid, $kind, $id, $various ? 0 : 5);
    $from = null;
    $src = (int)($_GET['merged_from'] ?? 0);
    if ($src > 0 && ($rule = \App\Services\MergeUndo::ruleFor($db, $uid, $kind, $src)) !== null) {
        $from = ['rule' => $rule, 'label' => \App\Services\MergeUndo::label($db, $uid, $kind, $src)];
    }
    return ['here' => $into['items'], 'total' => $into['total'], 'from' => $from, 'anchor' => $various ? 'merges-release-' . $id : null];
}

/** Layout of the lists of a kind ('release' | 'artist'): 'covers' (a grid, the default) or 'list' (rows), from its cookie (see view-menu.php). */
function list_view(string $kind): string {
    return (($_COOKIE[in_array($kind, ['artist', 'label'], true) ? $kind . '_view' : 'release_view'] ?? '') === 'list') ? 'list' : 'covers';
}

/**
 * The large version of a cover or artist picture URL, for the zoom window: a cover added by hand and an artist picture have a "/full"
 * file; a downloaded cover (250 px) has its large one fetched by the server the first time it is asked for (see /artwork/<mbid>/full).
 */
function zoom_url(string $url): string {
    if (preg_match('#^(/artwork/release/\d+|/artist-image/[a-f0-9]{16}|/artist-image/g/\d+-[a-f0-9]{12})(\?.*)?$#', $url, $m) === 1) return $m[1] . '/full' . ($m[2] ?? '');
    if (preg_match('#^/artwork/([a-f0-9-]{36})(\?.*)?$#i', $url, $m) === 1) return '/artwork/' . strtolower($m[1]) . '/full';
    return $url;
}

/**
 * A cover or picture that opens larger in a window when clicked (app.js, [data-zoom]). $set: every picture the window can browse
 * with its arrows ({thumb, full, id, mine} each, this one first); none or one: no arrows. $pickUrl: where a "Use this picture"
 * button in the window posts the shown picture's id (the artist's pick route), or '' for no button.
 */
function zoomable_img(string $url, string $label, array $set = [], string $pickUrl = ''): string {
    $more = count($set) > 1 || !empty($set[0]['credit']) ? ' data-zoom-set="' . e((string)json_encode(array_values($set), JSON_UNESCAPED_SLASHES)) . '"' : '';   // (one picture: for its credit)
    if ($more !== '' && $pickUrl !== '') {
        $more .= ' data-zoom-pick="' . e($pickUrl) . '" data-zoom-csrf="' . e(csrf_token()) . '"';
    }
    return '<button class="zoom-trigger" type="button" data-zoom="' . e(zoom_url($url)) . '"' . $more . ' aria-label="' . e($label) . '"><img class="entity-cover-img" src="' . e($url) . '" alt=""></button>';
}

