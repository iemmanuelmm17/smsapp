<?php
declare(strict_types=1);

namespace SmsApp\Security;

use RuntimeException;

final class PasswordHasher
{
    public function hash(string $password): string
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            throw new RuntimeException('Argon2id password hashing is not available in this PHP build.');
        }
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        if (!is_string($hash)) {
            throw new RuntimeException('The password could not be stored securely.');
        }
        return $hash;
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }
}
