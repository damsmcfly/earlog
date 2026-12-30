<?php
declare(strict_types=1);

use App\Services\AccountExport;
use App\Services\AccountImport;
use App\Services\HistoryImport;
use App\Services\Library;

/* ZIP files written by Earlog read back byte for byte, and a whole account moves to another server and back unchanged. */

test('ZIP: what ZipWriter writes (compressed or stored) reads back the same', function () {
    $big = random_bytes(300000) . str_repeat('compressible text ', 100000);
    $zip = temp_zip('roundtrip.zip', ['a.txt' => 'hello', 'dir/big.bin' => $big, 'empty.txt' => '']);
    $stored = temp_zip('stored.zip', ['dir/big.bin' => $big], true);
    foreach ([$zip, $stored] as $path) {
        $fh = fopen($path, 'rb');
        $read = [];
        foreach (HistoryImport::zipEntries($fh) as $e) {
            $read[$e['name']] = implode('', iterator_to_array(HistoryImport::zipChunks($fh, $e), false));
        }
        fclose($fh);
        assert_same(md5($big), md5($read['dir/big.bin'] ?? ''), basename($path) . ': big entry');
    }
    $fh = fopen($zip, 'rb');
    $names = array_column(HistoryImport::zipEntries($fh), 'name');
    fclose($fh);
    assert_same(['a.txt', 'dir/big.bin', 'empty.txt'], $names, 'entries');
});

/** Every listen of an account as [time, artist, track, release], sorted. */
function account_listens(PDO $db, int $uid): array {
    $q = $db->prepare('SELECT listened_at, artist_name, track_name, release_name FROM listens WHERE user_id = ? ORDER BY listened_at, track_name');
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_NUM);
}

test('Account export for another Earlog: everything comes back on an empty server, once', function () {
    $db = fresh_db();
    $uid = make_user($db, 'dams');
    HistoryImport::run($db, $uid, [FIXTURES . '/lastfm-recenttracks.json', FIXTURES . '/koito_export.json', FIXTURES . '/maloja_export_2023.json']);
    // The three files share plays (the same second): Last.fm's 2 listens, then only Koito's second one, nothing from Maloja.
    // Then a merge (Fat Jon into "Main & Guest") and a deleted listen.
    $id = static fn(string $name): int => (int)$db->query('SELECT id FROM artists WHERE name = ' . $db->quote($name))->fetchColumn();
    Library::addRule($db, $uid, 'artist', $id('Fat Jon'), $id('Main & Guest'));
    $db->prepare('INSERT INTO deleted_listens (user_id, listened_at, track_name, scrobbled_track_name, deleted_at) VALUES (?,?,?,?,?)')
        ->execute([$uid, 1690000000, 'Gone', null, time()]);
    $before = account_listens($db, $uid);
    assert_same(3, count($before), 'listens to move (plays shared by the files counted once)');

    $export = AccountExport::run($db, $uid, false);
    assert_true(is_file($export['path']) && str_starts_with($export['path'], TEST_TMP), 'export written in the test folder');
    assert_same('Earlog', HistoryImport::format($export['path']), 'recognised as an Earlog file');

    $db2 = fresh_db();
    $uid2 = make_user($db2, 'dams');
    $c = AccountImport::run($db2, $uid2, $export['path']);
    assert_same(count($before), $c['listens'], 'listens imported');
    assert_same($before, account_listens($db2, $uid2), 'the same listens, names and releases');
    assert_same(1, $c['merge_rules'], 'merge rule');
    assert_same(1, $c['deleted_listens'], 'deleted listen');
    $mbid = $db2->query("SELECT mbid FROM artists WHERE mbid = 'a0543ca0-0d30-4531-ae39-204ccac35ed2'")->fetchColumn();
    assert_same('a0543ca0-0d30-4531-ae39-204ccac35ed2', $mbid, 'artist MBID');

    $again = AccountImport::run($db2, $uid2, $export['path']);
    assert_same([0, count($before)], [$again['listens'], $again['duplicates']], 'imported again: listens, duplicates');
    assert_same(count($before), count(account_listens($db2, $uid2)), 'no doubles');
});

test('Account export: the artist pictures added by hand (the gallery) and the account\'s pick move too', function () {
    $db = fresh_db();
    $uid = make_user($db, 'dams');
    HistoryImport::run($db, $uid, [FIXTURES . '/lastfm-recenttracks.json']);
    $aid = (int)$db->query('SELECT artist_id FROM listens WHERE artist_id IS NOT NULL LIMIT 1')->fetchColumn();
    $img = imagecreatetruecolor(600, 400);
    imagefill($img, 0, 0, imagecolorallocate($img, 10, 120, 200));
    ob_start(); imagejpeg($img); $jpeg = ob_get_clean();
    \App\Services\ArtistImages::setViewer($uid);
    $added = \App\Services\ArtistImages::addPicture($db, $aid, $uid, $jpeg, 'upload');
    assert_same((string)$added['id'], (string)$db->query("SELECT picture_id FROM artist_picture_picks WHERE user_id = $uid AND artist_id = $aid")->fetchColumn(), 'the new picture is the pick of the account that added it');

    $export = AccountExport::run($db, $uid, true);
    $db2 = fresh_db();
    $uid2 = make_user($db2, 'dams');
    $c = AccountImport::run($db2, $uid2, $export['path']);
    assert_same(1, $c['artist_pictures'], 'gallery picture imported');
    $row = $db2->query('SELECT id, file, user_id, artist_id FROM artist_pictures')->fetch(PDO::FETCH_ASSOC);
    assert_same($uid2, (int)$row['user_id'], 'still added by this account');
    assert_true(\App\Services\ArtistImages::galleryPath((string)$row['file'], true) !== null && \App\Services\ArtistImages::galleryPath((string)$row['file'], false) !== null, 'both files copied');
    assert_same((string)$row['id'], (string)$db2->query("SELECT picture_id FROM artist_picture_picks WHERE user_id = $uid2")->fetchColumn(), 'pick restored');

    $again = AccountImport::run($db2, $uid2, $export['path']);
    assert_same(1, (int)$db2->query('SELECT COUNT(*) FROM artist_pictures')->fetchColumn(), 'imported again: the picture is not added twice');
});

test('An Earlog file made by a newer version is refused, nothing written', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $zip = temp_zip('earlog-account_future.zip', [
        'earlog.json' => json_encode(['format' => 'earlog-account', 'version' => AccountExport::VERSION + 1]),
        'account.json' => '{}',
    ]);
    try {
        AccountImport::run($db, $uid, $zip);
        fail('no error');
    } catch (RuntimeException $e) {
        assert_true(str_contains($e->getMessage(), 'newer Earlog'), 'message: ' . $e->getMessage());
    }
    assert_same(0, listen_count($db, $uid), 'listens');
});

test('ListenBrainz export: a combination ("A & B") gives its members\' MBIDs, only when every member has one', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = 'a0543ca0-0d30-4531-ae39-204ccac35ed2';
    $b = 'b1111111-2222-3333-4444-555555555555';
    $line = static function (string $artist, array $meta) use ($db, $uid): array {
        $meta = ['artist_name' => $artist, 'track_name' => 'Track', 'release_name' => 'Record'] + $meta;
        $ids = Library::resolve($db, $uid, $artist, 'Track', 'Record', $meta);
        Library::applyScrobbleMbids($db, $ids, $meta);   // as a scrobble does: the MBIDs it sent
        $rows = Library::withArtistLists($db, $uid, [['listened_at' => 1000, 'artist_id' => $ids['artist_id'], 'release_id' => $ids['release_id'], 'track_id' => $ids['track_id'],
            'artist_name' => $artist, 'track_name' => 'Track', 'release_name' => 'Record', 'metadata_json' => json_encode(['artist_name' => $artist, 'track_name' => 'Track']), 'release_mbid' => null]]);
        $mbids = (new ReflectionMethod(\App\Services\HistoryExport::class, 'artistMbids'))->invoke(null, $db, $rows);
        return (array)(new ReflectionMethod(\App\Services\HistoryExport::class, 'listen'))->invoke(null, $rows[0], $mbids)['track_metadata']['additional_info'];
    };
    $info = $line('Wun Two & Made in M', ['additional_info' => ['artist_mbids' => [$a, $b]]]);   // the members are known from the scrobble
    assert_same([$a, $b], $info['artist_mbids'] ?? null, 'members\' MBIDs, in order');

    $info = $line('Solo', ['additional_info' => ['artist_mbids' => [$a]]]);
    assert_same([$a], $info['artist_mbids'] ?? null, 'an artist\'s own MBID');

    $ids = Library::resolve($db, $uid, 'SMUV & Somebody', 'Track', 'Record', []);
    $db->prepare("INSERT INTO artist_credits (artist_id, position, name, join_phrase, mbid) VALUES (?, 0, 'SMUV', ' & ', ?), (?, 1, 'Somebody', '', NULL)")
       ->execute([$ids['artist_id'], $a, $ids['artist_id']]);
    $info = $line('SMUV & Somebody', []);
    assert_same(false, isset($info['artist_mbids']), 'a member without an MBID: none at all');
});
