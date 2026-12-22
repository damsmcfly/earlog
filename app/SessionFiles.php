<?php
declare(strict_types=1);

namespace App;

/**
 * Sign-ins kept as plain files in one folder (storage/sessions/), written by Earlog itself.
 * Some shared hosts (OVH) store PHP's own "files" sessions elsewhere whatever the save path says, and clean them up after
 * about 24 minutes; this handler makes the 30-day sign-in hold there too.
 * Only sessions holding something get a file. A file is written only when its data changes; otherwise its date is renewed, which is what the clean-up looks at.
 */
final class SessionFiles implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    public function __construct(private string $dir) {}

    private function file(string $id): ?string
    {
        // Ids are made by PHP; anything else (a forged cookie) never becomes a path.
        return preg_match('/^[A-Za-z0-9,-]{16,256}$/', $id) ? $this->dir . '/sess_' . $id : null;
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $f = $this->file($id);
        if ($f === null || !is_file($f)) return '';
        $data = @file_get_contents($f);
        return $data === false ? '' : $data;
    }

    public function write(string $id, string $data): bool
    {
        $f = $this->file($id);
        if ($f === null) return false;
        // An empty session (a visitor who never signed in, a bot) is not kept: no file for it.
        if ($data === '') { if (is_file($f)) @unlink($f); return true; }
        // Written to a temporary name first, then renamed: a request reading at the same moment never sees half a file.
        $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) === false) return false;
        @chmod($tmp, 0600);
        if (!@rename($tmp, $f)) { @unlink($tmp); return false; }
        return true;
    }

    public function destroy(string $id): bool
    {
        $f = $this->file($id);
        if ($f !== null && is_file($f)) @unlink($f);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $n = 0;
        clearstatcache();
        $limit = time() - $max_lifetime;
        foreach (glob($this->dir . '/sess_*') ?: [] as $f) {
            $m = @filemtime($f);
            // Leftover temporary files go after an hour.
            $tooOld = str_ends_with($f, '.tmp') ? $m !== false && $m < time() - 3600 : $m !== false && $m < $limit;
            if ($tooOld && @unlink($f)) $n++;
        }
        return $n;
    }

    public function validateId(string $id): bool
    {
        $f = $this->file($id);
        return $f !== null && is_file($f);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $f = $this->file($id);
        if ($f === null) return false;
        if ($data === '') return $this->write($id, $data);
        return is_file($f) ? @touch($f) : $this->write($id, $data);
    }
}
