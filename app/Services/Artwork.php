<?php
declare(strict_types=1);

namespace App\Services;

use GdImage;
use PDO;
use RuntimeException;

/**
 * Custom (user supplied) release artwork, shared by every account.
 *
 * Files live in storage/artwork/custom/: <releaseId>-<hash>.jpg (full size, at most 1500 px) and
 * <releaseId>-<hash>-250.jpg (thumbnail for lists). Every image goes through GD on the server, whatever its source:
 * that enforces the size cap, strips metadata, and guarantees what is stored really is a JPEG.
 */
final class Artwork
{
    public const MAX_SIDE = 1500;
    public const THUMB_SIDE = 250;
    public const MAX_DOWNLOAD_BYTES = 15728640;   // 15 MB
    public const MAX_PIXELS = 30000000;           // 30 megapixels: keeps GD inside the memory limit

    private const USER_AGENT = 'Mozilla/5.0 (compatible; Earlog/' . \App\Config::VERSION . '; self-hosted scrobbler)';

    /**
     * The Cover Art Archive (MetaBrainz) asks for the same identifying User-Agent as the MusicBrainz API, with EARLOG_CONTACT;
     * every other host gets the browser-like one, which some image servers require.
     */
    private static function userAgentFor(string $url): string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === 'coverartarchive.org' || str_ends_with($host, '.coverartarchive.org')) {
            return 'Earlog/' . \App\Config::VERSION . ' ( ' . (\App\Config::env('CONTACT') ?: 'self-hosted scrobbler') . ' )';
        }

        return self::USER_AGENT;
    }

    /* ------------------------------------------------------------------ storage */

    public static function directory(): string
    {
        $dir = \App\Config::storage() . '/artwork/custom';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the artwork directory.');
        }

        return $dir;
    }

    /** File of a release's own cover (in its subfolder, see App\Shards); with $create, ready to be written. */
    public static function path(int $releaseId, string $hash, bool $full, bool $create = false): string
    {
        return \App\Shards::file(self::directory(), self::fileName($releaseId, $hash, $full), $create);
    }

    /** Name of the file of a release's own cover: "<release id>-<hash>.jpg", its thumbnail "<release id>-<hash>-250.jpg". */
    public static function fileName(int $releaseId, string $hash, bool $full): string
    {
        $hash = preg_replace('/[^a-f0-9]/', '', $hash) ?? '';

        return $releaseId . '-' . $hash . ($full ? '' : '-' . self::THUMB_SIDE) . '.jpg';
    }

    public static function url(int $releaseId, string $hash, bool $full = false): string
    {
        return '/artwork/release/' . $releaseId . ($full ? '/full' : '') . '?v=' . $hash;
    }

    /** @return array{release_id:int,hash:string,width:int,height:int,bytes:int,source:string,source_url:?string,user_id:?int,updated_at:int}|null */
    public static function forRelease(PDO $db, int $releaseId): ?array
    {
        $q = $db->prepare('SELECT release_id, hash, width, height, bytes, source, source_url, user_id, updated_at FROM release_artwork WHERE release_id = ?');
        $q->execute([$releaseId]);
        $row = $q->fetch();

        return $row ?: null;
    }

    /**
     * Process and store an image as the artwork of a release, replacing the current one.
     *
     * @return array{hash:string,width:int,height:int,bytes:int}
     */
    public static function store(PDO $db, int $releaseId, int $userId, string $bytes, string $source, ?string $sourceUrl): array
    {
        $image = self::process($bytes);
        $hash = substr(sha1($image['full']), 0, 12);

        $previous = self::forRelease($db, $releaseId);

        $files = [
            ['full' => true, 'data' => $image['full']],
            ['full' => false, 'data' => $image['thumb']],
        ];
        foreach ($files as $file) {
            $target = self::path($releaseId, $hash, $file['full'], true);
            if (file_put_contents($target, $file['data'], LOCK_EX) === false) {
                throw new RuntimeException('Could not write the artwork file. Check that storage/artwork is writable.');
            }
        }

        $db->prepare(
            'INSERT INTO release_artwork (release_id, hash, width, height, bytes, source, source_url, user_id, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON CONFLICT(release_id) DO UPDATE SET
                hash = excluded.hash, width = excluded.width, height = excluded.height, bytes = excluded.bytes,
                source = excluded.source, source_url = excluded.source_url, user_id = excluded.user_id, updated_at = excluded.updated_at'
        )->execute([$releaseId, $hash, $image['width'], $image['height'], strlen($image['full']), $source, $sourceUrl, $userId, time()]);

        if ($previous !== null && $previous['hash'] !== $hash) {
            self::deleteFiles($releaseId, $previous['hash']);
        }

        return ['hash' => $hash, 'width' => $image['width'], 'height' => $image['height'], 'bytes' => strlen($image['full'])];
    }

    /** Remove the custom artwork of a release (the MusicBrainz cover, if any, shows again). */
    public static function remove(PDO $db, int $releaseId): bool
    {
        $row = self::forRelease($db, $releaseId);
        if ($row === null) {
            return false;
        }

        $db->prepare('DELETE FROM release_artwork WHERE release_id = ?')->execute([$releaseId]);
        self::deleteFiles($releaseId, $row['hash']);

        return true;
    }

    private static function deleteFiles(int $releaseId, string $hash): void
    {
        foreach ([true, false] as $full) {
            \App\Shards::delete(self::directory(), self::fileName($releaseId, $hash, $full));
        }
    }

    /* ------------------------------------------------------------------ image processing (GD) */

    /**
     * Decode an image, scale it down to at most 1500 px (never up, never cropped), and encode a full-size and a thumbnail JPEG.
     *
     * @return array{full:string,thumb:string,width:int,height:int}
     */
    public static function process(string $bytes): array
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('The PHP "gd" extension is required to process images.');
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            throw new RuntimeException('That file is not a supported image (use JPEG, PNG, GIF or WebP).');
        }

        [$width, $height, $type] = $info;

        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('That image format is not supported (use JPEG, PNG, GIF or WebP).');
        }
        if ($type === IMAGETYPE_WEBP && !function_exists('imagecreatefromwebp')) {
            throw new RuntimeException('This PHP build cannot read WebP images.');
        }
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('The image is too large to process (more than 30 megapixels).');
        }

        self::raiseMemoryLimit();

        $source = @imagecreatefromstring($bytes);
        if (!$source instanceof GdImage) {
            throw new RuntimeException('The image could not be decoded.');
        }

        if ($type === IMAGETYPE_JPEG) {
            $source = self::applyExifOrientation($source, $bytes);
        }

        $width = imagesx($source);
        $height = imagesy($source);

        $full = self::scaled($source, $width, $height, self::MAX_SIDE, 90);
        $thumb = self::scaled($source, $width, $height, self::THUMB_SIDE, 85);

        return ['full' => $full['bytes'], 'thumb' => $thumb['bytes'], 'width' => $full['width'], 'height' => $full['height']];
    }

    /** @return array{bytes:string,width:int,height:int} */
    private static function scaled(GdImage $source, int $width, int $height, int $maxSide, int $quality): array
    {
        $ratio = min(1.0, $maxSide / max($width, $height));
        $newWidth = max(1, (int)round($width * $ratio));
        $newHeight = max(1, (int)round($height * $ratio));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);   // transparency becomes white
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imageinterlace($canvas, true);                                         // progressive JPEG

        ob_start();
        imagejpeg($canvas, null, $quality);
        $bytes = (string)ob_get_clean();

        return ['bytes' => $bytes, 'width' => $newWidth, 'height' => $newHeight];
    }

    /** Best effort: honour the camera orientation flag of a JPEG (needs the exif extension). */
    private static function applyExifOrientation(GdImage $image, string $bytes): GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
        $orientation = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private static function raiseMemoryLimit(): void
    {
        $limit = (string)ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }

        $number = (int)$limit;
        $unit = strtolower(substr(trim($limit), -1));
        $bytes = match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };

        if ($bytes < 536870912) {
            @ini_set('memory_limit', '512M');
        }
    }

    /* ------------------------------------------------------------------ remote images (SSRF-safe) */

    /**
     * Download an image from any public web server.
     * Only http(s) on ports 80/443; the host must resolve to public addresses only (checked again for every redirect,
     * and the checked address is the one curl connects to, so DNS cannot change in between); size capped at 15 MB.
     *
     * @throws RuntimeException with a message that can be shown to the user
     */
    public static function fetchRemote(string $url): string
    {
        for ($hop = 0; $hop <= 4; $hop++) {
            [$host, $port, $address] = self::validateUrl($url);

            $headers = [];
            $body = '';
            $tooBig = false;

            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => self::userAgentFor($url),
                CURLOPT_HTTPHEADER => ['Accept: image/*,*/*;q=0.5'],
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooBig): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_DOWNLOAD_BYTES) {
                        $tooBig = true;

                        return 0;   // abort the transfer
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ];
            if ($address !== null) {
                $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $address];
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, $options);
            $ok = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            if ($tooBig) {
                throw new RuntimeException('The image is larger than 15 MB.');
            }

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = $headers['location'] ?? '';
                if ($location === '') {
                    throw new RuntimeException('The server redirected without saying where.');
                }
                $url = self::absoluteUrl($url, $location);
                continue;
            }

            if ($ok === false) {
                throw new RuntimeException('Could not download the image: ' . ($error !== '' ? $error : 'unknown error') . '.');
            }
            if (in_array($status, [401, 403], true)) {
                throw new RuntimeException($host . ' refused to send the image to Earlog (HTTP ' . $status . '). Save the image from your browser (right-click it), then upload it here.');
            }
            if ($status !== 200) {
                throw new RuntimeException('The server answered HTTP ' . $status . ' instead of sending the image.');
            }
            if ($body === '') {
                throw new RuntimeException('The server sent an empty response.');
            }

            return $body;
        }

        throw new RuntimeException('Too many redirects.');
    }

    /** @return array{0:string,1:int,2:?string} host, port, public IPv4 address to connect to (null for IP literals) */
    private static function validateUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            throw new RuntimeException('That does not look like a valid URL.');
        }

        $scheme = strtolower((string)$parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new RuntimeException('Only http and https URLs are allowed.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('URLs with a user name or password are not allowed.');
        }

        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port !== 80 && $port !== 443) {
            throw new RuntimeException('Only the standard web ports (80 and 443) are allowed.');
        }

        $host = strtolower(trim((string)$parts['host'], '[]'));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                throw new RuntimeException('That address points to a private or local network, which is not allowed.');
            }

            return [$host, $port, null];
        }

        $addresses = gethostbynamel($host);
        if (!is_array($addresses) || $addresses === []) {
            throw new RuntimeException('Could not find the server "' . $host . '".');
        }
        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                throw new RuntimeException('That server points to a private or local network, which is not allowed.');
            }
        }

        return [$host, $port, $addresses[0]];
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($ip);
        if ($long !== false) {
            // Ranges the PHP flags do not cover: carrier-grade NAT (100.64.0.0/10) and benchmarking (198.18.0.0/15).
            $inRange = static fn(string $from, string $to): bool => $long >= ip2long($from) && $long <= ip2long($to);
            if ($inRange('100.64.0.0', '100.127.255.255') || $inRange('198.18.0.0', '198.19.255.255')) {
                return false;
            }
        }

        return true;
    }

    private static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $dir = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $origin . $dir . '/' . $location;
    }

    /* ------------------------------------------------------------------ suggestions */

    /**
     * Artwork suggestions for a release: Cover Art Archive (this release, its release group, the MusicBrainz matches),
     * iTunes and Deezer. Full-size URLs are only ever downloaded by fetchRemote(), thumbnails are shown by the browser.
     *
     * @return array{mbid:string,groups:list<array{title:string,items:list<array{thumb:string,full:string,label:string,source:string}>}>,notes:list<string>}
     */
    public static function suggest(PDO $db, int $releaseId, bool $variousArtists = false): array
    {
        $q = $db->prepare('SELECT r.title, r.mbid, a.name AS artist_name FROM releases r LEFT JOIN artists a ON a.id = r.artist_id WHERE r.id = ?');
        $q->execute([$releaseId]);
        $release = $q->fetch();
        if (!$release) {
            throw new RuntimeException('Release not found.');
        }

        $title = (string)($release['title'] ?? '');
        $artist = $variousArtists ? '' : (string)($release['artist_name'] ?? '');   // a compilation has no single artist to search for

        $mbid = self::validMbid($release['mbid'] ?? '');
        if ($mbid === '') {
            $mbid = self::validMbid(Library::scrobbledReleaseMbid($db, $releaseId));
        }

        $groupId = '';
        if ($mbid !== '') {
            $q = $db->prepare('SELECT release_group_mbid FROM release_cache WHERE release_mbid = ?');
            $q->execute([$mbid]);
            $groupId = self::validMbid($q->fetchColumn());
        }

        $term = trim($artist . ' ' . $title);
        $requests = [];
        if ($mbid !== '') {
            $requests['caa_release'] = 'https://coverartarchive.org/release/' . $mbid;
        }
        if ($groupId !== '') {
            $requests['caa_group'] = 'https://coverartarchive.org/release-group/' . $groupId;
        }
        if ($term !== '') {
            $requests['itunes'] = 'https://itunes.apple.com/search?' . http_build_query(['term' => $term, 'entity' => 'album', 'media' => 'music', 'limit' => 6]);
            $requests['deezer_loose'] = 'https://api.deezer.com/search/album?' . http_build_query(['q' => $term, 'limit' => 6]);
            if ($artist !== '' && $title !== '') {
                $strict = 'artist:"' . str_replace('"', '', $artist) . '" album:"' . str_replace('"', '', $title) . '"';
                $requests['deezer_strict'] = 'https://api.deezer.com/search/album?' . http_build_query(['q' => $strict, 'limit' => 6]);
            }
        }

        $responses = self::getMany($requests);

        $groups = [];
        $notes = [];
        $seen = [];

        $add = static function (string $groupTitle, array $items) use (&$groups, &$seen): void {
            $kept = [];
            foreach ($items as $item) {
                if (isset($seen[$item['full']])) {
                    continue;
                }
                $seen[$item['full']] = true;
                $kept[] = $item;
            }
            if ($kept !== []) {
                $groups[] = ['title' => \App\I18n::text($groupTitle), 'items' => $kept];   // the titles below, in the page's language
            }
        };

        // Cover Art Archive: every image of this release, then of its release group.
        foreach (['caa_release' => 'Cover Art Archive: this release', 'caa_group' => 'Cover Art Archive: release group'] as $key => $groupTitle) {
            if (!isset($responses[$key])) {
                continue;
            }
            $response = $responses[$key];
            if ($response['status'] === 404) {
                continue;   // MusicBrainz knows the release, the archive has no images for it: normal
            }
            if ($response['status'] !== 200) {
                $notes[] = \App\I18n::text('Cover Art Archive could not be searched ({reason}).', ['reason' => self::describeFailure($response)]);
                continue;
            }
            $add($groupTitle, self::caaItems(json_decode((string)$response['body'], true)));
        }

        // Other editions: the MusicBrainz matches found for this release.
        $q = $db->prepare('SELECT mbid, title, artist_credit, release_date, country, format FROM release_candidates WHERE release_id = ? ORDER BY rank LIMIT 5');
        $q->execute([$releaseId]);
        $editions = [];
        foreach ($q->fetchAll() as $candidate) {
            if ($candidate['mbid'] === $mbid) {
                continue;
            }
            $editions[] = [
                'thumb' => 'https://coverartarchive.org/release/' . $candidate['mbid'] . '/front-250',
                'full' => 'https://coverartarchive.org/release/' . $candidate['mbid'] . '/front-1200',
                'label' => trim(implode(' · ', array_filter([(string)$candidate['title'], (string)$candidate['release_date'], (string)$candidate['country'], (string)$candidate['format']]))),
                'source' => 'caa',
            ];
        }
        $add('Cover Art Archive: other editions (MusicBrainz matches)', $editions);

        // iTunes
        if (isset($responses['itunes'])) {
            $response = $responses['itunes'];
            if ($response['status'] !== 200) {
                $notes[] = \App\I18n::text('iTunes could not be searched ({reason}).', ['reason' => self::describeFailure($response)]);
            } else {
                $items = [];
                $data = json_decode((string)$response['body'], true);
                foreach (($data['results'] ?? []) as $result) {
                    $small = self::httpsUrl($result['artworkUrl100'] ?? '');
                    if ($small === '' || !str_contains($small, '100x100')) {
                        continue;
                    }
                    $items[] = [
                        'thumb' => str_replace('100x100', '300x300', $small),
                        'full' => str_replace('100x100', '1500x1500', $small),
                        'label' => implode(' — ', array_filter([(string)($result['collectionName'] ?? ''), (string)($result['artistName'] ?? '')])),
                        'source' => 'itunes',
                    ];
                }
                $add('iTunes', $items);
            }
        }

        // Deezer: the strict (artist + release) search when it finds something, the loose one otherwise.
        $deezerItems = [];
        foreach (['deezer_strict', 'deezer_loose'] as $key) {
            if (!isset($responses[$key])) {
                continue;
            }
            $response = $responses[$key];
            if ($response['status'] !== 200) {
                $notes[] = \App\I18n::text('Deezer could not be searched ({reason}).', ['reason' => self::describeFailure($response)]);
                break;
            }
            $data = json_decode((string)$response['body'], true);
            foreach (($data['data'] ?? []) as $result) {
                $full = self::httpsUrl($result['cover_xl'] ?? '');
                if ($full === '') {
                    continue;
                }
                $deezerItems[] = [
                    'thumb' => self::httpsUrl($result['cover_medium'] ?? '') ?: $full,
                    'full' => $full,
                    'label' => implode(' — ', array_filter([(string)($result['title'] ?? ''), (string)($result['artist']['name'] ?? '')])),
                    'source' => 'deezer',
                ];
            }
            if ($deezerItems !== []) {
                break;
            }
        }
        $add('Deezer', $deezerItems);

        if ($mbid === '') {
            $notes[] = \App\I18n::text('No MusicBrainz release is linked to this release yet, so Cover Art Archive suggestions are limited. Use "Refresh" on the release page to find one.');
        }

        return ['mbid' => $mbid, 'groups' => $groups, 'notes' => $notes];
    }

    /** @return list<array{thumb:string,full:string,label:string,source:string}> */
    private static function caaItems(mixed $json): array
    {
        $items = [];
        foreach ((is_array($json) ? ($json['images'] ?? []) : []) as $image) {
            if (!is_array($image)) {
                continue;
            }

            $thumbs = is_array($image['thumbnails'] ?? null) ? $image['thumbnails'] : [];
            $thumb = self::httpsUrl($thumbs['500'] ?? $thumbs['250'] ?? $thumbs['small'] ?? $thumbs['large'] ?? '');
            $full = self::httpsUrl($thumbs['1200'] ?? $thumbs['large'] ?? $image['image'] ?? '');
            if ($thumb === '' || $full === '') {
                continue;
            }

            $types = is_array($image['types'] ?? null) ? implode(' / ', array_map('strval', $image['types'])) : '';
            $comment = trim((string)($image['comment'] ?? ''));

            $items[] = [
                'thumb' => $thumb,
                'full' => $full,
                'label' => trim(($types !== '' ? $types : 'Image') . ($comment !== '' ? ' · ' . $comment : '')),
                'source' => 'caa',
            ];
        }

        return $items;
    }

    private static function httpsUrl(mixed $value): string
    {
        $url = trim((string)$value);
        if (str_starts_with($url, 'http://')) {
            $url = 'https://' . substr($url, 7);
        }

        return str_starts_with($url, 'https://') ? $url : '';
    }

    private static function validMbid(mixed $value): string
    {
        $mbid = strtolower(trim((string)$value));

        return preg_match('/^[a-f0-9-]{36}$/', $mbid) ? $mbid : '';
    }

    /** @param array{status:int,error:string} $response */
    private static function describeFailure(array $response): string
    {
        return $response['status'] > 0 ? 'HTTP ' . $response['status'] : ($response['error'] !== '' ? $response['error'] : 'no answer');
    }

    /**
     * Several GET requests in parallel to fixed, trusted API hosts.
     *
     * @param array<string,string> $urls
     * @return array<string,array{status:int,body:string|false,error:string}>
     */
    private static function getMany(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $multi = curl_multi_init();
        $handles = [];

        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 4,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_USERAGENT => self::userAgentFor($url),
                CURLOPT_ENCODING => '',
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = $ch;
        }

        $running = 0;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0 && curl_multi_select($multi, 1.0) === -1) {
                usleep(2000);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $key => $ch) {
            $failed = curl_errno($ch) !== 0;
            $results[$key] = [
                'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body' => $failed ? false : (string)curl_multi_getcontent($ch),
                'error' => curl_error($ch),
            ];
            curl_multi_remove_handle($multi, $ch);
        }
        curl_multi_close($multi);

        return $results;
    }
}
