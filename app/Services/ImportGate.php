<?php
declare(strict_types=1);

namespace App\Services;

use App\Config;

/**
 * An import has priority over the background jobs. While one runs (HistoryImport, AccountImport), it holds storage/import.lock;
 * the lookup workers, the automatic step after a scrobble and the job buttons of Settings see it (busy()) and stop or wait,
 * instead of writing to the database in between and making the import fail with "database is locked". Scrobbles are still
 * accepted meanwhile: their writes are short, and the import waits for them.
 */
final class ImportGate
{
    /** @var resource|null */
    private static $handle = null;

    private static function file(): string
    {
        return Config::storage() . '/import.lock';
    }

    /** Marks an import as running, until release() or the end of the request. A second import waits for the first. */
    public static function hold(): void
    {
        if (self::$handle !== null) {
            return;
        }
        $fh = @fopen(self::file(), 'c');
        if ($fh !== false && flock($fh, LOCK_EX)) {
            self::$handle = $fh;
        }
    }

    public static function release(): void
    {
        if (self::$handle === null) {
            return;
        }
        flock(self::$handle, LOCK_UN);
        fclose(self::$handle);
        self::$handle = null;
    }

    /** Whether an import is running in another request or process. */
    public static function busy(): bool
    {
        if (self::$handle !== null) {
            return false;   // this request is the import
        }
        $fh = @fopen(self::file(), 'c');
        if ($fh === false) {
            return false;
        }
        $free = flock($fh, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }
}
