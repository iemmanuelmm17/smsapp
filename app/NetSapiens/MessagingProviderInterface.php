<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

use SmsApp\NetSapiens\DTO\ApiVersion;
use SmsApp\NetSapiens\DTO\ConnectionTestResult;
use SmsApp\NetSapiens\DTO\TokenTestResult;

/**
 * Provider boundary. Phase 1 exposes connection/auth checks; later phases add
 * typed message, session, contact, subscription, and media operations here.
 */
interface MessagingProviderInterface
{
    public function fetchApiVersion(): ApiVersion;

    public function testConnection(): ConnectionTestResult;

    public function testToken(): TokenTestResult;
}
