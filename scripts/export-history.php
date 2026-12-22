<?php
declare(strict_types=1);

/**
 * Listening history export (command line), the same as the Export buttons of Settings › Data.
 *
 * Usage:  php scripts/export-history.php <username> [output.zip] [--earlog [--no-pictures]]
 *   <username>      the account to export
 *   output.zip      where to copy the export; without it, the file stays in storage/exports/ and Settings › Data offers it for download
 *   --earlog    the whole account, for another Earlog server (App\Services\AccountExport); without it, the listens in the
 *                   ListenBrainz format, for another platform (App\Services\HistoryExport)
 *   --no-pictures   with --earlog: leave out the downloaded covers and artist pictures (the other server downloads them again);
 *                   custom covers and pictures added by hand are always included
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Database\Database;
use App\Services\AccountExport;
use App\Services\HistoryExport;

$args = array_slice($argv, 1);
$whole = in_array('--earlog', $args, true);
$pictures = !in_array('--no-pictures', $args, true);
$args = array_values(array_filter($args, static fn(string $a): bool => !in_array($a, ['--earlog', '--no-pictures'], true)));
$username = $args[0] ?? null;
$output = $args[1] ?? null;
if ($username === null || str_starts_with($username, '--')) {
    fwrite(STDERR, "Usage: php scripts/export-history.php <username> [output.zip] [--earlog [--no-pictures]]\n");
    exit(1);
}

$db = Database::connection();
$q = $db->prepare('SELECT id FROM users WHERE username = ?');
$q->execute([$username]);
$uid = $q->fetchColumn();
if ($uid === false) {
    fwrite(STDERR, "User \"{$username}\" not found.\n");
    exit(1);
}

@set_time_limit(0);
ini_set('memory_limit', '1G');
$started = microtime(true);
$progress = static function (int $n) use ($started): void {
    fwrite(STDOUT, sprintf("  %s listens (%d s)\n", number_format($n), (int)(microtime(true) - $started)));
};
try {
    $e = $whole ? AccountExport::run($db, (int)$uid, $pictures, $progress) : HistoryExport::run($db, (int)$uid, $progress);
} catch (Throwable $ex) {
    fwrite(STDERR, 'Stopped: ' . $ex->getMessage() . "\n");
    exit(1);
}
if ($output !== null && !copy($e['path'], $output)) {
    fwrite(STDERR, "Cannot write {$output}\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Done in %d s: %s listens, %.1f MB, %s\n", (int)(microtime(true) - $started), number_format($e['listens']), $e['size'] / 1048576, $output ?? $e['path']));
