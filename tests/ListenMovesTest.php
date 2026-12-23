<?php
declare(strict_types=1);

use App\Services\Library;
use App\Services\ListenMoves;
use App\Services\Merger;
use App\Services\MergeUndo;

/* Moving single listens to another release: past listens only, undone in one go, and left alone when a merge is undone. */

/** Store a scrobble as /1/submit-listens does; returns the listen id. */
function scrobble(PDO $db, int $uid, int $at, string $artist, string $track, ?string $release): int {
    $meta = ['artist_name' => $artist, 'track_name' => $track] + ($release !== null ? ['release_name' => $release] : []);
    $ids = Library::resolve($db, $uid, $artist, $track, $release, $meta);
    $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id) VALUES (?,?,?,?,?,?,?,?,?)')
       ->execute([$uid, $at, $ids['artist_name'], $ids['track_name'], $ids['release_name'], json_encode($meta), $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
    return (int)$db->lastInsertId();
}

function listen_place(PDO $db, int $id): array {
    $q = $db->prepare('SELECT l.release_name, t.name, t.release_id = l.release_id AS same FROM listens l JOIN tracks t ON t.id = l.track_id WHERE l.id = ?');
    $q->execute([$id]);
    $r = $q->fetch();
    return [(string)$r['release_name'], (string)$r['name'], (int)$r['same']];
}

test('Moved listens go to the track of the same name on the chosen release; later scrobbles do not follow', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = scrobble($db, $uid, 1000, 'Color TV', 'Meat Wagon', 'Color TV');
    $b = scrobble($db, $uid, 2000, 'Color TV', 'Meat Wagon', 'Color TV');
    scrobble($db, $uid, 3000, 'Color TV', 'Uggo', 'Best Of');
    $dest = (int)$db->query("SELECT id FROM releases WHERE title = 'Best Of'")->fetchColumn();

    $res = ListenMoves::move($db, $uid, [$a], $dest);
    assert_same(1, $res['moved'], 'moved');
    assert_same(['Best Of', 'Meat Wagon', 1], listen_place($db, $a), 'moved listen');
    assert_same(['Color TV', 'Meat Wagon', 1], listen_place($db, $b), 'other listen stays');
    $c = scrobble($db, $uid, 4000, 'Color TV', 'Meat Wagon', 'Color TV');
    assert_same(['Color TV', 'Meat Wagon', 1], listen_place($db, $c), 'a later scrobble stays where it always went');
    assert_same(0, ListenMoves::move($db, $uid, [$a], $dest)['moved'], 'already there: nothing moves');
});

test('Undoing a move puts the listens back and removes the rows it created', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = scrobble($db, $uid, 1000, 'Color TV', 'Meat Wagon', 'Color TV');
    scrobble($db, $uid, 2000, 'Color TV', 'Uggo', 'Best Of');
    $dest = (int)$db->query("SELECT id FROM releases WHERE title = 'Best Of'")->fetchColumn();
    $move = ListenMoves::move($db, $uid, [$a], $dest)['move_id'];
    assert_same(1, count(ListenMoves::listing($db, $uid)), 'listed');

    $res = ListenMoves::undo($db, $uid, $move);
    assert_same(1, $res['listens'], 'back');
    assert_same(['Color TV', 'Meat Wagon', 1], listen_place($db, $a), 'place');
    assert_same(0, (int)$db->query("SELECT COUNT(*) FROM tracks WHERE name = 'Meat Wagon' AND release_id = $dest")->fetchColumn(), 'track created by the move removed');
    assert_same([], ListenMoves::listing($db, $uid), 'no longer listed');
});

test('Undoing a merge leaves moved listens where the user put them', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = scrobble($db, $uid, 1000, 'Color TV', 'Meat Wagon', 'Color TV EP');   // scrobbled as the EP...
    $b = scrobble($db, $uid, 1500, 'Color TV', 'To Death', 'Color TV EP');
    scrobble($db, $uid, 2000, 'Color TV', 'Uggo', 'Color TV');
    $album = (int)$db->query("SELECT id FROM releases WHERE title = 'Color TV'")->fetchColumn();
    $ep = (int)$db->query("SELECT id FROM releases WHERE title = 'Color TV EP'")->fetchColumn();
    ListenMoves::move($db, $uid, [$a], $album);                              // ...but this one was heard from the album
    Merger::merge($db, $uid, 'release', $album, $ep);                         // later the EP is merged into the album
    assert_same('Color TV', listen_place($db, $b)[0], 'merged');
    $rule = (int)$db->query("SELECT id FROM merge_rules WHERE kind = 'release' AND source_id = $ep")->fetchColumn();
    MergeUndo::run($db, $uid, $rule, true);                                   // and the merge undone
    assert_same('Color TV EP', listen_place($db, $b)[0], 'the merged listen goes back to the EP');
    assert_same(['Color TV', 'Meat Wagon', 1], listen_place($db, $a), 'the moved listen stays on the album');
});

test('Deleting a moved listen removes it from its move', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = scrobble($db, $uid, 1000, 'Color TV', 'Meat Wagon', 'Color TV');
    scrobble($db, $uid, 2000, 'Color TV', 'Uggo', 'Best Of');
    $dest = (int)$db->query("SELECT id FROM releases WHERE title = 'Best Of'")->fetchColumn();
    ListenMoves::move($db, $uid, [$a], $dest);
    \App\Services\ListenCleanup::delete($db, $uid, [$a]);
    assert_same([], ListenMoves::listing($db, $uid), 'nothing left to undo');
});
