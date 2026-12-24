<?php
declare(strict_types=1);

/**
 * Release MBID worker (command line).
 *
 * Finds the MusicBrainz release of every release that has no MBID and was never looked up: first from the MBID its own
 * scrobbles carried (no request needed), then by a MusicBrainz search (by the artists' MBIDs when known, otherwise by
 * name, also for combined credits such as "A & B"). A single clear match is stored and its cover is queued; several
 * possible releases are saved for you to pick from on the release page.
 *
 * Usage:  php scripts/release-metadata-worker.php [--retry-errors]
 *   --retry-errors   look up again the releases that had no match or were waiting for review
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

$db = Database::connection();

if (!worker_run_lock()) {
    fwrite(STDOUT, "Another worker is already running, nothing to do.\n");
    exit(0);
}
if (!batch_take_turn()) {
    fwrite(STDOUT, "Another job has had the MusicBrainz turn for 5 minutes: stopping, the next run continues.\n");
    exit(0);
}

batch_limits(['budget' => 20.0, 'hard' => 60.0]);

if (in_array('--retry-errors', $argv, true)) {
    $reset = $db->exec("UPDATE releases SET looked_up_at = NULL, last_error = NULL WHERE last_error IS NOT NULL AND (mbid IS NULL OR mbid = '')");
    fwrite(STDOUT, "Releases put back in the queue: {$reset}\n");
}

$cursor = 0;
$ok = 0;
$failed = 0;
$review = 0;

while (true) {
    batch_started(true);
    if (\App\Services\ImportGate::busy()) {   // an import has priority: leave the database to it
        fwrite(STDOUT, "An import is running: stopping here, the next run continues.\n");
        break;
    }

    $q = $db->prepare(release_pending_sql('ASC', 'AND r.id > ?'));
    $q->bindValue(1, $cursor, PDO::PARAM_INT);
    $q->bindValue(2, ARTIST_BATCH_MAX, PDO::PARAM_INT);
    $q->execute();
    $releases = $q->fetchAll();

    if ($releases === []) {
        break;
    }

    $result = release_run_batch($db, $releases);
    worker_print_lines($result['lines']);
    $ok += $result['ok'];
    $failed += $result['failed'];
    $review += $result['review'];

    if ($result['backoff']) {
        fwrite(STDERR, "MusicBrainz is rate limiting. Stopping; run the worker again later.\n");
        exit(2);
    }
    if ($result['cursor'] === null) {
        break;   // nothing was finished (out of time): stop instead of looping forever
    }

    $cursor = $result['cursor'];
    if (!batch_take_turn()) {   // the turn is handed over between two batches: a job started in Settings goes in between
        fwrite(STDOUT, "Another job has had the MusicBrainz turn for 5 minutes: stopping, the next run continues.\n");
        break;
    }
}

fwrite(STDOUT, "Done: {$ok} ok, {$review} to review, {$failed} without a match or failed.\n");
