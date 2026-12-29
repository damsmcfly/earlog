<?php
declare(strict_types=1);

namespace App;

use Throwable;

/**
 * Covers, artist pictures, their records (JSON) and label logos are spread over subfolders named after the first two characters
 * of the file name: artwork/6f/6f0c….jpg, artist-images/meta/a3/a3….json. A folder then holds a few hundred files instead of tens
 * of thousands, so FTP clients can list it (some hosts stop listing a folder after a few thousand entries) and copies of the
 * storage folder are complete.
 *
 * Files from before this layout sit directly in their folder: every read looks in the subfolder first, then in the folder itself,
 * and the background work moves them to their subfolders a few hundred at a time (migrate()), so nothing has to be done by hand
 * and no page waits for it. New files always go to their subfolder.
 */
final class Shards
{
    /**
     * The folders (under storage/) whose files are spread out, and which of their files: other files there (index.json, state.json,
     * locks, .gitkeep) stay where they are.
     */
    public const FOLDERS = [
        'artwork' => '/^[a-f0-9-]{36}\.(jpg|png|webp)$/',
        'artwork/full' => '/^[a-f0-9-]{36}\.(jpg|png|webp|none)$/',
        'artwork/custom' => '/^\d+-[a-f0-9]+(-\d+)?\.jpg$/',
        'artist-images' => '/^[a-f0-9]{16}(-250)?\.jpg$/',
        'artist-images/meta' => '/^[a-f0-9]{16}\.json$/',
        'artist-images/gallery' => '/^\d+-[a-f0-9]{12}(-250)?\.jpg$/',
        'label-logos' => '/^\d+-[a-f0-9]+\.png$/',
    ];

    /** The subfolder of a file name: its first two characters ("6f0c….jpg" → "6f", "7-a1….jpg" → "7-"). */
    public static function sub(string $name): string
    {
        return strtolower(substr($name, 0, 2));
    }

    /**
     * The file $name of folder $dir, wherever it is: in its subfolder, else directly in $dir (not moved yet). When it is in neither,
     * the path in its subfolder, where a new file goes; with $create, that subfolder is made. To write, call with $create and write
     * to the path returned: a file not moved yet is then replaced where it is, and moved later.
     */
    public static function file(string $dir, string $name, bool $create = false): string
    {
        $sharded = $dir . '/' . self::sub($name) . '/' . $name;
        if (is_file($sharded)) {
            return $sharded;
        }
        $flat = $dir . '/' . $name;
        if (is_file($flat)) {
            return $flat;
        }
        if ($create && !is_dir(dirname($sharded))) {
            @mkdir(dirname($sharded), 0750, true);
        }
        return $sharded;   // also when the file was moved between the two looks above: it is there now
    }

    /** The existing file $name of folder $dir, or null. */
    public static function find(string $dir, string $name): ?string
    {
        $path = self::file($dir, $name);
        return is_file($path) ? $path : null;
    }

    /** Deletes the file $name of folder $dir, moved or not. Whether there was one. */
    public static function delete(string $dir, string $name): bool
    {
        $had = false;
        foreach ([$dir . '/' . self::sub($name) . '/' . $name, $dir . '/' . $name] as $path) {
            if (is_file($path)) {
                $had = @unlink($path) || $had;
            }
        }
        return $had;
    }

    /**
     * Every file of folder $dir matching $pattern (a regular expression on the file name), moved or not: name => path. For the rare
     * full listings (the artist picture records, when their index is rebuilt).
     *
     * @return array<string, string>
     */
    public static function all(string $dir, string $pattern): array
    {
        $out = [];
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                foreach (@scandir($path) ?: [] as $f) {
                    if (preg_match($pattern, $f) === 1) {
                        $out[$f] = $path . '/' . $f;
                    }
                }
            } elseif (preg_match($pattern, $entry) === 1 && !isset($out[$entry])) {
                $out[$entry] = $path;
            }
        }
        return $out;
    }

    private static function stateFile(): string
    {
        return Config::storage() . '/shards.json';
    }

    /**
     * The folders found with nothing left to move, at most a day ago. After a day they are looked at again (a quick listing of a
     * few hundred subfolders): files copied in later the old way, from an old backup for example, are then moved too.
     *
     * @return list<string>
     */
    private static function doneFolders(): array
    {
        $s = json_decode((string)@file_get_contents(self::stateFile()), true);
        if (!is_array($s) || (int)($s['at'] ?? 0) < time() - 86400) {
            return [];
        }
        return array_values(array_intersect(array_keys(self::FOLDERS), (array)($s['done'] ?? [])));
    }

    /** Whether every folder is laid out in subfolders (nothing left to move, as last seen). */
    public static function done(): bool
    {
        return count(self::doneFolders()) === count(self::FOLDERS);
    }

    /**
     * Moves files not in their subfolder yet, for at most $seconds or $max files; a folder with nothing left to move is noted in
     * storage/shards.json and not looked at again. Runs under a lock (a second caller returns at once). Returns the files moved.
     * A failure is logged and left for the next run: the files stay readable where they are.
     */
    public static function migrate(float $seconds = 2.0, int $max = 500): int
    {
        if (self::done()) {
            return 0;
        }
        $lock = @fopen(Config::storage() . '/shards.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }
            return 0;
        }
        $moved = 0;
        $until = microtime(true) + $seconds;
        try {
            $done = self::doneFolders();
            $at = $done === [] ? time() : (int)(json_decode((string)@file_get_contents(self::stateFile()), true)['at'] ?? time());
            foreach (self::FOLDERS as $folder => $pattern) {
                if (in_array($folder, $done, true)) {
                    continue;
                }
                $dir = Config::storage() . '/' . $folder;
                $left = false;
                $h = is_dir($dir) ? @opendir($dir) : false;
                if ($h !== false) {
                    while (($f = readdir($h)) !== false) {
                        if (preg_match($pattern, $f) !== 1 || !is_file($dir . '/' . $f)) {
                            continue;
                        }
                        if ($moved >= $max || microtime(true) >= $until) {
                            $left = true;
                            break;
                        }
                        $sub = $dir . '/' . self::sub($f);
                        if ((is_dir($sub) || @mkdir($sub, 0750, true)) && @rename($dir . '/' . $f, $sub . '/' . $f)) {
                            $moved++;
                        } else {
                            $left = true;   // tried again next time
                        }
                    }
                    closedir($h);
                }
                if ($left) {
                    break;
                }
                $done[] = $folder;   // nothing (more) to move here
                @file_put_contents(self::stateFile(), json_encode(['done' => array_values(array_unique($done)), 'at' => $at]), LOCK_EX);
            }
        } catch (Throwable $e) {
            error_log('Earlog: moving files into subfolders: ' . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $moved;
    }
}
