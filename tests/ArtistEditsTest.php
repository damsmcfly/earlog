<?php
declare(strict_types=1);

use App\Services\ArtistCredits;
use App\Services\ArtistEdits;
use App\Services\Library;
use App\Services\ListenMoves;
use App\Services\Merger;

/* Edit artists moves the listens: a release or track whose artists the user edited counts its listens for that artist. */

/** Store a scrobble as /1/submit-listens does (MBIDs included); returns the listen id. */
function ae_scrobble(PDO $db, int $uid, int $at, string $artist, string $track, ?string $release, array $extra = []): int {
    $meta = ['artist_name' => $artist, 'track_name' => $track] + ($release !== null ? ['release_name' => $release] : []) + $extra;
    $ids = Library::resolve($db, $uid, $artist, $track, $release, $meta);
    Library::applyScrobbleMbids($db, $ids, $meta);
    $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id) VALUES (?,?,?,?,?,?,?,?,?)')
       ->execute([$uid, $at, $ids['artist_name'], $ids['track_name'], $ids['release_name'], json_encode($meta), $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
    return (int)$db->lastInsertId();
}

/** [artist id, artist name, release id, track id] of a listen. */
function ae_listen(PDO $db, int $id): array {
    $q = $db->prepare('SELECT artist_id, artist_name, release_id, track_id FROM listens WHERE id = ?');
    $q->execute([$id]);
    return array_map(static fn($v) => is_numeric($v) ? (int)$v : $v, array_values($q->fetch()));
}

function ae_id(PDO $db, string $sql): int {
    return (int)$db->query($sql)->fetchColumn();
}

test('Editing the artists of a release moves its listens; later scrobbles follow; Reset gives them back', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ae_scrobble($db, $uid, 1000, 'Made in M', 'Nest', 'Nest');
    $made = ae_id($db, "SELECT id FROM artists WHERE name = 'Made in M'");
    $smuv = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1500, 'SMUV', 'Other', 'Other'));
    [, , $rid, $tid] = ae_listen($db, $a);

    $combo = Library::combinedArtist($db, [$made, $smuv], '');
    Library::setReleaseArtists($db, $uid, $rid, [$combo]);
    assert_same(1, ArtistEdits::sync($db, $uid, [$rid]), 'listens moved');
    assert_same([$combo, 'Made in M & SMUV', $rid, $tid], ae_listen($db, $a), 'the listen counts for the combination; release and track unchanged');

    $b = ae_scrobble($db, $uid, 2000, 'Made in M', 'Nest', 'Nest');
    assert_same([$combo, 'Made in M & SMUV', $rid, $tid], ae_listen($db, $b), 'a later scrobble follows the edit');
    assert_same(0, ArtistEdits::sync($db, $uid), 'nothing left to move');

    Library::resetReleaseArtists($db, $uid, $rid);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same([$made, 'Made in M', $rid, $tid], ae_listen($db, $a), 'Reset: back to the track artist');
    assert_same([$made, 'Made in M', $rid, $tid], ae_listen($db, $b), 'Reset: the later one too');
    $c = ae_scrobble($db, $uid, 3000, 'Made in M', 'Nest', 'Nest');
    assert_same($made, ae_listen($db, $c)[0], 'after Reset, scrobbles stay with the scrobbled artist');

    // MusicBrainz credits the release to the combination, the scrobbles say Made in M: saving its own artist is an edit.
    $db->prepare('UPDATE releases SET artist_id = ? WHERE id = ?')->execute([$combo, $rid]);
    Library::setReleaseArtists($db, $uid, $rid, [$combo]);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($combo, ae_listen($db, $a)[0], 'its own artist, saved: the listens follow it');
    // A release whose tracks are all by its own artist: saving that artist is no edit.
    $d = ae_scrobble($db, $uid, 4000, 'SMUV', 'Solo', 'Solo');
    $solo = ae_listen($db, $d)[2];
    Library::setReleaseArtists($db, $uid, $solo, [$smuv]);
    assert_same(0, ae_id($db, "SELECT COUNT(*) FROM user_release_artists WHERE release_id = $solo"), 'its own artist, its own tracks: no edit stored');
});

test('A track edit wins over its release edit; a Various Artists release moves nothing', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $one = ae_scrobble($db, $uid, 1000, 'Wun Two', 'Intro', 'Tape');
    $two = ae_scrobble($db, $uid, 1100, 'Wun Two', 'Outro', 'Tape');
    $other = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1200, 'CoryaYo', 'Solo', null));
    $third = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1300, 'Kuchenmann', 'Solo', null));
    $wun = ae_listen($db, $one)[0];
    [, , $rid, $intro] = ae_listen($db, $one);

    Library::setReleaseArtists($db, $uid, $rid, [$other]);
    Library::setTrackArtists($db, $uid, [$intro], [$third]);
    ArtistEdits::sync($db, $uid);
    assert_same($third, ae_listen($db, $one)[0], 'the track edit wins');
    assert_same($other, ae_listen($db, $two)[0], 'the release edit applies to the other track');
    assert_same($third, ae_listen($db, ae_scrobble($db, $uid, 2000, 'Wun Two', 'Intro', 'Tape'))[0], 'a new scrobble of the track: its edit');

    Library::setVarious($db, $uid, $rid, true);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($third, ae_listen($db, $one)[0], 'Various Artists: the track edit stays');
    assert_same($wun, ae_listen($db, $two)[0], 'Various Artists: its own list is ignored, the track artist again');
});

test('Converting old edits: a list of two artists becomes "A & B", its listens move; a name taken by other credits, or a Various Artists release, is kept', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ae_scrobble($db, $uid, 1000, 'Made in M', 'Nest', 'Nest');
    $made = ae_listen($db, $a)[0];
    $smuv = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1100, 'SMUV', 'Other', 'Other'));
    $rid = ae_listen($db, $a)[2];
    $b = ae_scrobble($db, $uid, 1200, 'Wun Two', 'Fold', 'Fold');
    $wun = ae_listen($db, $b)[0];
    $rid2 = ae_listen($db, $b)[2];
    $c = ae_scrobble($db, $uid, 1300, 'NoooN', 'Vast', 'Vast Universe');
    $noon = ae_listen($db, $c)[0];
    $va = ae_listen($db, $c)[2];
    Library::setVarious($db, $uid, $va, true);
    $db->prepare('INSERT INTO user_release_artists (user_id, release_id, artist_id, position) VALUES (?,?,?,0),(?,?,?,1)')
       ->execute([$uid, $va, $smuv, $uid, $va, $noon]);
    // An edit saved before edits moved listens: two separate artists. And one whose combination name belongs to other credits.
    $db->prepare('INSERT INTO user_release_artists (user_id, release_id, artist_id, position) VALUES (?,?,?,0),(?,?,?,1),(?,?,?,0),(?,?,?,1)')
       ->execute([$uid, $rid, $made, $uid, $rid, $smuv, $uid, $rid2, $wun, $uid, $rid2, $smuv]);
    $db->exec("INSERT INTO artists (name, mbid) VALUES ('Wun Two & SMUV', '')");
    ArtistCredits::saveManual($db, (int)$db->lastInsertId(), [['name' => 'Someone', 'join' => ' & ', 'mbid' => null], ['name' => 'Else', 'join' => '', 'mbid' => null]]);

    $res = ArtistEdits::convert($db, $uid);
    assert_same(['combined' => 1, 'kept' => 1, 'listens' => 1], $res, 'result');
    $combo = ae_id($db, "SELECT artist_id FROM user_release_artists WHERE release_id = $rid");
    assert_same('Made in M & SMUV', (string)$db->query("SELECT name FROM artists WHERE id = $combo")->fetchColumn(), 'one credited artist');
    assert_same(['Made in M', 'SMUV'], array_column(ArtistCredits::forArtist($db, $combo), 'name'), 'its members');
    assert_same($combo, ae_listen($db, $a)[0], 'its listen moved');
    assert_same($wun, ae_listen($db, $b)[0], 'the kept list moves nothing');
    assert_same(2, ae_id($db, "SELECT COUNT(*) FROM user_release_artists WHERE release_id = $rid2"), 'the kept list is unchanged');
    assert_same(2, ae_id($db, "SELECT COUNT(*) FROM user_release_artists WHERE release_id = $va"), 'Various Artists: its list is left as it is');
    assert_same(0, ae_id($db, "SELECT COUNT(*) FROM artists WHERE name = 'SMUV & NoooN'"), 'Various Artists: no combination made');
    assert_same($noon, ae_listen($db, $c)[0], 'Various Artists: its listen stays');
});

test('A release MusicBrainz credits to "A & B" counts the listens of A for "A & B"; not those of another artist, nor on a Various Artists release', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ae_scrobble($db, $uid, 1000, 'Made in M', 'Lost World', 'Trias');
    [$made, , $scrobbled, ] = ae_listen($db, $a);
    $wun = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1100, 'Wun Two', 'Solo', 'Solo'));
    $combo = Library::combinedArtist($db, [$made, $wun], '');
    $rid = Library::release($db, 'Trias', $combo);   // the release as MusicBrainz credits it
    Merger::merge($db, $uid, 'release', $rid, $scrobbled);
    assert_same([$combo, $rid], [ae_listen($db, $a)[0], ae_listen($db, $a)[2]], 'Made in M on "Made in M & Wun Two": counted for the combination');
    $b = ae_scrobble($db, $uid, 2000, 'Made in M', 'Lost World', 'Trias');
    assert_same([$combo, $rid], [ae_listen($db, $b)[0], ae_listen($db, $b)[2]], 'a later scrobble of that release follows');

    $other = ae_scrobble($db, $uid, 1200, 'Serge Gainsbourg', 'Bonnie', 'Other');
    $db->prepare('UPDATE listens SET release_id = ? WHERE id = ?')->execute([$rid, $other]);   // a stray track on the same release
    $db->prepare('UPDATE listens SET artist_id = ? WHERE id = ?')->execute([$made, $a]);   // as before the rule existed
    assert_same(1, ArtistEdits::sync($db, $uid), 'existing listens of the member move, and only those');
    assert_same($combo, ae_listen($db, $a)[0], 'moved');
    assert_same('Serge Gainsbourg', ae_listen($db, $other)[1], 'an artist that is not a member keeps its listen');

    Library::setReleaseArtists($db, $uid, $rid, [$made]);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($made, ae_listen($db, $a)[0], 'the user\'s own edit wins');
    Library::resetReleaseArtists($db, $uid, $rid);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($combo, ae_listen($db, $a)[0], 'Reset: the release\'s own credit again');

    ArtistCredits::hide($db, $combo);   // "this is one artist, not a combination"
    assert_same($made, ae_listen($db, $a)[0], 'credits hidden: back to the scrobbled artist');
    ArtistCredits::saveManual($db, $combo, [['name' => 'Made in M', 'join' => ' & ', 'mbid' => null], ['name' => 'Wun Two', 'join' => '', 'mbid' => null]]);
    assert_same($combo, ae_listen($db, $a)[0], 'credits defined again: the combination again');

    Library::setVarious($db, $uid, $rid, true);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($made, ae_listen($db, $a)[0], 'Various Artists: each track keeps its artist');
});

test('Listens moved off an edited release, or merged into one, take the artist of their new place', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ae_scrobble($db, $uid, 1000, 'Color TV', 'Meat Wagon', 'Color TV');
    $own = ae_listen($db, $a)[0];
    $rid = ae_listen($db, $a)[2];
    $b = ae_scrobble($db, $uid, 1100, 'Color TV', 'Uggo', 'Best Of');
    $dest = ae_listen($db, $b)[2];
    $other = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1200, 'Lack Of Interest', 'Trust', null));
    Library::setReleaseArtists($db, $uid, $rid, [$other]);
    ArtistEdits::sync($db, $uid, [$rid]);
    assert_same($other, ae_listen($db, $a)[0], 'edited');

    ListenMoves::move($db, $uid, [$a], $dest);
    assert_same($own, ae_listen($db, $a)[0], 'moved to a release without edit: its track artist again');

    Merger::merge($db, $uid, 'release', $rid, $dest);
    assert_same($other, ae_listen($db, $a)[0], 'merged into the edited release: the edit applies');
    assert_same($other, ae_listen($db, $b)[0], 'the other listen of the merged release too');
});

test('The MBIDs of a scrobble go to the scrobbled artist, not to the artist its edit gives the listen', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ae_scrobble($db, $uid, 1000, 'Nardcore', 'One', 'Split');
    $rid = ae_listen($db, $a)[2];
    $own = ae_listen($db, $a)[0];
    $other = ae_id($db, "SELECT artist_id FROM listens WHERE id = " . ae_scrobble($db, $uid, 1100, 'Someone', 'Two', null));
    Library::setReleaseArtists($db, $uid, $rid, [$other]);
    $mbid = '2e5fa0a4-0000-4000-8000-000000000001';
    $b = ae_scrobble($db, $uid, 2000, 'Nardcore', 'One', 'Split', ['additional_info' => ['artist_mbids' => [$mbid]]]);
    assert_same($other, ae_listen($db, $b)[0], 'the listen counts for the edit');
    assert_same($mbid, (string)$db->query("SELECT mbid FROM artists WHERE id = $own")->fetchColumn(), 'the scrobbled artist got the MBID');
    assert_same('', (string)$db->query("SELECT COALESCE(mbid, '') FROM artists WHERE id = $other")->fetchColumn(), 'the edit artist did not');
});
