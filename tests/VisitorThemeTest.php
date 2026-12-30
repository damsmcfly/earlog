<?php
declare(strict_types=1);

use App\Services\Theme;

/* The theme menu of visitors (not signed in): a ready-made theme or Earlog's own palette, as they come; nothing else. */

test('A visitor\'s theme is the ready-made one as it comes, with the default corners', function () {
    $paper = Theme::forVisitor('Paper');
    assert_same('Paper', $paper['preset'], 'the theme picked');
    assert_same('light', $paper['color-scheme'] ?? null, 'a light theme makes the page light');
    assert_same('#f5f5f3', $paper['--bg'] ?? null, 'its colours');
    assert_true(!isset($paper['--radius']) && !isset($paper['--radius-button']) && !isset($paper['--radius-small']), 'default corners');

    $midnight = Theme::forVisitor('Midnight');
    assert_true(!isset($midnight['color-scheme']), 'a dark theme leaves the page dark');

    assert_same([], Theme::forVisitor(Theme::VISITOR_ORIGINAL), 'Earlog\'s own palette and corners');
    assert_same(null, Theme::forVisitor('Nope'), 'an unknown name changes nothing');
    assert_same(null, Theme::forVisitor('}body{display:none'), 'nor anything else');
});

test('The visitor\'s cookie is read only when it names a theme of the menu', function () {
    $before = $_COOKIE;
    try {
        unset($_COOKIE['earlog_theme']);
        assert_same('', visitor_theme(), 'no cookie');
        $_COOKIE['earlog_theme'] = 'Gruvbox Light';
        assert_same('Gruvbox Light', visitor_theme(), 'a ready-made theme');
        $_COOKIE['earlog_theme'] = Theme::VISITOR_ORIGINAL;
        assert_same(Theme::VISITOR_ORIGINAL, visitor_theme(), 'Earlog\'s own palette');
        $_COOKIE['earlog_theme'] = '--bg:red';
        assert_same('', visitor_theme(), 'anything else is ignored');
        $_COOKIE['earlog_theme'] = ['Paper'];
        assert_same('', visitor_theme(), 'not a string');
    } finally {
        $_COOKIE = $before;
    }
});
