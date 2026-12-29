<?php
declare(strict_types=1);

use App\Services\Timeline;

/* The picture of an artist in lists: namesakes (two artists called "Justice") each show a cover of their own releases. */

test('Namesakes each get the cover of their own most played release', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $artist = static function (string $mbid) use ($db): int {
        $db->prepare('INSERT INTO artists (name, mbid) VALUES (?, ?)')->execute(['Justice', $mbid]);
        return (int)$db->lastInsertId();
    };
    $release = static function (string $title, int $aid, string $hash) use ($db): int {
        $db->prepare('INSERT INTO releases (title, artist_id) VALUES (?, ?)')->execute([$title, $aid]);
        $rid = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO release_artwork (release_id, hash, width, height, bytes) VALUES (?, ?, 250, 250, 1000)')->execute([$rid, $hash]);
        return $rid;
    };
    $listens = static function (int $aid, int $rid, int $n, int $at) use ($db, $uid): void {
        $q = $db->prepare("INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id) VALUES (?, ?, 'Justice', 'Song', 'R', '{}', ?, ?)");
        for ($i = 0; $i < $n; $i++) $q->execute([$uid, $at + $i, $aid, $rid]);
    };
    $french = $artist('a8aa73dd-d74a-4b44-a76f-4028b4432ff7');
    $other = $artist('860b2707-6153-4e3a-aa57-74d2b42c55b5');
    $cross = $release('Cross', $french, 'aaaaaaaaaaaa');
    $rock = $release('Rock', $other, 'bbbbbbbbbbbb');
    $listens($french, $cross, 3, 1000);
    $listens($other, $rock, 5, 2000);   // the other Justice is played more: by name alone, its cover wins for both

    assert_same('/artwork/release/' . $cross . '?v=aaaaaaaaaaaa', Timeline::artistCover($db, $uid, 'Justice', 0, 4102444800, $french), 'the first one');
    assert_same('/artwork/release/' . $rock . '?v=bbbbbbbbbbbb', Timeline::artistCover($db, $uid, 'Justice', 0, 4102444800, $other), 'the second one');
    assert_same('/artwork/release/' . $rock . '?v=bbbbbbbbbbbb', Timeline::artistCover($db, $uid, 'Justice', 0, 4102444800), 'without an id, as before');
});
