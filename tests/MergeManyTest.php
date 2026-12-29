<?php
declare(strict_types=1);

use App\Services\Library;
use App\Services\Merger;
use App\Services\MergeUndo;

/* Merging several artists, releases or tracks into one at once: all or nothing, and each merge undone on its own. */

/** Store a scrobble as /1/submit-listens does; returns the listen id. */
function mm_scrobble(PDO $db, int $uid, int $at, string $artist, string $track, string $release): int {
    $meta = ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $release];
    $ids = Library::resolve($db, $uid, $artist, $track, $release, $meta);
    $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id) VALUES (?,?,?,?,?,?,?,?,?)')
       ->execute([$uid, $at, $ids['artist_name'], $ids['track_name'], $ids['release_name'], json_encode($meta), $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
    return (int)$db->lastInsertId();
}

function mm_listen(PDO $db, int $id, string $column): int {
    return (int)$db->query("SELECT $column FROM listens WHERE id = $id")->fetchColumn();
}

function mm_id(PDO $db, string $sql): int {
    return (int)$db->query($sql)->fetchColumn();
}

test('Several tracks merge into one at once; later scrobbles of each follow', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = mm_scrobble($db, $uid, 1000, 'Color TV', 'Uggo', 'Color TV');
    $b = mm_scrobble($db, $uid, 2000, 'Color TV', 'Uggo (Remastered)', 'Color TV');
    $c = mm_scrobble($db, $uid, 3000, 'Color TV', 'Uggo!', 'Color TV');
    $keep = mm_listen($db, $a, 'track_id');

    assert_same(2, Merger::mergeMany($db, $uid, 'track', $keep, [mm_listen($db, $b, 'track_id'), mm_listen($db, $c, 'track_id'), $keep]), 'merged, the kept one ignored');
    assert_same($keep, mm_listen($db, $b, 'track_id'), 'first');
    assert_same($keep, mm_listen($db, $c, 'track_id'), 'second');
    assert_same(2, mm_id($db, "SELECT COUNT(*) FROM merge_rules WHERE kind = 'track'"), 'one rule each');
    assert_same(2, count(MergeUndo::listing($db, $uid)['track']), 'each listed in Settings › Merges');
    $d = mm_scrobble($db, $uid, 4000, 'Color TV', 'Uggo!', 'Color TV');
    assert_same($keep, mm_listen($db, $d, 'track_id'), 'a later scrobble goes to the kept track');
});

test('Several artists merge into one at once', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = mm_scrobble($db, $uid, 1000, 'The Beatles', 'Help!', 'Help!');
    $b = mm_scrobble($db, $uid, 2000, 'Beatles', 'Yesterday', 'Help!');
    $c = mm_scrobble($db, $uid, 3000, 'Beatles, The', 'Let It Be', 'Let It Be');
    $keep = mm_listen($db, $a, 'artist_id');

    assert_same(2, Merger::mergeMany($db, $uid, 'artist', $keep, [mm_listen($db, $b, 'artist_id'), mm_listen($db, $c, 'artist_id')]), 'merged');
    assert_same($keep, mm_listen($db, $b, 'artist_id'), 'first');
    assert_same($keep, mm_listen($db, $c, 'artist_id'), 'second');
    $d = mm_scrobble($db, $uid, 4000, 'Beatles, The', 'Across the Universe', 'Let It Be');
    assert_same($keep, mm_listen($db, $d, 'artist_id'), 'a later scrobble goes to the kept artist');
});

test('If one of several cannot be merged, none is', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = mm_scrobble($db, $uid, 1000, 'Color TV', 'Uggo', 'Color TV');
    $b = mm_scrobble($db, $uid, 2000, 'Color TV', 'Uggo (Remastered)', 'Color TV');
    $gone = mm_listen($db, $b, 'track_id');
    try {
        Merger::mergeMany($db, $uid, 'track', mm_listen($db, $a, 'track_id'), [$gone, 999999]);
        fail('the missing track should stop the merge');
    } catch (RuntimeException $e) {}
    assert_same($gone, mm_listen($db, $b, 'track_id'), 'the first merge was rolled back');
    assert_same(0, mm_id($db, 'SELECT COUNT(*) FROM merge_rules'), 'no rule left');
});

test('Undoing one of several release merges leaves the others merged, with their rules', function () {
    $db = fresh_db();
    $uid = make_user($db);
    mm_scrobble($db, $uid, 1000, 'Color TV', 'Uggo', 'Color TV');
    $ep = mm_scrobble($db, $uid, 2000, 'Color TV', 'Uggo', 'Color TV EP');
    $dx = mm_scrobble($db, $uid, 3000, 'Color TV', 'Meat Wagon', 'Color TV (Deluxe)');
    $album = mm_id($db, "SELECT id FROM releases WHERE title = 'Color TV'");
    $epId = mm_listen($db, $ep, 'release_id');

    Merger::mergeMany($db, $uid, 'release', $album, [$epId, mm_listen($db, $dx, 'release_id')]);
    MergeUndo::run($db, $uid, (int)MergeUndo::ruleFor($db, $uid, 'release', $epId), true);

    assert_same($epId, mm_listen($db, $ep, 'release_id'), 'the undone one is back on its release');
    assert_same($album, mm_listen($db, $dx, 'release_id'), 'the other stays merged');
    $later = mm_scrobble($db, $uid, 4000, 'Color TV', 'Meat Wagon', 'Color TV (Deluxe)');
    assert_same($album, mm_listen($db, $later, 'release_id'), 'the other merge still sends later scrobbles to the kept release');
    $back = mm_scrobble($db, $uid, 5000, 'Color TV', 'Uggo', 'Color TV EP');
    assert_same($epId, mm_listen($db, $back, 'release_id'), 'later scrobbles of the undone one stay on it');
});

test('Undoing one of several track merges leaves the other merged', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = mm_scrobble($db, $uid, 1000, 'Color TV', 'Uggo', 'Color TV');
    $b = mm_scrobble($db, $uid, 2000, 'Color TV', 'Uggo (Remastered)', 'Color TV');
    $c = mm_scrobble($db, $uid, 3000, 'Color TV', 'Uggo!', 'Color TV');
    $keep = mm_listen($db, $a, 'track_id');
    $bId = mm_listen($db, $b, 'track_id');

    Merger::mergeMany($db, $uid, 'track', $keep, [$bId, mm_listen($db, $c, 'track_id')]);
    MergeUndo::run($db, $uid, (int)MergeUndo::ruleFor($db, $uid, 'track', $bId), true);

    assert_same($bId, mm_listen($db, $b, 'track_id'), 'the undone one is back');
    assert_same($keep, mm_listen($db, $c, 'track_id'), 'the other stays merged');
    $later = mm_scrobble($db, $uid, 4000, 'Color TV', 'Uggo!', 'Color TV');
    assert_same($keep, mm_listen($db, $later, 'track_id'), 'its rule still holds');
});
