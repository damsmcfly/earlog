<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeZone;
use PDO;

/**
 * Local-time grouping done by SQLite instead of by PHP: instead of fetching one row per 15 minutes and calling date() on each of
 * them, the database groups by local hour / local day with the UTC offset of the server's time zone written as a CASE over the
 * time zone's transitions (daylight saving included). Results are the same, with a few thousand rows instead of hundreds of thousands.
 */
final class LocalTime
{
    /** First and last listen of the account in [from, to), or null without listens. @return array{0:int,1:int}|null */
    public static function bounds(PDO $db, int $uid, int $from, int $to): ?array
    {
        $q = $db->prepare('SELECT MIN(listened_at), MAX(listened_at) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');
        $q->execute([$uid, $from, $to]);
        $r = $q->fetch(PDO::FETCH_NUM);
        if (!$r || $r[0] === null) {
            return null;
        }

        return [(int)$r[0], (int)$r[1]];
    }

    /** SQL expression: UTC offset in seconds of the server time zone at listened_at, for listens between $lo and $hi. */
    public static function offsetSql(int $lo, int $hi, string $column = 'listened_at'): string
    {
        try {
            $tz = new DateTimeZone(date_default_timezone_get());
            $tr = $tz->getTransitions($lo, $hi);
        } catch (\Throwable $e) {
            $tr = [];
        }
        if (!is_array($tr) || $tr === []) {
            return (string)(int)date('Z', $lo);
        }

        return self::nested($tr, 0, count($tr) - 1, $column);
    }

    /** Binary-search shaped CASE over the states a..b (about log2(n) comparisons per row instead of n). */
    private static function nested(array $tr, int $a, int $b, string $column): string
    {
        if ($a >= $b) {
            return (string)(int)$tr[$a]['offset'];
        }
        $m = intdiv($a + $b, 2);

        return 'CASE WHEN ' . $column . ' < ' . (int)$tr[$m + 1]['ts'] . ' THEN ' . self::nested($tr, $a, $m, $column) . ' ELSE ' . self::nested($tr, $m + 1, $b, $column) . ' END';
    }

    /**
     * Scrobbles per local day, in the server's time zone. @return array<int,int> local day number (days since 1970-01-01) => count
     */
    public static function perLocalDay(PDO $db, int $uid, int $from, int $to): array
    {
        if ($from <= 0 && $to >= 4102444800) {   // whole history: kept until the data changes, shared by the pages that need it
            return ResultCache::remember($db, $uid, 'localday:all', static fn() => self::computeDays($db, $uid, $from, $to));
        }

        return self::computeDays($db, $uid, $from, $to);
    }

    private static function computeDays(PDO $db, int $uid, int $from, int $to): array
    {
        $b = self::bounds($db, $uid, $from, $to);
        if ($b === null) {
            return [];
        }
        $off = self::offsetSql($b[0], $b[1] + 1);
        $q = $db->prepare("SELECT (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? GROUP BY d");
        $q->execute([$uid, $from, $to]);
        $out = [];
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $out[(int)$r[0]] = (int)$r[1];
        }
        ksort($out);   // oldest day first

        return $out;
    }

    /** Scrobbles per local hour of the day (0-23). @return array<int,int> */
    public static function perLocalHour(PDO $db, int $uid, int $from, int $to): array
    {
        if ($from <= 0 && $to >= 4102444800) {
            return ResultCache::remember($db, $uid, 'localhour:all', static fn() => self::computeHours($db, $uid, $from, $to));
        }

        return self::computeHours($db, $uid, $from, $to);
    }

    private static function computeHours(PDO $db, int $uid, int $from, int $to): array
    {
        $out = array_fill(0, 24, 0);
        $b = self::bounds($db, $uid, $from, $to);
        if ($b === null) {
            return $out;
        }
        $off = self::offsetSql($b[0], $b[1] + 1);
        $q = $db->prepare("SELECT ((listened_at + ({$off})) % 86400) / 3600 AS h, COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? GROUP BY h");
        $q->execute([$uid, $from, $to]);
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $h = (int)$r[0];
            if ($h >= 0 && $h < 24) {
                $out[$h] += (int)$r[1];
            }
        }

        return $out;
    }
}
