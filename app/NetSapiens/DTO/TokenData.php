<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\DTO;

final class TokenData
{
    public function __construct(
        public readonly string $accessToken,
        public readonly ?string $refreshToken,
        public readonly int $expiresAt
    ) {
    }
}
