<?php
declare(strict_types=1);

namespace SmsApp\Support;

use RuntimeException;

final class Crypto
{
    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The application encryption key is invalid.');
        }
    }

    public static function load(string $keyFile): self
    {
        if (!is_file($keyFile)) {
            throw new RuntimeException('The application encryption key is unavailable.');
        }
        $key = file_get_contents($keyFile);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The application encryption key is invalid.');
        }
        return new self($key);
    }

    public static function createKeyFile(string $keyFile): self
    {
        if (is_file($keyFile)) {
            return self::load($keyFile);
        }
        $directory = dirname($keyFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private application storage could not be initialized.');
        }

        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $temporary = $keyFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporary, $key, LOCK_EX) !== strlen($key)) {
            @unlink($temporary);
            throw new RuntimeException('The application encryption key could not be created.');
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $keyFile)) {
            @unlink($temporary);
            if (is_file($keyFile)) {
                return self::load($keyFile);
            }
            throw new RuntimeException('The application encryption key could not be created.');
        }
        @chmod($keyFile, 0600);
        return new self($key);
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $this->key);
        return 'v1:' . base64_encode($nonce . $ciphertext);
    }

    public function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            throw new RuntimeException('Encrypted application data has an unsupported format.');
        }
        $packed = base64_decode(substr($encoded, 3), true);
        if (!is_string($packed) || strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Encrypted application data is invalid.');
        }

        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key);
        if (!is_string($plaintext)) {
            throw new RuntimeException('Encrypted application data could not be opened.');
        }
        return $plaintext;
    }
}
