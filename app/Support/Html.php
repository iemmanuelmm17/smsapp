<?php
declare(strict_types=1);

namespace SmsApp\Support;

final class Html
{
    public static function escape(null|string|int|float $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
