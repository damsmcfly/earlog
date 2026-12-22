<?php
declare(strict_types=1);

use App\Services\HistoryImport;

/*
 * Each import format: recognised from its file, and read into the right listens (times, names, what is kept in the metadata).
 * 1700000000 = 2023-11-14 22:13:20 UTC.
 */

/** The listens of a file: [listens (not null), number of skipped entries]. */
function read_listens(string $file): array {
    $listens = [];
    $skipped = 0;
    foreach (HistoryImport::listens($file) as $l) {
        $l === null ? $skipped++ : $listens[] = $l;
    }
    return [$listens, $skipped];
}

test('Last.fm API page: listens, MBIDs, the track playing now is left out', function () {
    $file = FIXTURES . '/lastfm-recenttracks.json';
    assert_same('Last.fm', HistoryImport::format($file), 'format');
    [$l, $skipped] = read_listens($file);
    assert_same(2, count($l), 'listens');
    assert_same(1, $skipped, 'skipped (now playing)');
    assert_same(['lastfm', 1700000000, 'SMUV', 'Sandy Beaches', 'Sandy Beaches'], [$l[0]['source'], $l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
    assert_same('35f03d8d-5a19-4333-9052-4ab3050b1afb', $l[0]['release_mbid'], 'release MBID');
    assert_same(['a0543ca0-0d30-4531-ae39-204ccac35ed2'], $l[0]['meta']['additional_info']['artist_mbids'], 'artist MBID');
    assert_same(null, $l[1]['release'], 'no album');
});

test('Last.fm through lastfmstats.com: dates in milliseconds, a scrobble without title is left out', function () {
    $file = FIXTURES . '/lastfmstats-tester.json';
    assert_same('Last.fm', HistoryImport::format($file), 'format');
    [$l, $skipped] = read_listens($file);
    assert_same(1, count($l), 'listens');
    assert_same(1, $skipped, 'skipped');
    assert_same([1700000600, 'Fat Jon', 'Codeswitcher', 'Lighting'], [$l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
});

test('ListenBrainz ZIP: listens/ files read as they are', function () {
    $item = static fn(int $ts, string $artist, string $track): string => json_encode(['listened_at' => $ts, 'track_metadata' => [
        'artist_name' => $artist, 'track_name' => $track, 'release_name' => 'Rel',
        'additional_info' => ['release_mbid' => '35f03d8d-5a19-4333-9052-4ab3050b1afb', 'submission_client' => 'test'],
    ]]) . "\n";
    $zip = temp_zip('listenbrainz_tester_1.zip', [
        'user.json' => '{"user_name":"tester"}',
        'listens/2023/11.jsonl' => $item(1700000000, 'A', 'One') . $item(1700000300, 'B', 'Two'),
        'listens/2023/12.jsonl' => $item(1701500000, 'C', 'Three'),
    ]);
    assert_same('ListenBrainz', HistoryImport::format($zip), 'format');
    [$l, $skipped] = read_listens($zip);
    assert_same(3, count($l), 'listens');
    assert_same(0, $skipped, 'skipped');
    assert_same(['listenbrainz', 1700000300, 'B', 'Two', 'Rel'], [$l[1]['source'], $l[1]['ts'], $l[1]['artist'], $l[1]['track'], $l[1]['release']]);
    assert_same('test', $l[1]['meta']['additional_info']['submission_client'], 'metadata kept as sent');
    assert_same('35f03d8d-5a19-4333-9052-4ab3050b1afb', $l[2]['release_mbid'], 'release MBID');
});

test('Spotify extended history: dated at the start, short and skipped plays kept, 0 ms left out, podcasts', function () {
    $file = FIXTURES . '/Streaming_History_Audio_2023.json';
    assert_same('Spotify', HistoryImport::format($file), 'format');
    [$l, $skipped] = read_listens($file);
    assert_same(3, count($l), 'listens');
    assert_same(1, $skipped, 'skipped (0 ms played)');
    assert_same([1700000000, 'Artist A', 'Song A', 'Album A'], [$l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']], 'ends at 22:16:40 after 200 s');
    assert_same('https://open.spotify.com/track/abc123', $l[0]['meta']['additional_info']['spotify_id'], 'Spotify link');
    assert_same(1700000215, $l[1]['ts'], 'a 5-second play is a listen');
    assert_same(true, $l[1]['meta']['additional_info']['skipped'] ?? null, 'skip kept');
    assert_same(['The Show', 'Episode 1', 'The Show', 'podcast'], [$l[2]['artist'], $l[2]['track'], $l[2]['release'], $l[2]['meta']['additional_info']['media_type']], 'podcast episode');
});

test('Spotify account data (last year): endTime minus msPlayed, no album', function () {
    [$l] = read_listens(FIXTURES . '/StreamingHistory_music_0.json');
    assert_same(1, count($l), 'listens');
    assert_same([1700000220, 'Artist C', 'Song C', null], [$l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
});

test('Spotify ZIP: the history files are found inside it', function () {
    $zip = temp_zip('my_spotify_data.zip', [
        'Spotify Extended Streaming History/Streaming_History_Audio_2023.json' => file_get_contents(FIXTURES . '/Streaming_History_Audio_2023.json'),
        'Spotify Extended Streaming History/ReadMeFirst.pdf' => 'not a history file',
    ]);
    assert_same('Spotify', HistoryImport::format($zip), 'format');
    [$l] = read_listens($zip);
    assert_same(3, count($l), 'listens');
});

test('Maloja: the album artist leads the credit, which keeps every artist', function () {
    $file = FIXTURES . '/maloja_export_2023.json';
    assert_same('Maloja', HistoryImport::format($file), 'format');
    [$l] = read_listens($file);
    assert_same(2, count($l), 'listens');
    assert_same(['maloja', 1700000000, 'Smog & Louisa', 'Run', 'Supper'], [$l[0]['source'], $l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
    assert_same(['Smog', 'Louisa'], $l[0]['meta']['additional_info']['artist_names'], 'artist list');
    assert_same(210000, $l[0]['meta']['additional_info']['duration_ms'], 'length');
    assert_same(['Solo Artist', null], [$l[1]['artist'], $l[1]['release']], 'no album');
});

test('Koito: primary aliases, primary artists first, MBIDs only when every artist has one', function () {
    $file = FIXTURES . '/koito_export.json';
    assert_same('Koito', HistoryImport::format($file), 'format');
    [$l] = read_listens($file);
    assert_same(2, count($l), 'listens');
    assert_same(['koito', 1700000000, 'smuv', 'Sandy Beaches', 'Sandy Beaches'], [$l[0]['source'], $l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
    assert_same(['a0543ca0-0d30-4531-ae39-204ccac35ed2'], $l[0]['meta']['additional_info']['artist_mbids'], 'artist MBID');
    assert_same('35f03d8d-5a19-4333-9052-4ab3050b1afb', $l[0]['release_mbid'], 'release MBID');
    assert_same('Main & Guest', $l[1]['artist'], 'primary artist first');
    assert_same(false, isset($l[1]['meta']['additional_info']['artist_mbids']), 'no partial MBID list');
    assert_same('7e1c6f2a-0000-4000-8000-000000000001', $l[1]['meta']['additional_info']['recording_mbid'], 'recording MBID');
    assert_same(null, $l[1]['release'], 'no album');
});

test('Rockbox .scrobbler.log (UTC): skipped plays kept and marked, broken lines left out', function () {
    $file = FIXTURES . '/utc.scrobbler.log';
    assert_same('Rockbox', HistoryImport::format($file), 'format');
    [$l, $skipped] = read_listens($file);
    assert_same(2, count($l), 'listens');
    assert_same(1, $skipped, 'broken line');
    assert_same(['rockbox', 1700000000, 'Artist R', 'Track 1', 'Album R'], [$l[0]['source'], $l[0]['ts'], $l[0]['artist'], $l[0]['track'], $l[0]['release']]);
    assert_same(false, isset($l[0]['meta']['additional_info']['skipped']), 'listened');
    assert_same(true, $l[1]['meta']['additional_info']['skipped'] ?? null, 'skipped play kept');
    assert_same('5b11f4ce-a62d-471e-81fc-a69a8278c7da', $l[1]['meta']['additional_info']['recording_mbid'], 'MBID');
    assert_same('Rockbox h300', $l[0]['meta']['additional_info']['media_player'], 'player');
});

test('Rockbox .scrobbler.log (TZ/UNKNOWN): the player clock is read in the server time zone', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');   // UTC+1 in November
    try {
        [$l] = read_listens(FIXTURES . '/local.scrobbler.log');
        assert_same(1700000000 - 3600, $l[0]['ts'], '22:13:20 on the player = 21:13:20 UTC');
    } finally {
        date_default_timezone_set($zone);
    }
});

test('Files that are not exports are not recognised', function () {
    assert_same(null, HistoryImport::format(temp_file('notes.json', '{"hello": "world"}')), 'other JSON');
    assert_same(null, HistoryImport::format(temp_zip('photos.zip', ['a.jpg' => 'x'])), 'other ZIP');
});
