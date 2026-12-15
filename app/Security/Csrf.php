<?php
declare(strict_types=1);

namespace SmsApp\Security;

use SmsApp\Support\HttpException;

final class Csrf
{
    public function token(): string
    {
        if (!isset($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    public function rotate(): void
    {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    public function validate(?string $provided): void
    {
        $expected = $_SESSION['_csrf_token'] ?? null;
        if (!is_string($provided) || !is_string($expected) || !hash_equals($expected, $provided)) {
            throw new HttpException(419, 'csrf_failed', 'The request could not be verified. Reload the page and try again.');
        }
    }
}
