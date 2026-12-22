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
