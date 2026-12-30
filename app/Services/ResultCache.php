<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Keeps the computed result of an expensive read-only page (timeline, overviews) until the data changes.
 *
 * A result is reused only while a "data version" is unchanged: the account's listens (count and last id), the covers fetched so far,
 * a revision number bumped after every change a person makes (every POST except the background worker batches: names, merges,
 * artist lists, deletions, settings...), the artist-image job state, and today's date (periods that end "now"). The background
 * metadata job's own writes do not invalidate anything, except a newly fetched cover. Files are in storage/cache/ (the 150 used last are kept) and can be
 * deleted at any time (for example after changing listens directly in the database).
 */
final class ResultCache
{
    private const KEEP = 150;   // files kept in the cache directory

    /** Work queued for after the answer has been sent (see later()). */
    private static array $later = [];

    /**
     * @template T
     * @param callable():T $compute
     * @param bool $stale Serve the saved result even when only new scrobbles or covers arrived since, and build it again once the
     *        answer has left (where the server allows it: PHP-FPM, LiteSpeed; elsewhere a result older than 10 minutes is built
     *        at once). A change a person makes (the revision) always ends it.
     * @param int|null $until For a result that only reads listens before this time (a past year, month or day): only the listens
     *        before it count in the data version, so new scrobbles keep it. Everything else still ends it as usual: a change a person
     *        makes (names, MBIDs, merges, artist lists, deletions: the revision), an import of older listens, a new cover, the date.
     * @return T
     */
    public static function remember(PDO $db, int $uid, string $key, callable $compute, ?int $maxAge = null, bool $stale = false, ?int $until = null)
    {
        if (Profile::cold()) {
            return $compute();   // ?profile=cold measures the real work, not the cache
        }
        try {
            $dir = \App\Config::storage() . '/cache';
            // A page in another language is another entry, made again when its translation file changes (English keeps the key it
            // always had).
            $lang = \App\I18n::lang();
            $file = $dir . '/' . sha1($uid . '|' . $key . ($lang !== 'en' ? '|' . $lang . '@' . \App\I18n::revision() : '')) . '.cache';
            $rev = 'rev' . self::revision();
            // With $maxAge the result is kept up to that many seconds even when new scrobbles or covers arrive; only a change a person
            // makes (the revision) or the age ends it early.
            $version = $maxAge !== null ? $rev : self::version($db, $uid, false, $until);
            if (is_file($file)) {
                $data = @unserialize((string)@file_get_contents($file), ['allowed_classes' => false]);
                if (is_array($data) && array_key_exists('value', $data)) {
                    if (($data['version'] ?? null) === $version && ($maxAge === null || time() - (int)($data['at'] ?? 0) < $maxAge)) {
                        self::touch($file);
                        return $data['value'];
                    }
                    if ($stale && ($data['rev'] ?? null) === $rev) {
                        if (self::canDefer()) {
                            self::later(static fn() => self::store($db, $uid, $file, $compute, $maxAge, $dir, null, null, $until));
                            return $data['value'];
                        }
                        if (time() - (int)($data['at'] ?? 0) < 600) {
                            self::touch($file);
                            return $data['value'];
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            return $compute();
        }

        return self::store($db, $uid, $file, $compute, $maxAge, $dir, $version, $rev, $until);
    }

    /** Computes a result and saves it, unless the data changed while computing (then it is returned but not kept). */
    private static function store(PDO $db, int $uid, string $file, callable $compute, ?int $maxAge, string $dir, ?string $version = null, ?string $rev = null, ?int $until = null)
    {
        if ($version === null) {   // a background refresh: the versions are those seen now
            $rev = 'rev' . self::revision();
            $version = $maxAge !== null ? $rev : self::version($db, $uid, true, $until);
        }
        $value = $compute();

        try {
            if (($maxAge !== null ? 'rev' . self::revision() : self::version($db, $uid, true, $until)) === $version) {
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                $tmp = $file . '.' . getmypid() . '.tmp';
                if (@file_put_contents($tmp, serialize(['version' => $version, 'rev' => $rev, 'at' => time(), 'value' => $value]), LOCK_EX) !== false) {
                    @rename($tmp, $file);
                }
                self::prune($dir);
            }
        } catch (Throwable $e) {
            // caching is best effort
        }

        return $value;
    }

    /** Whether this server can send the answer and keep working afterwards (needed by later()). */
    public static function canDefer(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /**
     * Runs $job once the answer has been sent and the session released. Only one request at a time does such work: if another
     * is busy, this one's jobs are dropped (the saved results stay as they are; a later visit asks again).
     */
    public static function later(callable $job): void
    {
        if (!self::canDefer()) {
            return;
        }
        if (self::$later === []) {
            register_shutdown_function([self::class, 'runLater']);
        }
        self::$later[] = $job;
    }

    /** @internal shutdown function of later() */
    public static function runLater(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // the next page of the same session must not wait for this one
        }
        $sent = function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();
        if (!$sent) {
            return;
        }
        ignore_user_abort(true);
        @set_time_limit(300);
        $dir = \App\Config::storage() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($dir . '/later.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;   // another request is already working
        }
        self::$versions = [];   // the data may have changed since the page was built
        try {
            while (($job = array_shift(self::$later)) !== null) {
                try {
                    $job();
                } catch (Throwable $e) {
                    // best effort: the next visit builds it
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @var array<string, string> version() of each account (and $until), read once per request (a page asks for several results) */
    private static array $versions = [];

    private static function version(PDO $db, int $uid, bool $fresh = false, ?int $until = null): string
    {
        $k = $uid . '|' . ($until ?? '');
        if (!$fresh && isset(self::$versions[$k])) {
            return self::$versions[$k];
        }
        return self::$versions[$k] = self::readVersion($db, $uid, $until);
    }

    private static function readVersion(PDO $db, int $uid, ?int $until = null): string
    {
        $parts = [];
        if ($until === null) {
            $q = $db->prepare('SELECT COUNT(*), MAX(id) FROM listens WHERE user_id = ?');
            $q->execute([$uid]);
        } else {   // only the listens before $until (the (user_id, listened_at) index): new scrobbles leave it as it is
            $q = $db->prepare('SELECT COUNT(*), MAX(id) FROM listens WHERE user_id = ? AND listened_at < ?');
            $q->execute([$uid, $until]);
        }
        $parts[] = ($until !== null ? 'to' . $until . ':' : '') . implode(':', $q->fetch(PDO::FETCH_NUM) ?: []);
        // Covers that were fetched meanwhile (the background metadata job): only a NEW cover changes this, not every job write.
        $parts[] = (int)$db->query("SELECT COUNT(*) FROM release_cache WHERE artwork_file IS NOT NULL AND artwork_file <> ''")->fetchColumn();
        $parts[] = implode(':', $db->query('SELECT COUNT(*), COALESCE(MAX(updated_at), 0) FROM release_artwork')->fetch(PDO::FETCH_NUM) ?: []);
        $parts[] = 'rev' . self::revision();
        $state = \App\Config::storage() . '/artist-images/state.json';
        clearstatcache(true, $state);
        $parts[] = is_file($state) ? (string)filemtime($state) : '-';
        $parts[] = date('Y-m-d');

        return implode('|', $parts);
    }

    private static function revisionFile(): string
    {
        return \App\Config::storage() . '/cache/revision';
    }

    public static function revision(): string
    {
        $f = self::revisionFile();
        clearstatcache(true, $f);

        return is_file($f) ? trim((string)@file_get_contents($f)) : '0';
    }

    /**
     * Called after every change a person makes (every POST except the background worker batches): names, merges, artist lists,
     * settings, deletions... They are not all visible in the listen count, so they are counted by this revision instead. The
     * background metadata job does NOT bump it (it would make every cached page look outdated while it runs); the covers it
     * fetches are noticed through release_cache, see version().
     */
    public static function bump(): void
    {
        $dir = \App\Config::storage() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents(self::revisionFile(), (string)hrtime(true), LOCK_EX);
    }

    /**
     * Marks a result as just used, so prune() keeps the results read often (a page visited every day but rarely rebuilt) rather than
     * only the ones written last. At most once every 5 minutes per file. The age of a result is its own 'at', not this date.
     */
    private static function touch(string $file): void
    {
        if (time() - (int)@filemtime($file) > 300) {
            @touch($file);
        }
    }

    private static function prune(string $dir): void
    {
        $files = glob($dir . '/*.cache') ?: [];
        if (count($files) <= self::KEEP) {
            return;
        }
        usort($files, static fn(string $a, string $b): int => (int)@filemtime($a) <=> (int)@filemtime($b));
        foreach (array_slice($files, 0, count($files) - self::KEEP) as $f) {
            @unlink($f);
        }
    }
}
