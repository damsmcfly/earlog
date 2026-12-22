<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Slows down password guessing on the sign-in form. Failed sign-ins are counted per username (or email) as typed and per IP
 * address over the last 15 minutes. Past a few failures, each further attempt has to wait: 30 s, then twice as long after
 * every new failure, up to 15 minutes. While the wait runs, the password is not even checked. A successful sign-in clears
 * the count of that username and that IP.
 */
final class LoginThrottle
{
    private const WINDOW = 900;      // failures older than this no longer count
    private const USER_FREE = 5;     // failures allowed per username before waits start
    private const IP_FREE = 20;      // per IP: higher, since a whole household or a reverse proxy can share one address
    private const FIRST_WAIT = 30;
    private const MAX_WAIT = 900;

    /** Seconds to wait before this login may be tried again (0: it may be tried now). */
    public static function wait(PDO $db, string $ip, string $login): int
    {
        $now = time();
        $wait = 0;
        $q = $db->prepare('SELECT COUNT(*), MAX(at) FROM login_failures WHERE key=? AND at>?');
        foreach (self::keys($ip, $login) as $key => $free) {
            $q->execute([$key, $now - self::WINDOW]);
            [$n, $last] = $q->fetch(PDO::FETCH_NUM);
            $n = (int)$n;
            if ($n >= $free) {
                $delay = min(self::MAX_WAIT, self::FIRST_WAIT * (2 ** min(10, $n - $free)));
                $wait = max($wait, (int)$last + $delay - $now);
            }
        }
        return $wait;
    }

    public static function failed(PDO $db, string $ip, string $login): void
    {
        $now = time();
        $q = $db->prepare('INSERT INTO login_failures (key, at) VALUES (?, ?)');
        foreach (array_keys(self::keys($ip, $login)) as $key) {
            $q->execute([$key, $now]);
        }
        $db->prepare('DELETE FROM login_failures WHERE at<?')->execute([$now - 86400]);
    }

    public static function succeeded(PDO $db, string $ip, string $login): void
    {
        $q = $db->prepare('DELETE FROM login_failures WHERE key=?');
        foreach (array_keys(self::keys($ip, $login)) as $key) {
            $q->execute([$key]);
        }
    }

    /** "1 minute 30 seconds", "45 seconds", "15 minutes". */
    public static function describe(int $seconds): string
    {
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        $parts = [];
        if ($m > 0) $parts[] = $m . ($m === 1 ? ' minute' : ' minutes');
        if ($s > 0 || $m === 0) $parts[] = $s . ($s === 1 ? ' second' : ' seconds');
        return implode(' ', $parts);
    }

    /** @return array<string,int> key => failures allowed */
    private static function keys(string $ip, string $login): array
    {
        $keys = ['ip:' . $ip => self::IP_FREE];
        $login = mb_strtolower(trim($login), 'UTF-8');
        if ($login !== '') $keys['login:' . $login] = self::USER_FREE;
        return $keys;
    }
}
