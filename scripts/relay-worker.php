<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/Services/SecretBox.php';
use App\Database\Database;
use App\Services\SecretBox;

$db = Database::connection();
$jobs = $db->query("SELECT j.id AS job_id,j.user_id,j.listen_id,j.attempts,l.listened_at,l.artist_name,l.track_name,l.release_name,l.metadata_json
 FROM relay_jobs j JOIN listens l ON l.id=j.listen_id
 WHERE j.status='pending' AND j.available_at<=strftime('%s','now')
 ORDER BY j.id LIMIT 30")->fetchAll();

foreach ($jobs as $job) {
    try {
        $q = $db->prepare('SELECT enabled,token_ciphertext FROM relay_settings WHERE user_id=?');
        $q->execute([$job['user_id']]);
        $cfg = $q->fetch();
        if (!$cfg || (int)$cfg['enabled'] !== 1 || empty($cfg['token_ciphertext'])) {
            $db->prepare("UPDATE relay_jobs SET status='skipped' WHERE id=?")->execute([$job['job_id']]);
            continue;
        }
        $token = SecretBox::decrypt($cfg['token_ciphertext']);
        $meta = json_decode($job['metadata_json'], true) ?: [];
        $trackMeta = [
            'artist_name' => (string)($meta['artist_name'] ?? $job['artist_name']),
            'track_name' => (string)($meta['track_name'] ?? $job['track_name'])
        ];
        $release = $meta['release_name'] ?? $job['release_name'];
        if ($release) $trackMeta['release_name'] = (string)$release;
        foreach (['recording_mbid','release_mbid','artist_mbids','additional_info'] as $key) {
            if (isset($meta[$key])) $trackMeta[$key] = $meta[$key];
        }
        $payload = json_encode(['listen_type'=>'single','payload'=>[[
            'listened_at'=>(int)$job['listened_at'],
            'track_metadata'=>$trackMeta
        ]]], JSON_THROW_ON_ERROR);
        $ch = curl_init('https://api.listenbrainz.org/1/submit-listens');
        curl_setopt_array($ch, [
            CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Token '.$token,'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>25
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException($err ?: "ListenBrainz HTTP {$status}: ".substr((string)$body,0,250));
        }
        $db->prepare("UPDATE relay_jobs SET status='sent',sent_at=strftime('%s','now'),last_error=NULL WHERE id=?")->execute([$job['job_id']]);
    } catch (Throwable $e) {
        $attempt = (int)$job['attempts'] + 1;
        $state = $attempt >= 8 ? 'failed' : 'pending';
        $delay = min(3600, 30 * (2 ** min($attempt, 7)));
        $db->prepare('UPDATE relay_jobs SET attempts=?,status=?,available_at=?,last_error=? WHERE id=?')
           ->execute([$attempt,$state,time()+$delay,substr($e->getMessage(),0,1000),$job['job_id']]);
    }
}
