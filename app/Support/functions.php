<?php
declare(strict_types=1);

use SmsApp\Support\Html;

if (!function_exists('e')) {
    function e(null|string|int|float $value): string
    {
        return Html::escape($value);
    }
}
