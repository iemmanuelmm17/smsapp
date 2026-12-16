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
        bool $verifyTls,
        ?int $maxResponseBytes = null
    ): HttpResponse {
        if (!function_exists('curl_init')) {
            throw new TransportException('curl_extension_missing');
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl_initialization_failed');
        }

        $responseHeaders = [];
        $responseBody = '';
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => $maxResponseBytes === null,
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
        if ($maxResponseBytes !== null) {
            $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use (&$responseBody, $maxResponseBytes): int {
                $length = strlen($chunk);
                if (strlen($responseBody) + $length > max(0, $maxResponseBytes)) {
                    return 0;
                }
                $responseBody .= $chunk;
                return $length;
            };
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);
            throw new TransportException('curl_configuration_failed');
        }

        $curlResult = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlErrno = curl_errno($handle);
        curl_close($handle);

        if ($curlResult === false || $curlErrno !== 0) {
            $errorCode = $maxResponseBytes !== null && $curlErrno === CURLE_WRITE_ERROR
                ? 'response_too_large'
                : 'curl_request_failed';
            throw new TransportException($errorCode);
        }
        if ($maxResponseBytes === null) {
            $responseBody = (string) $curlResult;
        }
        return new HttpResponse($status, $responseHeaders, $responseBody);
    }
}
