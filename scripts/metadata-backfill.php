<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
use App\Database\Database;

$db = Database::connection();
$rows = $db->query('SELECT metadata_json FROM listens')->fetchAll();
$queued = 0;
foreach ($rows as $row) {
    $meta = json_decode((string)$row['metadata_json'], true) ?: [];
    $mbid = '';
    $cands = [$meta];
    if (isset($meta['additional_info']) && is_array($meta['additional_info'])) $cands[] = $meta['additional_info'];
    foreach ($cands as $c) {
        foreach (['release_mbid','release_mbid_id'] as $key) {
            if (isset($c[$key]) && is_string($c[$key]) && trim($c[$key]) !== '') { $mbid = strtolower(trim($c[$key])); break 2; }
        }
    }
    if (preg_match('/^[a-f0-9-]{36}$/', $mbid)) {
        $db->prepare('INSERT OR IGNORE INTO metadata_jobs (release_mbid) VALUES (?)')->execute([$mbid]);
        $queued++;
    }
}
fwrite(STDOUT, "Queued {$queued} metadata jobs.\n");
