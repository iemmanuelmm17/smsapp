<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use SmsApp\Support\HttpException;

/** UI suggestion only. Does not authorize sending or establish provider semantics. */
final class ReplySenderSuggestion
{
    /** @param list<array<string,mixed>> $senders Already-filtered sender options. */
    public static function forSession(string $cachedNumber, array $senders): ?string
    {
        $key = self::key($cachedNumber);
        if ($key === null) return null;
        $match = null;
        foreach ($senders as $sender) {
            $number = $sender['ns_number'] ?? null;
            if (!is_string($number) || self::key($number) !== $key) continue;
            if ($match !== null) return null;
            $match = $number;
        }
        return $match;
    }

    private static function key(string $value): ?string
    {
        try { $number = PhoneNumber::normalize($value); } catch (HttpException) { return null; }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
