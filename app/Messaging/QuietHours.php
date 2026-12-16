<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmsApp\Support\HttpException;

final class QuietHours
{
    /**
     * Move an instant out of the owner's quiet window. The returned value is UTC;
     * wall-clock boundaries are evaluated in the selected IANA timezone.
     *
     * @param array{quiet_hours_enabled?: mixed, quiet_hours_start?: mixed, quiet_hours_end?: mixed, timezone?: mixed} $preferences
     */
    public function nextAllowedAt(DateTimeImmutable $instant, array $preferences): DateTimeImmutable
    {
        if ((int) ($preferences['quiet_hours_enabled'] ?? 0) !== 1) {
            return $instant->setTimezone(new DateTimeZone('UTC'));
        }

        $timezoneName = (string) ($preferences['timezone'] ?? 'UTC');
        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (\Throwable) {
            throw new HttpException(422, 'invalid_timezone', 'Choose a valid IANA timezone for quiet hours.');
        }

        $start = (string) ($preferences['quiet_hours_start'] ?? '21:00');
        $end = (string) ($preferences['quiet_hours_end'] ?? '08:00');
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start) !== 1
            || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $end) !== 1
            || $start === $end) {
            throw new InvalidArgumentException('Quiet hours must use two distinct valid local times.');
        }

        $local = $instant->setTimezone($timezone);
        $clock = $local->format('H:i');
        $crossesMidnight = $start > $end;
        $quiet = $crossesMidnight
            ? ($clock >= $start || $clock < $end)
            : ($clock >= $start && $clock < $end);
        if (!$quiet) {
            return $instant->setTimezone(new DateTimeZone('UTC'));
        }

        $endDate = $local;
        if ($crossesMidnight && $clock >= $start) {
            $endDate = $local->modify('+1 day');
        }
        [$hour, $minute] = array_map('intval', explode(':', $end));
        $allowed = $endDate->setTime($hour, $minute, 0);
        return $allowed->setTimezone(new DateTimeZone('UTC'));
    }
}
