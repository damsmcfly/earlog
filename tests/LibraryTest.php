<?php
declare(strict_types=1);

use App\Services\Library;

/* How incoming listens find their artist, release and track: MBIDs first, then names; a name in another case joins the row the
 * library already has, while edits and merges keep matching names exactly. */

function artist_rows(PDO $db): array {
    return $db->query('SELECT name FROM artists ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
}

test('Same name in another case: one artist, one release, one track, in the spelling the library has', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = Library::resolve($db, $uid, 'SMUV', 'Have Sun Fun', 'Sandy Beaches');
    $b = Library::resolve($db, $uid, 'smuv', 'have sun fun', 'SANDY BEACHES');
    assert_same([$a['artist_id'], $a['release_id'], $a['track_id']], [$b['artist_id'], $b['release_id'], $b['track_id']], 'same rows');
    assert_same(['SMUV', 'Have Sun Fun', 'Sandy Beaches'], [$b['artist_name'], $b['track_name'], $b['release_name']], 'library spelling');
    assert_same(['SMUV'], artist_rows($db), 'artists');
});

test('An exact match wins over a match in another case', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $db->exec("INSERT INTO artists (name) VALUES ('Abc'), ('ABC')");
    $ids = Library::resolve($db, $uid, 'ABC', 'Track', null);
    assert_same('ABC', $db->query('SELECT name FROM artists WHERE id = ' . $ids['artist_id'])->fetchColumn(), 'artist');
});

test('A scrobble with an artist MBID goes to the artist that has it, whatever the name', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $mbid = 'a0543ca0-0d30-4531-ae39-204ccac35ed2';
    $db->prepare("INSERT INTO artists (name, mbid) VALUES ('SMUV', ?)")->execute([$mbid]);
    $ids = Library::resolve($db, $uid, 'S.M.U.V.', 'Track', null, ['additional_info' => ['artist_mbids' => [$mbid]]]);
    assert_same(['SMUV', 'SMUV'], [$db->query('SELECT name FROM artists WHERE id = ' . $ids['artist_id'])->fetchColumn(), $ids['artist_name']], 'artist, listen name');
});

test('Edits and merges still match names exactly (a rename to another case stays possible)', function () {
    $db = fresh_db();
    $first = Library::artist($db, 'Foo');
    $second = Library::artist($db, 'FOO');
    assert_true($first !== $second, 'Library::artist() does not fold case');
    assert_same(['Foo', 'FOO'], artist_rows($db), 'artists');
});

test('A merged artist: later listens of the old name follow the merge', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $old = Library::resolve($db, $uid, 'Old Name', 'Track', 'Album');
    $new = Library::resolve($db, $uid, 'New Name', 'Other', 'Album 2');
    Library::addRule($db, $uid, 'artist', $old['artist_id'], $new['artist_id']);
    $later = Library::resolve($db, $uid, 'Old Name', 'Track 3', null);
    assert_same($new['artist_id'], $later['artist_id'], 'artist');
    assert_same('New Name', $later['artist_name'], 'name shown');
});

test('A release MBID MusicBrainz does not have is dropped, the release looked up by title, and scrobbles do not bring it back', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $dead = '0fab4837-a72f-4b11-b8de-6548d332582c';
    $db->prepare('INSERT INTO artists (name, mbid) VALUES (?, ?)')->execute(['Parquet Courts', '']);
    $aid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO releases (title, artist_id, mbid, looked_up_at) VALUES (?,?,?,?)')->execute(['Monastic Living', $aid, $dead, time()]);
    $rid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$uid, 1700000000, 'Parquet Courts', 'No, No, No!', 'Monastic Living', json_encode(['additional_info' => ['release_mbid' => $dead]]), $aid, $rid]);
    $db->prepare("INSERT INTO metadata_jobs (release_mbid, status, attempts, last_error) VALUES (?, 'failed', 5, 'MusicBrainz HTTP 404: release not found or rejected (deleted?).')")->execute([$dead]);

    // The fetches that had already failed that way are handled once, when the database is opened.
    $db->exec("DELETE FROM app_settings WHERE name = 'dead_release_mbids'");
    (new ReflectionProperty(\App\Database\Database::class, 'connection'))->setValue(null, null);
    $db = \App\Database\Database::connection();
    $r = $db->query("SELECT mbid, looked_up_at FROM releases WHERE id = $rid")->fetch(PDO::FETCH_NUM);
    assert_same([null, null], $r, 'MBID dropped, the release waits for a lookup by title');
    assert_same(0, (int)$db->query('SELECT COUNT(*) FROM metadata_jobs')->fetchColumn(), 'the failed fetch is gone');
    assert_same(true, \App\Services\Library::deadReleaseMbid($db, strtoupper($dead)), 'kept as dead');

    // A new scrobble with the same MBID does not put it back, and the free lookup from the scrobbles does not offer it.
    \App\Services\Library::applyScrobbleMbids($db, ['release_id' => $rid, 'artist_id' => $aid, 'artist_name' => 'Parquet Courts'], ['additional_info' => ['release_mbid' => $dead]]);
    assert_same(null, $db->query("SELECT mbid FROM releases WHERE id = $rid")->fetchColumn(), 'not set again by a scrobble');
    assert_same('', \App\Services\Library::scrobbledReleaseMbid($db, $rid), 'not offered by the scrobbles');

    // A release whose MBID the user deleted keeps its lock.
    $db->prepare('INSERT INTO releases (title, artist_id, mbid, looked_up_at, mbid_locked) VALUES (?,?,NULL,?,1)')->execute(['Other', $aid, 123]);
    $locked = (int)$db->lastInsertId();
    assert_same(0, \App\Services\Library::dropReleaseMbid($db, $dead), 'no other release had it');
    assert_same([null, 123, 1], $db->query("SELECT mbid, looked_up_at, mbid_locked FROM releases WHERE id = $locked")->fetch(PDO::FETCH_NUM), 'the locked one is untouched');
});
