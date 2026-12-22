<?php
declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require $file;
});

// PHP errors go to storage/php-errors.log, readable wherever the server's own logs are not (shared hosting): over FTP, next to
// the database. Docker sends them to its log instead (error_log = /dev/stderr in docker/php.ini). Past 5 MB the file starts over,
// the previous one kept as php-errors.old.log.
if (ini_get('error_log') !== '/dev/stderr') {
    $errorLog = \App\Config::storage() . '/php-errors.log';
    if (@filesize($errorLog) > 5_000_000) @rename($errorLog, \App\Config::storage() . '/php-errors.old.log');
    ini_set('log_errors', '1');
    ini_set('error_log', $errorLog);
}

// Sign-ins last 30 days from the last visit. Sessions are kept in storage/sessions/, not in the host's shared folder, where PHP's
// default (24 minutes without a visit) or another site's clean-up would end them early. Expired files are removed by PHP now and
// then (1 request in 100).
const SESSION_LIFETIME = 30 * 86400;
$sessionDir = \App\Config::storage() . '/sessions';
if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
    error_log('Earlog: cannot create ' . $sessionDir . ' (' . (error_get_last()['message'] ?? 'unknown error') . '); sign-ins use PHP\'s shared folder and may end early.');
} elseif (!is_writable($sessionDir)) {
    error_log('Earlog: ' . $sessionDir . ' is not writable; sign-ins use PHP\'s shared folder and may end early.');
} else {
    // Earlog writes the files itself: some hosts (OVH) put PHP's own session files elsewhere whatever the save path says.
    session_save_path($sessionDir);
    session_set_save_handler(new \App\SessionFiles($sessionDir), true);
}
ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '100');
session_name('earlog_session');
session_set_cookie_params([
    'lifetime' => SESSION_LIFETIME,
    'httponly' => true,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
// Pictures (covers, artist images) are public and many load at once: no session, so no cookie and no "do not cache" headers.
// The scrobbler API (/1/...) signs in with its token on every request: no session either.
$isImage = preg_match('#^/(?:artwork|artist-image|label-logo|1)/#', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)) === 1;
if (!$isImage && session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
    // The cookie is sent again once a day while signed in, so the 30 days count from the last visit, not from the sign-in.
    if (!empty($_SESSION['user']) && (int)($_SESSION['cookie_at'] ?? 0) < time() - 86400 && !headers_sent()) {
        $_SESSION['cookie_at'] = time();
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), ['expires' => time() + SESSION_LIFETIME, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite']]);
    }
}

require_once __DIR__ . '/helpers.php';

use App\Database\Database;
$db = Database::connection();
