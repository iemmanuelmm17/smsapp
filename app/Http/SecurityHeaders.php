<?php
declare(strict_types=1);

namespace SmsApp\Http;

/** Centralized application security headers, including HSTS only for a directly detected HTTPS request. */
final class SecurityHeaders
{
    /** @return array<string,string> */
    public static function values(bool $https): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Content-Security-Policy' => "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self'; script-src 'self'; connect-src 'self'",
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'Cache-Control' => 'no-store, private',
        ];
        if ($https) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        return $headers;
    }

    public static function sendFromGlobals(): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('X-Powered-By');
        $httpsValue = $_SERVER['HTTPS'] ?? '';
        $https = is_string($httpsValue) && $httpsValue !== '' && !in_array(strtolower($httpsValue), ['off', '0'], true);
        foreach (self::values($https) as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
