<?php
declare(strict_types=1);

/**
 * Artist MBIDs from releases (command line).
 *
 * For every artist without an MBID that has releases with an MBID: reads the artist credits of the release on MusicBrainz
 * (one request per second) and stores the MBID of the credited artist that has exactly the same name.
 *
 * Usage:  php scripts/artist-mbid-from-releases.php [--retry]
 *   --retry   check again the artists that were checked without result
 *
 * Exit code: 0 done (or another worker is running), 2 MusicBrainz is rate limiting: run it again later.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/workers.php';

use App\Database\Database;
use App\Services\ArtistFromReleases;

$db = Database::connection();

if (!batch_lock()) {
    fwrite(STDOUT, "Another worker is already running, nothing to do.\n");
    exit(0);
}

batch_limits(['budget' => 20.0, 'hard' => 60.0]);

if (in_array('--retry', $argv, true)) {
    fwrite(STDOUT, 'Artists put back in the queue: ' . ArtistFromReleases::retry($db) . "\n");
}

$cursor = 0;
$ok = $failed = $review = 0;

while (true) {
    batch_started(true);
    $artists = ArtistFromReleases::queue($db, $cursor, ARTIST_BATCH_MAX);
    if ($artists === []) {
        break;
    }

    $result = ArtistFromReleases::run($db, $artists);
    worker_print_lines($result['lines']);
    $ok += $result['ok'];
    $failed += $result['failed'];
    $review += $result['review'];

    if ($result['backoff']) {
        fwrite(STDERR, "MusicBrainz is rate limiting. Stopping; run the worker again later.\n");
        exit(2);
    }
    if ($result['cursor'] === null) {
        break;
    }
    $cursor = $result['cursor'];
}

fwrite(STDOUT, "Done: {$ok} MBIDs stored, {$review} to look at, {$failed} not found.\n");
