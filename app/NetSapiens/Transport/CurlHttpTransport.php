<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\Transport;

use SmsApp\NetSapiens\DTO\HttpResponse;

final class CurlHttpTransport implements HttpTransportInterface
{
    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        bool $verifyTls
    ): HttpResponse {
        if (!function_exists('curl_init')) {
            throw new TransportException('curl_extension_missing');
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl_initialization_failed');
        }

        $responseHeaders = [];
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeoutSeconds),
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $name = strtolower(trim(substr($line, 0, $separator)));
                    $value = trim(substr($line, $separator + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $value;
                    }
                }
                return $length;
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);
            throw new TransportException('curl_configuration_failed');
        }

        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlErrno = curl_errno($handle);
        curl_close($handle);

        if ($responseBody === false || $curlErrno !== 0) {
            throw new TransportException('curl_request_failed');
        }
        return new HttpResponse($status, $responseHeaders, (string) $responseBody);
    }
}
