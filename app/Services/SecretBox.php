<?php
declare(strict_types=1);
namespace App\Services;

final class SecretBox {
    private static function key(): string {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new \RuntimeException('The PHP Sodium extension is required for encrypted relay tokens.');
        }
        $encoded = \App\Config::env('APP_KEY') ?: '';
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('Set EARLOG_APP_KEY to a base64-encoded 32-byte key.');
        }
        return $key;
    }
    /** Whether a valid EARLOG_APP_KEY is set (and Sodium is there), so relay tokens can be saved and read. */
    public static function ready(): bool {
        try { self::key(); return true; } catch (\RuntimeException) { return false; }
    }
    public static function encrypt(string $plain): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }
    public static function decrypt(string $ciphertext): string {
        $raw = base64_decode($ciphertext, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Invalid encrypted relay token.');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        if ($plain === false) throw new \RuntimeException('Cannot decrypt relay token; check EARLOG_APP_KEY.');
        return $plain;
    }
}
