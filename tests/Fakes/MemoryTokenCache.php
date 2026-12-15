<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\TokenCacheInterface;

final class MemoryTokenCache implements TokenCacheInterface
{
    private ?TokenData $token = null;

    public function get(): ?TokenData
    {
        return $this->token;
    }

    public function put(TokenData $token): void
    {
        $this->token = $token;
    }

    public function clear(): void
    {
        $this->token = null;
    }
}
