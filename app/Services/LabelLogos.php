<?php
declare(strict_types=1);

namespace App\Services;

use GdImage;
use PDO;
use RuntimeException;

/**
 * Label logos, shared by every account: the label's logo on Wikidata (a Wikimedia Commons file, fetched by the Label logos job), or
 * an image picked by hand on the label page (upload, paste, a link, or a suggestion).
 *
 * One logo per label, in storage/label-logos/<labelId>-<hash>.png, at most 600 px, transparency kept (logos are often black on
 * transparent: the page shows them on a white tile). The labels row says where it came from (logo_source: wikidata, upload, url,
 * musicbrainz). A logo picked by hand is never replaced by the job; removing it leaves the label without one until you pick another.
 */
final class LabelLogos
{
    public const MAX_SIDE = 600;

    public static function directory(): string
    {
        $dir = \App\Config::storage() . '/label-logos';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the label logos directory.');
        }
        return $dir;
    }

    /** File of a label's logo (in its subfolder, see App\Shards); with $create, ready to be written. */
    public static function path(int $labelId, string $hash, bool $create = false): string
    {
        return \App\Shards::file(self::directory(), $labelId . '-' . (preg_replace('/[^a-f0-9]/', '', $hash) ?? '') . '.png', $create);
    }

    public static function url(int $labelId, string $hash): string
    {
        return '/label-logo/' . $labelId . '?v=' . $hash;
    }

    /** @return ?array{hash:string,source:string,url:?string} the label's logo, when it has one */
    public static function forLabel(PDO $db, int $labelId): ?array
    {
        $q = $db->prepare('SELECT logo_hash, logo_source, logo_url FROM labels WHERE id = ?');
        $q->execute([$labelId]);
        $r = $q->fetch();
        if (!$r || (string)($r['logo_hash'] ?? '') === '') return null;
        return ['hash' => (string)$r['logo_hash'], 'source' => (string)$r['logo_source'], 'url' => $r['logo_url'] !== null ? (string)$r['logo_url'] : null];
    }

    /**
     * Processes an image and keeps it as the label's logo, replacing the current one.
     * @return array{hash:string,width:int,height:int,bytes:int}
     */
    public static function store(PDO $db, int $labelId, string $bytes, string $source, ?string $sourceUrl): array
    {
        $image = self::process($bytes);
        $hash = substr(sha1($image['png']), 0, 12);
        $previous = self::forLabel($db, $labelId);
        if (file_put_contents(self::path($labelId, $hash, true), $image['png'], LOCK_EX) === false) {
            throw new RuntimeException('Could not write the logo file. Check that storage/label-logos is writable.');
        }
        $db->prepare('UPDATE labels SET logo_hash = ?, logo_source = ?, logo_url = ?, logo_checked_at = COALESCE(logo_checked_at, ?), logo_error = NULL WHERE id = ?')
           ->execute([$hash, $source, $sourceUrl, time(), $labelId]);
        if ($previous !== null && $previous['hash'] !== $hash) @unlink(self::path($labelId, $previous['hash']));
        return ['hash' => $hash, 'width' => $image['width'], 'height' => $image['height'], 'bytes' => strlen($image['png'])];
    }

    /**
     * Inverts the colours of the label's logo (a negative), transparency kept: white on black becomes black on white. Doing it again
     * gives the original back. Where the logo came from stays as it was.
     * @return array{hash:string}
     */
    public static function invert(PDO $db, int $labelId): array
    {
        $row = self::forLabel($db, $labelId);
        if ($row === null) throw new RuntimeException('This label has no logo to invert.');
        $file = self::path($labelId, $row['hash']);
        $image = is_file($file) ? @imagecreatefrompng($file) : false;
        if (!$image instanceof GdImage) throw new RuntimeException('The logo file could not be read.');
        if (!imageistruecolor($image)) imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        if (!imagefilter($image, IMG_FILTER_NEGATE)) throw new RuntimeException('The logo could not be inverted.');
        ob_start();
        imagepng($image, null, 9);
        $png = (string)ob_get_clean();
        $hash = substr(sha1($png), 0, 12);
        if (file_put_contents(self::path($labelId, $hash, true), $png, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the logo file. Check that storage/label-logos is writable.');
        }
        $db->prepare('UPDATE labels SET logo_hash = ? WHERE id = ?')->execute([$hash, $labelId]);
        if ($hash !== $row['hash']) @unlink($file);
        return ['hash' => $hash];
    }

    /** Removes the label's logo. The job does not bring one back (the label stays checked). */
    public static function remove(PDO $db, int $labelId): bool
    {
        $row = self::forLabel($db, $labelId);
        if ($row === null) return false;
        $db->prepare('UPDATE labels SET logo_hash = NULL, logo_source = NULL, logo_url = NULL, logo_checked_at = COALESCE(logo_checked_at, ?) WHERE id = ?')->execute([time(), $labelId]);
        @unlink(self::path($labelId, $row['hash']));
        return true;
    }

    /**
     * Decodes an image and encodes it as a PNG of at most MAX_SIDE px (never up, never cropped), transparency kept.
     * @return array{png:string,width:int,height:int}
     */
    public static function process(string $bytes): array
    {
        if (!extension_loaded('gd')) throw new RuntimeException('The PHP "gd" extension is required to process images.');
        $info = @getimagesizefromstring($bytes);
        if ($info === false) throw new RuntimeException('That file is not a supported image (use PNG, JPEG, GIF or WebP).');
        [$width, $height, $type] = $info;
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('That image format is not supported (use PNG, JPEG, GIF or WebP).');
        }
        if ($width < 1 || $height < 1 || $width * $height > Artwork::MAX_PIXELS) throw new RuntimeException('The image is too large to process (more than 30 megapixels).');
        $source = @imagecreatefromstring($bytes);
        if (!$source instanceof GdImage) throw new RuntimeException('The image could not be decoded.');
        if (!imageistruecolor($source)) imagepalettetotruecolor($source);   // GIF and palette PNG: keep their transparency
        $ratio = min(1.0, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int)round($width * $ratio));
        $h = max(1, (int)round($height * $ratio));
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagepng($out, null, 9);
        $png = (string)ob_get_clean();
        if ($png === '') throw new RuntimeException('The logo could not be encoded.');
        return ['png' => $png, 'width' => $w, 'height' => $h];
    }
}
