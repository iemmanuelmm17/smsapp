<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\DTO;

final class ConnectionTestResult
{
    public function __construct(
        public readonly bool $success,
        public readonly string $summary,
        public readonly int $elapsedMilliseconds
    ) {
    }
}
