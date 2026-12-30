<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Combined artist credits such as "AK420 & Alcynoos".
 *
 * Scrobblers write several artists into one artist field, so such a credit is ONE row in `artists` but several artists on
 * MusicBrainz. `artist_credits` keeps one row per credited artist, in order, with the text that joins it to the next one
 * and, once known, its MusicBrainz artist MBID. `artist_credit_candidates` holds the search results to pick from when a
 * credited artist could not be matched automatically.
 */
final class ArtistCredits
{
    /** Symbols split anywhere; words only when they stand alone between spaces. The whole separator is captured. */
    private const SEPARATOR = '~(\s*(?:[&×/,;]|(?<=\s)(?:and|x|vs\.?|with|feat\.?|ft\.?|featuring|\+)(?=\s))\s*)~iu';

    /** "A (feat. B)" is the same as "A feat. B": the brackets belong to the separator. */
    private const BRACKETED_FEATURE = '~\s*[\(\[]\s*((?:feat\.?|ft\.?|featuring|with|vs\.?)\s+[^\)\]]+)[\)\]]~iu';

    /* ------------------------------------------------------------------ splitting */

    /**
     * Split a credit into its artists.
     *
     *   "AK420 & Alcynoos"           => AK420 (join " & "), Alcynoos
     *   "A feat. B", "A (feat. B)"   => A, B
     *   "A x B", "A vs. B", "A / B", "A, B; C", "A with B", "A + B", "A and B"
     *
     * Returns [] when the credit does not look combined (fewer than two names). Callers only use the result as a
     * fallback, so bands such as "Hall & Oates" are still looked up as a whole first.
     *
     * @return list<array{name:string,join:string}>
     */
    public static function split(string $credit): array
    {
        $credit = preg_replace(self::BRACKETED_FEATURE, ' $1', $credit) ?? $credit;

        $pieces = preg_split(self::SEPARATOR, $credit, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($pieces)) {
            return [];
        }

        // $pieces alternates: name, separator, name, separator, ..., name
        $parts = [];
        $seen = [];
        $count = count($pieces);
        for ($i = 0; $i < $count; $i += 2) {
            $name = trim($pieces[$i]);
            $key = Library::lookupKey($name);
            if ($name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $parts[] = ['name' => $name, 'join' => (string)($pieces[$i + 1] ?? '')];
        }

        if (count($parts) < 2) {
            return [];
        }
        $parts[count($parts) - 1]['join'] = '';

        return $parts;
    }

    /** @return list<string> the individual names, or [] when the credit does not look combined */
    public static function parts(string $credit): array
    {
        return array_map(static fn(array $part): string => $part['name'], self::split($credit));
    }

    /* ------------------------------------------------------------------ storage */

    /** @return list<array{position:int,name:string,join_phrase:string,mbid:?string,last_error:?string}> */
    /**
     * The members of a combined artist, for showing each one with its own link: name (with the user's renames), the text that
     * joins it to the next one, and the id of its own artist row (null when it has none). [] when the artist is not a combination
     * (no credits, credits hidden, or fewer than two members). Memoised per request.
     *
     * @return list<array{id:?int,name:string,join:string}>
     */
    public static function members(PDO $db, int $uid, int $artistId): array
    {
        static $memo = [];
        if ($artistId <= 0) {
            return [];
        }
        if (array_key_exists($artistId, $memo)) {
            return $memo[$artistId];
        }
        $rows = self::isOff($db, $artistId) ? [] : self::forArtist($db, $artistId);
        $out = [];
        if (count($rows) >= 2) {
            foreach ($rows as $r) {
                $id = self::artistFor($db, (string)$r['name'], $r['mbid'] ?? null, $artistId, !empty($r['locked']));
                $name = $id !== null ? (string)UserNames::name($db, $uid, 'artist', $id, (string)$r['name']) : (string)$r['name'];
                $out[] = ['id' => $id, 'name' => $name, 'join' => (string)($r['join_phrase'] ?? ''), 'mbid' => (string)($r['mbid'] ?? '')];
            }
        }
        return $memo[$artistId] = $out;
    }

    public static function forArtist(PDO $db, int $artistId): array
    {
        $q = $db->prepare('SELECT position, name, join_phrase, mbid, last_error, locked FROM artist_credits WHERE artist_id = ? ORDER BY position');
        $q->execute([$artistId]);

        return $q->fetchAll();
    }

    /**
     * Replace the credit rows of an artist. Entries that carry an 'mbid' keep it; 'locked' (with its 'note') keeps one without.
     *
     * @param list<array{name:string,join?:string,mbid?:?string}> $parts
     */
    public static function replace(PDO $db, int $artistId, array $parts): void
    {
        $db->prepare('DELETE FROM artist_credits WHERE artist_id = ?')->execute([$artistId]);
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ?')->execute([$artistId]);

        $insert = $db->prepare('INSERT INTO artist_credits (artist_id, position, name, join_phrase, mbid, locked, last_error) VALUES (?,?,?,?,?,?,?)');
        foreach (array_values($parts) as $position => $part) {
            $insert->execute([$artistId, $position, $part['name'], $part['join'] ?? '', $part['mbid'] ?? null, empty($part['locked']) ? 0 : 1, $part['note'] ?? null]);
        }
        self::ensureArtists($db, $artistId);
        ArtistEdits::creditsChanged($db, $artistId);
    }

    public static function setMbid(PDO $db, int $artistId, int $position, string $mbid): void
    {
        $db->prepare('UPDATE artist_credits SET mbid = ?, last_error = NULL, locked = 0 WHERE artist_id = ? AND position = ?')->execute([$mbid, $artistId, $position]);
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ? AND position = ?')->execute([$artistId, $position]);
        self::ensureArtists($db, $artistId);
        ArtistEdits::creditsChanged($db, $artistId);
    }

    /* ------------------------------------------------------------------ credited artists as artists of their own */

    /**
     * The `artists` row of a credited artist (one that has its own artist page): by MusicBrainz MBID, otherwise by name
     * (case-insensitive). A same-named artist whose MBID differs is somebody else and is not matched. A credited artist marked
     * as having no MBID ($noMbid: "Not on MusicBrainz", or its MBID deleted) is not any same-named artist that has one.
     */
    public static function artistFor(PDO $db, string $name, ?string $mbid, int $excludeId = 0, bool $noMbid = false): ?int
    {
        $mbid = strtolower(trim((string)$mbid));
        if (preg_match('/^[a-f0-9-]{36}$/', $mbid) !== 1) {
            $mbid = '';
        }

        if ($mbid !== '') {
            $q = $db->prepare('SELECT id FROM artists WHERE mbid = ? AND id <> ? ORDER BY id LIMIT 1');
            $q->execute([$mbid, $excludeId]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return (int)$id;
            }
        }

        $q = $db->prepare('SELECT id, mbid FROM artists WHERE name = ? COLLATE NOCASE AND id <> ? ORDER BY id');
        $q->execute([trim($name), $excludeId]);
        foreach ($q->fetchAll() as $row) {
            $other = strtolower(trim((string)$row['mbid']));
            if ($other === '' || $other === $mbid || ($mbid === '' && !$noMbid)) {
                return (int)$row['id'];
            }
        }

        return null;
    }

    /**
     * The combined artists ("A & B") whose credits include this artist: the other direction of artistFor(), same matching rule.
     * Nothing is copied: releases and listens stay on the combined artist, this only finds them.
     *
     * @return list<array{id:int|string,name:string}>
     */
    public static function combinedFor(PDO $db, int $artistId): array
    {
        $q = $db->prepare('SELECT name, mbid FROM artists WHERE id = ?');
        $q->execute([$artistId]);
        $me = $q->fetch();
        if (!$me) {
            return [];
        }
        $mbid = strtolower(trim((string)$me['mbid']));
        if (preg_match('/^[a-f0-9-]{36}$/', $mbid) !== 1) {
            $mbid = '';
        }

        $q = $db->prepare(
            "SELECT DISTINCT a.id AS id, a.name AS name
             FROM artist_credits c JOIN artists a ON a.id = c.artist_id
             WHERE c.artist_id <> :id
               AND ((:mbid <> '' AND c.mbid = :mbid)
                    OR (c.name = :name COLLATE NOCASE AND (((c.mbid IS NULL OR c.mbid = '') AND (c.locked = 0 OR :mbid = '')) OR :mbid = '')))
             ORDER BY a.name"
        );
        $q->execute([':id' => $artistId, ':mbid' => $mbid, ':name' => trim((string)$me['name'])]);

        return $q->fetchAll();
    }

    /**
     * Make sure every credited artist with a known MBID has an artist row, so it has an artist page that can list the
     * combined releases. An existing artist (same MBID, or same name without a conflicting MBID) is reused, never duplicated;
     * a same-named artist with another MBID is somebody else, so the credit gets an artist of its own (artists may share a name).
     */
    public static function ensureArtists(PDO $db, int $artistId): void
    {
        foreach (self::forArtist($db, $artistId) as $row) {
            $mbid = strtolower(trim((string)($row['mbid'] ?? '')));
            if (preg_match('/^[a-f0-9-]{36}$/', $mbid) !== 1) {
                continue;
            }
            if (self::artistFor($db, (string)$row['name'], $mbid, $artistId) !== null) {
                continue;
            }
            $db->prepare('INSERT OR IGNORE INTO artists (name, mbid) VALUES (?, ?)')->execute([trim((string)$row['name']), $mbid]);
        }
    }

    public static function setError(PDO $db, int $artistId, int $position, string $message): void
    {
        $db->prepare('UPDATE artist_credits SET last_error = ? WHERE artist_id = ? AND position = ?')->execute([$message, $artistId, $position]);
    }

    /** @param list<array<string,mixed>> $candidates as returned by artist_match() */
    public static function saveCandidates(PDO $db, int $artistId, int $position, array $candidates): void
    {
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ? AND position = ?')->execute([$artistId, $position]);

        $insert = $db->prepare(
            'INSERT OR REPLACE INTO artist_credit_candidates (artist_id, position, mbid, name, disambiguation, type, country, begin_year, score, rank, fetched_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach (array_values($candidates) as $rank => $c) {
            $insert->execute([$artistId, $position, $c['mbid'], $c['name'], $c['disambiguation'], $c['type'], $c['country'], $c['begin'], $c['score'], $rank, time()]);
        }
    }

    /** MBIDs of all credited artists, in order; [] when there are no credits or any of them is still unknown. */
    public static function mbids(PDO $db, int $artistId): array
    {
        $rows = self::forArtist($db, $artistId);
        if ($rows === []) {
            return [];
        }

        $mbids = [];
        foreach ($rows as $row) {
            if (empty($row['mbid'])) {
                return [];
            }
            $mbids[] = (string)$row['mbid'];
        }

        return $mbids;
    }

    /**
     * Bring artists.last_error in line with the credits: cleared when every credited artist is known, otherwise it says
     * what is missing. (The combined artist itself never has an MBID of its own.)
     */
    public static function refreshStatus(PDO $db, int $artistId): void
    {
        $rows = self::forArtist($db, $artistId);
        if ($rows === []) {
            return;
        }

        $unknown = array_values(array_filter($rows, static fn(array $row): bool => empty($row['mbid'])));
        if ($unknown === []) {
            $message = null;
        } else {
            $q = $db->prepare('SELECT COUNT(*) FROM artist_credit_candidates WHERE artist_id = ?');
            $q->execute([$artistId]);
            $message = (int)$q->fetchColumn() > 0
                ? 'Needs review: pick the MusicBrainz artist for ' . implode(', ', array_column($unknown, 'name'))
                : 'No MusicBrainz match for: ' . implode(', ', array_column($unknown, 'name'));
        }

        $db->prepare("UPDATE artists SET mbid = CASE WHEN mbid IS NULL THEN '' ELSE mbid END, last_error = ? WHERE id = ?")->execute([$message, $artistId]);
    }

    /**
     * Fill the credits straight from a scrobble that lists one artist MBID per credited artist (no API call).
     * Does nothing when the number of MBIDs does not match the number of names, or when the credits are already complete.
     *
     * @param list<string> $mbids in credit order
     */
    public static function fromScrobble(PDO $db, int $artistId, string $credit, array $mbids): bool
    {
        if (self::isManual($db, $artistId) || self::isOff($db, $artistId) || self::hasLocked($db, $artistId)) {
            return false;   // defined, hidden or edited by hand: automatic parsing must not overwrite it
        }
        $parts = self::split($credit);
        if ($parts === [] || count($parts) !== count($mbids)) {
            return false;
        }
        if (self::mbids($db, $artistId) !== []) {
            return false;
        }

        foreach ($parts as $position => $part) {
            $parts[$position]['mbid'] = $mbids[$position];
        }
        self::replace($db, $artistId, $parts);
        self::refreshStatus($db, $artistId);

        return true;
    }

    /* ------------------------------------------------------------------ credits defined by hand */

    /** True when the user split this artist into its credited artists by hand: automatic name parsing must then leave the credits alone. */
    public static function isManual(PDO $db, int $artistId): bool
    {
        $q = $db->prepare('SELECT credits_manual FROM artists WHERE id = ?');
        $q->execute([$artistId]);

        return (int)$q->fetchColumn() === 1;
    }

    /**
     * Define the credited artists of an artist by hand, whatever its name looks like ("Pedro Lima E Os Leonenses" => Pedro Lima,
     * Os Leonenses). Names without an MBID are looked up later (Refresh, or "Look up" on the credited artists card).
     *
     * @param list<array{name:string,join?:string,mbid?:?string}> $parts
     */
    public static function saveManual(PDO $db, int $artistId, array $parts): void
    {
        self::replace($db, $artistId, $parts);
        $db->prepare('UPDATE artists SET credits_manual = 1, credits_off = 0 WHERE id = ?')->execute([$artistId]);
        self::refreshStatus($db, $artistId);
        ArtistEdits::creditsChanged($db, $artistId);   // again: replace() ran while its credits may still have been hidden
    }

    /** Remove the credited artists (hand-made or automatic) and go back to automatic name parsing. */
    public static function clear(PDO $db, int $artistId): void
    {
        $db->prepare('DELETE FROM artist_credits WHERE artist_id = ?')->execute([$artistId]);
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ?')->execute([$artistId]);
        $db->prepare('UPDATE artists SET credits_manual = 0, last_error = NULL WHERE id = ?')->execute([$artistId]);
        ArtistEdits::creditsChanged($db, $artistId);
    }

    /**
     * Delete the MBID of one credited artist, or mark it as not on MusicBrainz ($note). It stays without one: the lookups skip it
     * until an MBID is set by hand again, and it is not taken for a same-named artist that has an MBID.
     */
    public static function deleteMbid(PDO $db, int $artistId, int $position, string $note = 'MBID removed'): void
    {
        $db->prepare("UPDATE artist_credits SET mbid = NULL, locked = 1, last_error = ? WHERE artist_id = ? AND position = ?")->execute([$note, $artistId, $position]);
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ? AND position = ?')->execute([$artistId, $position]);
        ArtistEdits::creditsChanged($db, $artistId);
    }

    /** True when a credited artist's MBID was deleted by hand: automatic filling must leave the credits alone. */
    public static function hasLocked(PDO $db, int $artistId): bool
    {
        $q = $db->prepare('SELECT 1 FROM artist_credits WHERE artist_id = ? AND locked = 1 LIMIT 1');
        $q->execute([$artistId]);

        return (bool)$q->fetchColumn();
    }

    /** True when the user said "this is one artist, not a combination" (the credited artists were hidden). */
    public static function isOff(PDO $db, int $artistId): bool
    {
        $q = $db->prepare('SELECT credits_off FROM artists WHERE id = ?');
        $q->execute([$artistId]);

        return (int)$q->fetchColumn() === 1;
    }

    /**
     * Hide the credited artists: this is a single artist ("Antony and the Johnsons"), not a combination. The credits are removed and
     * its name is never split automatically again (until credited artists are defined by hand).
     */
    public static function hide(PDO $db, int $artistId): void
    {
        $db->prepare('DELETE FROM artist_credits WHERE artist_id = ?')->execute([$artistId]);
        $db->prepare('DELETE FROM artist_credit_candidates WHERE artist_id = ?')->execute([$artistId]);
        // A combination that found no match was parked with mbid '' and an error: it is a plain artist now, to be looked up as one.
        $db->prepare("UPDATE artists SET credits_manual = 0, credits_off = 1, last_error = NULL, mbid = CASE WHEN mbid = '' AND mbid_locked = 0 THEN NULL ELSE mbid END WHERE id = ?")->execute([$artistId]);
        ArtistEdits::creditsChanged($db, $artistId);
    }
}
