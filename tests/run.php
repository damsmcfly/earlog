<?php
declare(strict_types=1);

/**
 * Earlog's tests: php tests/run.php [filter]
 *
 * No dependencies. Every *Test.php file of this folder registers tests with test('name', fn); [filter] runs only the tests whose
 * file or name contains it. Everything runs in a temporary storage folder (EARLOG_STORAGE), deleted at the end: the real
 * database, covers and exports are never opened. Each test starts with a new empty database (fresh_db()).
 * Exit code 0 when every test passes, 1 otherwise.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) return false;            // silenced with @
    throw new ErrorException($msg, 0, $no, $file, $line);   // a warning or notice fails the test that caused it
});

$tmp = sys_get_temp_dir() . '/earlog-tests-' . bin2hex(random_bytes(4));
mkdir($tmp . '/storage', 0777, true);
putenv('EARLOG_STORAGE=' . $tmp . '/storage');
putenv('EARLOG_DB=' . $tmp . '/start.sqlite');   // never a database named by the environment
putenv('EARLOG_REGISTRATION');
putenv('EARLOG_LOGIN_PATH');
putenv('EARLOG_AUTO_METADATA=0');
ini_set('session.save_path', $tmp);
define('TEST_TMP', $tmp);
define('FIXTURES', __DIR__ . '/fixtures');

require dirname(__DIR__) . '/app/bootstrap.php';

/* ---- the little test framework ---- */

final class TestFailure extends Exception {}

/** @var array<int,array{file:string,name:string,fn:callable}> */
$GLOBALS['tests'] = [];
function test(string $name, callable $fn): void {
    $GLOBALS['tests'][] = ['file' => basename((string)($GLOBALS['currentFile'] ?? '')), 'name' => $name, 'fn' => $fn];
}

function fail(string $message): never {
    throw new TestFailure($message);
}
function assert_same(mixed $expected, mixed $actual, string $what = ''): void {
    if ($expected !== $actual) {
        fail(($what !== '' ? $what . ': ' : '') . 'expected ' . export($expected) . ', got ' . export($actual));
    }
}
function assert_true(bool $condition, string $what): void {
    if (!$condition) fail($what);
}
function export(mixed $v): string {
    return is_string($v) ? '"' . $v . '"' : (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** A new empty database (all tables created), used by the code under test from now on. */
function fresh_db(): PDO {
    static $n = 0;
    $n++;
    putenv('EARLOG_DB=' . TEST_TMP . "/test-{$n}.sqlite");
    (new ReflectionProperty(\App\Database\Database::class, 'connection'))->setValue(null, null);
    return \App\Database\Database::connection();
}

/** A user of the current database; returns its id. */
function make_user(PDO $db, string $name = 'alex'): int {
    $db->prepare('INSERT INTO users (username, email, password_hash, token_hash, created_at) VALUES (?,?,?,?,?)')
        ->execute([$name, $name . '@example.com', password_make('test-password-1'), 'x', time()]);
    return (int)$db->lastInsertId();
}

/** A file written in the temporary folder (for fixtures built in code); returns its path. */
function temp_file(string $name, string $content): string {
    $dir = TEST_TMP . '/files-' . bin2hex(random_bytes(3));
    mkdir($dir);
    file_put_contents($dir . '/' . $name, $content);
    return $dir . '/' . $name;
}

/** A ZIP built from name => content, with the project's own ZipWriter (no zip extension needed). */
function temp_zip(string $name, array $entries, bool $store = false): string {
    $path = temp_file($name, '');
    $zip = new \App\Services\ZipWriter($path);
    foreach ($entries as $entry => $content) {
        $zip->begin($entry, 1700000000, $store);
        $zip->add($content);
    }
    $zip->close();
    return $path;
}

/* ---- run ---- */

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    $GLOBALS['currentFile'] = $file;
    require $file;
}

$passed = 0;
$failed = [];
$start = microtime(true);
foreach ($GLOBALS['tests'] as $t) {
    if ($filter !== '' && stripos($t['file'] . ' ' . $t['name'], $filter) === false) continue;
    try {
        ($t['fn'])();
        $passed++;
        echo '.';
    } catch (Throwable $e) {
        $failed[] = [$t, $e];
        echo 'F';
    }
}
echo "\n\n";
foreach ($failed as [$t, $e]) {
    echo "FAILED  {$t['file']} › {$t['name']}\n        " . $e->getMessage() . "\n";
    if (!$e instanceof TestFailure) {
        echo '        ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
    echo "\n";
}
printf("%d passed, %d failed (%.1f s)\n", $passed, count($failed), microtime(true) - $start);

// Clean up the temporary folder (the databases are closed first).
restore_error_handler();
session_write_close();
(new ReflectionProperty(\App\Database\Database::class, 'connection'))->setValue(null, null);
unset($db, $GLOBALS['db']);
gc_collect_cycles();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);

exit($failed ? 1 : 0);
