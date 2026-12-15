<?php
declare(strict_types=1);

namespace SmsApp\Support;

final class Paths
{
    private static ?string $root = null;

    public static function root(): string
    {
        if (self::$root !== null) {
            return self::$root;
        }

        $configured = getenv('SMSAPP_HOME');
        $root = is_string($configured) && trim($configured) !== ''
            ? rtrim($configured, DIRECTORY_SEPARATOR)
            : dirname(__DIR__, 2);

        $resolved = realpath($root);
        self::$root = $resolved !== false ? $resolved : $root;
        return self::$root;
    }

    public static function path(string ...$segments): string
    {
        return self::root() . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
    }

    public static function installed(): bool
    {
        return is_file(self::path('config', 'install.lock'))
            && is_file(self::path('config', 'master.key'))
            && is_file(self::path('config', 'settings.enc'))
            && is_file(self::path('data', 'app.sqlite'));
    }

    public static function installationStarted(): bool
    {
        return is_file(self::path('config', 'install.lock'))
            || is_file(self::path('config', 'installing.lock'))
            || is_file(self::path('config', 'master.key'))
            || is_file(self::path('config', 'settings.enc'))
            || is_file(self::path('data', 'app.sqlite'));
    }

    public static function ensurePrivateDirectories(): void
    {
        foreach (['config', 'data', 'logs', 'storage', 'storage/media', 'storage/backups'] as $relative) {
            $path = self::path($relative);
            if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
                throw new \RuntimeException('Private application storage could not be initialized.');
            }
        }
    }
}
