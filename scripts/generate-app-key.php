<?php
declare(strict_types=1);
if (!function_exists('sodium_crypto_secretbox')) {
    fwrite(STDERR, "PHP Sodium extension is required.\n"); exit(1);
}
echo base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), PHP_EOL;
