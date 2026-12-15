<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\DTO;

final class TokenTestResult
{
    public function __construct(
        public readonly bool $success,
        public readonly string $summary,
        public readonly ?string $expiresAt = null
    ) {
    }
}
