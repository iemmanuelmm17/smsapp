<?php
declare(strict_types=1);

namespace SmsApp\Support;

final class Flash
{
    public static function put(string $type, string $message): void
    {
        $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
    }

    public static function take(): ?array
    {
        $flash = $_SESSION['_flash'] ?? null;
        unset($_SESSION['_flash']);
        if (!is_array($flash) || !isset($flash['type'], $flash['message'])) {
            return null;
        }
        return ['type' => (string) $flash['type'], 'message' => (string) $flash['message']];
    }
}
