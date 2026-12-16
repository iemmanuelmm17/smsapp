<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\Transport;

use SmsApp\NetSapiens\DTO\HttpResponse;

interface HttpTransportInterface
{
    /** @param list<string> $headers */
    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        bool $verifyTls,
        ?int $maxResponseBytes = null
    ): HttpResponse;
}
