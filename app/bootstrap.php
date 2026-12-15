<?php
declare(strict_types=1);

use SmsApp\Security\SessionManager;
use SmsApp\Support\Paths;

spl_autoload_register(static function (string $class): void {
    $prefix = 'SmsApp\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'functions.php';

if (!extension_loaded('pdo_sqlite') || !extension_loaded('sodium') || !defined('PASSWORD_ARGON2ID')) {
    // The front controller catches bootstrap exceptions and returns a generic page.
    throw new RuntimeException('A required secure storage extension is unavailable.');
}

Paths::ensurePrivateDirectories();
SessionManager::start();
