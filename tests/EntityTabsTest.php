<?php
declare(strict_types=1);

/* The tabs of artist, release and label pages: their addresses, the tab an address opens, and where deleting listens comes back to. */

test('Each tab has its own address; the first one is the page\'s own, and empty tabs are left out', function () {
    [$items, $active] = entity_tabs('/artist/12-color-tv', [
        'releases' => ['Releases', 3],
        'tracks' => ['Tracks', 0],
        'listens' => ['Listens', 40],
    ], null);
    assert_same(['releases', 'listens'], array_keys($items), 'no Tracks tab');
    assert_same('/artist/12-color-tv', $items['releases'][0], 'first tab: the page itself');
    assert_same('/artist/12-color-tv/listens', $items['listens'][0], 'another tab: its word after the name');
    assert_same(40, $items['listens'][2], 'its number of rows');
    assert_same('releases', $active, 'opens on the first tab');

    assert_same('listens', entity_tabs('/artist/12', ['releases' => ['R', 3], 'listens' => ['L', 4]], 'listens')[1], 'the tab asked for');
    assert_same('releases', entity_tabs('/artist/12', ['releases' => ['R', 3], 'tracks' => ['T', 0]], 'tracks')[1], 'an empty tab asked for: the first');
    [$items, $active] = entity_tabs('/artist/12', ['releases' => ['R', 0], 'tracks' => ['T', 5]], null);
    assert_same(['/artist/12', 'tracks'], [$items['tracks'][0], $active], 'no releases: Tracks is first, at the page\'s address');
    assert_same([[], ''], entity_tabs('/artist/12', ['releases' => ['R', 0]], null), 'nothing at all');
});

test('The tab an address names', function () {
    assert_same('listens', entity_tab_asked('/artist/12-color-tv/listens'), 'artist');
    assert_same('tracks', entity_tab_asked('/release/12-color-tv/34-best-of/tracks'), 'release');
    assert_same('artists', entity_tab_asked('/label/5/artists'), 'label');
    assert_same(null, entity_tab_asked('/artist/12-color-tv'), 'none');
    assert_same(null, entity_tab_asked('/release/12-listens/34-tracks'), 'a name that looks like a tab is not one');
});

test('Profile pages and return addresses include the tabs', function () {
    assert_same(true, is_page_path('/artist/12-color-tv/listens'), 'artist tab');
    assert_same(true, is_page_path('/release/12-x/34-y/artists'), 'release tab');
    assert_same(true, is_page_path('/label/5-rough-trade/releases'), 'label tab');
    assert_same(false, is_page_path('/artist/12/settings'), 'not a tab');

    assert_same('/artist/12-color-tv/listens?listens=3', listens_back('/artist/12-color-tv/listens?listens=3'), 'Listens tab');
    assert_same('/u/alex/2021-03-10.html', listens_back('/u/alex/2021-03-10.html'), 'a day page');
    assert_same('', listens_back('//evil.example/artist/1'), 'another site');
    assert_same('', listens_back('https://evil.example/artist/1'), 'another site, with a scheme');
    assert_same('', listens_back('/settings'), 'another page');
});
