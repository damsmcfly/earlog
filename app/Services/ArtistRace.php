<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * The Artist race page: a few of the most played artists, their running totals drawn against each other, on the calendar (absolute)
 * or from each one's first listen (relative). The page lists the candidates; the chart asks for the listens of the chosen ones
 * (series()), counted per day in the server's timezone.
 */
final class ArtistRace
{
    /** Artists the page offers. */
    public const CANDIDATES = 200;

    /** Artists drawn at once. */
    public const MAX_SHOWN = 10;

    /**
     * The most played artists of all time (scrobbles resolved to an artist only), with the account's own names.
     *
     * @return list<array{id:int,name:string,plays:int}>
     */
    public static function candidates(PDO $db, int $uid): array
    {
        $out = [];
        foreach (Timeline::topRows($db, $uid, 0, 4102444800, 'artist', self::CANDIDATES + 20) as $r) {
            if (empty($r['artist_id'])) {
                continue;   // scrobbled without an artist id: nothing to ask the series for
            }
            $id = (int)$r['artist_id'];
            $out[] = ['id' => $id, 'name' => (string)UserNames::name($db, $uid, 'artist', $id, (string)$r['name']), 'plays' => (int)$r['plays']];
            if (count($out) >= self::CANDIDATES) {
                break;
            }
        }

        return $out;
    }

    /**
     * For each artist id: its name, and its listens per day ([day, count], day = days since 1970-01-01 in the server's timezone,
     * oldest first). Unknown ids, and ids without listens, are left out.
     *
     * @param list<int> $ids
     * @return array{today:int,artists:list<array{id:int,name:string,days:list<array{0:int,1:int}>}>}
     */
    public static function series(PDO $db, int $uid, array $ids): array
    {
        $out = [];
        $q = $db->prepare('SELECT listened_at FROM listens INDEXED BY idx_listens_user_artist_time WHERE user_id = ? AND artist_id = ? ORDER BY listened_at');
        $n = $db->prepare('SELECT name FROM artists WHERE id = ?');
        foreach (array_slice(array_values(array_unique($ids)), 0, self::MAX_SHOWN) as $id) {
            $q->execute([$uid, $id]);
            $days = [];
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) {
                $t = (int)$t;
                $d = intdiv($t + (int)date('Z', $t), 86400);   // the local day, summer time included
                $days[$d] = ($days[$d] ?? 0) + 1;
            }
            if ($days === []) {
                continue;
            }
            $n->execute([$id]);
            $name = (string)UserNames::name($db, $uid, 'artist', $id, (string)$n->fetchColumn());
            $out[] = ['id' => $id, 'name' => $name, 'days' => array_map(null, array_keys($days), array_values($days))];
        }
        $now = time();

        return ['today' => intdiv($now + (int)date('Z', $now), 86400), 'artists' => $out];
    }
}
