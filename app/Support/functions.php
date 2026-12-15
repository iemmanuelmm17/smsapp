<?php
declare(strict_types=1);

use SmsApp\Support\Html;
use SmsApp\Support\Paths;

if (!function_exists('e')) {
    function e(null|string|int|float $value): string
    {
        return Html::escape($value);
    }
}

if (!function_exists('app_url')) {
    function app_url(string $path): string
    {
        return Paths::url($path);
    }
}
