<?php
declare(strict_types=1);

namespace SmsApp\Support;

final class RequestContext
{
    private static string $referenceId = '';

    public static function initialize(): string
    {
        self::$referenceId = bin2hex(random_bytes(8));
        return self::$referenceId;
    }

    public static function referenceId(): string
    {
        if (self::$referenceId === '') {
            return self::initialize();
        }
        return self::$referenceId;
    }
}
