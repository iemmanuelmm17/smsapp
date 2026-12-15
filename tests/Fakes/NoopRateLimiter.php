<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use SmsApp\NetSapiens\RateLimiterInterface;

final class NoopRateLimiter implements RateLimiterInterface
{
    public function waitForSlot(int $requestsPerMinute): void
    {
    }
}
