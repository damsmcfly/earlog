<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use PDO;

/**
 * Data for the period pages: all-time (years), YYYY (months), YYYY-MM (days) and YYYY-MM-DD (tracks of one day).
 *
 * Periods are cut in the server's PHP time zone (the same one the history page uses to print dates), as half-open
 * timestamp ranges [from, to), so the (user_id, listened_at) index is used and daylight saving needs no special case.
 * Bars are linear: width = count / largest count of the same chart.
 */
final class Timeline
{
    public const PER_PAGE = 100;
    private const TOP = 10;
    private const FAR_FUTURE = 4102444800;   // 2100-01-01

    /**
     * @return ?array{0:string,1:array<string,mixed>} [view name, view variables], or null when the period does not exist
     *         (malformed, before the first listen's year, or in the future)
     */
    public static function build(PDO $db, int $uid, string $key, int $pageNum): ?array
    {
        $now = time();

        // The account's "registration date" is its oldest listen.
        $q = $db->prepare('SELECT MIN(listened_at) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        $first = (int)$q->fetchColumn();
        if ($first < 1 || $first > $now) {
            $first = $now;
        }

        $level = '';
        $y = 0;
        $mo = 1;
        $d = 1;
        if ($key === 'all-time') {
            $level = 'all';
        } elseif (preg_match('/^(\d{4})$/', $key, $m) === 1) {
            $level = 'year';
            $y = (int)$m[1];
        } elseif (preg_match('/^(\d{4})-(\d{2})$/', $key, $m) === 1) {
            $level = 'month';
            $y = (int)$m[1];
            $mo = (int)$m[2];
            if ($mo < 1 || $mo > 12) {
                return null;
            }
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $key, $m) === 1) {
            $level = 'day';
            $y = (int)$m[1];
            $mo = (int)$m[2];
            $d = (int)$m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
        } else {
            return null;
        }

        if ($level !== 'all' && ($y < (int)date('Y', $first) || $y > (int)date('Y', $now))) {
            return null;
        }

        $start = null;
        $end = null;
        if ($level === 'year') {
            $start = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $y));
            $end = $start->modify('+1 year');
        } elseif ($level === 'month') {
            $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $mo));
            $end = $start->modify('+1 month');
        } elseif ($level === 'day') {
            $start = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $y, $mo, $d));
            $end = $start->modify('+1 day');
        }
        $from = $start !== null ? $start->getTimestamp() : 0;
        $to = $end !== null ? $end->getTimestamp() : self::FAR_FUTURE;
        if ($level !== 'all' && $from > $now) {
            return null;
        }

        $count = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');
        $count->execute([$uid, $from, $to]);
        $total = (int)$count->fetchColumn();

        /* ---- titles, breadcrumb, navigation ---- */
        // Dates in the page's language; a date that starts a title or a breadcrumb step takes a capital (French month and day names have none).
        $crumbs = [[\App\I18n::text('Years'), $level === 'all' ? null : \purl('/all-time.html')]];
        $prev = $next = null;

        if ($level === 'all') {
            $heading = \App\I18n::text('All-time');
            $periodName = 'all-time';
        } elseif ($level === 'year') {
            $heading = (string)$y;
            $periodName = $heading;
            $crumbs[] = [$heading, null];
            if ($first < $from) $prev = \purl('/' . ($y - 1) . '.html');
            if ($to <= $now) $next = \purl('/' . ($y + 1) . '.html');
        } elseif ($level === 'month') {
            $heading = \App\I18n::ucfirst(\App\I18n::date('F Y', $start->getTimestamp()));
            $periodName = \App\I18n::date('F Y', $start->getTimestamp());   // in a sentence: "in December 2025", "en décembre 2025"
            $crumbs[] = [(string)$y, \purl(sprintf('/%04d.html', $y))];
            $crumbs[] = [\App\I18n::ucfirst(\App\I18n::date('F', $start->getTimestamp())), null];
            if ($first < $from) $prev = \purl('/' . $start->modify('-1 month')->format('Y-m') . '.html');
            if ($to <= $now) $next = \purl('/' . $end->format('Y-m') . '.html');
        } else {
            $heading = \App\I18n::ucfirst(\App\I18n::date('l, F j, Y', $start->getTimestamp()));
            $periodName = $heading;
            $crumbs[] = [(string)$y, \purl(sprintf('/%04d.html', $y))];
            $crumbs[] = [\App\I18n::ucfirst(\App\I18n::date('F', $start->getTimestamp())), \purl(sprintf('/%04d-%02d.html', $y, $mo))];
            $crumbs[] = [\App\I18n::ucfirst(\App\I18n::date('D j', $start->getTimestamp())), null];
            if ($first < $from) $prev = \purl('/' . $start->modify('-1 day')->format('Y-m-d') . '.html');
            if ($to <= $now) $next = \purl('/' . $end->format('Y-m-d') . '.html');
        }

        $vars = [
            'level' => $level, 'nav' => 'years', 'heading' => $heading, 'headingShort' => $level === 'day' ? \App\I18n::ucfirst(\App\I18n::date('D, M j, Y', $start->getTimestamp())) : null, 'periodName' => $periodName, 'total' => $total,
            'crumbs' => $crumbs, 'prevUrl' => $prev, 'nextUrl' => $next,
        ];

        /* ---- one day: every track, newest first ---- */
        if ($level === 'day') {
            $q = $db->prepare(self::LISTEN_SQL . 'ORDER BY listened_at DESC, id DESC');
            $q->execute([$uid, $from, $to]);
            $vars['listens'] = self::withArtwork($db, $uid, $q->fetchAll());
            $vars['dayUrl'] = \purl('/' . date('Y-m-d', $from) . '.html');   // where deleting listens comes back to
            return ['timeline-day', $vars];
        }

        /* ---- bars ---- */
        $measure = static function (DateTimeImmutable $s, DateTimeImmutable $e, bool $withTop) use ($db, $uid, $now, $count): array {
            $a = $s->getTimestamp();
            $b = $e->getTimestamp();
            if ($a > $now) {
                return [0, null, true];   // not reached yet
            }
            $count->execute([$uid, $a, $b]);
            $c = (int)$count->fetchColumn();
            $t = null;
            if ($withTop && $c > 0) {
                $t = self::topRows($db, $uid, $a, $b, 'artist', 1)[0]['artist_name'] ?? null;
            }
            return [$c, $t, false];
        };

        $bars = [];
        if ($level === 'all' || $level === 'year') {
            // One pass over the listens gives every bar's scrobbles and top artist (instead of two queries per bar).
            $periods = [];
            if ($level === 'all') {
                for ($yy = (int)date('Y', $first); $yy <= (int)date('Y', $now); $yy++) {
                    $s = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $yy));
                    $periods[$yy] = [$s, $s->modify('+1 year')];
                }
            } else {
                for ($mm = 1; $mm <= 12; $mm++) {
                    $s = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $mm));
                    $periods[$mm] = [$s, $s->modify('+1 month')];
                }
            }
            $ranges = [];
            foreach ($periods as $k => [$s, $e]) {
                $ranges[$k] = [$s->getTimestamp(), $e->getTimestamp()];
            }
            $pass = self::yearPass($db, $uid, 'artist', $ranges);
            foreach ($periods as $k => [$s, $e]) {
                $future = $s->getTimestamp() > $now;
                $c = $future ? 0 : (int)$pass[$k]['plays'];
                $t = null;
                if ($c > 0 && $pass[$k]['top'] !== null) {
                    $row = self::itemRow($db, $uid, 'artist', $pass[$k]['top']['id'], $ranges[$k][0], $ranges[$k][1], $pass[$k]['top']['plays']);
                    $t = $row['artist_name'] ?? null;
                }
                $bars[] = $level === 'all'
                    ? ['label' => (string)$k, 'count' => $c, 'top' => $t, 'href' => \purl('/' . $k . '.html'), 'future' => $future]
                    : ['label' => \App\I18n::ucfirst(\App\I18n::date('F', $s->getTimestamp())), 'count' => $c, 'top' => $t, 'href' => \purl(sprintf('/%04d-%02d.html', $y, $k)), 'future' => $future];
            }
        } else {
            $days = (int)$start->format('t');
            for ($dd = 1; $dd <= $days; $dd++) {
                $s = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $y, $mo, $dd));
                [$c, $t, $future] = $measure($s, $s->modify('+1 day'), false);
                $bars[] = ['label' => \App\I18n::ucfirst(\App\I18n::date('D. M d', $s->getTimestamp())), 'count' => $c, 'top' => $t, 'href' => \purl(sprintf('/%04d-%02d-%02d.html', $y, $mo, $dd)), 'future' => $future];
            }
        }
        $max = 0;
        foreach ($bars as $b) {
            $max = max($max, $b['count']);
        }
        foreach ($bars as &$b) {
            $b['pct'] = $max > 0 ? $b['count'] / $max * 100 : 0.0;   // linear, relative to the largest bar
        }
        unset($b);
        $vars['bars'] = $bars;
        Profile::lap('bars (count + top artist per bar)');

        /* ---- top lists ---- */
        $vars['topArtists'] = self::topArtists($db, $uid, $from, $to);
        Profile::lap('top artists');
        $vars['topReleases'] = self::topReleases($db, $uid, $from, $to);
        Profile::lap('top releases');

        /* ---- discovery and distribution charts ---- */
        // No discovery on the all-time page and the first year's page: everything heard there is new by definition (always 100 %).
        $vars['discovery'] = null;
        if ($level !== 'all' && !($level === 'year' && $y === (int)date('Y', $first))) {
            $vars['discovery'] = self::discovery($db, $uid, $from, $to);
            Profile::lap('discovery');
        }
        $vars['charts'] = self::charts($db, $uid, $from, $to, $level);
        Profile::lap('hour/day/month charts');
        if ($level === 'all' || $level === 'year') {
            // The growth chart (the whole history; a year's page highlights that year's months) is the same on every one of these pages
            // and on the Overview: the page adds the Overview's saved one ('growth', see overview_charts() in public/index.php).
            $vars['growthYear'] = $level === 'year' ? $y : null;
        }

        /* ---- paginated listens of the period ---- */
        $perPage = self::PER_PAGE;
        $pages = max(1, (int)ceil($total / $perPage));
        $pageNum = max(1, min($pageNum, $pages));
        $q = $db->prepare(self::LISTEN_SQL . 'ORDER BY listened_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($pageNum - 1) * $perPage));
        $q->execute([$uid, $from, $to]);
        $vars['listens'] = self::withArtwork($db, $uid, $q->fetchAll());
        Profile::lap('listens of the page + covers');
        $vars['pageNum'] = $pageNum;
        $vars['perPage'] = $perPage;

        return ['timeline', $vars];
    }

    /**
     * The "listens" part of an all-time or year page, read fresh (it is cheap) so that the newest scrobbles show even when the rest of
     * the page comes from the cache: the total, the listens of the requested page, and the paging.
     *
     * @param array<string,mixed> $vars the variables of a cached timeline page
     * @return array<string,mixed>
     */
    public static function refreshListens(PDO $db, int $uid, array $vars, string $key, int $pageNum): array
    {
        if ($key === 'all-time') {
            $from = 0;
            $to = self::FAR_FUTURE;
        } elseif (preg_match('/^\d{4}$/', $key) === 1) {
            $s = new DateTimeImmutable($key . '-01-01 00:00:00');
            $from = $s->getTimestamp();
            $to = $s->modify('+1 year')->getTimestamp();
        } else {
            return $vars;
        }
        $count = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?');
        $count->execute([$uid, $from, $to]);
        $total = (int)$count->fetchColumn();
        $perPage = self::PER_PAGE;
        $pages = max(1, (int)ceil($total / $perPage));
        $pageNum = max(1, min($pageNum, $pages));
        $q = $db->prepare(self::LISTEN_SQL . 'ORDER BY listened_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($pageNum - 1) * $perPage));
        $q->execute([$uid, $from, $to]);
        $vars['total'] = $total;
        $vars['listens'] = self::withArtwork($db, $uid, $q->fetchAll());
        $vars['pageNum'] = $pageNum;
        $vars['perPage'] = $perPage;

        return $vars;
    }

    private const LISTEN_SQL = 'SELECT id, artist_name, track_name, release_name, listened_at, metadata_json, artist_id, release_id, track_id
                                FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? ';

    /**
     * One page of the Listens tab of an artist, release or label page: the listens $idsSql gives (SQL selecting listen ids, with
     * its $params), newest first, as history rows. With $artistId (an artist page), a listen is marked 'credited' unless the artists its
     * row shows are that artist alone: another artist, a combination that includes it ("A & B", a release whose artists were set so),
     * or it beside others.
     * @param array{per:int,offset:int} $pg list_page()
     */
    public static function listensOf(PDO $db, int $uid, string $idsSql, array $params, array $pg, ?int $artistId = null): array
    {
        $q = $db->prepare('SELECT id, artist_name, track_name, release_name, listened_at, metadata_json, artist_id, release_id, track_id
                            FROM listens WHERE id IN (' . $idsSql . ') ORDER BY listened_at DESC, id DESC LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset']);
        $q->execute($params);
        $rows = self::withArtwork($db, $uid, $q->fetchAll());   // with the artists each row shows (Library::withArtistLists())
        if ($artistId !== null) {
            foreach ($rows as &$row) {
                $row['credited'] = array_map(static fn(array $a): int => (int)$a['id'], $row['artists']) !== [$artistId];
            }
            unset($row);
        }

        return $rows;
    }

    private static function withArtwork(PDO $db, int $uid, array $rows): array
    {
        foreach ($rows as &$row) {
            $row['artwork_url'] = Library::artworkUrl($db, $uid, !empty($row['release_id']) ? (int)$row['release_id'] : null, json_decode((string)($row['metadata_json'] ?? ''), true) ?: []);
            unset($row['metadata_json']);
        }
        unset($row);

        return Library::withArtistLists($db, $uid, $rows);   // artists the user edited replace the scrobbled one
    }

    /** @return list<array{name:string,href:?string,art:?string,sub:?string,subHref:?string,plays:int,pct:float}> */
    private static function topArtists(PDO $db, int $uid, int $from, int $to): array
    {
        $rows = self::topRows($db, $uid, $from, $to, 'artist', self::TOP);

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'aid' => !empty($r['artist_id']) ? (int)$r['artist_id'] : null,
                'name' => (string)$r['name'], 'href' => artist_href(!empty($r['artist_id']) ? (int)$r['artist_id'] : null, (string)$r['name']),
                'art' => self::artistCover($db, $uid, (string)$r['name'], $from, $to, !empty($r['artist_id']) ? (int)$r['artist_id'] : null), 'sub' => null, 'subHref' => null, 'plays' => (int)$r['plays'], 'pct' => 0.0,
            ];
        }

        return self::scale($items);
    }

    /** @return list<array{name:string,href:?string,art:?string,sub:?string,subHref:?string,plays:int,pct:float}> */
    private static function topReleases(PDO $db, int $uid, int $from, int $to): array
    {
        // Bare columns (metadata_json...) come from an arbitrary row of each group; they are only used for the cover fallback.
        $rows = self::topRows($db, $uid, $from, $to, 'release', self::TOP);

        $labels = Library::releaseLabels($db, $uid);
        $items = [];
        foreach ($rows as $r) {
            $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
            $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
            $artist = (string)$r['artist_name'];
            if ($rid !== null && isset($labels[$rid])) {   // Various Artists, or an artist list edited by hand
                $aid = $labels[$rid]['artist_id'];
                $artist = $labels[$rid]['label'];
            }
            $items[] = [
                'name' => (string)$r['name'], 'href' => release_href($aid, $artist, $rid, (string)$r['name']),
                'art' => Library::artworkUrl($db, $uid, $rid, json_decode((string)$r['metadata_json'], true) ?: []),
                'sub' => $artist, 'subHref' => artist_href($aid, $artist), 'subAid' => $aid,
                'plays' => (int)$r['plays'], 'pct' => 0.0,
            ];
        }

        return self::scale($items);
    }

    /**
     * The most played artists / releases / tracks of a period, one row per item. Counting is done on ids (answered from an index
     * without reading listen rows); only the few winners are then read for their names and cover MBID. Items scrobbled without an id
     * (nothing resolved them) are grouped by name and merged into the ranking. $sort (My Library's Sort menu, see SORTS): most
     * played first (the default), fewest, by name (A–Z, Z–A: the account's own name for the item, else its name) or by last listen.
     *
     * @return list<array<string,mixed>> name, artist_name, artist_id, release_id, release_name, track_id, metadata_json, plays, last_played
     */
    public static function topRows(PDO $db, int $uid, int $from, int $to, string $kind, int $limit, int $offset = 0, string $sort = 'plays'): array
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : 'plays';
        $want = $limit;
        $limit += $offset;   // the ranking is cut after merging with unresolved items, so each source supplies offset + limit rows
        $idCol = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        $nameCol = ['artist' => 'artist_name', 'release' => 'release_name', 'track' => 'track_name'][$kind];
        $range = 'user_id = ? AND listened_at >= ? AND listened_at < ?';
        $args = [$uid, $from, $to];

        // Over a long period (My Library, all time), count from the index by item: it holds every column needed, so no listen row is read.
        // Left to the sampled statistics (Database::analyze), SQLite can pick the index by date instead, which reads every listen of the
        // period (seconds for all time). Short periods (a day, a month, a year) keep its own choice, the fastest there.
        $byItem = ['artist' => 'idx_listens_user_artist_time', 'release' => 'idx_listens_user_release', 'track' => 'idx_listens_user_track_time'][$kind];
        $hint = $to - $from > 2 * 366 * 86400 ? ' INDEXED BY ' . $byItem : '';
        $order = ['plays' => 'plays DESC', 'fewest' => 'plays ASC', 'az' => 'skey ASC', 'za' => 'skey DESC',
            'recent' => 'last_played DESC', 'oldest' => 'last_played ASC'][$sort];
        $grouped = "SELECT {$idCol} AS id, COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens{$hint} WHERE {$range} AND {$idCol} IS NOT NULL GROUP BY {$idCol}";
        if ($sort === 'az' || $sort === 'za') {
            // by name: the name the account gave the item (Edit name), else the item's own; counted first, then joined
            [$table, $col] = ['artist' => ['artists', 'name'], 'release' => ['releases', 'title'], 'track' => ['tracks', 'name']][$kind];
            $q = $db->prepare("SELECT g.id, g.plays, g.last_played, sort_key(COALESCE(un.name, e.{$col}, '')) AS skey FROM ({$grouped}) g JOIN {$table} e ON e.id = g.id
                               LEFT JOIN user_names un ON un.user_id = ? AND un.kind = ? AND un.entity_id = g.id ORDER BY {$order}, g.id LIMIT " . $limit);
            $q->execute([...$args, $uid, $kind]);
        } else {
            $q = $db->prepare("{$grouped} ORDER BY {$order}, id LIMIT " . $limit);
            $q->execute($args);
        }
        $cands = [];
        foreach ($q->fetchAll() as $r) {
            $cands[] = ['id' => (int)$r['id'], 'name' => null, 'skey' => (string)($r['skey'] ?? ''), 'plays' => (int)$r['plays'], 'last' => (int)$r['last_played']];
        }

        // Unresolved items: only looked at when there are some (an index seek tells).
        $q = $db->prepare("SELECT 1 FROM listens WHERE user_id = ? AND {$idCol} IS NULL AND listened_at >= ? AND listened_at < ? LIMIT 1");
        $q->execute($args);
        if ($q->fetchColumn() !== false) {
            $extra = $kind === 'release' ? " AND release_name IS NOT NULL AND release_name <> ''" : '';
            $q = $db->prepare("SELECT {$nameCol} AS name, sort_key({$nameCol}) AS skey, COUNT(*) AS plays, MAX(listened_at) AS last_played FROM listens WHERE {$range} AND {$idCol} IS NULL{$extra} GROUP BY {$nameCol} ORDER BY {$order} LIMIT " . $limit);
            $q->execute($args);
            foreach ($q->fetchAll() as $r) {
                $cands[] = ['id' => null, 'name' => (string)$r['name'], 'skey' => (string)$r['skey'], 'plays' => (int)$r['plays'], 'last' => (int)$r['last_played']];
            }
        }

        $byName = static fn(array $a, array $b): int => strcmp($a['skey'], $b['skey']);   // Database::sortKey(), as in SQL
        $tie = static fn(array $a, array $b): int => strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')) ?: (($a['id'] ?? 0) <=> ($b['id'] ?? 0));
        usort($cands, match ($sort) {
            'plays' => static fn(array $a, array $b): int => ($b['plays'] <=> $a['plays']) ?: $tie($a, $b),
            'fewest' => static fn(array $a, array $b): int => ($a['plays'] <=> $b['plays']) ?: $tie($a, $b),
            'az' => static fn(array $a, array $b): int => $byName($a, $b) ?: $tie($a, $b),
            'za' => static fn(array $a, array $b): int => $byName($b, $a) ?: $tie($a, $b),
            'recent' => static fn(array $a, array $b): int => ($b['last'] <=> $a['last']) ?: $tie($a, $b),
            'oldest' => static fn(array $a, array $b): int => ($a['last'] <=> $b['last']) ?: $tie($a, $b),
        });
        $cands = array_slice($cands, $offset, $want);

        $cols = 'artist_name, release_name, track_name, artist_id, release_id, track_id, metadata_json';
        $out = [];
        foreach ($cands as $c) {
            if ($c['id'] !== null) {
                $d = $db->prepare("SELECT {$cols} FROM listens WHERE user_id = ? AND {$idCol} = ? AND listened_at >= ? AND listened_at < ? ORDER BY listened_at DESC LIMIT 1");
                $d->execute([$uid, $c['id'], $from, $to]);
            } else {
                $d = $db->prepare("SELECT {$cols} FROM listens WHERE {$range} AND {$idCol} IS NULL AND {$nameCol} = ? LIMIT 1");
                $d->execute([$uid, $from, $to, $c['name']]);
            }
            $r = $d->fetch();
            if (!$r) {
                continue;
            }
            $r['name'] = (string)$r[$nameCol];
            $r['plays'] = $c['plays'];
            $r['last_played'] = $c['last'];
            $out[] = $r;
        }

        return $out;
    }

    /** My Library's sort orders: key => label (English; I18n::text() for the page). "Most recent" and "Oldest": by last listen. */
    public const SORTS = ['plays' => 'Most listens', 'fewest' => 'Fewest listens', 'az' => 'A–Z', 'za' => 'Z–A', 'recent' => 'Most recent', 'oldest' => 'Oldest'];

    /**
     * The picture of an artist in a list: its own picture, else the cover of its most played release in the period. $artistName is
     * the stored (not renamed) name. With $artistId, namesakes (two artists called "Justice") each get their own: the picture chosen
     * for that artist, and the cover of a release of that artist only.
     */
    public static function artistCover(PDO $db, int $uid, string $artistName, int $from, int $to, ?int $artistId = null): ?string
    {
        // The artist's own picture (Deezer, only when switched on and already cached: no network here), else the cover of the most played release.
        // Without the id, a name shared by several artists with their own pictures shows none here.
        $picture = ArtistImages::url($db, $artistName, $artistId);
        if ($picture !== null) {
            return $picture;
        }

        // Counted from the index alone (no listen rows are read); the scrobble's own cover MBID is read only if the release has no cover.
        // A name shared by several artists is narrowed to this one: only then are its listen rows read (few, and only for those names).
        $own = $artistId !== null && self::sharedName($db, $artistName);
        $q = $db->prepare('SELECT release_id, MAX(id) AS last_id FROM listens WHERE user_id = ? AND artist_name = ? AND listened_at >= ? AND listened_at < ? AND release_id IS NOT NULL'
                          . ($own ? ' AND artist_id = ?' : '') . ' GROUP BY release_id ORDER BY COUNT(*) DESC LIMIT 3');
        $q->execute($own ? [$uid, $artistName, $from, $to, $artistId] : [$uid, $artistName, $from, $to]);
        foreach ($q->fetchAll() as $c) {
            $art = Library::artworkUrl($db, $uid, (int)$c['release_id']);
            if ($art === null) {
                $m = $db->prepare('SELECT metadata_json FROM listens WHERE id = ?');
                $m->execute([(int)$c['last_id']]);
                $art = Library::artworkUrl($db, $uid, (int)$c['release_id'], json_decode((string)$m->fetchColumn(), true) ?: []);
            }
            if ($art !== null) {
                return $art;
            }
        }

        return null;
    }

    /** Whether several artists have this exact name (namesakes), from the artists' name index; remembered for the request. */
    private static function sharedName(PDO $db, string $name): bool
    {
        static $memo = [];
        $key = spl_object_id($db) . ':' . $name;
        if (!isset($memo[$key])) {
            $q = $db->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM artists WHERE name = ? LIMIT 2)');
            $q->execute([$name]);
            $memo[$key] = (int)$q->fetchColumn() > 1;
        }

        return $memo[$key];
    }

    /* ------------------------------------------------------------------ one pass for every year (top.html, discovery.html) */

    /**
     * For each year, in ONE pass over the account's listens per kind (counting on ids from an index): how many different items were
     * played, how many of them were heard for the first time that year, the most played item of the year and the most played new one.
     * Replaces two queries per kind and year. $ranges are ALL years from the first listen's year on, ascending: year => [from, to).
     *
     * @param array<int,array{0:int,1:int}> $ranges
     * @return array<int,array{total:int,fresh:int,top:?array{id:int,plays:int},topFresh:?array{id:int,plays:int}}>
     */
    public static function yearPass(PDO $db, int $uid, string $kind, array $ranges): array
    {
        static $memo = [];
        $memoKey = $uid . ':' . $kind . ':' . md5(json_encode($ranges));
        if (isset($memo[$memoKey])) {
            return $memo[$memoKey];
        }

        // Kept (with the other cached pages) until the data changes: top.html, discovery.html and all-time.html share it.
        return $memo[$memoKey] = ResultCache::remember($db, $uid, 'yearpass2:' . $kind . ':' . md5(json_encode($ranges)), static fn() => self::computeYearPass($db, $uid, $kind, $ranges));
    }

    /** @param array<int,array{0:int,1:int}> $ranges */
    private static function computeYearPass(PDO $db, int $uid, string $kind, array $ranges): array
    {
        $id = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        ksort($ranges);
        $years = array_keys($ranges);
        $last = count($years) - 1;
        $case = 'CASE';
        foreach ($years as $i => $y) {
            if ($i < $last) {
                $case .= ' WHEN listened_at < ' . (int)$ranges[$y][1] . ' THEN ' . $i;
            }
        }
        $case = $last === 0 ? '0' : $case . ' ELSE ' . $last . ' END';

        $out = [];
        foreach ($years as $y) {
            $out[$y] = ['total' => 0, 'fresh' => 0, 'plays' => 0, 'top' => null, 'top3' => [], 'topFresh' => null];   // top3: the 3 most played, most first
        }
        $lo = (int)$ranges[$years[0]][0];
        $hi = (int)$ranges[$years[$last]][1];
        $q = $db->prepare("SELECT {$id} AS id, ({$case}) AS y, COUNT(*) AS plays FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ? AND {$id} IS NOT NULL GROUP BY {$id}, y ORDER BY {$id}, y");
        $q->execute([$uid, $lo, $hi]);
        $cur = null;
        $firstY = -1;
        $totals = [];   // item => plays over the whole history
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $item = (int)$r[0];
            $y = $years[(int)$r[1]];
            $plays = (int)$r[2];
            $totals[$item] = ($totals[$item] ?? 0) + $plays;
            if ($item !== $cur) {
                $cur = $item;
                $firstY = $y;   // rows of one item come in year order: the first one is the year it was first heard
            }
            $out[$y]['total']++;
            $out[$y]['plays'] += $plays;
            if ($out[$y]['top'] === null || $plays > $out[$y]['top']['plays']) {
                $out[$y]['top'] = ['id' => $item, 'plays' => $plays];
            }
            if (count($out[$y]['top3']) < 3 || $plays > $out[$y]['top3'][2]['plays']) {   // on a tie the one seen first (lowest id) stays ahead
                $t3 = $out[$y]['top3'];
                $at = count($t3);
                while ($at > 0 && $plays > $t3[$at - 1]['plays']) {
                    $at--;
                }
                array_splice($t3, $at, 0, [['id' => $item, 'plays' => $plays]]);
                $out[$y]['top3'] = array_slice($t3, 0, 3);
            }
            if ($y === $firstY) {
                $out[$y]['fresh']++;
                if ($out[$y]['topFresh'] === null || $plays > $out[$y]['topFresh']['plays']) {
                    $out[$y]['topFresh'] = ['id' => $item, 'plays' => $plays];
                }
            }
        }

        // Whole history: how many different items, and the most played one (lowest id on a tie).
        $best = null;
        foreach ($totals as $item => $plays) {
            if ($best === null || $plays > $best['plays']) {
                $best = ['id' => (int)$item, 'plays' => (int)$plays];
            }
        }
        $out['all'] = ['total' => count($totals), 'top' => $best];

        return $out;
    }

    /** Every year from the first listen's year to this year, as the overview pages cut them (so their passes are shared). @return array<int,array{0:int,1:int}> */
    public static function allYearRanges(PDO $db, int $uid): array
    {
        $now = time();
        $q = $db->prepare('SELECT MIN(listened_at) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        $first = (int)$q->fetchColumn();
        if ($first < 1 || $first > $now) {
            $first = $now;
        }
        $ranges = [];
        for ($y = (int)date('Y', $first); $y <= (int)date('Y', $now); $y++) {
            $s = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $y));
            $ranges[$y] = [$s->getTimestamp(), $s->modify('+1 year')->getTimestamp()];
        }

        return $ranges;
    }

    /**
     * One listen row of an item in a period, shaped like a row of topRows() (name, artist_name, artist_id, release_*, track_id, plays).
     *
     * @return array<string,mixed>|null
     */
    public static function itemRow(PDO $db, int $uid, string $kind, int $itemId, int $from, int $to, int $plays): ?array
    {
        $idCol = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        $nameCol = ['artist' => 'artist_name', 'release' => 'release_name', 'track' => 'track_name'][$kind];
        $d = $db->prepare("SELECT artist_name, release_name, track_name, artist_id, release_id, track_id FROM listens WHERE user_id = ? AND {$idCol} = ? AND listened_at >= ? AND listened_at < ? ORDER BY listened_at DESC LIMIT 1");
        $d->execute([$uid, $itemId, $from, $to]);
        $r = $d->fetch();
        if (!$r) {
            return null;
        }
        $r['name'] = (string)$r[$nameCol];
        $r['plays'] = $plays;

        return $r;
    }

    /**
     * discovery() of several years at once (same result as calling it for each year, from one pass per kind).
     *
     * @param array<int,array{0:int,1:int}> $allRanges every year from the first listen on
     * @param list<int> $report the years wanted
     * @return array<int,array<string,array{total:int,fresh:int,pct:float,top:?array}>>
     */
    public static function discoveryByYears(PDO $db, int $uid, array $allRanges, array $report): array
    {
        $out = [];
        foreach (['artist', 'release', 'track'] as $kind) {
            // Artists: counted under the artists the listens are credited to (see CreditedArtists); releases and tracks: on ids.
            $pass = $kind === 'artist' ? CreditedArtists::yearPass($db, $uid, $allRanges) : self::yearPass($db, $uid, $kind, $allRanges);
            $idCol = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
            foreach ($report as $y) {
                $p = $pass[$y] ?? ['total' => 0, 'fresh' => 0, 'topFresh' => null];
                [$from, $to] = $allRanges[$y];
                $top = null;
                if ($kind === 'artist') {
                    if ($p['topFresh'] !== null) {
                        $top = CreditedArtists::item($db, $uid, $p['topFresh']['id'], $p['topFresh']['plays'], $from, $to);
                    }
                } elseif ($p['topFresh'] !== null) {
                    $r = self::itemRow($db, $uid, $kind, $p['topFresh']['id'], $from, $to, $p['topFresh']['plays']);
                    if ($r !== null) {
                        $top = self::discoveryItem($db, $uid, $from, $to, $kind, $idCol, $r + ['id' => $p['topFresh']['id']]);
                    }
                }
                $out[$y][$kind] = ['total' => $p['total'], 'fresh' => $p['fresh'], 'pct' => $p['total'] > 0 ? $p['fresh'] / $p['total'] * 100 : 0.0, 'top' => $top];
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ discovery */

    /**
     * What the user heard for the first time in the period. An artist / release / track is "new" when none of the user's
     * listens of it is older than the period; the share is new items / distinct items played in the period.
     * For all-time every item is new by definition, so the share is 100 %.
     *
     * @return array<string,array{total:int,fresh:int,pct:float,top:?array}>
     */
    public static function discovery(PDO $db, int $uid, int $from, int $to): array
    {
        $out = [];
        foreach (['artist', 'release', 'track'] as $kind) {
            $out[$kind] = self::discover($db, $uid, $from, $to, $kind);
        }

        return $out;
    }

    /**
     * The first listen of every artist, release and track id: ['artist_id' => [id => listened_at], 'release_id' => …, 'track_id' => …,
     * 'maxId' => the newest listen id it saw], for discovery ("new in this period" = first listen not before it). One pass for all the
     * period pages instead of a look into the past for each item of each page. Served as saved while only scrobbles came in since (a
     * change you make builds it again): the listens it misses all came after it was made, which changes nothing for a period that ends
     * before them; when one of them is older than $to (an import of old listens), it is made again at once.
     * @return array{artist_id: array<int,int>, release_id: array<int,int>, track_id: array<int,int>, maxId: int}
     */
    public static function firsts(PDO $db, int $uid, int $to): array
    {
        static $memo = [];
        $map = $memo[$uid] ?? ResultCache::remember($db, $uid, 'firsts1', static fn(): array => self::computeFirsts($db, $uid), null, true);
        // listens added since the map was made (rowids above its newest: the unary + keeps SQLite on the rowid range) older than $to
        $q = $db->prepare('SELECT 1 FROM listens WHERE id > ? AND +user_id = ? AND +listened_at < ? LIMIT 1');
        $q->execute([$map['maxId'], $uid, $to]);
        if ($q->fetchColumn() !== false) {
            $map = self::computeFirsts($db, $uid);
        }

        return $memo[$uid] = $map;
    }

    private static function computeFirsts(PDO $db, int $uid): array
    {
        $q = $db->prepare('SELECT COALESCE(MAX(id), 0) FROM listens WHERE user_id = ?');
        $q->execute([$uid]);
        $map = ['maxId' => (int)$q->fetchColumn()];
        foreach (['artist_id', 'release_id', 'track_id'] as $col) {   // GROUP BY over the (user_id, <id>, listened_at) indexes
            $q = $db->prepare("SELECT {$col}, MIN(listened_at) FROM listens WHERE user_id = ? AND {$col} IS NOT NULL GROUP BY {$col}");
            $q->execute([$uid]);
            $map[$col] = array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
        }

        return $map;
    }

    private static function discover(PDO $db, int $uid, int $from, int $to, string $kind): array
    {
        if ($kind === 'artist') {
            return self::discoverArtists($db, $uid, $from, $to);
        }
        $id = ['artist' => 'artist_id', 'release' => 'release_id', 'track' => 'track_id'][$kind];
        $nameCol = ['artist' => 'artist_name', 'release' => 'release_name', 'track' => 'track_name'][$kind];
        $extra = $kind === 'release' ? " AND release_name IS NOT NULL AND release_name <> ''" : '';
        $range = "user_id = ? AND listened_at >= ? AND listened_at < ? AND {$id} IS NOT NULL{$extra}";

        // Candidates are grouped first, so the "heard before?" check runs once per item (an index seek), not once per listen.
        $cand = "SELECT {$id} AS id FROM listens WHERE {$range} GROUP BY {$id}";
        if ($from <= 0 && $to >= self::FAR_FUTURE) {
            // Whole history: everything is new, and the shared yearly pass already knows how many items there are and the most played.
            $all = self::yearPass($db, $uid, $kind, self::allYearRanges($db, $uid))['all'] ?? ['total' => 0, 'top' => null];
            $top = null;
            if ($all['top'] !== null) {
                $r = self::itemRow($db, $uid, $kind, $all['top']['id'], $from, $to, $all['top']['plays']);
                if ($r !== null) {
                    $top = self::discoveryItem($db, $uid, $from, $to, $kind, $id, $r + ['id' => $all['top']['id']]);
                }
            }

            return ['total' => (int)$all['total'], 'fresh' => (int)$all['total'], 'pct' => $all['total'] > 0 ? 100.0 : 0.0, 'top' => $top];
        }
        // Only ids and counts are grouped (answered from an index); the names of the single winner are read afterwards.
        $inner = "SELECT {$id} AS id, COUNT(*) AS plays FROM listens WHERE {$range} GROUP BY {$id}";
        $win = null;
        if ($from > 0) {
            // New: first listen ever (firsts(), shared by every period) not before the period. Most played first, then lowest id.
            $firsts = self::firsts($db, $uid, $to)[$id];
            $q = $db->prepare($inner);
            $q->execute([$uid, $from, $to]);
            $total = $fresh = 0;
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                $total++;
                if (($firsts[(int)$r[0]] ?? $from) < $from) {
                    continue;
                }
                $fresh++;
                if ($win === null || (int)$r[1] > $win['plays'] || ((int)$r[1] === $win['plays'] && (int)$r[0] < $win['id'])) {
                    $win = ['id' => (int)$r[0], 'plays' => (int)$r[1]];
                }
            }
        } else {
            $q = $db->prepare("SELECT COUNT(*) FROM ({$cand}) c");
            $q->execute([$uid, $from, $to]);
            $total = $fresh = (int)$q->fetchColumn();
            if ($fresh > 0) {
                $q = $db->prepare("SELECT c.id, c.plays FROM ({$inner}) c ORDER BY c.plays DESC, c.id LIMIT 1");
                $q->execute([$uid, $from, $to]);
                $win = $q->fetch() ?: null;
            }
        }

        $top = null;
        if ($win !== null) {
            $d = $db->prepare("SELECT {$nameCol} AS name, artist_id, artist_name, release_id, release_name FROM listens WHERE user_id = ? AND {$id} = ? AND listened_at >= ? AND listened_at < ? ORDER BY listened_at DESC LIMIT 1");
            $d->execute([$uid, (int)$win['id'], $from, $to]);
            $r = $d->fetch();
            if ($r) {
                $top = self::discoveryItem($db, $uid, $from, $to, $kind, $id, $r + ['id' => (int)$win['id'], 'plays' => (int)$win['plays']]);
            }
        }

        return ['total' => $total, 'fresh' => $fresh, 'pct' => $total > 0 ? $fresh / $total * 100 : 0.0, 'top' => $top];
    }

    /** discover() for artists, counted under the artists the listens are credited to (see CreditedArtists). */
    private static function discoverArtists(PDO $db, int $uid, int $from, int $to): array
    {
        if ($from <= 0 && $to >= self::FAR_FUTURE) {   // whole history: everything is new; the shared yearly pass knows the rest
            $all = CreditedArtists::yearPass($db, $uid, self::allYearRanges($db, $uid))['all'] ?? ['total' => 0, 'top' => null];
            $top = $all['top'] !== null ? CreditedArtists::item($db, $uid, $all['top']['id'], $all['top']['plays'], $from, $to) : null;

            return ['total' => (int)$all['total'], 'fresh' => (int)$all['total'], 'pct' => $all['total'] > 0 ? 100.0 : 0.0, 'top' => $top];
        }
        $stats = CreditedArtists::period($db, $uid, $from, $to);
        $total = count($stats);
        $fresh = CreditedArtists::fresh($db, $uid, $from, $stats, self::firsts($db, $uid, $to));
        $top = null;
        foreach ($fresh as $aid => $st) {   // most played first
            $top = CreditedArtists::item($db, $uid, (int)$aid, $st['plays'], $from, $to);
            if ($top !== null) {
                break;
            }
        }

        return ['total' => $total, 'fresh' => count($fresh), 'pct' => $total > 0 ? count($fresh) / $total * 100 : 0.0, 'top' => $top];
    }

    private static function discoveryItem(PDO $db, int $uid, int $from, int $to, string $kind, string $idCol, array $r): array
    {
        $itemId = (int)$r['id'];
        $aid = !empty($r['artist_id']) ? (int)$r['artist_id'] : null;
        $rid = !empty($r['release_id']) ? (int)$r['release_id'] : null;
        $name = (string)$r['name'];
        $artist = (string)($r['artist_name'] ?? '');
        if ($kind === 'release') {
            $label = Library::releaseLabels($db, $uid, [$itemId])[$itemId] ?? null;
            if ($label !== null) {
                $aid = $label['artist_id'];
                $artist = $label['label'];
            }
        }
        if ($kind === 'track') {
            $label = Library::trackLabels($db, $uid, [$itemId])[$itemId] ?? null;
            if ($label !== null) {
                $aid = $label['artist_id'];
                $artist = $label['label'];
            }
        }

        if ($kind === 'artist') {
            return ['aid' => $itemId, 'name' => $name, 'href' => artist_href($itemId, $name), 'art' => self::artistCover($db, $uid, $name, $from, $to, $itemId),
                    'sub' => null, 'subHref' => null, 'plays' => (int)$r['plays']];
        }

        // Cover fallback: the MBID the scrobbles carried (read for this one item only).
        $m = $db->prepare("SELECT metadata_json FROM listens WHERE user_id = ? AND {$idCol} = ? AND listened_at >= ? AND listened_at < ? LIMIT 1");
        $m->execute([$uid, $itemId, $from, $to]);
        $art = Library::artworkUrl($db, $uid, $rid, json_decode((string)$m->fetchColumn(), true) ?: []);

        $href = $kind === 'release'
            ? release_href($aid, $artist, $itemId, $name)
            : track_href($aid, $artist, $rid, (string)($r['release_name'] ?? ''), $itemId, $name);

        return ['name' => $name, 'href' => $href, 'art' => $art, 'sub' => $artist, 'subHref' => artist_href($aid, $artist), 'subAid' => $aid, 'plays' => (int)$r['plays']];
    }

    /* ------------------------------------------------------------------ distribution charts */

    /**
     * Hour of day, day of week and month of year distributions of the period (vertical bar charts).
     * Listens are counted in 15-minute buckets in SQL (every time zone offset is a multiple of 15 minutes, so a bucket never
     * straddles an hour, day or month boundary) and sorted into local hours / days / months here, in the server's time zone.
     *
     * @return array<string,array{title:string,subtitle:string,items:list<array{label:string,count:int,pct:float,tip:string}>}>
     */
    private static function charts(PDO $db, int $uid, int $from, int $to, string $level): array
    {
        // Grouped by local hour and by local day in SQL (see LocalTime): a few thousand rows instead of one per 15 minutes.
        $hours = LocalTime::perLocalHour($db, $uid, $from, $to);
        $days = array_fill(0, 7, 0);
        $months = array_fill(0, 12, 0);
        foreach (LocalTime::perLocalDay($db, $uid, $from, $to) as $dayNumber => $c) {
            [$n, $m] = explode('-', gmdate('N-n', (int)$dayNumber * 86400));
            $days[(int)$n - 1] += $c;
            $months[(int)$m - 1] += $c;
        }

        $hourLabels = [];
        $hourNames = [];
        for ($h = 0; $h < 24; $h++) {
            $hourLabels[] = $h . 'h';
            $hourNames[] = sprintf('%02d:00–%02d:59', $h, $h);
        }
        // Names in the page's language: a known Monday (2024-01-01) and the first of each month of 2024, written with I18n::date().
        $dayNames = $dayShort = $monthNames = $monthShort = [];
        for ($i = 0; $i < 7; $i++) {
            $ts = mktime(12, 0, 0, 1, 1 + $i, 2024);
            $dayNames[] = \App\I18n::date('l', $ts);
            $dayShort[] = \App\I18n::date('D', $ts);
        }
        for ($i = 0; $i < 12; $i++) {
            $ts = mktime(12, 0, 0, $i + 1, 1, 2024);
            $monthNames[] = \App\I18n::date('F', $ts);
            $monthShort[] = \App\I18n::date('M', $ts);
        }

        $charts = [
            'hours' => self::chart(\App\I18n::text('Hours'), \App\I18n::text('Listens by hour of the day'), $hourLabels, $hourNames, $hours),
            'days' => self::chart(\App\I18n::text('Weekdays'), \App\I18n::text('Listens by day of the week'), $dayShort, $dayNames, $days),
        ];
        if ($level !== 'month') {
            $charts['months'] = self::chart(\App\I18n::text('Months'), \App\I18n::text('Listens by month of the year'), $monthShort, $monthNames, $months);
        }

        return $charts;
    }

    /**
     * The all-time page's hour / day / month charts and growth chart, for the bottom of the Overview.
     *
     * @return array{charts: array<string, array>, growth: ?array}
     */
    public static function overviewCharts(PDO $db, int $uid): array
    {
        return ['charts' => self::charts($db, $uid, 0, self::FAR_FUTURE, 'all'), 'growth' => self::growth($db, $uid)];
    }

    /* ------------------------------------------------------------------ growth chart (all-time page) */

    /**
     * Cumulative scrobbles, artists, releases and tracks at the end of every local month, from the month of the first scrobble to
     * this month. An artist / release / track counts from the month it was first heard; items are counted on ids, like the yearly
     * passes. Returns null without listens.
     *
     * @return ?array{months:list<array{label:string,year:int,month:int,scrobbles:int,artists:int,releases:int,tracks:int}>}
     */
    public static function growth(PDO $db, int $uid): ?array
    {
        $bounds = LocalTime::bounds($db, $uid, 0, self::FAR_FUTURE);
        if ($bounds === null) {
            return null;
        }
        $now = time();
        $y0 = (int)date('Y', $bounds[0]);
        $m0 = (int)date('n', $bounds[0]);
        $count = ((int)date('Y', $now) - $y0) * 12 + (int)date('n', $now) - $m0 + 1;
        if ($count < 1) {
            $count = 1;
        }
        // Local day number (days since 1970-01-01 in the server's time zone) => month index from the first month.
        $monthOf = static function (int $day) use ($y0, $m0, $count): int {
            [$y, $m] = explode('-', gmdate('Y-n', $day * 86400));

            return max(0, min($count - 1, ((int)$y - $y0) * 12 + (int)$m - $m0));
        };

        $series = ['scrobbles' => array_fill(0, $count, 0)];
        foreach (LocalTime::perLocalDay($db, $uid, 0, self::FAR_FUTURE) as $day => $c) {   // shared with the hour/day/month charts
            $series['scrobbles'][$monthOf((int)$day)] += $c;
        }

        // First listen of every item (GROUP BY id over the (user_id, id, listened_at) indexes), then those firsts grouped by local day.
        $off = LocalTime::offsetSql($bounds[0], $bounds[1] + 1);
        foreach (['artists' => 'artist_id', 'releases' => 'release_id', 'tracks' => 'track_id'] as $key => $idCol) {
            $series[$key] = array_fill(0, $count, 0);
            $q = $db->prepare("SELECT (listened_at + ({$off})) / 86400 AS d, COUNT(*) FROM (SELECT MIN(listened_at) AS listened_at FROM listens WHERE user_id = ? AND {$idCol} IS NOT NULL GROUP BY {$idCol}) GROUP BY d");
            $q->execute([$uid]);
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                $series[$key][$monthOf((int)$r[0])] += (int)$r[1];
            }
        }

        $months = [];
        $run = ['scrobbles' => 0, 'artists' => 0, 'releases' => 0, 'tracks' => 0];
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y0, $m0));
        for ($i = 0; $i < $count; $i++) {
            $d = $start->modify('+' . $i . ' month');
            foreach ($run as $key => $v) {
                $run[$key] = $v + $series[$key][$i];
            }
            $months[] = ['label' => \App\I18n::date('F Y', $d->getTimestamp()), 'year' => (int)$d->format('Y'), 'month' => (int)$d->format('n')] + $run;
        }

        return ['months' => $months];
    }

    /**
     * Axis tops of a two-axis chart. Both axes use the same number of equal steps (4, 5 or 6, so their gridlines line up), each step
     * being a "nice" value (1, 2, 2.5 or 5 times a power of ten); the step count is the one that leaves the least empty room on the
     * two axes together.
     *
     * @return array{steps:int,left:float,right:float}
     */
    public static function dualAxis(float $leftMax, float $rightMax): array
    {
        $nice = static function (float $v): float {
            if ($v <= 0) {
                return 1.0;
            }
            $p = 10 ** floor(log10($v));
            foreach ([1, 2, 2.5, 5, 10] as $f) {
                if ($f * $p >= $v - 1e-9) {
                    return $f * $p;
                }
            }

            return 10 * $p;
        };
        $best = null;
        foreach ([4, 5, 6] as $n) {
            $left = $nice($leftMax / $n) * $n;
            $right = $nice($rightMax / $n) * $n;
            $waste = ($left - $leftMax) / $left + ($right - $rightMax) / $right;
            if ($best === null || $waste < $best['waste'] - 1e-9) {
                $best = ['steps' => $n, 'left' => $left, 'right' => $right, 'waste' => $waste];
            }
        }
        unset($best['waste']);

        return $best;
    }

    /** Bars are linear: height = count / largest count of the chart. */
    private static function chart(string $title, string $subtitle, array $labels, array $names, array $counts): array
    {
        $max = max(1, max($counts));
        $sum = array_sum($counts);
        $items = [];
        foreach ($counts as $i => $c) {
            $items[] = [
                'label' => $labels[$i],
                'count' => $c,
                'pct' => $c / $max * 100,
                'tip' => \App\I18n::text('{name}: {count}', ['name' => $names[$i], 'count' => \App\I18n::plural((int)$c, '{n} listen', '{n} listens')]) . ($sum > 0 ? ' (' . \App\I18n::number($c / $sum * 100, 1) . ' %)' : ''),
            ];
        }

        return ['title' => $title, 'subtitle' => $subtitle, 'items' => $items];
    }

    /** Bars of a top list are linear against the first (largest) entry of that same list. */
    private static function scale(array $items): array
    {
        $max = $items !== [] ? max(1, (int)$items[0]['plays']) : 1;
        foreach ($items as &$i) {
            $i['pct'] = $i['plays'] / $max * 100;
        }
        unset($i);

        return $items;
    }
}
