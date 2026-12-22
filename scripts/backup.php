<?php
declare(strict_types=1);

/**
 * A consistent copy of the database, safe to make while the server runs and scrobbles arrive. The copy is checked before the
 * script reports success. How it is made, the first that this server's SQLite allows:
 *   1. VACUUM INTO (SQLite 3.27+): one read snapshot, written compacted to a new file;
 *   2. SQLite's online backup (PHP's sqlite3 extension);
 *   3. a plain file copy while writes are held back for a moment (scrobbles wait, none is lost).
 *
 * Usage:  php scripts/backup.php [folder] [--keep=N]
 *   folder    where the copy goes (default storage/backups), named earlog-YYYY-MM-DD_HHMMSS.sqlite
 *   --keep=N  afterwards, keep only the N newest copies made by this script in that folder (other files there are never touched).
 *             Without it, EARLOG_BACKUPS (environment or config.ini) gives N; neither: every copy is kept.
 *
 * Hosts whose scheduled tasks take no arguments (OVH's shared hosting) run it as is: set EARLOG_BACKUPS in config.ini.
 *
 * Covers and artist pictures are files in storage/, not in the database: see TECHNICAL.md, "Backing up and updating".
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

$dir = \App\Config::storage() . '/backups';
$keep = max(0, (int)(\App\Config::env('BACKUPS') ?: 0));
$method = '';   // --method=vacuum|sqlite3|copy: only that one (to test a host)
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--keep=(\d+)$/', $arg, $m)) {
        $keep = (int)$m[1];
    } elseif (preg_match('/^--method=(vacuum|sqlite3|copy)$/', $arg, $m)) {
        $method = $m[1];
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Usage: php scripts/backup.php [folder] [--keep=N]\n");
        exit(1);
    } else {
        $dir = rtrim($arg, '/\\');
    }
}
if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
    fwrite(STDERR, "Cannot create the folder {$dir}.\n");
    exit(1);
}

$name = 'earlog-' . date('Y-m-d_His') . '.sqlite';
$file = $dir . '/' . $name;
$part = $file . '.part';   // never a half-written file under the final name
@unlink($part);

/** SQLite's online backup, through PHP's sqlite3 extension. */
function backup_sqlite3(string $source, string $target): void {
    $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
    $from->busyTimeout(60000);
    $to = new SQLite3($target);
    if (!$from->backup($to)) throw new RuntimeException('the online backup failed: ' . $from->lastErrorMsg());
    $to->close();
    $from->close();
}

/** A plain copy of the database file (and its write-ahead log) while writers are held back: consistent, then folded into one file. */
function backup_copy(PDO $db, string $source, string $target): void {
    $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');   // most of the log into the main file first: the copy is short
    $db->exec('BEGIN IMMEDIATE');                    // no write until COMMIT (they wait, up to their own timeout)
    try {
        if (!copy($source, $target)) throw new RuntimeException('cannot copy the database file');
        @unlink($target . '-wal');
        if (is_file($source . '-wal') && filesize($source . '-wal') > 0 && !copy($source . '-wal', $target . '-wal')) {
            throw new RuntimeException('cannot copy the write-ahead log');
        }
    } finally {
        $db->exec('COMMIT');
    }
    $copy = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $copy->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $copy->exec('PRAGMA journal_mode = DELETE');   // one self-contained file
    $copy = null;
    @unlink($target . '-wal');
    @unlink($target . '-shm');
}

$start = microtime(true);
$used = '';
try {
    $db = \App\Database\Database::open();
    $db->exec('PRAGMA busy_timeout = 60000');
    $source = \App\Config::dbPath(\App\Config::storage());
    $errors = [];
    foreach ($method !== '' ? [$method] : ['vacuum', 'sqlite3', 'copy'] as $m) {
        @unlink($part);
        try {
            if ($m === 'vacuum') {
                $db->prepare('VACUUM INTO ?')->execute([$part]);
            } elseif ($m === 'sqlite3') {
                if (!class_exists('SQLite3') || !method_exists('SQLite3', 'backup')) throw new RuntimeException('PHP\'s sqlite3 extension is not available');
                backup_sqlite3($source, $part);
            } else {
                backup_copy($db, $source, $part);
            }
            $used = $m;
            break;
        } catch (Throwable $e) {
            $errors[] = $m . ': ' . $e->getMessage();
        }
    }
    $db = null;
    if ($used === '') throw new RuntimeException(implode('; ', $errors));

    $copy = new PDO('sqlite:' . $part, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $check = (string)$copy->query('PRAGMA quick_check')->fetchColumn();
    $listens = (int)$copy->query('SELECT COUNT(*) FROM listens')->fetchColumn();
    $copy = null;
    if ($check !== 'ok') {
        throw new RuntimeException('the copy failed its check: ' . $check);
    }
    if (!rename($part, $file)) {
        throw new RuntimeException('cannot rename the copy to ' . $file);
    }
} catch (Throwable $e) {
    @unlink($part);
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}

printf("Backed up %s listens to %s (%.1f MB, %.1f s, %s).\n", number_format($listens), $file, filesize($file) / 1048576, microtime(true) - $start,
    ['vacuum' => 'VACUUM INTO', 'sqlite3' => 'online backup', 'copy' => 'file copy'][$used]);

if ($keep > 0) {
    $made = glob($dir . '/earlog-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]_[0-9][0-9][0-9][0-9][0-9][0-9].sqlite') ?: [];
    rsort($made);   // the names sort by date: newest first
    foreach (array_slice($made, $keep) as $old) {
        if (@unlink($old)) echo 'Removed the older copy ' . basename($old) . "\n";
    }
}
