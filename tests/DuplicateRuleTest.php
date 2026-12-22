<?php
declare(strict_types=1);

use App\Services\HistoryImport;

/*
 * The "already there" rule of imports: a listen is skipped when the history before its file has one within SAME_PLAY (10) seconds
 * whatever its title, or one with the same title (case, punctuation and "(feat. …)" ignored) within the window (60 s). Listens of
 * one file are never compared with each other. Listens the user deleted are skipped by the same rule.
 */

/** A ListenBrainz .jsonl file of [timestamp, artist, track] rows. */
function lb_file(array $rows): string {
    $lines = '';
    foreach ($rows as [$ts, $artist, $track]) {
        $lines .= json_encode(['listened_at' => $ts, 'track_metadata' => ['artist_name' => $artist, 'track_name' => $track]]) . "\n";
    }
    return temp_file('listens-' . bin2hex(random_bytes(3)) . '.jsonl', $lines);
}

function listen_count(PDO $db, int $uid): int {
    $q = $db->prepare('SELECT COUNT(*) FROM listens WHERE user_id = ?');
    $q->execute([$uid]);
    return (int)$q->fetchColumn();
}

test('Importing the same file twice adds nothing the second time', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $file = lb_file([[1700000000, 'A', 'One'], [1700000300, 'A', 'Two'], [1700000600, 'B', 'Three']]);
    assert_same(3, HistoryImport::run($db, $uid, [$file])['imported'], 'first import');
    $again = HistoryImport::run($db, $uid, [$file]);
    assert_same([0, 3], [$again['imported'], $again['duplicates']], 'second import: imported, duplicates');
    assert_same(3, listen_count($db, $uid), 'listens');
});

test('The same play: any title within 10 seconds is already there', function () {
    $db = fresh_db();
    $uid = make_user($db);
    HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'Original Title']])]);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000008, 'A', 'Renamed On Another Service'], [1700000030, 'A', 'Another Song']])]);
    assert_same([1, 1], [$r['imported'], $r['duplicates']], 'imported, duplicates');
});

test('The same title within 60 seconds is already there; "(feat. …)", case and punctuation are ignored', function () {
    $db = fresh_db();
    $uid = make_user($db);
    HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'Song (feat. Guest)']])]);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000045, 'A', 'SONG!'], [1700000090, 'A', 'Song']])]);
    assert_same([1, 1], [$r['imported'], $r['duplicates']], '45 s later: duplicate; 90 s later: a new play');
});

test('Listens of one file are not compared with each other (doubles of the export are kept)', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'One'], [1700000000, 'A', 'One'], [1700000005, 'A', 'Short Intro']])]);
    assert_same(3, $r['imported'], 'imported');
});

test('Two overlapping files of one import add their common listens once', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'One'], [1700000300, 'A', 'Two']]), lb_file([[1700000300, 'A', 'Two'], [1700000600, 'A', 'Three']])]);
    assert_same([3, 1], [$r['imported'], $r['duplicates']], 'imported, duplicates');
});

test('A listen the user deleted is not brought back, even without the duplicate check', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $db->prepare('INSERT INTO deleted_listens (user_id, listened_at, track_name, scrobbled_track_name, deleted_at) VALUES (?,?,?,?,?)')
        ->execute([$uid, 1700000000, 'One', null, time()]);
    $file = lb_file([[1700000004, 'A', 'One (renamed)'], [1700000040, 'A', 'one'], [1700000500, 'A', 'Two']]);
    $r = HistoryImport::run($db, $uid, [$file], ['dedupe' => false]);
    assert_same([1, 2], [$r['imported'], $r['deleted']], 'imported, deleted');
});

test('A dry run counts but writes nothing', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'One'], [1700000300, 'A', 'Two']])], ['dry_run' => true]);
    assert_same(2, $r['imported'], 'counted');
    assert_same(0, listen_count($db, $uid), 'written');
    assert_same(0, (int)$db->query('SELECT COUNT(*) FROM artists')->fetchColumn(), 'artists created');
});

test('With a source chosen, listens of another format are ignored, and the import is recorded', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $r = HistoryImport::run($db, $uid, [lb_file([[1700000000, 'A', 'One']]), FIXTURES . '/lastfm-recenttracks.json'], ['source' => 'lastfm']);
    assert_same([2, 2], [$r['imported'], $r['ignored']], 'imported (Last.fm), ignored (ListenBrainz + now playing)');
    assert_same('lastfm', $db->query('SELECT source FROM history_imports')->fetchColumn(), 'recorded');
});

test('Listens of other accounts do not count as already there', function () {
    $db = fresh_db();
    $a = make_user($db, 'alex');
    $b = make_user($db, 'blair');
    $file = lb_file([[1700000000, 'A', 'One']]);
    HistoryImport::run($db, $a, [$file]);
    assert_same(1, HistoryImport::run($db, $b, [$file])['imported'], 'imported for the second account');
});

test('An imported listen is linked to its artist, release and track', function () {
    $db = fresh_db();
    $uid = make_user($db);
    HistoryImport::run($db, $uid, [FIXTURES . '/lastfm-recenttracks.json']);
    $row = $db->query("SELECT l.artist_id, l.release_id, l.track_id, a.mbid FROM listens l JOIN artists a ON a.id = l.artist_id WHERE l.track_name = 'Sandy Beaches'")->fetch();
    assert_true($row !== false && $row['artist_id'] && $row['release_id'] && $row['track_id'], 'linked');
    assert_same('a0543ca0-0d30-4531-ae39-204ccac35ed2', $row['mbid'], 'artist MBID stored');
    assert_same(1, (int)$db->query("SELECT COUNT(*) FROM metadata_jobs WHERE release_mbid = '35f03d8d-5a19-4333-9052-4ab3050b1afb'")->fetchColumn(), 'cover queued');
});

test('Track titles compared loosely', function () {
    $k = [HistoryImport::class, 'titleKey'];
    assert_same($k('Song'), $k('Song (feat. Someone)'), 'feat.');
    assert_same($k('Song'), $k('song [ft. X]'), 'ft. in brackets');
    assert_same($k("Don't Stop"), $k('dont stop'), 'punctuation');
    assert_true($k('Song (Live)') !== $k('Song'), 'a live version is another track');
    assert_true($k('Song [Part 2]') !== $k('Song'), 'a part is another track');
});
