<?php
declare(strict_types=1);

use App\Services\LoginThrottle;

/* Sign-in limits, registration, the one-profile mode and the sign-in address. */

test('Sign-in limits: waits start after 5 failures for a name, double, and a success clears them', function () {
    $db = fresh_db();
    for ($i = 0; $i < 4; $i++) LoginThrottle::failed($db, '10.0.0.1', 'Alex');
    assert_same(0, LoginThrottle::wait($db, '10.0.0.1', 'alex'), 'after 4 failures');
    LoginThrottle::failed($db, '10.0.0.1', 'alex');
    $wait = LoginThrottle::wait($db, '10.0.0.9', 'ALEX');
    assert_true($wait > 25 && $wait <= 30, 'about 30 s after 5 failures, from any address and in any case (got ' . $wait . ')');
    LoginThrottle::failed($db, '10.0.0.1', 'alex');
    $wait = LoginThrottle::wait($db, '10.0.0.1', 'alex');
    assert_true($wait > 55 && $wait <= 60, 'about 60 s after 6 (got ' . $wait . ')');
    assert_same(0, LoginThrottle::wait($db, '10.0.0.2', 'blair'), 'another name from another address');
    LoginThrottle::succeeded($db, '10.0.0.1', 'alex');
    assert_same(0, LoginThrottle::wait($db, '10.0.0.1', 'alex'), 'after a success');
});

test('Sign-in limits per address: 20 failures across names', function () {
    $db = fresh_db();
    for ($i = 0; $i < 19; $i++) LoginThrottle::failed($db, '10.0.0.5', 'name' . $i);
    assert_same(0, LoginThrottle::wait($db, '10.0.0.5', 'new-name'), 'after 19');
    LoginThrottle::failed($db, '10.0.0.5', 'name19');
    assert_true(LoginThrottle::wait($db, '10.0.0.5', 'new-name') > 0, 'after 20, even for a new name');
    assert_same(0, LoginThrottle::wait($db, '10.0.0.6', 'new-name'), 'another address');
});

test('Wait texts', function () {
    assert_same('30 seconds', LoginThrottle::describe(30));
    assert_same('1 second', LoginThrottle::describe(1));
    assert_same('1 minute 30 seconds', LoginThrottle::describe(90));
    assert_same('15 minutes', LoginThrottle::describe(900));
});

test('Registration: open for the first account only, unless EARLOG_REGISTRATION=open', function () {
    $db = fresh_db();
    assert_same(true, registration_open($db), 'no account yet');
    make_user($db);
    assert_same(false, registration_open($db), 'after the first account');
    putenv('EARLOG_REGISTRATION=open');
    try {
        assert_same(true, registration_open($db), 'open');
    } finally {
        putenv('EARLOG_REGISTRATION');
    }
});

test('One-profile mode: one account and registration closed', function () {
    $db = fresh_db();
    assert_same(null, solo_owner($db), 'no account');
    $id = make_user($db, 'dams');
    assert_same(['dams', $id], [(string)solo_owner($db)['username'], (int)solo_owner($db)['id']], 'one account');
    putenv('EARLOG_REGISTRATION=open');
    try {
        assert_same(null, solo_owner($db), 'registration open');
    } finally {
        putenv('EARLOG_REGISTRATION');
    }
    make_user($db, 'second');
    assert_same(null, solo_owner($db), 'two accounts');
});

test('Sign-in address: a valid, free path, else /login', function () {
    assert_same('/my-door', login_path_for('/my-door'));
    assert_same('/my-door', login_path_for('my-door/'), 'slashes added and trimmed');
    assert_same('/login', login_path_for(''), 'not set');
    foreach (['/settings', '/u', '/artist', '/2024.html', '/top.html', '/a/b', '/..', '/with space', '/' . str_repeat('x', 65)] as $bad) {
        assert_same('/login', login_path_for($bad), $bad);
    }
});

test('Passwords: rules, and hashes that check', function () {
    assert_true(password_problem('short') !== null, 'too short');
    assert_same(null, password_problem('a-long-enough-password'), 'long enough');
    $hash = password_make('a-long-enough-password');
    assert_same(true, password_check('a-long-enough-password', $hash), 'right password');
    assert_same(false, password_check('a-long-enough-passwore', $hash), 'wrong password');
});
