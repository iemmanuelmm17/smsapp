<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens\Transport;

use RuntimeException;

final class TransportException extends RuntimeException
{
    public function __construct(public readonly string $transportCode)
    {
        parent::__construct('The messaging service could not be reached.');
    }
}
