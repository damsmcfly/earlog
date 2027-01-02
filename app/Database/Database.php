<?php
declare(strict_types=1);

namespace App\Database;

use PDO;

final class Database {
    private static ?PDO $connection = null;

    public static function connection(): PDO {
        if (self::$connection) return self::$connection;
        self::$connection = self::open();
        self::migrate(self::$connection);
        self::refreshStatistics(self::$connection);
        return self::$connection;
    }

    /** A new connection to the database, separate from the shared one (for work that runs after the response). */
    public static function open(): PDO {
        $dir = \App\Config::storage();
        if (!is_dir($dir)) mkdir($dir, 0770, true);
        // Pdo\Sqlite (PHP 8.4+) has createFunction(); PDO's own sqliteCreateFunction() is deprecated from PHP 8.5.
        $class = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::class : PDO::class;
        $db = new $class('sqlite:' . \App\Config::dbPath($dir), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        self::provideMissingFunctions($db);
        self::addFunction($db, 'sort_key', static fn(?string $s): string => self::sortKey((string)$s), 1, true);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA synchronous = NORMAL');  // safe with WAL, far fewer fsyncs per write
        return $db;
    }

    /**
     * unixepoch() (the current time in seconds, used in statements and as the default of many columns) came with SQLite 3.38 (2022).
     * PHP built against an older SQLite library, as on some shared hosts, lacks it: every statement or insert that uses it would
     * fail. There, the same function is provided from PHP. Where SQLite has its own, nothing changes.
     */
    private static function provideMissingFunctions(PDO $db): void {
        try {
            $db->query('SELECT unixepoch()')->closeCursor();
            return;
        } catch (\PDOException) {
        }
        self::addFunction($db, 'unixepoch', static fn(): int => time(), 0);
    }

    /**
     * The key names are sorted by (A–Z in My Library, sort_key() in SQL): lower case, without accents (É and e, ç and c, æ and ae
     * sort together), full-width letters and digits as ordinary ones, without invisible characters (a byte order mark, zero-width
     * spaces) or leading spaces. SQLite's own NOCASE only folds A–Z, which put every accented name after Z.
     */
    public static function sortKey(string $s): string {
        static $map = null;
        if ($map === null) {
            $map = ['æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'þ' => 'th', 'ĳ' => 'ij'];
            $plain = ['a' => 'àáâãäåāăąǎ', 'c' => 'çćĉċč', 'd' => 'ďđð', 'e' => 'èéêëēĕėęě', 'g' => 'ĝğġģ', 'h' => 'ĥħ', 'i' => 'ìíîïĩīĭįıǐ',
                'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľŀł', 'n' => 'ñńņňŉ', 'o' => 'òóôõöøōŏőǒ', 'r' => 'ŕŗř', 's' => 'śŝşšș', 't' => 'ţťŧț',
                'u' => 'ùúûüũūŭůűųǔ', 'w' => 'ŵ', 'y' => 'ýÿŷ', 'z' => 'źżž'];
            foreach ($plain as $to => $letters) foreach (mb_str_split($letters) as $l) $map[$l] = $to;
        }
        $s = mb_convert_kana($s, 'as', 'UTF-8');   // full-width letters, digits and spaces as ordinary ones
        $s = preg_replace('/[\x{FEFF}\x{200B}-\x{200D}\x{2060}]/u', '', $s) ?? $s;
        return strtr(mb_strtolower(ltrim($s), 'UTF-8'), $map);
    }

    /** Make a PHP function callable from SQL on this connection: Pdo\Sqlite::createFunction() from PHP 8.4 on, PDO's own before. */
    public static function addFunction(PDO $db, string $name, callable $fn, int $args, bool $deterministic = false): void {
        if ($db instanceof \Pdo\Sqlite) {
            $db->createFunction($name, $fn, $args, $deterministic ? \Pdo\Sqlite::DETERMINISTIC : 0);
        } else {
            $db->sqliteCreateFunction($name, $fn, $args, $deterministic ? PDO::SQLITE_DETERMINISTIC : 0);
        }
    }

    /**
     * Table statistics (sqlite_stat1) let SQLite pick the right index: without them it may walk every listen of a user in release
     * order to answer "the releases of this artist", which makes merges and some pages take seconds. They are built when missing and
     * refreshed once a week, from a sample of each index (analysis_limit), which takes a fraction of a second even on large libraries.
     */
    private static function refreshStatistics(PDO $db): void {
        $last = (int)($db->query("SELECT value FROM app_settings WHERE name = 'statistics_at'")->fetchColumn() ?: 0);
        if ($last > time() - 7 * 86400 && $db->query("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchColumn()) return;
        try {
            $db->exec('PRAGMA analysis_limit = 1000');
            $db->exec('ANALYZE');
            $db->prepare("INSERT INTO app_settings (name, value) VALUES ('statistics_at', ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value")->execute([(string)time()]);
        } catch (\Throwable $e) {
            error_log('Earlog: could not refresh database statistics: ' . $e->getMessage());   // a busy database: tried again next request
        }
    }

    /**
     * Artists may share a name: older databases declared artists.name UNIQUE, which SQLite can only remove by rebuilding the table.
     * Ids, MBIDs and every link to them are kept (the standard "create new, copy, drop, rename" procedure, with foreign keys off).
     */
    private static function allowSameNameArtists(PDO $db): void {
        $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='artists'")->fetchColumn();
        if (preg_match('/name\s+TEXT\s+NOT\s+NULL\s+UNIQUE/i', $sql) === 1) {
            $db->exec('PRAGMA foreign_keys = OFF');
            try {
                $db->exec('BEGIN IMMEDIATE');
                $db->exec('CREATE TABLE artists_rebuild (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, mbid TEXT, last_error TEXT, mbid_locked INTEGER NOT NULL DEFAULT 0, credits_manual INTEGER NOT NULL DEFAULT 0, credits_off INTEGER NOT NULL DEFAULT 0)');
                $db->exec('INSERT INTO artists_rebuild (id, name, mbid, last_error, mbid_locked, credits_manual, credits_off) SELECT id, name, mbid, last_error, mbid_locked, credits_manual, credits_off FROM artists');
                $db->exec('DROP TABLE artists');
                $db->exec('ALTER TABLE artists_rebuild RENAME TO artists');
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                try { $db->exec('ROLLBACK'); } catch (\Throwable $ignored) {}
                throw $e;
            } finally {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
        $db->exec('CREATE INDEX IF NOT EXISTS idx_artists_name ON artists(name)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_artists_mbid ON artists(mbid)');
    }

    /** Releases may share title and artist (two different "Nervosas"): same rebuild as for artists; ids and links are kept. */
    private static function allowSameTitleReleases(PDO $db): void {
        $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='releases'")->fetchColumn();
        if (preg_match('/UNIQUE\s*\(\s*title\s*,\s*artist_id\s*\)/i', $sql) === 1) {
            $db->exec('PRAGMA foreign_keys = OFF');
            try {
                $db->exec('BEGIN IMMEDIATE');
                $db->exec('CREATE TABLE releases_rebuild (id INTEGER PRIMARY KEY AUTOINCREMENT, mbid TEXT, title TEXT, artist_id INTEGER REFERENCES artists(id), last_error TEXT, looked_up_at INTEGER, mbid_locked INTEGER NOT NULL DEFAULT 0)');
                $db->exec('INSERT INTO releases_rebuild (id, mbid, title, artist_id, last_error, looked_up_at, mbid_locked) SELECT id, mbid, title, artist_id, last_error, looked_up_at, mbid_locked FROM releases');
                $db->exec('DROP TABLE releases');
                $db->exec('ALTER TABLE releases_rebuild RENAME TO releases');
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                try { $db->exec('ROLLBACK'); } catch (\Throwable $ignored) {}
                throw $e;
            } finally {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
        $db->exec('CREATE INDEX IF NOT EXISTS idx_releases_title ON releases(title, artist_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_releases_mbid ON releases(mbid)');
    }

    private static function migrate(PDO $db): void {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    token_hash TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS listens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    listened_at INTEGER NOT NULL,
    artist_name TEXT NOT NULL,
    track_name TEXT NOT NULL,
    release_name TEXT,
    metadata_json TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_listens_user_time ON listens(user_id, listened_at DESC);
CREATE INDEX IF NOT EXISTS idx_listens_user_artist ON listens(user_id, artist_name);
CREATE TABLE IF NOT EXISTS playing_now (
    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    artist_name TEXT NOT NULL,
    track_name TEXT NOT NULL,
    release_name TEXT,
    metadata_json TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS relay_settings (
    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0,
    token_ciphertext TEXT,
    updated_at INTEGER NOT NULL DEFAULT (unixepoch())
);
CREATE TABLE IF NOT EXISTS relay_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    listen_id INTEGER NOT NULL REFERENCES listens(id) ON DELETE CASCADE,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at INTEGER NOT NULL DEFAULT (unixepoch()),
    last_error TEXT,
    created_at INTEGER NOT NULL DEFAULT (unixepoch()),
    sent_at INTEGER,
    UNIQUE(user_id, listen_id)
);
CREATE INDEX IF NOT EXISTS idx_relay_jobs_ready ON relay_jobs(status, available_at);
CREATE TABLE IF NOT EXISTS release_cache (
    release_mbid TEXT PRIMARY KEY,
    release_title TEXT,
    artist_credit TEXT,
    release_date TEXT,
    release_group_mbid TEXT,
    artwork_file TEXT,
    fetched_at INTEGER,
    last_error TEXT,
    labels TEXT,
    labels_attempts INTEGER NOT NULL DEFAULT 0,
    labels_error TEXT
);
CREATE TABLE IF NOT EXISTS release_groups (
    mbid TEXT PRIMARY KEY,
    first_date TEXT,
    primary_type TEXT,
    secondary_types TEXT,
    fetched_at INTEGER,
    attempts INTEGER NOT NULL DEFAULT 0,
    last_error TEXT
);
CREATE TABLE IF NOT EXISTS metadata_jobs (
    release_mbid TEXT PRIMARY KEY,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at INTEGER NOT NULL DEFAULT (unixepoch()),
    last_error TEXT
);
CREATE TABLE IF NOT EXISTS artists (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    mbid TEXT,
    last_error TEXT,
    mbid_locked INTEGER NOT NULL DEFAULT 0,
    credits_manual INTEGER NOT NULL DEFAULT 0,
    credits_off INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS releases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    mbid TEXT,
    title TEXT,
    artist_id INTEGER REFERENCES artists(id)
);
CREATE TABLE IF NOT EXISTS tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    artist_id INTEGER REFERENCES artists(id),
    release_id INTEGER REFERENCES releases(id)
);
CREATE TABLE IF NOT EXISTS merge_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    kind TEXT NOT NULL,
    source_id INTEGER NOT NULL,
    target_id INTEGER NOT NULL,
    created_at INTEGER NOT NULL DEFAULT (unixepoch()),
    UNIQUE(user_id, kind, source_id)
);
CREATE INDEX IF NOT EXISTS idx_merge_rules_target ON merge_rules(user_id, kind, target_id);
CREATE TABLE IF NOT EXISTS artist_release_checks (
    artist_id INTEGER PRIMARY KEY REFERENCES artists(id) ON DELETE CASCADE,
    result TEXT NOT NULL,
    detail TEXT,
    checked_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS artist_candidates (
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    mbid TEXT NOT NULL,
    name TEXT NOT NULL,
    disambiguation TEXT,
    type TEXT,
    country TEXT,
    begin_year TEXT,
    score INTEGER NOT NULL DEFAULT 0,
    rank INTEGER NOT NULL DEFAULT 0,
    fetched_at INTEGER NOT NULL DEFAULT (unixepoch()),
    PRIMARY KEY (artist_id, mbid)
);
CREATE TABLE IF NOT EXISTS release_candidates (
    release_id INTEGER NOT NULL REFERENCES releases(id) ON DELETE CASCADE,
    mbid TEXT NOT NULL,
    title TEXT NOT NULL,
    artist_credit TEXT,
    release_date TEXT,
    country TEXT,
    status TEXT,
    format TEXT,
    track_count INTEGER,
    group_type TEXT,
    score INTEGER NOT NULL DEFAULT 0,
    rank INTEGER NOT NULL DEFAULT 0,
    fetched_at INTEGER NOT NULL DEFAULT (unixepoch()),
    PRIMARY KEY (release_id, mbid)
);
CREATE TABLE IF NOT EXISTS artist_credits (
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    position INTEGER NOT NULL,
    name TEXT NOT NULL,
    join_phrase TEXT NOT NULL DEFAULT '',
    mbid TEXT,
    last_error TEXT,
    PRIMARY KEY (artist_id, position)
);
CREATE TABLE IF NOT EXISTS artist_credit_candidates (
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    position INTEGER NOT NULL,
    mbid TEXT NOT NULL,
    name TEXT NOT NULL,
    disambiguation TEXT,
    type TEXT,
    country TEXT,
    begin_year TEXT,
    score INTEGER NOT NULL DEFAULT 0,
    rank INTEGER NOT NULL DEFAULT 0,
    fetched_at INTEGER NOT NULL DEFAULT (unixepoch()),
    PRIMARY KEY (artist_id, position, mbid)
);
CREATE TABLE IF NOT EXISTS release_lookup_cache (
    artist_key TEXT NOT NULL,
    title_key TEXT NOT NULL,
    mbid TEXT NOT NULL DEFAULT '',
    looked_up_at INTEGER NOT NULL,
    PRIMARY KEY (artist_key, title_key)
);
CREATE TABLE IF NOT EXISTS release_artwork (
    release_id INTEGER PRIMARY KEY REFERENCES releases(id) ON DELETE CASCADE,
    hash TEXT NOT NULL,
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    bytes INTEGER NOT NULL,
    source TEXT NOT NULL DEFAULT 'upload',
    source_url TEXT,
    user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
    updated_at INTEGER NOT NULL DEFAULT (unixepoch())
);
CREATE TABLE IF NOT EXISTS user_names (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    kind TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    updated_at INTEGER NOT NULL DEFAULT (unixepoch()),
    PRIMARY KEY (user_id, kind, entity_id)
);
CREATE TABLE IF NOT EXISTS user_various_releases (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    release_id INTEGER NOT NULL REFERENCES releases(id) ON DELETE CASCADE,
    created_at INTEGER NOT NULL DEFAULT (unixepoch()),
    PRIMARY KEY (user_id, release_id)
);
CREATE TABLE IF NOT EXISTS user_release_artists (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    release_id INTEGER NOT NULL REFERENCES releases(id) ON DELETE CASCADE,
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    position INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, release_id, artist_id)
);
CREATE TABLE IF NOT EXISTS user_track_artists (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    track_id INTEGER NOT NULL REFERENCES tracks(id) ON DELETE CASCADE,
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    position INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, track_id, artist_id)
);
CREATE TABLE IF NOT EXISTS user_artist_defaults (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    artist_id INTEGER NOT NULL REFERENCES artists(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, name)
);
CREATE TABLE IF NOT EXISTS user_release_defaults (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    artist_id INTEGER NOT NULL DEFAULT 0,
    title TEXT NOT NULL,
    release_id INTEGER NOT NULL REFERENCES releases(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, artist_id, title)
);
SQL);
        $columns = $db->query("PRAGMA table_info(listens)")->fetchAll();
        // The names copied onto listens (what lists show and the search reads) carry no invisible characters: zero-width spaces and
        // joiners, word joiner, BOM ("1927\u{200B}-\u{200B}1952"), so a typed "1927-1952" finds them. The shared rows and the scrobbled
        // names (metadata_json) keep them. Triggers clean every write; the listens stored before are cleaned once, here.
        if ($db->query("SELECT 1 FROM sqlite_master WHERE type='trigger' AND name='listens_visible_names_ins'")->fetchColumn() === false) {
            $cps = [8203, 8204, 8205, 8288, 65279];
            $strip = static function (string $c) use ($cps): string { foreach ($cps as $cp) $c = "REPLACE($c, char($cp), '')"; return $c; };
            $has = static fn(string $c): string => '(' . implode(' OR ', array_map(static fn(int $cp): string => "instr($c, char($cp)) > 0", $cps)) . ')';
            $when = static fn(string $p): string => $has($p . 'artist_name') . ' OR ' . $has($p . 'release_name') . ' OR ' . $has($p . 'track_name');
            $set = 'artist_name = ' . $strip('artist_name') . ', release_name = ' . $strip('release_name') . ', track_name = ' . $strip('track_name');
            $db->exec('BEGIN IMMEDIATE');
            try {
                $db->exec("UPDATE listens SET $set WHERE " . $when(''));
                $db->exec("CREATE TRIGGER listens_visible_names_ins AFTER INSERT ON listens WHEN " . $when('NEW.') . " BEGIN UPDATE listens SET $set WHERE id = NEW.id; END");
                $db->exec("CREATE TRIGGER listens_visible_names_upd AFTER UPDATE OF artist_name, release_name, track_name ON listens WHEN " . $when('NEW.') . " BEGIN UPDATE listens SET $set WHERE id = NEW.id; END");
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');
                throw $e;
            }
        }
        // Release matches keep their release group, so the review page can show the group's cover when the release has none.
        if (!in_array('group_mbid', array_column($db->query('PRAGMA table_info(release_candidates)')->fetchAll(), 'name'), true)) {
            $db->exec("ALTER TABLE release_candidates ADD COLUMN group_mbid TEXT NOT NULL DEFAULT ''");
        }
        // The labels of a release, as MusicBrainz lists them: JSON [{name, mbid}], '[]' when it lists none, NULL when not fetched yet.
        // labels_attempts / labels_error: unused; kept so that no database needs a change.
        $cacheCols = array_column($db->query('PRAGMA table_info(release_cache)')->fetchAll(), 'name');
        if (!in_array('labels', $cacheCols, true)) $db->exec('ALTER TABLE release_cache ADD COLUMN labels TEXT');
        if (!in_array('labels_attempts', $cacheCols, true)) $db->exec('ALTER TABLE release_cache ADD COLUMN labels_attempts INTEGER NOT NULL DEFAULT 0');
        if (!in_array('labels_error', $cacheCols, true)) $db->exec('ALTER TABLE release_cache ADD COLUMN labels_error TEXT');
        \App\Services\Labels::migrate($db);   // labels and release_labels: the label pages
        $columns = $db->query("PRAGMA table_info(users)")->fetchAll();
        $names = array_column($columns, 'name');
        if (!in_array('email', $names, true)) $db->exec("ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT ''");
        if (!in_array('password_hash', $names, true)) $db->exec("ALTER TABLE users ADD COLUMN password_hash TEXT NOT NULL DEFAULT ''");
        // Profiles (/u/<username>) are public unless the owner turns it off in Settings.
        if (!in_array('public', $names, true)) $db->exec("ALTER TABLE users ADD COLUMN public INTEGER NOT NULL DEFAULT 1");
        // Theme overrides (Settings › Theme): JSON of CSS variable => value, only what differs from app.css.
        if (!in_array('theme', $names, true)) $db->exec("ALTER TABLE users ADD COLUMN theme TEXT NOT NULL DEFAULT ''");
        // Language of the pages (Settings › Account): a code of App\I18n::codes() (a file of app/lang/), '' = the browser's.
        if (!in_array('language', $names, true)) $db->exec("ALTER TABLE users ADD COLUMN language TEXT NOT NULL DEFAULT ''");
        // Former usernames, so links to /u/<old name> keep working after a rename (an account that takes the name later wins).
        $db->exec("CREATE TABLE IF NOT EXISTS username_history (old_username TEXT PRIMARY KEY COLLATE NOCASE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, changed_at INTEGER NOT NULL)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email ON users(email) WHERE email <> ''");
        // Usernames are unique whatever their case ("Dams" and "dams" are the same account, as in the /u/<name> URLs). Created only
        // when no two existing accounts differ by case alone; the app checks it anyway (username_taken()).
        $dupes = (int)$db->query("SELECT COUNT(*) FROM (SELECT 1 FROM users GROUP BY username COLLATE NOCASE HAVING COUNT(*) > 1)")->fetchColumn();
        if ($dupes === 0) $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_username_nocase ON users(username COLLATE NOCASE)");
        $acols = $db->query("PRAGMA table_info(artists)")->fetchAll();
        $anames = array_column($acols, 'name');
        if (!in_array('mbid', $anames, true)) $db->exec("ALTER TABLE artists ADD COLUMN mbid TEXT");
        if (!in_array('last_error', $anames, true)) $db->exec("ALTER TABLE artists ADD COLUMN last_error TEXT");
        if (!in_array('mbid_locked', $anames, true)) $db->exec("ALTER TABLE artists ADD COLUMN mbid_locked INTEGER NOT NULL DEFAULT 0");
        if (!in_array('credits_manual', $anames, true)) $db->exec("ALTER TABLE artists ADD COLUMN credits_manual INTEGER NOT NULL DEFAULT 0");
        if (!in_array('credits_off', $anames, true)) $db->exec("ALTER TABLE artists ADD COLUMN credits_off INTEGER NOT NULL DEFAULT 0");
        $creditCols = array_column($db->query("PRAGMA table_info(artist_credits)")->fetchAll(), 'name');
        if (!in_array('locked', $creditCols, true)) $db->exec("ALTER TABLE artist_credits ADD COLUMN locked INTEGER NOT NULL DEFAULT 0");
        self::allowSameNameArtists($db);   // older databases: artists.name was UNIQUE
        // After the rebuild above. Set once the Unmatched artists job has tried an artist.
        if (!in_array('deep_looked_up_at', array_column($db->query("PRAGMA table_info(artists)")->fetchAll(), 'name'), true)) {
            $db->exec("ALTER TABLE artists ADD COLUMN deep_looked_up_at INTEGER");
        }
        $lcols = $db->query("PRAGMA table_info(listens)")->fetchAll();
        $lnames = array_column($lcols, 'name');
        if (!in_array('artist_id', $lnames, true)) $db->exec("ALTER TABLE listens ADD COLUMN artist_id INTEGER");
        if (!in_array('release_id', $lnames, true)) $db->exec("ALTER TABLE listens ADD COLUMN release_id INTEGER");
        if (!in_array('track_id', $lnames, true)) $db->exec("ALTER TABLE listens ADD COLUMN track_id INTEGER");
        $rcols = $db->query("PRAGMA table_info(releases)")->fetchAll();
        $rnames = array_column($rcols, 'name');
        if (!in_array('last_error', $rnames, true)) $db->exec("ALTER TABLE releases ADD COLUMN last_error TEXT");
        if (!in_array('looked_up_at', $rnames, true)) $db->exec("ALTER TABLE releases ADD COLUMN looked_up_at INTEGER");
        if (!in_array('mbid_locked', $rnames, true)) $db->exec("ALTER TABLE releases ADD COLUMN mbid_locked INTEGER NOT NULL DEFAULT 0");
        self::allowSameTitleReleases($db);   // older databases: UNIQUE(title, artist_id)
        // After the rebuild above, which only knows the older columns. Set once the Unmatched releases job has tried a release.
        if (!in_array('deep_looked_up_at', array_column($db->query("PRAGMA table_info(releases)")->fetchAll(), 'name'), true)) {
            $db->exec("ALTER TABLE releases ADD COLUMN deep_looked_up_at INTEGER");
        }
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_release ON listens(release_id)');
        // Per-user lookups by artist / release / track (artwork, merges, detail pages) would otherwise scan every listen.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_release ON listens(user_id, release_id, listened_at DESC)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_artist_id ON listens(user_id, artist_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_track ON listens(user_id, track_id)');
        // Covering index for "the most played release of an artist" (artist covers on the lists): answered without reading listen rows.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_artistname_release ON listens(user_id, artist_name, release_id, listened_at)');
        // Covering index for the listen search (LIKE '%…%' reads every listen of the user): the search reads this index, newest
        // first, and never the listen rows with their metadata, which are several times larger.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_search ON listens(user_id, listened_at DESC, id DESC, artist_name, track_name, release_name, track_id, release_id)');
        $db->exec('CREATE TABLE IF NOT EXISTS app_settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        // Review queue (Settings › Metadata): items a reviewer skipped go to the end of the queue, oldest skip first.
        $db->exec('CREATE TABLE IF NOT EXISTS review_skips (user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, kind TEXT NOT NULL, item_id INTEGER NOT NULL, skipped_at INTEGER NOT NULL, PRIMARY KEY (user_id, kind, item_id))');
        // Undo a merge (Settings › Merges): what a merge changed besides listens and rules, so undoing it can put that back too.
        $db->exec('CREATE TABLE IF NOT EXISTS merge_log (user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, kind TEXT NOT NULL, source_id INTEGER NOT NULL, target_id INTEGER NOT NULL, created_at INTEGER NOT NULL, data TEXT NOT NULL, PRIMARY KEY (user_id, kind, source_id))');
        // Discovery: "did this user hear this artist / track before this date?" must be a single index seek.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_artist_time ON listens(user_id, artist_id, listened_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_user_track_time ON listens(user_id, track_id, listened_at)');
        // Deleting listens asks "does ANY account still use this track / release / artist?": those checks must be index seeks.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_track ON listens(track_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listens_artist ON listens(artist_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_tracks_release ON tracks(release_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_tracks_artist ON tracks(artist_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_releases_artist ON releases(artist_id)');
        // Incoming listens find a name the library has in another case (Library::resolve): seeks, not scans.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_artists_name_nocase ON artists(name COLLATE NOCASE)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_releases_artist_title_nocase ON releases(artist_id, title COLLATE NOCASE)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_tracks_artist_name_nocase ON tracks(artist_id, name COLLATE NOCASE)');
        // History imports (Settings › Data): one row per finished import, so the page can say when each source was last imported.
        $db->exec('CREATE TABLE IF NOT EXISTS history_imports (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, source TEXT NOT NULL, files TEXT NOT NULL, imported INTEGER NOT NULL, duplicates INTEGER NOT NULL, ignored INTEGER NOT NULL, created_at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_history_imports_user ON history_imports(user_id, source, created_at)');
        // Failed sign-ins per username and per IP (App\Services\LoginThrottle), kept one day.
        $db->exec('CREATE TABLE IF NOT EXISTS login_failures (key TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_login_failures_key ON login_failures(key, at)');
        // Deleted listens: their time and title only, so that an import does not bring back what the user deleted (see HistoryImport).
        $db->exec('CREATE TABLE IF NOT EXISTS deleted_listens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, listened_at INTEGER NOT NULL, track_name TEXT NOT NULL, scrobbled_track_name TEXT, deleted_at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_deleted_listens_user ON deleted_listens(user_id, listened_at)');
        // Listens moved by hand to another release (App\Services\ListenMoves): one row per move, and where each listen was before,
        // so the move can be undone (Settings › Merges) and undoing a merge leaves those listens where the user put them.
        $db->exec('CREATE TABLE IF NOT EXISTS listen_moves (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, release_id INTEGER NOT NULL, created_at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listen_moves_user ON listen_moves(user_id, created_at)');
        $db->exec('CREATE TABLE IF NOT EXISTS listen_move_items (move_id INTEGER NOT NULL REFERENCES listen_moves(id) ON DELETE CASCADE, listen_id INTEGER NOT NULL REFERENCES listens(id) ON DELETE CASCADE, release_id INTEGER, release_title TEXT, track_id INTEGER, PRIMARY KEY (move_id, listen_id))');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_listen_move_items_listen ON listen_move_items(listen_id)');
        // Artist pictures added by hand (App\Services\ArtistImages, the gallery): several per artist, shared by every account; each
        // account picks the one its profile shows (picture_id 0: the Deezer picture). The artist id is not a foreign key: a merged
        // artist keeps its row, and its pictures show on the artist it was merged into.
        $db->exec('CREATE TABLE IF NOT EXISTS artist_pictures (id INTEGER PRIMARY KEY AUTOINCREMENT, artist_id INTEGER NOT NULL, file TEXT NOT NULL UNIQUE, source TEXT NOT NULL, user_id INTEGER REFERENCES users(id) ON DELETE SET NULL, width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_artist_pictures_artist ON artist_pictures(artist_id)');
        $db->exec('CREATE TABLE IF NOT EXISTS artist_picture_picks (user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, artist_id INTEGER NOT NULL, picture_id INTEGER NOT NULL, PRIMARY KEY (user_id, artist_id))');
        // A picture from Wikimedia Commons keeps its credit (JSON: author, licence, links), shown with it as the licence asks.
        if (!in_array('credit', array_column($db->query('PRAGMA table_info(artist_pictures)')->fetchAll(), 'name'), true)) {
            $db->exec('ALTER TABLE artist_pictures ADD COLUMN credit TEXT');
        }
        // The Commons pictures job (see artist_commons_run_batch): one row per artist looked at, for the MBID it was looked up with
        // (a new MBID is looked up again), with the Commons file found, or none.
        $db->exec('CREATE TABLE IF NOT EXISTS artist_commons (artist_id INTEGER PRIMARY KEY, mbid TEXT NOT NULL, checked_at INTEGER, attempts INTEGER NOT NULL DEFAULT 0, error TEXT, file TEXT)');
        // Release MBIDs MusicBrainz has no release for (HTTP 404): scrobbles that carry one are read without it (Library::dropReleaseMbid).
        $db->exec('CREATE TABLE IF NOT EXISTS dead_release_mbids (mbid TEXT PRIMARY KEY, found_at INTEGER NOT NULL)');
        // Once: the fetches that had already failed that way drop their MBID too, so their releases are looked up by title.
        if ($db->query("SELECT 1 FROM app_settings WHERE name = 'dead_release_mbids'")->fetchColumn() === false) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $dead = $db->query("SELECT release_mbid FROM metadata_jobs WHERE status = 'failed' AND last_error LIKE 'MusicBrainz HTTP 404%'")->fetchAll(PDO::FETCH_COLUMN);
                $releases = 0;
                foreach ($dead as $mbid) $releases += \App\Services\Library::dropReleaseMbid($db, (string)$mbid);
                $db->prepare("INSERT INTO app_settings (name, value) VALUES ('dead_release_mbids', ?)")->execute([json_encode(['at' => time(), 'mbids' => count($dead), 'releases' => $releases])]);
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');   // nothing is half done: tried again on the next request
                error_log('Earlog: dropping the release MBIDs MusicBrainz does not have failed: ' . $e->getMessage());
            }
        }
        // Edit artists moves the listens (App\Services\ArtistEdits). The edits saved before that are converted once: lists of two
        // or more artists become one credited artist ("A & B"), and the listens of every edited release and track follow.
        if ($db->query("SELECT 1 FROM app_settings WHERE name = 'artist_edits_listens'")->fetchColumn() === false) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $done = [];
                foreach ($db->query('SELECT user_id FROM user_release_artists UNION SELECT user_id FROM user_track_artists')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                    $done[(int)$uid] = \App\Services\ArtistEdits::convert($db, (int)$uid);
                }
                $db->prepare("INSERT INTO app_settings (name, value) VALUES ('artist_edits_listens', ?)")->execute([json_encode(['at' => time(), 'users' => $done])]);
                $db->exec('COMMIT');
                \App\Services\ResultCache::bump();   // the saved pages counted those listens for their former artists
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');   // nothing is half done: tried again on the next request
                error_log('Earlog: converting the artist edits failed: ' . $e->getMessage());
            }
        }
        // A release MusicBrainz credits to a combination ("A & B") counts the listens of its members for it (ArtistEdits, rule 3):
        // once for the listens already there; later ones follow on their own.
        if ($db->query("SELECT 1 FROM app_settings WHERE name = 'artist_edits_release_credits'")->fetchColumn() === false) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $done = [];
                foreach ($db->query('SELECT DISTINCT user_id FROM listens')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                    $done[(int)$uid] = \App\Services\ArtistEdits::sync($db, (int)$uid);
                }
                $db->prepare("INSERT INTO app_settings (name, value) VALUES ('artist_edits_release_credits', ?)")->execute([json_encode(['at' => time(), 'listens' => $done])]);
                $db->exec('COMMIT');
                \App\Services\ResultCache::bump();
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');   // nothing is half done: tried again on the next request
                error_log('Earlog: applying the release credits failed: ' . $e->getMessage());
            }
        }
    }
}
