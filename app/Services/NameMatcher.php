<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Name comparison for "is this search result really that artist?".
 *
 * normalize(): lower case, Latin accents removed, "&" and "+" read as "and", a leading "the" dropped, and only letters and digits
 * (any script) kept. So "Sigur Rós" = "Sigur Ros", "Simon & Garfunkel" = "Simon and Garfunkel", "The Beatles" = "Beatles", while
 * "Alpha" never equals "Alpha Tribute Band".
 * Accent removal uses PHP's intl (Normalizer) when it is installed and a built-in table of Latin letters otherwise.
 */
final class NameMatcher
{
    private const TABLE = [
        'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ā'=>'a','ă'=>'a','ą'=>'a','æ'=>'ae','ç'=>'c','ć'=>'c','č'=>'c','ĉ'=>'c','ċ'=>'c',
        'ď'=>'d','đ'=>'d','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ē'=>'e','ĕ'=>'e','ė'=>'e','ę'=>'e','ě'=>'e','ĝ'=>'g','ğ'=>'g','ġ'=>'g','ģ'=>'g',
        'ĥ'=>'h','ħ'=>'h','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ĩ'=>'i','ī'=>'i','ĭ'=>'i','į'=>'i','ı'=>'i','ĵ'=>'j','ķ'=>'k','ĺ'=>'l','ļ'=>'l',
        'ľ'=>'l','ł'=>'l','ñ'=>'n','ń'=>'n','ņ'=>'n','ň'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ō'=>'o','ŏ'=>'o','ő'=>'o',
        'œ'=>'oe','ŕ'=>'r','ŗ'=>'r','ř'=>'r','ś'=>'s','ŝ'=>'s','ş'=>'s','š'=>'s','ß'=>'ss','ţ'=>'t','ť'=>'t','ŧ'=>'t','ù'=>'u','ú'=>'u','û'=>'u',
        'ü'=>'u','ũ'=>'u','ū'=>'u','ŭ'=>'u','ů'=>'u','ű'=>'u','ų'=>'u','ŵ'=>'w','ý'=>'y','ÿ'=>'y','ŷ'=>'y','ź'=>'z','ż'=>'z','ž'=>'z',
    ];

    public static function normalize(string $name): string
    {
        $s = mb_strtolower(trim($name), 'UTF-8');
        $s = str_replace(['&', '+'], ' and ', $s);
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($d)) {
                $s = preg_replace('/\p{Mn}+/u', '', $d) ?? $s;
            }
        }
        $s = strtr($s, self::TABLE);   // also covers what NFD does not decompose (ø, ł, đ, æ, œ, ß...) and the no-intl case
        $s = preg_replace('/^the\s+/u', '', trim(preg_replace('/\s+/u', ' ', $s) ?? $s)) ?? $s;

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? '';
    }

    public static function same(string $a, string $b): bool
    {
        $x = self::normalize($a);

        return $x !== '' && $x === self::normalize($b);
    }
}
