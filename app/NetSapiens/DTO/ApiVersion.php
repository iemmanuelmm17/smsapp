<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\DTO;

final class ApiVersion
{
    public function __construct(
        public readonly string $version,
        public readonly string $hostname
    ) {
    }
}
