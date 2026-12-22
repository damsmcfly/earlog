<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

/** Per-user display names for artists, releases and tracks. Shared rows are never modified. */
final class UserNames
{
    private const SHARED = ['artist' => ['artists', 'name'], 'release' => ['releases', 'title'], 'track' => ['tracks', 'name']];
    private const LISTENS = ['artist' => ['artist_id', 'artist_name'], 'release' => ['release_id', 'release_name'], 'track' => ['track_id', 'track_name']];

    private static array $cache = [];

    /** @return array<string,array<int,string>> kind => entity id => custom name */
    public static function all(PDO $db, int $uid): array
    {
        if (!isset(self::$cache[$uid])) {
            $q = $db->prepare('SELECT kind, entity_id, name FROM user_names WHERE user_id = ?');
            $q->execute([$uid]);
            $map = [];
            foreach ($q->fetchAll() as $r) {
                $map[$r['kind']][(int)$r['entity_id']] = (string)$r['name'];
            }
            self::$cache[$uid] = $map;
        }
        return self::$cache[$uid];
    }

    /** Drop the cached names of a user (after a transaction that may have changed them was rolled back or committed). */
    public static function forget(int $uid): void
    {
        unset(self::$cache[$uid]);
    }

    /** The user's custom name for an item, or $fallback. */
    public static function name(PDO $db, int $uid, string $kind, ?int $id, ?string $fallback): ?string
    {
        if ($id === null || $id < 1) return $fallback;
        return self::all($db, $uid)[$kind][$id] ?? $fallback;
    }

    /** Name stored on the shared row (what MusicBrainz / the first scrobble gave). */
    public static function original(PDO $db, string $kind, int $id): ?string
    {
        [$table, $col] = self::SHARED[$kind] ?? throw new InvalidArgumentException('Unknown kind.');
        $q = $db->prepare("SELECT {$col} FROM {$table} WHERE id = ?");
        $q->execute([$id]);
        $v = $q->fetchColumn();
        return $v === false || $v === null ? null : (string)$v;
    }

    public static function set(PDO $db, int $uid, string $kind, int $id, string $name): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if ($name === '') throw new InvalidArgumentException('The name cannot be empty.');
        if (mb_strlen($name, 'UTF-8') > 255) throw new InvalidArgumentException('The name is too long (255 characters at most).');
        $original = self::original($db, $kind, $id);
        if ($original === null) throw new InvalidArgumentException('Item not found.');
        if ($name === $original) {
            self::reset($db, $uid, $kind, $id);
            return;
        }
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO user_names (user_id, kind, entity_id, name, updated_at) VALUES (?,?,?,?,?)
                          ON CONFLICT(user_id, kind, entity_id) DO UPDATE SET name = excluded.name, updated_at = excluded.updated_at')
               ->execute([$uid, $kind, $id, $name, time()]);
            self::writeListens($db, $uid, $kind, $id, $name);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        unset(self::$cache[$uid]);
    }

    public static function reset(PDO $db, int $uid, string $kind, int $id): void
    {
        $original = self::original($db, $kind, $id);
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM user_names WHERE user_id = ? AND kind = ? AND entity_id = ?')->execute([$uid, $kind, $id]);
            if ($original !== null) self::writeListens($db, $uid, $kind, $id, $original);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        unset(self::$cache[$uid]);
    }

    /** Apply the user's overrides to the names of a freshly resolved scrobble (result of Library::resolve). */
    public static function decorate(PDO $db, int $uid, array $ids): array
    {
        $ids['artist_name'] = (string)self::name($db, $uid, 'artist', $ids['artist_id'], $ids['artist_name']);
        if ($ids['release_id'] !== null) $ids['release_name'] = self::name($db, $uid, 'release', $ids['release_id'], $ids['release_name']);
        $ids['track_name'] = (string)self::name($db, $uid, 'track', $ids['track_id'], $ids['track_name']);
        return $ids;
    }

    /** Re-write every override onto the user's listens (a merge copies the shared names onto them). */
    public static function reapply(PDO $db, int $uid): void
    {
        foreach (self::all($db, $uid) as $kind => $items) {
            foreach ($items as $id => $name) self::writeListens($db, $uid, $kind, (int)$id, $name);
        }
    }

    private static function writeListens(PDO $db, int $uid, string $kind, int $id, string $name): void
    {
        [$idCol, $nameCol] = self::LISTENS[$kind];
        $db->prepare("UPDATE listens SET {$nameCol} = ? WHERE user_id = ? AND {$idCol} = ?")->execute([$name, $uid, $id]);
    }
}
