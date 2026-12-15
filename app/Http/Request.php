<?php
declare(strict_types=1);

namespace SmsApp\Http;

use SmsApp\Support\Paths;

final class Request
{
    /** @param array<string, mixed> $query @param array<string, mixed> $form */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $form,
        private readonly array $headers,
        public readonly string $remoteAddress,
        public readonly string $userAgent
    ) {
    }

    public static function fromGlobals(): self
    {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        $basePath = Paths::basePath();
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath)) ?: '/';
        }
        if ($path !== '/') {
            $path = rtrim($path, '/') ?: '/';
        }
        $headers = [];
        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $name => $value) {
                    if (is_string($name) && is_scalar($value)) {
                        $headers[strtolower($name)] = (string) $value;
                    }
                }
            }
        }
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_') && is_scalar($value)) {
                $headerName = strtolower(str_replace('_', '-', substr($name, 5)));
                $headers[$headerName] ??= (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] ??= (string) $_SERVER['CONTENT_TYPE'];
        }

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            self::scalarForm($_POST),
            $headers,
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500)
        );
    }

    /** @param array<string, mixed> $form @return array<string, string> */
    private static function scalarForm(array $form): array
    {
        $normalized = [];
        foreach ($form as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $normalized[$key] = (string) $value;
            }
        }
        return $normalized;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function expectsJson(): bool
    {
        return str_starts_with($this->path, '/admin/api/')
            || str_contains(strtolower((string) $this->header('accept')), 'application/json');
    }

    public function csrfToken(): ?string
    {
        $header = $this->header('x-csrf-token');
        if ($header !== null) {
            return strlen($header) <= 256 ? $header : null;
        }
        $value = $this->form['_csrf'] ?? null;
        return is_string($value) && strlen($value) <= 256 ? $value : null;
    }

    public function postString(string $key, string $default = ''): string
    {
        $value = $this->form[$key] ?? $default;
        if (!is_string($value) && !is_numeric($value)) {
            return $default;
        }
        return substr((string) $value, 0, 4096);
    }
}
