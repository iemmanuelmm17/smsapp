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

    /** URL mount path, e.g. /smsapp, or empty when served at the host root. */
    public static function basePath(): string
    {
        $configured = $_SERVER['SMSAPP_BASE_PATH'] ?? getenv('SMSAPP_BASE_PATH');
        if (is_string($configured) && trim($configured) !== '') {
            $normalized = self::normalizeBasePath($configured);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $scriptPath = is_string($scriptName) ? parse_url($scriptName, PHP_URL_PATH) : null;
        if (is_string($scriptPath) && $scriptPath !== '') {
            if (preg_match('~^(.*?)/public/(?:index|error)\.php$~i', $scriptPath, $matches) === 1) {
                return self::normalizeBasePath($matches[1]) ?? '';
            }
            if (preg_match('~^(.*?)/(?:index|error)\.php$~i', $scriptPath, $matches) === 1) {
                return self::normalizeBasePath($matches[1]) ?? '';
            }
        }

        // Fallback for rewrites that do not preserve SCRIPT_NAME: derive the URL
        // mount from the physical project directory under Apache's document root.
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if (is_string($documentRoot) && $documentRoot !== '') {
            $realDocumentRoot = realpath($documentRoot);
            $realApplicationRoot = realpath(self::root());
            if ($realDocumentRoot !== false && $realApplicationRoot !== false) {
                $document = rtrim(str_replace('\\', '/', $realDocumentRoot), '/');
                $application = rtrim(str_replace('\\', '/', $realApplicationRoot), '/');
                if (strcasecmp($application, $document) === 0) {
                    return '';
                }
                $prefix = $document === '' ? '/' : $document . '/';
                if (strncasecmp($application, $prefix, strlen($prefix)) === 0) {
                    $relative = substr($application, strlen($prefix));
                    return self::normalizeBasePath('/' . str_replace('\\', '/', $relative)) ?? '';
                }
                if (strncasecmp($document, $application . '/public', strlen($application . '/public')) === 0) {
                    return '';
                }
            }
        }
        return '';
    }

    public static function url(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $basePath = self::basePath();
        $pathOnly = parse_url($path, PHP_URL_PATH);
        if (!is_string($pathOnly)) {
            $pathOnly = $path;
        }
        if ($basePath === '' || $pathOnly === $basePath || str_starts_with($pathOnly, $basePath . '/')) {
            return $path;
        }
        return $basePath . $path;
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

    private static function normalizeBasePath(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || $path === '/') {
            return '';
        }
        if (!str_starts_with($path, '/') || preg_match('#[^/A-Za-z0-9._~-]#', $path)
            || str_contains($path, '//') || preg_match('~(?:^|/)\.\.(?:/|$)~', $path)) {
            return null;
        }
        return rtrim($path, '/');
    }
}
