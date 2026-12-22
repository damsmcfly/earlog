<?php
declare(strict_types=1);

/**
 * Listening history importer (command line), meant for big histories: ListenBrainz and Last.fm exports.
 *
 * Usage:  php scripts/import-history.php <username> --source=listenbrainz|lastfm|spotify|maloja|koito|rockbox|earlog [file | folder ...] [--dry-run] [--window=60] [--no-dedupe]
 *   <username>    the Earlog account that receives the listens (register it in the browser first)
 *   --source=…    listenbrainz, lastfm, spotify, maloja, koito, rockbox or earlog: only the files (and listens) of that source are imported, as with the button
 *                 (earlog: a whole account exported by another Earlog, see App\Services\AccountImport)
 *   file/folder   export files (.zip, .jsonl, .json, .scrobbler.log); without any, the files of that source in the "import" folder are read
 *   --dry-run     read everything and print what would be imported, without writing anything
 *   --window=N    a listen is "already there" when the account has the same track title within N seconds (default 60)
 *   --no-dedupe   do not look for listens that are already there (faster, but then import each file only once)
 *
 * ListenBrainz: the export .zip as downloaded from listenbrainz.org (Settings > Export), or the .jsonl files inside it.
 * Last.fm: pages of the API (recenttracks) or flat exports such as lastfmstats.
 * See App\Services\HistoryImport for what is stored. Interrupted? Run the same command again: what is already there is skipped.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Database\Database;
use App\Services\HistoryImport;

$options = ['dry_run' => false, 'dedupe' => true, 'window' => HistoryImport::WINDOW, 'source' => ''];
$paths = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $options['dry_run'] = true;
    } elseif ($arg === '--no-dedupe') {
        $options['dedupe'] = false;
    } elseif (preg_match('/^--source=(.*)$/', $arg, $m)) {
        $options['source'] = strtolower($m[1]);
    } elseif (preg_match('/^--window=(\d+)$/', $arg, $m)) {
        $options['window'] = (int)$m[1];
    } elseif (str_starts_with($arg, '--') && !file_exists($arg)) {   // a file or folder whose name starts with "--" is a path
        fwrite(STDERR, "Unknown option {$arg}\n");
        exit(1);
    } else {
        $paths[] = $arg;
    }
}
$username = array_shift($paths);
if ($username === null || !isset(HistoryImport::SOURCES[$options['source']])) {
    fwrite(STDERR, "Usage: php scripts/import-history.php <username> --source=listenbrainz|lastfm|spotify|maloja|koito|rockbox|earlog [file | folder ...] [--dry-run] [--window=60] [--no-dedupe]\n");
    exit(1);
}
$label = HistoryImport::SOURCES[$options['source']];
if ($paths === []) {
    $paths[] = HistoryImport::folder();
}

$files = [];
foreach ($paths as $path) {
    if (is_dir($path)) {
        foreach (HistoryImport::files($path) as $f) {
            if ($f['format'] === $label) {
                $files[] = $f['path'];
            }
        }
    } elseif (is_file($path)) {
        if (HistoryImport::format($path) !== $label) {
            fwrite(STDERR, basename($path) . " is not a {$label} export.\n");
            exit(1);
        }
        $files[] = $path;
    } else {
        fwrite(STDERR, "Not found: {$path}\n");
        exit(1);
    }
}
if ($files === []) {
    fwrite(STDERR, "No {$label} file to import.\n");
    exit(1);
}

$db = Database::connection();
$q = $db->prepare('SELECT id FROM users WHERE username = ?');
$q->execute([$username]);
$uid = $q->fetchColumn();
if ($uid === false) {
    fwrite(STDERR, "User \"{$username}\" not found. Register the account in the browser first.\n");
    exit(1);
}

@set_time_limit(0);
ini_set('memory_limit', '1G');
$started = microtime(true);
if ($options['dry_run']) {
    fwrite(STDOUT, "Dry run: nothing is written.\n");
}

if ($options['source'] === 'earlog') {   // a whole account: one file after the other
    foreach ($files as $file) {
        fwrite(STDOUT, 'Reading ' . basename($file) . "\n");
        try {
            $c = \App\Services\AccountImport::run($db, (int)$uid, $file, $options['dry_run'], static function (string $what, array $data) use ($started): void {
                fwrite(STDOUT, sprintf("  %s listens so far (%d s)\n", number_format($data['listens']), (int)(microtime(true) - $started)));
            });
        } catch (Throwable $e) {
            fwrite(STDERR, 'Stopped: ' . $e->getMessage() . "\nNothing was written.\n");
            exit(1);
        }
        fwrite(STDOUT, sprintf("%s in %d s: %s listens %s.\n%s\n", $options['dry_run'] ? 'Dry run done' : 'Done', (int)(microtime(true) - $started),
            number_format($c['listens']), $options['dry_run'] ? 'would be imported' : 'imported', \App\Services\AccountImport::summary($c)));
    }
    exit(0);
}

try {
    $c = HistoryImport::run($db, (int)$uid, $files, $options, static function (string $what, array $data) use ($started): void {
        if ($what === 'file') {
            fwrite(STDOUT, 'Reading ' . $data['name'] . "\n");
        } else {
            fwrite(STDOUT, sprintf("  %s listens so far (%d s)\n", number_format($data['imported']), (int)(microtime(true) - $started)));
        }
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'Stopped: ' . $e->getMessage() . "\n"
        . ($options['dry_run'] ? "Nothing was written.\n" : "Everything up to the last batch of 2000 listens is saved; run the same command again to continue.\n"));
    exit(1);
}

fwrite(STDOUT, sprintf(
    "%s in %d s: %s listens %s, %s already there, %s deleted by you, %s skipped (not listens: never played, now playing, or no date, artist or title).\n",
    $options['dry_run'] ? 'Dry run done' : 'Done', (int)(microtime(true) - $started),
    number_format($c['imported']), $options['dry_run'] ? 'would be imported' : 'imported',
    number_format($c['duplicates']), number_format($c['deleted']), number_format($c['ignored'])
));
if (!$options['dry_run'] && $c['imported'] > 0) {
    fwrite(STDOUT, "Next: php scripts/metadata-worker.php, then release-metadata-worker.php, then artist-metadata-worker.php\n");
}
