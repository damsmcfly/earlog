<?php
declare(strict_types=1);

namespace App;

/** Environment settings (EARLOG_<NAME>), the version and the database path. */
final class Config {
    /** The Earlog version (semantic versioning), shown in the sidebar and by /health. */
    public const VERSION = '1.2.0';

    /** Settings read from config.ini at the project root (see config.example.ini), loaded once. */
    private static ?array $file = null;

    /** The value of EARLOG_<name>, or false when it is not set. In this order: the environment; the server variables
     *  (SetEnv in an .htaccess file reaches PHP that way on FastCGI hosts, with a REDIRECT_ prefix after a rewrite);
     *  config.ini at the project root, for hosts where neither can be set. */
    public static function env(string $name): string|false {
        $key = 'EARLOG_' . $name;
        $value = getenv($key);
        if ($value !== false) return $value;
        foreach ([$key, 'REDIRECT_' . $key] as $k) {
            if (isset($_SERVER[$k]) && is_string($_SERVER[$k])) return $_SERVER[$k];
        }
        if (self::$file === null) {
            $path = dirname(__DIR__) . '/config.ini';
            $read = is_file($path) ? @parse_ini_file($path, false, INI_SCANNER_RAW) : [];
            self::$file = is_array($read) ? $read : [];
        }
        $value = self::$file[$key] ?? false;
        return is_string($value) ? trim($value) : false;
    }

    /** Where Earlog's source code is: EARLOG_SOURCE_URL if set, else the project's repository. Linked in the sidebar, next to the
     *  version (the AGPL asks that people using a copy over the network can get its source: a changed copy links to its own). */
    public static function sourceUrl(): string {
        $set = self::env('SOURCE_URL');
        return $set !== false && preg_match('#^https?://#i', $set) === 1 ? $set : 'https://github.com/damsmcfly/earlog';
    }

    /** The address people reach this server at (EARLOG_PUBLIC_URL, such as https://music.example.com), without a final /, or null
     *  when it is not set: the API's links then start with the address it was called at. */
    public static function publicUrl(): ?string {
        $set = self::env('PUBLIC_URL');
        return $set !== false && preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~i', trim($set)) === 1 ? rtrim(trim($set), '/') : null;
    }

    /** The folder of everything the server writes (database, covers, pictures, caches, exports, backups): EARLOG_STORAGE if set, else storage/. */
    public static function storage(): string {
        $set = self::env('STORAGE');
        return $set !== false && $set !== '' ? rtrim($set, '/\\') : dirname(__DIR__) . '/storage';
    }

    /** SQLite file: EARLOG_DB if set, else storage/earlog.sqlite. */
    public static function dbPath(string $storageDir): string {
        $set = self::env('DB');
        return $set !== false && $set !== '' ? $set : $storageDir . '/earlog.sqlite';
    }
}
