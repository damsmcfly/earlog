<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Writes a ZIP file entry by entry, without the zip extension: each entry is compressed with zlib (deflate) as it is written, so a
 * big entry never sits in memory. One entry is open at a time; its CRC and sizes follow its data (a "data descriptor"), and the
 * central directory is written by close(). Readable by any unzip tool and by HistoryImport. Up to 4 GB per entry and per file.
 */
final class ZipWriter
{
    /** @var resource */
    private $fh;
    /** @var list<array{name:string,crc:int,csize:int,usize:int,offset:int,time:int,date:int}> */
    private array $entries = [];
    private ?array $open = null;
    private $deflate = null;
    private $crc = null;

    public function __construct(string $path)
    {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Cannot write ' . $path);
        }
        $this->fh = $fh;
    }

    /** Start a new entry (the previous one is finished first). $store: kept as it is, not compressed (pictures, already compressed). */
    public function begin(string $name, ?int $mtime = null, bool $store = false): void
    {
        $this->end();
        [$time, $date] = self::dosTime($mtime ?? time());
        $offset = (int)ftell($this->fh);
        $method = $store ? 0 : 8;
        // Local header: version 2.0, flags = data descriptor (bit 3) + UTF-8 names (bit 11), deflate or stored; CRC and sizes come after the data.
        $this->write(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0808, $method, $time, $date, 0, 0, 0, strlen($name), 0) . $name);
        $this->open = ['name' => $name, 'offset' => $offset, 'time' => $time, 'date' => $date, 'csize' => 0, 'usize' => 0, 'method' => $method];
        $this->deflate = $store ? null : deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
        $this->crc = hash_init('crc32b');
    }

    /** Add data to the open entry. */
    public function add(string $data): void
    {
        if ($this->open === null || $data === '') {
            return;
        }
        hash_update($this->crc, $data);
        $this->open['usize'] += strlen($data);
        $out = $this->deflate !== null ? deflate_add($this->deflate, $data, ZLIB_NO_FLUSH) : $data;
        $this->open['csize'] += strlen($out);
        $this->write($out);
    }

    /** Finish the open entry, if any. */
    public function end(): void
    {
        if ($this->open === null) {
            return;
        }
        $out = $this->deflate !== null ? deflate_add($this->deflate, '', ZLIB_FINISH) : '';
        $this->open['csize'] += strlen($out);
        $this->write($out);
        $crc = (int)hexdec(hash_final($this->crc));
        if ($this->open['usize'] > 0xFFFFFFFF || $this->open['csize'] > 0xFFFFFFFF) {
            throw new RuntimeException($this->open['name'] . ' is larger than 4 GB');
        }
        $this->write(pack('VVVV', 0x08074b50, $crc, $this->open['csize'], $this->open['usize']));
        $this->entries[] = $this->open + ['crc' => $crc];
        $this->open = null;
        $this->deflate = null;
        $this->crc = null;
    }

    /** Finish the file: the central directory, then the end record. */
    public function close(): void
    {
        $this->end();
        $start = (int)ftell($this->fh);
        foreach ($this->entries as $e) {
            $this->write(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0808, $e['method'], $e['time'], $e['date'], $e['crc'], $e['csize'], $e['usize'],
                strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']) . $e['name']);
        }
        $size = (int)ftell($this->fh) - $start;
        if ($start > 0xFFFFFFFF || count($this->entries) > 0xFFFF) {
            throw new RuntimeException('The export is larger than a plain ZIP file can hold');
        }
        $this->write(pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->entries), count($this->entries), $size, $start, 0));
        fclose($this->fh);
    }

    private function write(string $bytes): void
    {
        if ($bytes !== '' && fwrite($this->fh, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write the ZIP file (disk full?)');
        }
    }

    /** @return array{0:int,1:int} MS-DOS time and date (local time, 2-second steps) */
    private static function dosTime(int $ts): array
    {
        $d = getdate($ts);
        $year = max(1980, $d['year']);

        return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), (($year - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
    }
}
