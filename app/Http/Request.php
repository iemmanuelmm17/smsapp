<?php
declare(strict_types=1);

namespace SmsApp\Http;

use SmsApp\Support\HttpException;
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
        public readonly string $userAgent,
        public readonly string $rawBody = '',
        public readonly bool $bodyTooLarge = false,
        public readonly array $files = [],
        public readonly array $listForm = []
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

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $contentType = strtolower(trim(explode(';', (string) ($headers['content-type'] ?? ''), 2)[0]));
        $rawBody = '';
        $bodyTooLarge = false;
        if ($method === 'POST' && $contentType === 'application/json') {
            $body = @file_get_contents('php://input', false, null, 0, 1_048_577);
            if (is_string($body)) {
                $bodyTooLarge = strlen($body) > 1_048_576;
                $rawBody = $bodyTooLarge ? '' : $body;
            }
        }

        return new self(
            $method,
            $path,
            $_GET,
            self::scalarForm($_POST),
            $headers,
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            $rawBody,
            $bodyTooLarge,
            is_array($_FILES) ? $_FILES : [],
            self::listForm($_POST)
        );
    }

    /** @param array<string, mixed> $form @return array<string, list<string>> */
    private static function listForm(array $form): array
    {
        $normalized = [];
        foreach ($form as $key => $value) {
            if (!is_string($key) || !is_array($value) || !array_is_list($value)) {
                continue;
            }
            $items = [];
            foreach (array_slice($value, 0, 101) as $item) {
                if (is_string($item) || is_numeric($item)) {
                    $items[] = substr((string) $item, 0, 4096);
                } else {
                    $items[] = '';
                }
            }
            $normalized[$key] = $items;
        }
        return $normalized;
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
            || str_starts_with($this->path, '/webhooks/')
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

    /** @return list<string> */
    public function postList(string $key, int $maximumItems = 100, int $maximumBytes = 4096): array
    {
        $values = $this->listForm[$key] ?? ($this->form[$key] ?? []);
        if (!is_array($values) || !array_is_list($values)) {
            return [];
        }
        if (count($values) > max(1, min(100, $maximumItems))) {
            throw new HttpException(422, 'form_list_too_large', 'The submitted selection contains too many items.');
        }
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value) && !is_numeric($value)) {
                throw new HttpException(422, 'invalid_form_list', 'The submitted selection contains an invalid value.');
            }
            $value = (string) $value;
            if ($value === '' || strlen($value) > max(1, min(65_536, $maximumBytes))) {
                throw new HttpException(422, 'invalid_form_list', 'The submitted selection contains an invalid value.');
            }
            $result[] = $value;
        }
        return $result;
    }

    public function postString(string $key, string $default = '', int $maximumBytes = 4096): string
    {
        $value = $this->form[$key] ?? $default;
        if (!is_string($value) && !is_numeric($value)) {
            return $default;
        }
        return substr((string) $value, 0, max(0, min(65_536, $maximumBytes)));
    }

    /** @return array{name: string, tmp_name: string, error: int}|null */
    public function uploadedFile(string $field): ?array
    {
        if (!array_key_exists($field, $this->files)) {
            return null;
        }
        $file = $this->files[$field];
        if (!is_array($file) || is_array($file['tmp_name'] ?? null)) {
            throw new HttpException(422, 'invalid_upload', 'Choose one valid image attachment at a time.');
        }
        $name = $file['name'] ?? '';
        $tmpName = $file['tmp_name'] ?? '';
        $error = filter_var($file['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
        if (!is_string($name) || !is_string($tmpName) || $error === false) {
            throw new HttpException(422, 'invalid_upload', 'The uploaded image could not be read. Choose it again and retry.');
        }
        return ['name' => substr($name, 0, 255), 'tmp_name' => $tmpName, 'error' => (int) $error];
    }
}
