<?php
declare(strict_types=1);

namespace SmsApp\Security;

final class SessionManager
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Strict');
        ini_set('session.gc_maxlifetime', '1800');

        $httpsValue = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        $https = $httpsValue !== '' && !in_array($httpsValue, ['off', '0', 'false'], true);
        session_name('SMSAPPSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }
}
