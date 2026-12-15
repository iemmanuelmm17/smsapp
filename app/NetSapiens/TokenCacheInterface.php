<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

use SmsApp\NetSapiens\DTO\TokenData;

interface TokenCacheInterface
{
    public function get(): ?TokenData;

    public function put(TokenData $token): void;

    public function clear(): void;
}
