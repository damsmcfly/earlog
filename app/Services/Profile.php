<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Add ?profile=1 to a timeline or overview page to see where the time goes: a small box at the bottom of the page lists the time
 * spent in each step (the page cache is skipped for that request). Without the parameter this does nothing.
 */
final class Profile
{
    private static bool $on = false;
    private static float $last = 0.0;
    private static float $start = 0.0;
    /** @var list<array{0:string,1:float}> */
    private static array $laps = [];

    public static function enable(): void
    {
        if (self::$on) {
            return;
        }
        self::$on = true;
        self::$start = self::$last = microtime(true);
        register_shutdown_function(static function (): void {
            $total = (microtime(true) - self::$start) * 1000;
            $rows = '';
            foreach (self::$laps as [$label, $ms]) {
                $rows .= htmlspecialchars($label) . ': ' . number_format($ms, 0) . " ms\n";
            }
            echo '<pre style="position:fixed;right:8px;bottom:8px;max-height:60vh;overflow:auto;margin:0;padding:10px 12px;background:#000c;color:#9f9;font:12px/1.5 monospace;z-index:99999;border:1px solid #484">'
                . "profile " . ((($_GET['profile'] ?? '') === 'cold') ? '(cold: cache ignored)' : '(with cache)') . ", page build total " . number_format($total, 0) . " ms\n" . $rows . '</pre>';
        });
    }

    public static function enabled(): bool
    {
        return self::$on;
    }

    /** ?profile=cold: ignore the page cache to measure the real work (plain ?profile=1 uses the cache like a normal visit). */
    public static function cold(): bool
    {
        return self::$on && (($_GET['profile'] ?? '') === 'cold');
    }

    /** Record the time since the previous lap under this label. */
    public static function lap(string $label): void
    {
        if (!self::$on) {
            return;
        }
        $now = microtime(true);
        self::$laps[] = [$label, ($now - self::$last) * 1000];
        self::$last = $now;
    }
}
