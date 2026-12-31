<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/api.php';

/** api_period() with this query string. */
function api_period_for(array $query): array {
    $saved = $_GET;
    $_GET = $query;
    try {
        return api_period();
    } finally {
        $_GET = $saved;
    }
}

test('API periods: a year, a month, a day', function () {
    $p = api_period_for(['range' => '2024']);
    assert_same([mktime(0, 0, 0, 1, 1, 2024), mktime(0, 0, 0, 1, 1, 2025), false], [$p['from'], $p['to'], $p['named']], 'a year');
    $p = api_period_for(['range' => '2024-02']);
    assert_same([mktime(0, 0, 0, 2, 1, 2024), mktime(0, 0, 0, 3, 1, 2024)], [$p['from'], $p['to']], 'a month');
    $p = api_period_for(['range' => '2024-02-29']);
    assert_same([mktime(0, 0, 0, 2, 29, 2024), mktime(0, 0, 0, 3, 1, 2024)], [$p['from'], $p['to']], 'a day');
});

test('API periods: the usual ones, and all time when none is given', function () {
    $p = api_period_for([]);
    assert_same(['all_time', 0, true], [$p['range'], $p['from'], $p['named']], 'none given');
    $p = api_period_for(['range' => 'today']);
    assert_same([mktime(0, 0, 0), mktime(0, 0, 0, (int)date('n'), (int)date('j') + 1)], [$p['from'], $p['to']], 'today');
    $p = api_period_for(['range' => 'this_month']);
    assert_same([mktime(0, 0, 0, (int)date('n'), 1), true], [$p['from'], $p['named']], 'this month, as My Library has it');
});

test('API periods: from/to include both days; min_ts/max_ts as given', function () {
    $p = api_period_for(['from' => '2024-03-01', 'to' => '2024-06-30']);
    assert_same(['custom', mktime(0, 0, 0, 3, 1, 2024), mktime(0, 0, 0, 7, 1, 2024), false], [$p['range'], $p['from'], $p['to'], $p['named']], 'both days');
    $p = api_period_for(['from' => '2024-03-01']);
    assert_same([mktime(0, 0, 0, 3, 1, 2024), 4102444800], [$p['from'], $p['to']], 'no end');
    $p = api_period_for(['min_ts' => '1700000000', 'max_ts' => '1710000000']);
    assert_same([1700000000, 1710000000], [$p['from'], $p['to']], 'timestamps');
});

test('API addresses: full, with the scheme the request came with', function () {
    $saved = $_SERVER;
    try {
        $_SERVER['HTTP_HOST'] = 'music.example.org';
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        assert_same('http://music.example.org/artist/1-a', api_absolute('/artist/1-a'), 'plain http');
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        assert_same('https://music.example.org/artist/1-a', api_absolute('/artist/1-a'), 'behind a proxy that speaks https');
        $_SERVER['HTTP_HOST'] = 'bad host/<x>';
        assert_same('https://localhost/a', api_absolute('/a'), 'an odd Host header is not copied');
        assert_same(null, api_absolute(null), 'nothing stays nothing');
    } finally {
        $_SERVER = $saved;
    }
});

test('API periods: rolling ones end now and are not saved', function () {
    $before = time();
    $p = api_period_for(['range' => 'last_7_days']);
    assert_true($p['from'] >= $before - 7 * 86400 && $p['from'] <= time() - 7 * 86400, 'seven days back from now');
    assert_same([4102444800, false], [$p['to'], $p['named']], 'up to now, worked out each time');
    $p = api_period_for(['range' => 'last_365_days']);
    assert_true($p['from'] <= time() - 365 * 86400, 'a year back');
});

test('API addresses: EARLOG_PUBLIC_URL wins over the address of the call', function () {
    $saved = $_SERVER;
    try {
        $_SERVER['HTTP_HOST'] = 'earlog';   // a program calling it inside Docker
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        putenv('EARLOG_PUBLIC_URL=https://music.example.com/');
        assert_same('https://music.example.com/artist/1-a', api_absolute('/artist/1-a'), 'the public address, without a double /');
        putenv('EARLOG_PUBLIC_URL=not an address');
        assert_same('http://earlog/artist/1-a', api_absolute('/artist/1-a'), 'an unreadable setting is ignored');
    } finally {
        putenv('EARLOG_PUBLIC_URL');
        $_SERVER = $saved;
    }
});

test('API info: the Weird stats cards follow the period (days with listens, Eddington number, busiest year, month and day)', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $add = $db->prepare('INSERT INTO listens (user_id, listened_at, artist_name, track_name, release_name, metadata_json) VALUES (?,?,?,?,?,?)');
    $listens = ['2023-12-31 12:00' => 1, '2024-03-01 12:00' => 3, '2024-03-02 12:00' => 2, '2024-04-10 12:00' => 1];
    foreach ($listens as $when => $n) for ($i = 0; $i < $n; $i++) $add->execute([$uid, strtotime($when) + $i, 'A', 'T', 'R', '{}']);

    $all = \App\Services\WeirdStats::days($db, $uid, 0, 4102444800);
    assert_same(4, $all['activeDays'], 'days with listens');
    assert_same(2, $all['eddington'], 'Eddington number: 2 days with 2 listens or more');
    assert_same(['2024', 6], $all['year'], 'busiest year');
    assert_same(['2024-03', 5], $all['month'], 'busiest month');
    assert_same(['2024-03-01', 3], $all['day'], 'busiest day');

    $april = \App\Services\WeirdStats::days($db, $uid, strtotime('2024-04-01'), strtotime('2024-05-01'));
    assert_same([1, 1, ['2024', 1], ['2024-04', 1], ['2024-04-10', 1]], [$april['activeDays'], $april['eddington'], $april['year'], $april['month'], $april['day']], 'April only');

    $none = \App\Services\WeirdStats::days($db, $uid, strtotime('2030-01-01'), 4102444800);
    assert_same([0, 0, null, null, null], [$none['activeDays'], $none['eddington'], $none['year'], $none['month'], $none['day']], 'a period without listens');
});

test('API listens: a combination ("A & B") gives the artists credited in it, with their MBIDs and joining words', function () {
    $db = fresh_db();
    $uid = make_user($db);
    $artist = $db->prepare('INSERT INTO artists (name, mbid) VALUES (?, ?)');
    $mbidA = '11111111-1111-1111-1111-111111111111';
    $mbidB = '22222222-2222-2222-2222-222222222222';
    $artist->execute(['Wun Two', $mbidA]);
    $a = (int)$db->lastInsertId();
    $artist->execute(['CoryaYo', $mbidB]);
    $b = (int)$db->lastInsertId();
    $artist->execute(['Wun Two & CoryaYo', '']);
    $combo = (int)$db->lastInsertId();
    $artist->execute(['Descendents', '']);
    $plain = (int)$db->lastInsertId();
    $credit = $db->prepare('INSERT INTO artist_credits (artist_id, position, name, join_phrase, mbid) VALUES (?,?,?,?,?)');
    $credit->execute([$combo, 0, 'Wun Two', ' & ', $mbidA]);
    $credit->execute([$combo, 1, 'CoryaYo', '', $mbidB]);

    $got = api_credited_artists($db, $uid, [['id' => $combo, 'name' => 'Wun Two & CoryaYo']]);
    assert_same([[$a, 'Wun Two', $mbidA, ' & '], [$b, 'CoryaYo', $mbidB, '']],
        array_map(static fn(array $x): array => [$x['id'], $x['name'], $x['mbid'], $x['join']], $got), 'the two credited artists');
    $got = api_credited_artists($db, $uid, [['id' => $plain, 'name' => 'Descendents']]);
    assert_same([[$plain, 'Descendents', null, '']], array_map(static fn(array $x): array => [$x['id'], $x['name'], $x['mbid'], $x['join']], $got), 'one artist');
});

test('API info: the busiest year, month or day only over a period that runs over more than one', function () {
    $spans = static function (array $query): array {
        $p = api_period_for($query);
        return array_values(api_spans($p['from'], $p['to']));
    };
    assert_same([true, true, true], $spans([]), 'all time');
    assert_same([false, true, true], $spans(['range' => '2015']), 'a year');
    assert_same([false, false, true], $spans(['range' => '2015-03']), 'a month');
    assert_same([false, false, false], $spans(['range' => '2015-03-14']), 'a day');
    assert_same([true, true, true], $spans(['from' => '2014-12-15', 'to' => '2015-01-13']), 'over the new year');
    assert_same([false, true, true], $spans(['from' => '2015-01-31', 'to' => '2015-02-01']), 'over two months');
    assert_same([false, false, false], $spans(['range' => 'today']), 'today');
    assert_same([false, false, false], array_values(api_spans(strtotime('2099-01-01'), 4102444800)), 'not started yet');
});
