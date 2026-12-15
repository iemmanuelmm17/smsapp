<?php
declare(strict_types=1);

namespace SmsApp\Http;

use SmsApp\Support\Paths;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = []
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function json(array $payload, int $status = 200): self
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return new self($status, is_string($json) ? $json : '{"ok":false,"error":{"code":"encoding_error","message":"The response could not be generated."}}', [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public static function redirect(string $location, int $status = 303): self
    {
        if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
            $location = Paths::url($location);
        }
        return new self($status, '', ['Location' => $location, 'Cache-Control' => 'no-store, private']);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        echo $this->body;
    }
}
