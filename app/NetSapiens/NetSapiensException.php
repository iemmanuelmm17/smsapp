<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

use RuntimeException;

final class NetSapiensException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
        public readonly ?string $safeDiagnostic = null
    ) {
        parent::__construct('The configured messaging service request failed.');
    }
}
