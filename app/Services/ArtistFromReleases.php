<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Fills the missing MusicBrainz artist MBIDs from the releases that already have one.
 *
 * A release with an MBID is looked up on MusicBrainz (one request per second, shared with the other workers) and its artist
 * credits are read. When exactly ONE credited artist has the same name as our artist (NameMatcher: case, accents, "&"/"and",
 * leading "The"), that artist's MBID is stored. Nothing is guessed: an artist that is not on the release, a name that matches
 * several credits, or an MBID that another artist of the library already has, are reported and left alone.
 *
 * Every artist is checked once (table artist_release_checks); "Retry" checks the ones without result again.
 */
final class ArtistFromReleases
{
    private const MAX_RELEASES = 3;

    /** WHERE part: artists still without MBID, not combined credits, not locked, not checked yet, with at least one release that has an MBID. */
    private const ELIGIBLE = "a.mbid_locked = 0 AND (a.mbid IS NULL OR a.mbid = '')
        AND NOT EXISTS (SELECT 1 FROM artist_credits c WHERE c.artist_id = a.id)
        AND NOT EXISTS (SELECT 1 FROM artist_release_checks k WHERE k.artist_id = a.id)
        AND (EXISTS (SELECT 1 FROM releases r WHERE r.artist_id = a.id AND length(r.mbid) = 36)
             OR EXISTS (SELECT 1 FROM tracks t JOIN releases r ON r.id = t.release_id WHERE t.artist_id = a.id AND length(r.mbid) = 36))";

    /** ELIGIBLE, without the artists nobody sees (every listen credited to other artists). */
    private static function eligible(PDO $db): string
    {
        return self::ELIGIBLE . ' AND ' . Merger::notHiddenSql($db, 'a.id');
    }

    /** @return array{pending:int,filled:int,nomatch:int} */
    public static function stats(PDO $db): array
    {
        $pending = (int)$db->query('SELECT COUNT(*) FROM artists a WHERE ' . self::eligible($db))->fetchColumn();
        $rows = $db->query('SELECT result, COUNT(*) FROM artist_release_checks GROUP BY result')->fetchAll(PDO::FETCH_KEY_PAIR);
        $filled = (int)($rows['set'] ?? 0);

        return ['pending' => $pending, 'filled' => $filled, 'nomatch' => array_sum(array_map('intval', $rows)) - $filled];
    }

    /** Put the artists that were checked without result back in the queue. */
    public static function retry(PDO $db): int
    {
        return (int)$db->exec("DELETE FROM artist_release_checks WHERE result <> 'set'");
    }

    public static function remaining(PDO $db, int $cursor): int
    {
        $q = $db->prepare('SELECT COUNT(*) FROM artists a WHERE a.id > ? AND ' . self::eligible($db));
        $q->execute([$cursor]);

        return (int)$q->fetchColumn();
    }

    /** @return list<array{id:int|string,name:string}> */
    public static function queue(PDO $db, int $cursor, int $limit): array
    {
        $q = $db->prepare('SELECT a.id, a.name FROM artists a WHERE a.id > ? AND ' . self::eligible($db) . ' ORDER BY a.id LIMIT ?');
        $q->bindValue(1, $cursor, PDO::PARAM_INT);
        $q->bindValue(2, $limit, PDO::PARAM_INT);
        $q->execute();

        return $q->fetchAll();
    }

    /** @return list<array{id:int,mbid:string,title:string}> */
    private static function releases(PDO $db, int $artistId): array
    {
        $q = $db->prepare("SELECT r.id, r.mbid, r.title FROM releases r
                           WHERE length(r.mbid) = 36 AND (r.artist_id = :a OR r.id IN (SELECT release_id FROM tracks WHERE artist_id = :a))
                           ORDER BY r.id DESC LIMIT " . self::MAX_RELEASES);
        $q->execute([':a' => $artistId]);

        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'mbid' => (string)$r['mbid'], 'title' => (string)$r['title']], $q->fetchAll());
    }

    private static function record(PDO $db, int $artistId, string $result, string $detail): void
    {
        $db->prepare('INSERT OR REPLACE INTO artist_release_checks (artist_id, result, detail, checked_at) VALUES (?,?,?,?)')
           ->execute([$artistId, $result, substr($detail, 0, 500), time()]);
    }

    /**
     * Credited artists of a release: list of [name, artist name, artist mbid]. Cached for the request (collaborations share releases).
     *
     * @return list<array{0:string,1:string,2:string}>|null null when MusicBrainz does not know the release
     */
    private static function credits(string $releaseMbid): ?array
    {
        static $cache = [];
        if (array_key_exists($releaseMbid, $cache)) {
            return $cache[$releaseMbid];
        }
        $r = \mb_get('https://musicbrainz.org/ws/2/release/' . rawurlencode($releaseMbid) . '?inc=artist-credits&fmt=json');
        if ($r['status'] === 404 || $r['status'] === 400) {
            return $cache[$releaseMbid] = null;
        }
        if ($r['body'] === false || $r['status'] !== 200) {
            throw new \RuntimeException($r['error'] ?: 'MusicBrainz HTTP ' . $r['status']);
        }
        $data = json_decode((string)$r['body'], true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ((array)($data['artist-credit'] ?? []) as $c) {
            $id = is_array($c) ? (string)($c['artist']['id'] ?? '') : '';
            if (preg_match('/^[a-f0-9-]{36}$/', $id) === 1) {
                $out[] = [(string)($c['name'] ?? ''), (string)($c['artist']['name'] ?? ''), $id];
            }
        }

        return $cache[$releaseMbid] = $out;
    }

    /**
     * One bounded chunk. Same shape as artist_run_batch(): lines, ok (MBID stored), failed (no match), review (needs a look), backoff, cursor.
     *
     * @param list<array{id:int|string,name:string}> $artists
     * @return array<string,mixed>
     */
    public static function run(PDO $db, array $artists): array
    {
        $lines = [];
        $ok = $failed = $review = $attempted = 0;
        $backoff = false;
        $cursor = null;

        // MusicBrainz asked us (or the automatic lookup after a scrobble) to slow down a moment ago: do not add to the load.
        if (\batch_cooldown_active()) {
            $left = max(1, (int)ceil((float)(\batch_lock_state()['cool'] ?? 0) - microtime(true)));

            return ['lines' => [['level' => 'warn', 'text' => 'MusicBrainz asked to slow down a moment ago; waiting about ' . $left . ' s.']],
                'ok' => 0, 'failed' => 0, 'review' => 0, 'backoff' => true, 'cursor' => null];
        }

        foreach ($artists as $a) {
            if ($attempted > 0 && \batch_elapsed() > \batch_limits()['budget']) {
                break;
            }
            $attempted++;
            $aid = (int)$a['id'];
            $name = (string)$a['name'];
            $href = \purl('/artist/' . $aid . \slug_tail($name));

            try {
                $found = null;       // [mbid, release title]
                $seen = 0;
                $ambiguous = false;
                foreach (self::releases($db, $aid) as $rel) {
                    $credits = self::credits($rel['mbid']);
                    if ($credits === null) {
                        continue;
                    }
                    $seen++;
                    $ids = [];
                    foreach ($credits as [$credited, $official, $id]) {
                        if (NameMatcher::same($name, $credited) || NameMatcher::same($name, $official)) {
                            $ids[$id] = true;
                        }
                    }
                    if (count($ids) === 1) {
                        $found = [array_key_first($ids), $rel['title']];
                        break;
                    }
                    if (count($ids) > 1) {
                        $ambiguous = true;
                    }
                }

                if ($found !== null) {
                    $other = Merger::freeMbid($db, $found[0], $aid);   // a left-over or merged-away holder gives it up
                    if ($other !== null) {
                        $on = $db->prepare('SELECT name FROM artists WHERE id = ?');
                        $on->execute([$other]);
                        $msg = 'MBID ' . $found[0] . ' already belongs to ' . (string)$on->fetchColumn() . ' (#' . $other . '): same artist twice? merge them';
                        self::record($db, $aid, 'taken', $msg);
                        $review++;
                        $lines[] = ['level' => 'warn', 'label' => $name, 'href' => $href, 'text' => ': ' . $msg . '.'];
                    } else {
                        $db->prepare("UPDATE artists SET mbid = ?, last_error = NULL WHERE id = ? AND (mbid IS NULL OR mbid = '')")->execute([$found[0], $aid]);
                        $db->prepare('DELETE FROM artist_candidates WHERE artist_id = ?')->execute([$aid]);
                        self::record($db, $aid, 'set', $found[0]);
                        $ok++;
                        $lines[] = ['level' => 'ok', 'label' => $name, 'href' => 'https://musicbrainz.org/artist/' . $found[0], 'text' => ' (from the release "' . $found[1] . '")'];
                    }
                } else {
                    $why = $ambiguous ? 'several credited artists share this name on the release' : ($seen === 0 ? 'MusicBrainz does not know the release(s)' : 'not among the credited artists of the release(s)');
                    self::record($db, $aid, $ambiguous ? 'ambiguous' : 'nomatch', $why);
                    $failed++;
                    $lines[] = ['level' => 'error', 'label' => $name, 'href' => $href, 'text' => ': ' . $why];
                }
            } catch (\UpstreamThrottled $e) {
                $backoff = true;
                \batch_cooldown_set(120);   // the automatic lookup and the other workers stay quiet too
                $lines[] = ['level' => 'warn', 'text' => 'Upstream rate limit (' . $e->getMessage() . '). Pausing; "' . $name . '" was not counted.'];
                break;
            } catch (Throwable $e) {
                // Out of time on a later artist: left for the next request. On the first one it would happen again, for ever:
                // counted as an error instead. Left unchecked, so that the next run tries it again.
                if ($e instanceof \DeadlineReached && $attempted > 1) {
                    $lines[] = ['level' => 'info', 'text' => 'Time limit for this request reached; continuing in the next one.'];
                    break;
                }
                $msg = $e instanceof \DeadlineReached ? 'MusicBrainz answered too slowly (time limit of the request reached); try again later' : substr($e->getMessage(), 0, 300);
                $failed++;
                $lines[] = ['level' => 'error', 'label' => $name, 'text' => ': ' . $msg . ' (will be tried again)'];
                $cursor = $aid;
                continue;
            }
            $cursor = $aid;
        }

        return ['lines' => $lines, 'ok' => $ok, 'failed' => $failed, 'review' => $review, 'backoff' => $backoff, 'cursor' => $cursor];
    }
}
