<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Per-account theme: the CSS variables of the :root block of public/assets/app.css, overridden by the values an account saved
 * (Settings › Theme). app.css is the single source of the variables and their defaults: a variable added there shows up in the
 * Theme tab by itself. Only colours (#rrggbb, rgba()) and radii (px) are offered; every saved value is checked against a strict
 * pattern, so the generated <style> can never carry anything else. An account stores only what differs from the defaults.
 */
final class Theme
{
    /** Short description of what each variable paints, and the group it is listed in. Variables missing here are listed under "Other". */
    private const INFO = [
        '--bg' => ['Surfaces', 'Page background'],
        '--side' => ['Surfaces', 'Sidebar, dark boxes, picture placeholders'],
        '--panel' => ['Surfaces', 'Panels, cards and modals'],
        '--raised' => ['Surfaces', 'Bar tracks, empty pixels, avatar'],
        '--hover' => ['Surfaces', 'Hovered search results in modals'],
        '--input-bg' => ['Surfaces', 'Text fields and dropdowns'],
        '--control-bg' => ['Surfaces', 'Buttons, button groups, tabs'],
        '--inset-bg' => ['Surfaces', 'Cover placeholders, tooltips, MBID chips, month labels, warning notices'],
        '--line' => ['Surfaces', 'Borders and separators'],
        '--row-alt' => ['Surfaces', 'Every other table row'],
        '--tint' => ['Surfaces', 'Hovered month of the growth chart'],
        '--tint-strong' => ['Surfaces', 'Version pill'],
        '--shadow' => ['Surfaces', 'Drop shadows (menus, tooltips)'],
        '--backdrop' => ['Surfaces', 'Behind modals and the phone menu'],
        '--text' => ['Text', 'Main text'],
        '--input-text' => ['Text', 'Text in text fields and dropdowns'],
        '--control-text' => ['Text', 'Text of buttons, button groups'],
        '--inset-text' => ['Text', 'Text of tooltips, month labels, warning notices'],
        '--text-strong' => ['Text', 'Bar labels, active menu entry, tabs'],
        '--text-soft' => ['Text', 'Top names inside bars, sign-in labels'],
        '--muted' => ['Text', 'Secondary text: dates, counts, hints'],
        '--white' => ['Text', 'Text on red (year labels, delete buttons)'],
        '--focus' => ['Text', 'Border of the focused input'],
        '--accent' => ['Accent', 'Bars, pixels, highlights, primary buttons'],
        '--accent-light' => ['Accent', 'Table headers'],
        '--accent-bg' => ['Accent', 'Logo symbol, now-playing placeholder'],
        '--on-accent' => ['Accent', 'Text on primary buttons'],
        '--accent-tint' => ['Accent', 'Selected and ticked rows'],
        '--green' => ['Notices and status', 'Live dot and LIVE pill'],
        '--green-bg' => ['Notices and status', 'Success notice background'],
        '--green-line' => ['Notices and status', 'Success notice border, LIVE pill border'],
        '--green-text' => ['Notices and status', 'Success notice text'],
        '--red-bg' => ['Notices and status', 'Error notice background'],
        '--red-line' => ['Notices and status', 'Error notice border'],
        '--red-text' => ['Notices and status', 'Error notice text, modal errors'],
        '--danger' => ['Notices and status', 'Delete buttons, danger zone border'],
        '--danger-hover' => ['Notices and status', 'Hovered delete buttons'],
        '--danger-text' => ['Notices and status', 'Danger zone title'],
        '--ok' => ['Jobs and badges', 'Job log: times of successful lines'],
        '--warn' => ['Jobs and badges', 'Job log: warnings'],
        '--warn-bg' => ['Jobs and badges', 'Job log: note about dropped lines'],
        '--error' => ['Jobs and badges', 'Job log: errors'],
        '--milestone' => ['Jobs and badges', 'Milestone days and the #1 star'],
        '--eya' => ['Jobs and badges', 'Every-Year Artist badge'],
        '--radius' => ['Corners', 'Panels, boxes, notices, modals'],
        '--radius-button' => ['Corners', 'Buttons, inputs, covers, tooltips'],
        '--radius-small' => ['Corners', 'Bars, pixel squares, swatches'],
    ];
    private const GROUPS = ['Surfaces', 'Text', 'Accent', 'Notices and status', 'Jobs and badges', 'Corners', 'Other'];

    /**
     * Ready-made themes for the dropdown of the Theme tab: [bg, side, panel, line, raised, hover, text, text-strong, text-soft, muted,
     * accent, accent-light]. Everything else (overlays, notices, job colours, inputs) is derived by preset() for a light or dark page.
     * An optional 13th item (var => value) overrides derived colours, for schemes with their own status palette (Gruvbox).
     * Corners are not part of a theme: picking one keeps the account's radii.
     */
    private const PALETTES = [
        'dark' => [
            'Midnight' => ['#141a24', '#0e131b', '#1b2330', '#2a3445', '#263142', '#2f3b4f', '#d6deea', '#f3f6fb', '#aab6c8', '#7d8aa0', '#4f8cff', '#6f9ff5'],
            'Forest'   => ['#161c18', '#101511', '#1d251f', '#2c3830', '#29342c', '#334136', '#d8e3d9', '#f1f6f1', '#aebdaf', '#7f9282', '#5fae6e', '#6cbb7b'],
            'Amethyst' => ['#1c1726', '#15111d', '#241e31', '#352c47', '#2f2740', '#3a3050', '#e0d9ee', '#f6f2fc', '#b9aecd', '#8a7fa0', '#a970ff', '#b58cff'],
            'Ember'    => ['#1e1b18', '#161411', '#27231f', '#3a342e', '#332d27', '#3f3730', '#e8dfd5', '#faf5ef', '#c2b6a8', '#948778', '#e8823a', '#f09a5a'],
            'Ocean'    => ['#10201f', '#0b1716', '#162a28', '#22403c', '#1f3835', '#294842', '#d3e8e4', '#f0faf8', '#a3c4bf', '#74968f', '#2bb3a3', '#45c4b4'],
            'Gruvbox Dark' => ['#282828', '#1d2021', '#32302f', '#504945', '#3c3836', '#504945', '#ebdbb2', '#fbf1c7', '#d5c4a1', '#a89984', '#83a598', '#458588', [
                '--green' => '#b8bb26', '--green-text' => '#b8bb26', '--red-text' => '#fb4934', '--ok' => '#98971a', '--warn' => '#d79921',
                '--error' => '#fb4934', '--danger' => '#cc241d', '--danger-hover' => '#9d0006', '--danger-text' => '#fb4934',
                '--milestone' => '#fabd2f', '--eya' => '#8ec07c',
            ]],
            'Monokai Pro' => ['#2d2a2e', '#221f22', '#353236', '#403e41', '#403e41', '#4a474b', '#fcfcfa', '#ffffff', '#c1c0c0', '#939293', '#ff6188', '#ff7f9f', [
                '--green' => '#a9dc76', '--green-text' => '#a9dc76', '--red-text' => '#ff6188', '--ok' => '#a9dc76', '--warn' => '#fc9867',
                '--error' => '#ff6188', '--danger' => '#ff6188', '--danger-hover' => '#e04f73', '--danger-text' => '#ff6188',
                '--milestone' => '#ffd866', '--eya' => '#78dce8',
            ]],
            'Monokai Pro Classic' => ['#272822', '#1d1e19', '#2f302a', '#3e3d32', '#3e3d32', '#49483e', '#fdfff1', '#ffffff', '#c2c2bf', '#90908a', '#a6e22e', '#b8e858', [
                '--green' => '#a6e22e', '--green-text' => '#a6e22e', '--red-text' => '#f92672', '--ok' => '#a6e22e', '--warn' => '#fd971f',
                '--error' => '#f92672', '--danger' => '#f92672', '--danger-hover' => '#d81e62', '--danger-text' => '#f92672',
                '--milestone' => '#e6db74', '--eya' => '#66d9ef',
            ]],
            'Monokai Pro Spectrum' => ['#222222', '#191919', '#2a2a2a', '#363537', '#363537', '#424143', '#f7f1ff', '#ffffff', '#bab6c0', '#8b888f', '#5ad4e6', '#7bddeb', [
                '--green' => '#7bd88f', '--green-text' => '#7bd88f', '--red-text' => '#fc618d', '--ok' => '#7bd88f', '--warn' => '#fd9353',
                '--error' => '#fc618d', '--danger' => '#fc618d', '--danger-hover' => '#de5079', '--danger-text' => '#fc618d',
                '--milestone' => '#fce566', '--eya' => '#5ad4e6',
            ]],
            'Monokai Pro Ristretto' => ['#2c2525', '#211c1c', '#342c2c', '#403838', '#403838', '#4a4141', '#fff1f3', '#ffffff', '#c3b7b8', '#948a8b', '#a8a9eb', '#b9baef', [
                '--green' => '#adda78', '--green-text' => '#adda78', '--red-text' => '#fd6883', '--ok' => '#adda78', '--warn' => '#f38d70',
                '--error' => '#fd6883', '--danger' => '#fd6883', '--danger-hover' => '#e0566f', '--danger-text' => '#fd6883',
                '--milestone' => '#f9cc6c', '--eya' => '#85dacc',
            ]],
            'Monokai Pro Octagon' => ['#282a3a', '#1e1f2b', '#2f3242', '#3a3d4b', '#3a3d4b', '#444756', '#eaf2f1', '#ffffff', '#b2b9bd', '#888d94', '#9cd1bb', '#b0dac9', [
                '--green' => '#bad761', '--green-text' => '#bad761', '--red-text' => '#ff657a', '--ok' => '#bad761', '--warn' => '#ff9b5e',
                '--error' => '#ff657a', '--danger' => '#ff657a', '--danger-hover' => '#e05468', '--danger-text' => '#ff657a',
                '--milestone' => '#ffd76d', '--eya' => '#9cd1bb',
            ]],
            'Monokai Pro Machine' => ['#273136', '#1d2528', '#2d383d', '#3a4449', '#3a4449', '#444f54', '#f2fffc', '#ffffff', '#b8c4c3', '#8b9798', '#a2e57b', '#b5ea95', [
                '--green' => '#a2e57b', '--green-text' => '#a2e57b', '--red-text' => '#ff6d7e', '--ok' => '#a2e57b', '--warn' => '#ffb270',
                '--error' => '#ff6d7e', '--danger' => '#ff6d7e', '--danger-hover' => '#e05a6b', '--danger-text' => '#ff6d7e',
                '--milestone' => '#ffed72', '--eya' => '#7cd5f1',
            ]],
        ],
        'light' => [
            'Paper'    => ['#f5f5f3', '#ebebe8', '#ffffff', '#dcdcd8', '#e6e6e2', '#ececea', '#2b2b2b', '#111111', '#555555', '#767676', '#b23a3a', '#a33030'],
            'Sky'      => ['#f2f6fb', '#e6edf6', '#ffffff', '#d3deeb', '#dde6f1', '#e8eef6', '#1f2a3a', '#0d1522', '#4a5a70', '#66758b', '#2f6fdf', '#2459b8'],
            'Mint'     => ['#f1f7f3', '#e3efe7', '#ffffff', '#cfe1d5', '#d9e9de', '#e6f1ea', '#1f3027', '#0f1d15', '#4a6355', '#647c6e', '#2f9a5f', '#237a4a'],
            'Lavender' => ['#f6f3fb', '#ece6f6', '#ffffff', '#ddd3ee', '#e5ddf2', '#efe9f8', '#2a2338', '#161024', '#574c6b', '#756b8b', '#7b4fd6', '#6538bd'],
            'Sand'     => ['#f8f4ec', '#efe8da', '#fffdf8', '#e2d8c4', '#e9e0cd', '#f1eadb', '#3a3126', '#1f1910', '#6a5d4c', '#857763', '#c0652a', '#a5531f'],
            'Gruvbox Light' => ['#fbf1c7', '#f2e5bc', '#f9f5d7', '#d5c4a1', '#ebdbb2', '#ebdbb2', '#3c3836', '#282828', '#504945', '#7c6f64', '#076678', '#458588', [
                '--green' => '#79740e', '--green-text' => '#79740e', '--red-text' => '#9d0006', '--ok' => '#79740e', '--warn' => '#b57614',
                '--error' => '#9d0006', '--danger' => '#cc241d', '--danger-hover' => '#9d0006', '--danger-text' => '#9d0006',
                '--milestone' => '#b57614', '--eya' => '#427b58',
            ]],
            'Monokai Pro Light' => ['#faf4f2', '#ede7e5', '#fffbfa', '#d9d2d0', '#ede7e5', '#e6dfdd', '#29242a', '#19151a', '#5a5459', '#706b6e', '#1c8ca8', '#17738a', [
                '--green' => '#269d69', '--green-text' => '#1e7d54', '--red-text' => '#c93a66', '--ok' => '#269d69', '--warn' => '#cc7a0a',
                '--error' => '#e14775', '--danger' => '#e14775', '--danger-hover' => '#c93a66', '--danger-text' => '#c93a66',
                '--milestone' => '#cc7a0a', '--eya' => '#1c8ca8',
            ]],
            'Monokai Pro Sun' => ['#f8efe7', '#ede4dc', '#fdf8f3', '#d8cdc3', '#ede4dc', '#e5dbd2', '#2c232e', '#1a141b', '#5c5357', '#72696d', '#218871', '#1b705d', [
                '--green' => '#218871', '--green-text' => '#1b6e5c', '--red-text' => '#b33c60', '--ok' => '#218871', '--warn' => '#b16803',
                '--error' => '#ce4770', '--danger' => '#ce4770', '--danger-hover' => '#b33c60', '--danger-text' => '#b33c60',
                '--milestone' => '#b16803', '--eya' => '#2473b6',
            ]],
        ],
    ];

    /** @var array<string, array{scheme: string, vars: array<string, string>}>|null */
    private static ?array $presets = null;

    /** @return array<string, array{scheme: string, vars: array<string, string>}> the ready-made themes, by name */
    public static function presets(): array
    {
        if (self::$presets !== null) return self::$presets;
        $out = [];
        foreach (self::PALETTES as $scheme => $themes) {
            foreach ($themes as $name => $p) $out[$name] = ['scheme' => $scheme, 'vars' => self::preset($scheme === 'light', $p)];
        }
        return self::$presets = $out;
    }

    /**
     * The ready-made theme an account's colours come from: the one stored with them, or else (themes saved before it was stored)
     * the one with the same page background and accent that shares the most values. '' for Earlog's own palette.
     */
    public static function presetName(array $saved): string
    {
        $presets = self::presets();
        if (isset($saved['preset'], $presets[$saved['preset']])) return $saved['preset'];
        $best = ''; $bestScore = 0;
        foreach ($presets as $name => $p) {
            if (($saved['--bg'] ?? null) !== self::baseValue($p['vars']['--bg']) || ($saved['--accent'] ?? null) !== self::baseValue($p['vars']['--accent'])) continue;
            $score = 0;
            foreach ($p['vars'] as $var => $v) if (($saved[$var] ?? null) === self::baseValue($v)) $score++;
            if ($score > $bestScore) [$best, $bestScore] = [$name, $score];
        }
        return $best;
    }

    private static function baseValue(string $v): string
    {
        return self::normalise(self::typeOf($v) ?? 'color', $v);
    }

    /** @param list<string> $p see PALETTES */
    private static function preset(bool $light, array $p): array
    {
        [$bg, $side, $panel, $line, $raised, $hover, $text, $strong, $soft, $muted, $accent, $accentLight] = $p;
        $rgb = static fn(string $hex): string => implode(',', array_map('hexdec', str_split(ltrim($hex, '#'), 2)));
        $vars = [
            '--bg' => $bg, '--side' => $side, '--panel' => $panel, '--line' => $line, '--raised' => $raised, '--hover' => $hover,
            '--input-bg' => $light ? $panel : $side, '--control-bg' => $side, '--inset-bg' => $side,
            '--input-text' => $text, '--control-text' => $text, '--inset-text' => $text, '--text' => $text, '--text-strong' => $strong, '--text-soft' => $soft,
            '--muted' => $muted, '--focus' => $accent, '--white' => '#ffffff',
            '--accent' => $accent, '--accent-light' => $accentLight, '--on-accent' => self::readableOn($accent, $light ? $strong : $side), '--accent-bg' => $light ? $panel : $bg,
            '--accent-tint' => 'rgba(' . $rgb($accent) . ',' . ($light ? '0.12' : '0.16') . ')',
            '--tint' => $light ? 'rgba(0,0,0,0.04)' : 'rgba(255,255,255,0.05)',
            '--tint-strong' => $light ? 'rgba(0,0,0,0.06)' : 'rgba(255,255,255,0.08)',
            '--row-alt' => $light ? 'rgba(0,0,0,0.025)' : 'rgba(255,255,255,0.025)',
            '--shadow' => $light ? 'rgba(0,0,0,0.15)' : 'rgba(0,0,0,0.5)',
            '--backdrop' => $light ? 'rgba(0,0,0,0.35)' : 'rgba(0,0,0,0.65)',
        ];
        $status = $light
            ? ['--green' => '#2e9e5b', '--green-bg' => '#e6f4ea', '--green-line' => '#a8d5b5', '--green-text' => '#1e6b3a',
               '--red-bg' => '#fbe9e9', '--red-line' => '#e5b3b3', '--red-text' => '#9b2c2c',
               '--danger' => '#c62828', '--danger-hover' => '#a01f1f', '--danger-text' => '#c62828',
               '--ok' => '#1f8a55', '--warn' => '#9a6700', '--warn-bg' => 'rgba(229,160,0,0.15)', '--error' => '#c62828',
               '--milestone' => '#d4a106', '--eya' => '#1f8a3a']
            : [];   // dark themes keep the notice and job colours of app.css
        return array_merge($vars + $status, $p[12] ?? []);
    }

    /** Of white and $dark, the text colour that reads best on $bg (WCAG contrast ratio). */
    private static function readableOn(string $bg, string $dark): string
    {
        $lum = static function (string $hex): float {
            $c = array_map(static fn(string $h): float => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
            $c = array_map(static fn(float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        $b = $lum($bg);
        return (1.05 / ($b + 0.05)) >= (($b + 0.05) / ($lum($dark) + 0.05)) ? '#ffffff' : $dark;
    }

    /** The page's colour scheme stored with a theme ('dark', the default of app.css, or 'light' for light themes). */
    public static function scheme(array $saved): string
    {
        return ($saved['color-scheme'] ?? 'dark') === 'light' ? 'light' : 'dark';
    }

    /** @var array<string, string>|null name => default value as written in app.css (the last one wins) */
    private static ?array $defaults = null;

    /** @return array<string, string> */
    public static function defaults(): array
    {
        if (self::$defaults !== null) return self::$defaults;
        $css = (string)@file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        $vars = [];
        if (preg_match('/:root\s*\{(.*?)\}/s', $css, $m)) {
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/i', $m[1], $all, PREG_SET_ORDER);
            foreach ($all as $v) $vars[strtolower($v[1])] = trim($v[2]);
        }
        return self::$defaults = $vars;
    }

    /**
     * The editable variables, grouped: [group => [name => ['type' => color|alpha|length, 'default' => as written,
     * 'value' => what the inputs start from (#rrggbb, rgba(r,g,b,a) or Npx), 'help' => text]]].
     * @param array<string, string> $saved the account's overrides
     */
    public static function fields(array $saved = []): array
    {
        $out = array_fill_keys(self::GROUPS, []);
        $presetName = self::presetName($saved);
        $theme = $presetName !== '' ? self::presets()[$presetName]['vars'] : [];
        foreach (self::defaults() as $name => $raw) {
            $resolved = self::resolve($raw);
            $type = self::typeOf($resolved);
            if ($type === null) continue;   // not a colour or a radius
            [$group, $help] = self::INFO[$name] ?? ['Other', ''];
            $out[$group][$name] = [
                'type' => $type,
                'default' => self::normalise($type, $resolved),
                'value' => $saved[$name] ?? self::borrowed($raw, $saved) ?? self::normalise($type, $resolved),
                'base' => $type !== 'length' && isset($theme[$name]) ? self::normalise($type, $theme[$name]) : self::normalise($type, $resolved),   // the chosen theme's value
                'help' => $help,
            ];
        }
        return array_filter($out);
    }

    /**
     * Keeps the valid values that differ from the defaults (normalised), for storage.
     * @param array<string, mixed> $input name => value as posted
     * @return array<string, string>
     */
    public static function clean(array $input): array
    {
        $keep = [];
        $defaults = self::defaults();
        foreach ($input as $name => $value) {
            $name = strtolower((string)$name);
            if ($name === 'preset') {   // the ready-made theme the colours started from: the baseline of the Theme tab's dots and resets
                if (is_string($value) && isset(self::presets()[$value])) $keep[$name] = $value;
                continue;
            }
            if ($name === 'color-scheme') {   // light themes: native controls and scrollbars follow (dark is app.css's own)
                if ($value === 'light') $keep[$name] = 'light';
                continue;
            }
            if (!isset($defaults[$name]) || !is_string($value)) continue;
            $type = self::typeOf(self::resolve($defaults[$name]));
            if ($type === null) continue;
            $v = self::validate($type, $value);
            if ($v === null) continue;
            // same as the default: nothing to store, unless the default borrows another variable (--input-bg: var(--side)), which keeps
            // its value apart from that one: changing the sidebar later does not change the inputs
            if ($v === self::normalise($type, self::resolve($defaults[$name])) && !str_starts_with($defaults[$name], 'var(')) continue;
            $keep[$name] = $v;
        }
        return $keep;
    }

    /** The overrides as a CSS rule ('' when there are none). Values are only ever ones that passed validate(). */
    public static function css(array $saved): string
    {
        $decl = '';
        $clean = self::clean($saved);
        foreach ($clean as $name => $value) if ($name !== 'preset') $decl .= $name . ':' . $value . ';';
        if ($decl !== '') $decl .= '--labels:' . self::labelsColour($clean) . ';';   // with Earlog's own palette, app.css has it
        return $decl === '' ? '' : ':root{' . $decl . '}';
    }

    /**
     * The colour of labels (the Overview's Labels card, My Library's Labels tab), worked out from the theme rather than set: the hue
     * farthest from the accent (the Listens card and tabs) and from the artists, releases and tracks colours (--green, --warn,
     * --milestone), with the lightness and chroma of the theme's --error, so it suits the palette. No fixed colour could do this:
     * every hue is some theme's accent. Worked out in OKLCH, where one lightness looks as light whatever the hue (a blue as light as
     * a red in HSL looks much darker). A grey colour does not count.
     * @param array<string, string> $clean clean() of the theme (missing variables: app.css's defaults)
     */
    public static function labelsColour(array $clean): string
    {
        $value = static function (string $name) use ($clean): string {
            $v = $clean[$name] ?? self::normalise('color', self::resolve(self::defaults()[$name] ?? '#808080'));
            return self::validate('color', $v) ?? '#808080';
        };
        $taken = [];
        foreach (['--accent', '--green', '--warn', '--milestone'] as $name) {
            [, $c, $h] = self::oklch($value($name));
            if ($c >= 0.04) $taken[] = $h;
        }
        $best = 280.0; $bestGap = -1.0;
        for ($h = 0; $h < 360; $h += 5) {
            $gap = 360.0;
            foreach ($taken as $t) $gap = min($gap, 180 - abs(180 - abs($h - $t)));
            if ($gap > $bestGap) { $best = (float)$h; $bestGap = $gap; }
        }
        [$l, $c] = self::oklch($value('--error'));
        $light = self::scheme($clean) === 'light';
        $l = $light ? max(0.45, min(0.58, $l)) : max(0.62, min(0.75, $l));
        $c = max(0.10, min(0.17, $c));
        for (; $c > 0; $c -= 0.005) {   // the most colourful version the screen can show
            $rgb = self::fromOklch($l, $c, $best);
            if ($rgb !== null) return $rgb;
        }
        return self::fromOklch($l, 0, $best) ?? '#808080';
    }

    /** #rrggbb as OKLCH: [lightness 0-1, chroma, hue in degrees]. */
    private static function oklch(string $hex): array
    {
        $lin = array_map(static function (string $h): float {
            $v = hexdec($h) / 255;
            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));
        [$r, $g, $b] = $lin;
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);
        $L = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
        $A = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
        $B = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
        return [$L, sqrt($A * $A + $B * $B), fmod(rad2deg(atan2($B, $A)) + 360, 360)];
    }

    /** OKLCH as #rrggbb, or null when the screen cannot show it (outside sRGB). */
    private static function fromOklch(float $L, float $C, float $H): ?string
    {
        $A = $C * cos(deg2rad($H)); $B = $C * sin(deg2rad($H));
        $l = ($L + 0.3963377774 * $A + 0.2158037573 * $B) ** 3;
        $m = ($L - 0.1055613458 * $A - 0.0638541728 * $B) ** 3;
        $s = ($L - 0.0894841775 * $A - 1.2914855480 * $B) ** 3;
        $rgb = [4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
                -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
                -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s];
        $out = '#';
        foreach ($rgb as $v) {
            if ($v < -0.0005 || $v > 1.0005) return null;
            $v = max(0.0, min(1.0, $v));
            $v = $v <= 0.0031308 ? 12.92 * $v : 1.055 * $v ** (1 / 2.4) - 0.055;
            $out .= sprintf('%02x', (int)round($v * 255));
        }
        return $out;
    }

    /** The name a visitor's theme menu stores for Earlog's own palette (the ready-made themes go by their names). */
    public const VISITOR_ORIGINAL = 'earlog';

    /**
     * What a visitor sees after picking a theme in the sidebar's menu: that ready-made theme, or Earlog's own palette (VISITOR_ORIGINAL),
     * as it comes: nothing of the profile's theme is kept, so the corners are app.css's defaults. Null for a name that is neither: the
     * profile's theme stays.
     * @return array<string, string>|null
     */
    public static function forVisitor(string $name): ?array
    {
        if ($name === self::VISITOR_ORIGINAL) return [];
        if (!isset(self::presets()[$name])) return null;
        $p = self::presets()[$name];
        return self::clean($p['vars'] + ['preset' => $name] + ($p['scheme'] === 'light' ? ['color-scheme' => 'light'] : []));
    }

    /** @return array<string, string> the overrides stored for an account */
    public static function decode(?string $json): array
    {
        $data = json_decode((string)$json, true);
        return is_array($data) ? self::clean($data) : [];
    }

    /** For a default that borrows another variable (var(--side)), the account's value of that one, as the page shows it. */
    private static function borrowed(string $raw, array $saved): ?string
    {
        return preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', $raw, $m) ? ($saved[strtolower($m[1])] ?? null) : null;
    }

    private static function resolve(string $value, int $depth = 0): string
    {
        if ($depth < 5 && preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', $value, $m)) {
            $ref = self::defaults()[strtolower($m[1])] ?? '';
            return self::resolve($ref, $depth + 1);
        }
        return $value;
    }

    private static function typeOf(string $value): ?string
    {
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value)) return 'color';
        if (preg_match('/^rgba\(/i', $value)) return 'alpha';
        if (preg_match('/^\d+(\.\d+)?px$/', $value)) return 'length';
        return null;
    }

    private static function normalise(string $type, string $value): string
    {
        return self::validate($type, $value) ?? $value;
    }

    /** The value in its canonical form (#rrggbb, rgba(r,g,b,a), Npx), or null when it is not valid for the type. */
    private static function validate(string $type, string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($type === 'color') {
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m)) return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
            return preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : null;
        }
        if ($type === 'alpha') {
            if (!preg_match('/^rgba\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d*\.?\d+)\s*\)$/', $value, $m)) return null;
            [$r, $g, $b, $a] = [(int)$m[1], (int)$m[2], (int)$m[3], (float)$m[4]];
            if ($r > 255 || $g > 255 || $b > 255 || $a > 1) return null;
            return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . rtrim(rtrim(number_format($a, 3, '.', ''), '0'), '.') . ')';
        }
        if (!preg_match('/^(\d{1,2})(\.\d+)?(px)?$/', $value, $m)) return null;   // length: 0 to 40 px
        $n = (float)($m[1] . ($m[2] ?? ''));
        return $n <= 40 ? rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.') . 'px' : null;
    }
}
