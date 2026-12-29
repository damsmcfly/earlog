<?php
declare(strict_types=1);

/**
 * Release metadata worker (command line).
 *
 * Downloads the MusicBrainz data and the cover art of every pending release job, one request per second, until the queue
 * is empty. Jobs that failed recently wait 15 minutes before they are tried again.
 *
 * Usage:  php scripts/metadata-worker.php [--retry-failed]
 *   --retry-failed   put jobs that failed 5 times back in the queue first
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

if (in_array('--retry-failed', $argv, true)) {
    $reset = $db->exec("UPDATE metadata_jobs SET status = 'pending', attempts = 0, available_at = " . time() . " WHERE status = 'failed'");
    fwrite(STDOUT, "Failed jobs put back in the queue: {$reset}\n");
}

$moved = \App\Shards::migrate(20.0, 20000);   // files from before the subfolder layout (nothing once done)
if ($moved > 0) {
    fwrite(STDOUT, "Files moved into subfolders: {$moved}" . (\App\Shards::done() ? '' : ' (more next run)') . "\n");
}

$artworkDir = \App\Config::storage() . '/artwork';
$cursor = 0;
$ok = 0;
$failed = 0;

while (true) {
    batch_started(true);
    if (\App\Services\ImportGate::busy()) {   // an import has priority: leave the database to it
        fwrite(STDOUT, "An import is running: stopping here, the next run continues.\n");
        break;
    }

    $q = $db->prepare("SELECT rowid AS rid, release_mbid, attempts FROM metadata_jobs WHERE status = 'pending' AND available_at <= ? AND rowid > ? ORDER BY rowid LIMIT ?");
    $q->bindValue(1, time(), PDO::PARAM_INT);
    $q->bindValue(2, $cursor, PDO::PARAM_INT);
    $q->bindValue(3, METADATA_BATCH_MAX, PDO::PARAM_INT);
    $q->execute();
    $jobs = $q->fetchAll();

    if ($jobs === []) {
        break;
    }

    $result = metadata_run_batch($db, $jobs, $artworkDir);
    worker_print_lines($result['lines']);
    $ok += $result['ok'];
    $failed += $result['failed'];

    if ($result['backoff']) {
        fwrite(STDERR, "MusicBrainz or the Cover Art Archive is rate limiting. Stopping; run the worker again later.\n");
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

fwrite(STDOUT, "Done: {$ok} ok, {$failed} failed.\n");
