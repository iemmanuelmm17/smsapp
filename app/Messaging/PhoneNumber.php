<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use SmsApp\Support\HttpException;

final class PhoneNumber
{
    public static function normalize(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/[\s().-]+/', '', $value) ?? '';
        if (str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }
        if (preg_match('/^\d{7,15}$/D', $value) !== 1 || preg_match('/[1-9]/', $value) !== 1) {
            throw new HttpException(422, 'invalid_phone_number', 'Enter a phone number with 7 to 15 digits.');
        }
        return $value;
    }

    /** @return list<string> */
    public static function parseList(string $value, int $maximum): array
    {
        if (strlen($value) > 20_000) {
            throw new HttpException(422, 'recipient_list_too_large', 'The recipient list is too large.');
        }
        $entries = preg_split('/[,;\r\n]+/', $value) ?: [];
        $numbers = [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $number = self::normalize($entry);
            if (!in_array($number, $numbers, true)) {
                $numbers[] = $number;
            }
            if (count($numbers) > $maximum) {
                throw new HttpException(422, 'too_many_recipients', 'The recipient limit was exceeded.');
            }
        }
        if ($numbers === []) {
            throw new HttpException(422, 'recipient_required', 'Enter at least one recipient phone number.');
        }
        return $numbers;
    }
}
