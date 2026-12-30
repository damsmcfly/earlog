<?php
declare(strict_types=1);

namespace App\Services;

use App\I18n;
use DateTimeImmutable;
use PDO;

/**
 * Listening over time on artist, release, track and label pages: the listens of each year for the small chart in the page's
 * heading, and for the window it opens the running total at the end of each month (since the account's first listen) and one
 * square per day (since the item's first listen, as on the Pixel grid page).
 *
 * An artist counts as on its page: the listens scrobbled under it, and apart from them its credited plays (listens of tracks or
 * releases credited to it, scrobbled under another artist). A label counts the listens of its releases.
 */
final class OverTime
{
    public const KINDS = ['artist', 'release', 'track', 'label'];

    /**
     * Listens per local day (the server's time zone, as the other day grids), kept until the data changes.
     * @return array{first:int,own:array<int,int>,credited:array<int,int>} day number (days since 1970-01-01) => listens; first = the
     *         account's first listen
     */
    public static function days(PDO $db, int $uid, string $kind, int $id): array
    {
        return ResultCache::remember($db, $uid, 'overtime:' . $kind . ':' . $id, static fn(): array => self::computeDays($db, $uid, $kind, $id));
    }

    private static function computeDays(PDO $db, int $uid, string $kind, int $id): array
    {
        $out = ['first' => 0, 'own' => [], 'credited' => []];
        $bounds = LocalTime::bounds($db, $uid, 0, 4102444800);
        if ($bounds === null || !in_array($kind, self::KINDS, true)) {
            return $out;
        }
        $out['first'] = $bounds[0];
        $off = LocalTime::offsetSql($bounds[0], $bounds[1] + 1);
        foreach (self::sources($db, $kind, $id) as $part => [$sql, $params]) {
            $q = $db->prepare("SELECT (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM ({$sql}) GROUP BY d");
            $q->execute([':u' => $uid] + $params);
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                $out[$part][(int)$r[0]] = (int)$r[1];
            }
            ksort($out[$part]);
        }

        return $out;
    }

    /**
     * The listens of an item, as SQL giving listened_at, with its parameters (besides :u, the account).
     * @return array<string, array{0:string,1:array<string,int>}> 'own' and, for an artist, 'credited'
     */
    private static function sources(PDO $db, string $kind, int $id): array
    {
        if ($kind === 'label') {
            return ['own' => ['SELECT listened_at FROM listens WHERE user_id = :u AND release_id IN (' . Labels::releaseIdsSql() . ')', [':label' => $id]]];
        }
        $column = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        $out = ['own' => ['SELECT listened_at FROM listens WHERE user_id = :u AND ' . $column . ' = :id', [':id' => $id]]];
        if ($kind === 'artist') {
            $out['credited'] = [self::creditedSql($db, $id), [':id' => $id]];
        }

        return $out;
    }

    /**
     * An artist's credited plays, counted as its page counts them (public/index.php, the artist page): listens of tracks and releases
     * credited to it or to a combination that includes it ("A & B"), and listens scrobbled under such a combination (unless that
     * track's artists were edited); a combination also owns the releases MusicBrainz credits to it. Never the listens scrobbled under
     * the artist itself, which are its own plays.
     */
    private static function creditedSql(PDO $db, int $aid): string
    {
        $comboIds = array_map(static fn(array $c): int => (int)$c['id'], ArtistCredits::combinedFor($db, $aid));
        $creditIn = implode(',', array_merge([$aid], $comboIds));   // integers only
        $ownRelSql = ArtistCredits::forArtist($db, $aid) !== []
            ? ' UNION SELECT r.id FROM releases r WHERE r.artist_id = ' . $aid . ' AND NOT EXISTS (SELECT 1 FROM user_release_artists x WHERE x.user_id = :u AND x.release_id = r.id)'
            : '';
        $comboListens = $comboIds === [] ? '' : ' UNION SELECT id, listened_at, artist_id FROM listens c WHERE c.user_id = :u AND c.artist_id IN (' . implode(',', $comboIds) . ')
            AND NOT EXISTS (SELECT 1 FROM user_track_artists y WHERE y.user_id = :u AND y.track_id = c.track_id)';

        return 'SELECT listened_at FROM (
                    SELECT id, listened_at, artist_id FROM listens WHERE user_id = :u AND track_id IN (SELECT track_id FROM user_track_artists WHERE user_id = :u AND artist_id IN (' . $creditIn . '))
                    UNION SELECT id, listened_at, artist_id FROM listens WHERE user_id = :u AND release_id IN (SELECT release_id FROM user_release_artists WHERE user_id = :u AND artist_id IN (' . $creditIn . ')' . $ownRelSql . ')'
                    . $comboListens . '
                ) WHERE artist_id IS NOT :id';
    }

    /**
     * The small chart: listens of each year, from the year of the account's first listen to this one. Null when the item has no
     * listens, or all of them on one day (one bar would say nothing).
     * @return array{years:list<array{year:int,own:int,credited:int}>,max:int,credited:bool}|null
     */
    public static function years(PDO $db, int $uid, string $kind, int $id): ?array
    {
        $d = self::days($db, $uid, $kind, $id);
        if (count($d['own'] + $d['credited']) < 2) {   // keys are day numbers: the days with listens
            return null;
        }
        $from = (int)date('Y', $d['first']);
        $to = max($from, (int)date('Y'));
        $years = [];
        for ($y = $from; $y <= $to; $y++) {
            $years[$y] = ['year' => $y, 'own' => 0, 'credited' => 0];
        }
        foreach (['own', 'credited'] as $part) {
            foreach ($d[$part] as $day => $n) {
                $y = (int)gmdate('Y', $day * 86400);
                if (isset($years[$y])) {
                    $years[$y][$part] += $n;
                }
            }
        }
        $max = max(array_map(static fn(array $r): int => $r['own'] + $r['credited'], $years));

        return ['years' => array_values($years), 'max' => $max, 'credited' => $d['credited'] !== []];
    }

    /**
     * The window: the running total at the end of each month since the account's first listen, and the item's pixel grid (one square
     * per day from its first listen to today, shaded against its own busiest days). Null without listens.
     * @return array{months:list<array{label:string,year:int,month:int,total:int}>,grid:array,lastCol:int,total:int,days:int,first:int}|null
     */
    public static function detail(PDO $db, int $uid, string $kind, int $id): ?array
    {
        $d = self::days($db, $uid, $kind, $id);
        $perDay = $d['own'];
        foreach ($d['credited'] as $day => $n) {
            $perDay[$day] = ($perDay[$day] ?? 0) + $n;
        }
        if ($perDay === []) {
            return null;
        }
        ksort($perDay);

        // Months: from the account's first month to this one (as the Overview's chart), the item's listens added up.
        $start = new DateTimeImmutable(date('Y-m-01 00:00:00', $d['first']));
        $count = max(1, ((int)date('Y') - (int)$start->format('Y')) * 12 + (int)date('n') - (int)$start->format('n') + 1);
        $perMonth = array_fill(0, $count, 0);
        foreach ($perDay as $day => $n) {
            [$y, $m] = explode('-', gmdate('Y-n', $day * 86400));
            $i = ((int)$y - (int)$start->format('Y')) * 12 + (int)$m - (int)$start->format('n');
            $perMonth[max(0, min($count - 1, $i))] += $n;
        }
        $months = [];
        $run = 0;
        for ($i = 0; $i < $count; $i++) {
            $month = $start->modify('+' . $i . ' month');
            $run += $perMonth[$i];
            $months[] = ['label' => I18n::date('F Y', $month->getTimestamp()), 'year' => (int)$month->format('Y'), 'month' => (int)$month->format('n'), 'total' => $run];
        }

        // Pixel grid: the same squares as the Pixel grid page, without milestones.
        $daily = [];
        foreach ($perDay as $day => $n) {
            $daily[gmdate('Y-m-d', $day * 86400)] = $n;
        }
        $firstDay = new DateTimeImmutable(array_key_first($daily) . ' 00:00:00');
        $lastDay = new DateTimeImmutable(array_key_last($daily) . ' 00:00:00');
        $today = new DateTimeImmutable(date('Y-m-d') . ' 00:00:00');
        if ($lastDay > $today) {
            $today = $lastDay;   // a listen dated in the future (a clock set wrong) stays visible
        }
        $grid = Overviews::pixelGrid($firstDay, $today, $daily, Overviews::thresholds($daily), []);
        $monday = $firstDay->modify('-' . ((int)$firstDay->format('N') - 1) . ' days');

        return [
            'months' => $months,
            'grid' => $grid,
            'lastCol' => intdiv((int)$monday->diff($lastDay)->days, 7),   // the week of the item's last listen: where the grid opens
            'total' => $run,
            'days' => count($perDay),
            'first' => $firstDay->getTimestamp(),
        ];
    }

    /** The name an item's page shows (the account's own name for it), or null when there is no such item. */
    public static function name(PDO $db, int $uid, string $kind, int $id): ?string
    {
        if ($kind === 'label') {
            $label = Labels::find($db, $id);
            return $label !== null ? (string)$label['name'] : null;
        }
        $table = ['artist' => 'SELECT name FROM artists', 'release' => 'SELECT title FROM releases', 'track' => 'SELECT name FROM tracks'][$kind] ?? null;
        if ($table === null) {
            return null;
        }
        $q = $db->prepare($table . ' WHERE id = ?');
        $q->execute([$id]);
        $original = $q->fetchColumn();
        if ($original === false) {
            return null;
        }

        return (string)UserNames::name($db, $uid, $kind, $id, (string)$original);
    }
}
