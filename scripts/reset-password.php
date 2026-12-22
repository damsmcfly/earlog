<?php
declare(strict_types=1);

/**
 * Sets a new password for an account whose password is lost, and prints it. Sign in with it, then choose your own in
 * Settings › Account. The account's failed sign-ins are cleared, so it can be used at once; its API token is not changed.
 *
 * Usage:  php scripts/reset-password.php <username or email>
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

$login = trim((string)($argv[1] ?? ''));
if ($login === '') {
    fwrite(STDERR, "Usage: php scripts/reset-password.php <username or email>\n");
    exit(1);
}

$db = \App\Database\Database::connection();
$q = $db->prepare('SELECT id, username, email FROM users WHERE username = :login COLLATE NOCASE OR email = :email ORDER BY username = :login DESC LIMIT 1');
$q->execute([':login' => $login, ':email' => strtolower($login)]);
$user = $q->fetch();
if (!$user) {
    fwrite(STDERR, "No account named \"{$login}\".\n");
    exit(1);
}

// 20 characters without look-alikes (0/O, 1/l/I), so it can be typed from the screen.
$alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$password = '';
for ($i = 0; $i < 20; $i++) {
    $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
}

$db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_make($password), (int)$user['id']]);
$db->prepare('DELETE FROM login_failures WHERE key IN (?, ?)')->execute([
    'login:' . mb_strtolower((string)$user['username'], 'UTF-8'),
    'login:' . mb_strtolower((string)$user['email'], 'UTF-8'),
]);

echo "New password for {$user['username']}: {$password}\n";
echo "Sign in with it, then choose your own in Settings › Account.\n";
