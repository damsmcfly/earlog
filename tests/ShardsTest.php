<?php
declare(strict_types=1);

use App\Services\ArtistImages;
use App\Services\Artwork;
use App\Shards;

/* Pictures and their records spread over subfolders: found before and after the move, new files written in their subfolder. */

/** Runs $fn with a storage folder of its own (the move's state file is per storage folder), then puts the shared one back. */
function shards_in_storage(callable $fn): void {
    $before = getenv('EARLOG_STORAGE');
    $dir = TEST_TMP . '/shards-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    putenv('EARLOG_STORAGE=' . $dir);
    try {
        $fn($dir);
    } finally {
        putenv('EARLOG_STORAGE=' . $before);
    }
}

function shards_put(string $path, string $data = 'x'): void {
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    file_put_contents($path, $data);
}

test('A file is found in its subfolder or directly in its folder, and a new one goes to its subfolder', function () {
    shards_in_storage(function (string $s) {
        $dir = $s . '/artwork';
        shards_put($dir . '/0123456789ab.jpg', 'old');   // not a cover name, but the helpers do not care
        assert_same($dir . '/0123456789ab.jpg', Shards::file($dir, '0123456789ab.jpg'), 'flat file found');
        assert_same($dir . '/ab/abcdef.jpg', Shards::file($dir, 'abcdef.jpg'), 'missing: its subfolder');
        assert_true(!is_dir($dir . '/ab'), 'no folder made without $create');
        Shards::file($dir, 'abcdef.jpg', true);
        assert_true(is_dir($dir . '/ab'), 'folder made with $create');
        assert_same(null, Shards::find($dir, 'abcdef.jpg'), 'find: nothing');
        shards_put($dir . '/01/0123456789ab.jpg', 'new');
        assert_same($dir . '/01/0123456789ab.jpg', Shards::file($dir, '0123456789ab.jpg'), 'the subfolder wins');
        assert_true(Shards::delete($dir, '0123456789ab.jpg'), 'deleted');
        assert_true(!is_file($dir . '/0123456789ab.jpg') && !is_file($dir . '/01/0123456789ab.jpg'), 'both copies deleted');
        assert_true(!Shards::delete($dir, '0123456789ab.jpg'), 'nothing left to delete');
    });
});

test('The move puts every picture and record in its subfolder, leaves the other files, and is noted as done', function () {
    shards_in_storage(function (string $s) {
        $mbid = '6f0c1d2e-0000-4000-8000-000000000001';
        $flat = [
            'artwork/' . $mbid . '.jpg',
            'artwork/full/' . $mbid . '.none',
            'artwork/custom/12-a1b2c3d4e5f6.jpg',
            'artwork/custom/12-a1b2c3d4e5f6-250.jpg',
            'artist-images/a3b4c5d6e7f80912.jpg',
            'artist-images/a3b4c5d6e7f80912-250.jpg',
            'artist-images/meta/a3b4c5d6e7f80912.json',
            'artist-images/gallery/7-0a1b2c3d4e5f.jpg',
            'label-logos/45-ffee.png',
        ];
        $stay = ['artist-images/meta/index.json', 'artist-images/state.json', 'artist-images/custom.json', 'artwork/.gitkeep'];
        foreach (array_merge($flat, $stay) as $f) shards_put($s . '/' . $f);
        shards_put($s . '/artist-images/meta/a3b4c5d6e7f80912.json', '{"status":"ok"}');

        assert_true(!Shards::done(), 'not done before');
        assert_same($s . '/artist-images/a3b4c5d6e7f80912-250.jpg', ArtistImages::imagePathForKey('a3b4c5d6e7f80912', false), 'found before the move');

        assert_same(3, Shards::migrate(5.0, 3), 'stops at the limit');
        assert_true(!Shards::done(), 'not done after a partial move');
        assert_same(count($flat) - 3, Shards::migrate(5.0, 500), 'the rest');
        assert_true(Shards::done(), 'done');
        assert_same(0, Shards::migrate(), 'nothing more');

        foreach ($flat as $f) {
            $name = basename($f);
            assert_true(is_file($s . '/' . dirname($f) . '/' . Shards::sub($name) . '/' . $name), 'moved: ' . $f);
            assert_true(!is_file($s . '/' . $f), 'not left behind: ' . $f);
        }
        foreach ($stay as $f) assert_true(is_file($s . '/' . $f), 'stays: ' . $f);
        assert_true(is_file($s . '/artwork/full/6f/' . $mbid . '.none'), 'full covers in their own subfolders');
        assert_true(is_file($s . '/artist-images/gallery/7-/7-0a1b2c3d4e5f.jpg'), 'one-digit artist ids too');
        assert_same('{"status":"ok"}', file_get_contents(Shards::file($s . '/artist-images/meta', 'a3b4c5d6e7f80912.json')), 'record kept');
        assert_same($s . '/artist-images/a3/a3b4c5d6e7f80912-250.jpg', ArtistImages::imagePathForKey('a3b4c5d6e7f80912', false), 'found after the move');
        assert_same(['a3b4c5d6e7f80912.json'], array_keys(Shards::all($s . '/artist-images/meta', '/^[a-f0-9]{16}\.json$/')), 'listing sees moved records, not index.json');

        // A file copied in later the old way (an old backup) is still read, and moved once the day has passed
        shards_put($s . '/label-logos/46-aaaa.png');
        file_put_contents($s . '/shards.json', json_encode(['done' => array_keys(Shards::FOLDERS), 'at' => time() - 90000]));
        assert_same(1, Shards::migrate(), 'looked at again after a day');
        assert_true(is_file($s . '/label-logos/46/46-aaaa.png'), 'moved');
    });
});

test('Custom covers are written in their subfolder and found there', function () {
    shards_in_storage(function (string $s) {
        $path = Artwork::path(37, 'abcdef123456', false, true);
        assert_same(Artwork::directory() . '/37/' . Artwork::fileName(37, 'abcdef123456', false), $path, 'written in its subfolder');
        file_put_contents($path, 'img');
        assert_same($path, Artwork::path(37, 'abcdef123456', false), 'read from there');
        shards_put(Artwork::directory() . '/' . Artwork::fileName(38, 'abcdef123456', true));
        assert_same(Artwork::directory() . '/' . Artwork::fileName(38, 'abcdef123456', true), Artwork::path(38, 'abcdef123456', true), 'an old flat file is read');
    });
});
