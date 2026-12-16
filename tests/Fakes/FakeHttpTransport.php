<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use Closure;
use SmsApp\NetSapiens\DTO\HttpResponse;
use SmsApp\NetSapiens\Transport\HttpTransportInterface;
use SmsApp\NetSapiens\Transport\TransportException;

final class FakeHttpTransport implements HttpTransportInterface
{
    /** @var list<array{method: string, url: string, headers: array, body: ?string}> */
    public array $requests = [];

    public function __construct(private readonly Closure $responder)
    {
    }

    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        bool $verifyTls,
        ?int $maxResponseBytes = null
    ): HttpResponse {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $response = ($this->responder)($method, $url, $headers, $body, count($this->requests));
        if (!$response instanceof HttpResponse) {
            throw new \LogicException('Fake transport responder must return an HTTP response.');
        }
        if ($maxResponseBytes !== null && strlen($response->body) > max(0, $maxResponseBytes)) {
            throw new TransportException('response_too_large');
        }
        return $response;
    }
}
