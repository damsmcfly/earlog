<?php
declare(strict_types=1);

use App\Services\Labels;
use App\Services\Library;
use App\Services\OverTime;
use App\Services\ResultCache;

/* Listening over time on artist, release, track and label pages: the small chart's years, and the window's months and pixel grid. */

/** Store a scrobble at a local date and time ('2021-03-10 12:00'); returns the ids Library gave it. The cache reads the data
 * version once per request: it is read again, as on the next page. */
function ot_scrobble(PDO $db, int $uid, string $when, string $artist, string $track, string $release): array {
    $meta = ['artist_name' => $artist, 'track_name' => $track, 'release_name' => $release];
    $ids = Library::resolve($db, $uid, $artist, $track, $release, $meta);
    $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json, artist_id, release_id, track_id) VALUES (?,?,?,?,?,?,?,?,?)')
       ->execute([$uid, strtotime($when), $ids['artist_name'], $ids['track_name'], $ids['release_name'], json_encode($meta), $ids['artist_id'], $ids['release_id'], $ids['track_id']]);
    (new ReflectionProperty(ResultCache::class, 'versions'))->setValue(null, []);
    return $ids;
}

test('The small chart runs from the account\'s first year to this one, and is left out when every listen is on one day', function () {
    $db = fresh_db();
    $uid = make_user($db);
    ot_scrobble($db, $uid, '2019-05-01 12:00', 'Other', 'Song', 'Record');
    $a = ot_scrobble($db, $uid, '2021-03-10 12:00', 'Color TV', 'Meat Wagon', 'Color TV');
    ot_scrobble($db, $uid, '2021-03-10 18:00', 'Color TV', 'Meat Wagon', 'Color TV');
    assert_same(null, OverTime::years($db, $uid, 'artist', (int)$a['artist_id']), 'one day only');

    ot_scrobble($db, $uid, '2022-07-01 12:00', 'Color TV', 'Uggo', 'Color TV');
    $y = OverTime::years($db, $uid, 'artist', (int)$a['artist_id']);
    $years = array_column($y['years'], 'year');
    assert_same(2019, $years[0], 'from the account\'s first year');
    assert_same((int)date('Y'), end($years), 'to this year');
    $by = array_column($y['years'], 'own', 'year');
    assert_same([2019 => 0, 2020 => 0, 2021 => 2, 2022 => 1], array_slice($by, 0, 4, true), 'listens per year');
    assert_same(2, $y['max'], 'busiest year');
    assert_same(false, $y['credited'], 'no credited plays');
    assert_same(null, OverTime::years($db, $uid, 'track', (int)$a['track_id']), 'the track: both its listens on one day');
});

test('An artist\'s credited plays are counted apart from the listens scrobbled under it', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $own = ot_scrobble($db, $uid, '2021-03-10 12:00', 'Color TV', 'Meat Wagon', 'Color TV');
    ot_scrobble($db, $uid, '2022-03-10 12:00', 'Color TV', 'Meat Wagon', 'Color TV');
    $feat = ot_scrobble($db, $uid, '2022-04-10 12:00', 'Someone Else', 'Duet', 'Split');
    $db->prepare('INSERT INTO user_track_artists (user_id, track_id, artist_id, position) VALUES (?,?,?,1)')->execute([$uid, $feat['track_id'], $own['artist_id']]);

    $y = OverTime::years($db, $uid, 'artist', (int)$own['artist_id']);
    assert_same(true, $y['credited'], 'has credited plays');
    $year = array_column($y['years'], null, 'year')[2022];
    assert_same([1, 1], [$year['own'], $year['credited']], '2022: one own, one credited');
    assert_same(3, OverTime::detail($db, $uid, 'artist', (int)$own['artist_id'])['total'], 'the window adds both');
});

test('The window adds the listens up month by month and opens the grid on the week of the last listen', function () {
    $db = fresh_db();
    $uid = make_user($db);
    ot_scrobble($db, $uid, '2021-01-15 12:00', 'Other', 'Song', 'Record');
    $a = ot_scrobble($db, $uid, '2021-03-10 12:00', 'Color TV', 'Meat Wagon', 'Color TV');   // a Wednesday
    ot_scrobble($db, $uid, '2021-03-24 12:00', 'Color TV', 'Meat Wagon', 'Color TV');
    ot_scrobble($db, $uid, '2021-03-24 13:00', 'Color TV', 'Meat Wagon', 'Color TV');

    $d = OverTime::detail($db, $uid, 'release', (int)$a['release_id']);
    assert_same('2021-01', sprintf('%d-%02d', $d['months'][0]['year'], $d['months'][0]['month']), 'months start at the account\'s first listen');
    assert_same([0, 0, 3], array_column(array_slice($d['months'], 0, 3), 'total'), 'running total');
    assert_same(3, end($d['months'])['total'], 'still 3 this month');
    assert_same([3, 2], [$d['total'], $d['days']], 'listens and days');
    assert_same(2, $d['lastCol'], 'the week of March 24 is the third column (weeks start on Monday March 8)');
    assert_same(null, OverTime::detail($db, $uid, 'release', 999), 'no listens: nothing');
});

test('A label counts the listens of its releases', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $a = ot_scrobble($db, $uid, '2021-03-10 12:00', 'Color TV', 'Meat Wagon', 'Color TV');
    ot_scrobble($db, $uid, '2022-03-10 12:00', 'Color TV', 'Uggo', 'Color TV');
    ot_scrobble($db, $uid, '2022-03-11 12:00', 'Other', 'Song', 'Record');
    $mbid = '11111111-2222-3333-4444-555555555555';
    $db->prepare('UPDATE releases SET mbid = ? WHERE id = ?')->execute([$mbid, $a['release_id']]);
    Labels::save($db, $mbid, [['name' => 'Rough Trade', 'mbid' => null]]);
    $label = (int)$db->query("SELECT id FROM labels WHERE name = 'Rough Trade'")->fetchColumn();

    assert_same('Rough Trade', OverTime::name($db, $uid, 'label', $label), 'name');
    assert_same(2, OverTime::detail($db, $uid, 'label', $label)['total'], 'its release only');
    assert_same(null, OverTime::name($db, $uid, 'label', 999), 'no such label');
});
