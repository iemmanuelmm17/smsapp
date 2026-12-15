<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

interface RateLimiterInterface
{
    public function waitForSlot(int $requestsPerMinute): void;
}
