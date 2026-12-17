<?php
declare(strict_types=1);

namespace SmsApp\Config;

use DateTimeZone;

final class SettingsValidator
{
    /** @return array{settings: array, changed: list<string>, errors: list<string>} */
    public function validate(array $input, array $current): array
    {
        $settings = array_replace_recursive(SettingsRepository::defaults(), $current);
        $errors = [];
        $changed = [];

        $appName = trim((string) ($input['app_name'] ?? ''));
        if ($appName === '' || strlen($appName) > 60 || preg_match('/[\x00-\x1F\x7F]/', $appName)) {
            $errors[] = 'Enter an app name no longer than 60 characters.';
        } else {
            $this->set($settings, 'app.name', $appName, $changed);
        }

        $timezone = trim((string) ($input['timezone'] ?? 'UTC'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') {
            $errors[] = 'Choose a valid timezone.';
        } else {
            $this->set($settings, 'app.timezone', $timezone, $changed);
        }

        $publicUrl = trim((string) ($input['public_url'] ?? ($settings['app']['public_url'] ?? '')));
        if ($publicUrl !== '' && !$this->validPublicUrl($publicUrl)) {
            $errors[] = 'Enter a canonical public HTTP or HTTPS app URL without credentials, query, or fragment.';
        } else {
            $publicUrl = rtrim($publicUrl, '/');
            $this->set($settings, 'app.public_url', $publicUrl, $changed);
        }

        $smtpEnabledRaw = (string) ($input['smtp_enabled'] ?? (($settings['smtp']['enabled'] ?? false) ? '1' : '0'));
        if (!in_array($smtpEnabledRaw, ['0', '1'], true)) {
            $errors[] = 'Choose whether SMTP notifications are enabled.';
        } else {
            $this->set($settings, 'smtp.enabled', $smtpEnabledRaw === '1', $changed);
        }

        $smtpHost = trim((string) ($input['smtp_host'] ?? ($settings['smtp']['host'] ?? '')));
        if (strlen($smtpHost) > 255 || ($smtpHost !== '' && !$this->validSmtpHost($smtpHost))) {
            $errors[] = 'Enter a valid SMTP hostname or IP address without a scheme or path.';
        } else {
            $this->set($settings, 'smtp.host', $smtpHost, $changed);
        }

        $smtpPortRaw = (string) ($input['smtp_port'] ?? (string) ($settings['smtp']['port'] ?? 587));
        $smtpPort = filter_var($smtpPortRaw, FILTER_VALIDATE_INT);
        if ($smtpPort === false || $smtpPort < 1 || $smtpPort > 65535) {
            $errors[] = 'Enter a valid SMTP port from 1 to 65535.';
        } else {
            $this->set($settings, 'smtp.port', $smtpPort, $changed);
        }

        $smtpEncryption = (string) ($input['smtp_encryption'] ?? ($settings['smtp']['encryption'] ?? 'starttls'));
        if (!in_array($smtpEncryption, ['starttls', 'ssl'], true)) {
            $errors[] = 'Choose SMTP STARTTLS or implicit TLS encryption.';
        } else {
            $this->set($settings, 'smtp.encryption', $smtpEncryption, $changed);
        }

        $smtpUsername = trim((string) ($input['smtp_username'] ?? ($settings['smtp']['username'] ?? '')));
        if (strlen($smtpUsername) > 255 || preg_match('/[\x00-\x1F\x7F]/', $smtpUsername)) {
            $errors[] = 'Enter a valid SMTP username.';
        } else {
            $this->set($settings, 'smtp.username', $smtpUsername, $changed);
        }

        $smtpFromEmail = trim((string) ($input['smtp_from_email'] ?? ($settings['smtp']['from_email'] ?? '')));
        if ($smtpFromEmail !== '' && (strlen($smtpFromEmail) > 254 || filter_var($smtpFromEmail, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = 'Enter a valid SMTP sender email address.';
        } else {
            $this->set($settings, 'smtp.from_email', $smtpFromEmail, $changed);
        }

        $smtpFromName = trim((string) ($input['smtp_from_name'] ?? ($settings['smtp']['from_name'] ?? 'SMSApp')));
        if ($smtpFromName === '' || strlen($smtpFromName) > 120 || preg_match('/[\x00-\x1F\x7F]/', $smtpFromName)) {
            $errors[] = 'Enter a sender name up to 120 characters without control characters.';
        } else {
            $this->set($settings, 'smtp.from_name', $smtpFromName, $changed);
        }

        $smtpTimeoutRaw = (string) ($input['smtp_timeout'] ?? (string) ($settings['smtp']['timeout'] ?? 15));
        $smtpTimeout = filter_var($smtpTimeoutRaw, FILTER_VALIDATE_INT);
        if ($smtpTimeout === false || $smtpTimeout < 3 || $smtpTimeout > 60) {
            $errors[] = 'Enter an SMTP timeout from 3 to 60 seconds.';
        } else {
            $this->set($settings, 'smtp.timeout', $smtpTimeout, $changed);
        }

        $smtpPassword = (string) ($input['smtp_password'] ?? '');
        if ($smtpPassword !== '') {
            if (strlen($smtpPassword) > 4096 || preg_match('/[\x00-\x1F\x7F]/', $smtpPassword)) {
                $errors[] = 'The SMTP password has an invalid format.';
            } else {
                $this->set($settings, 'smtp.password', $smtpPassword, $changed);
            }
        }

        $smtpEnabled = (bool) ($settings['smtp']['enabled'] ?? false);
        if ($smtpEnabled) {
            if ($smtpHost === '' || $smtpFromEmail === '' || $smtpPort === false || $smtpEncryption === '') {
                $errors[] = 'Configure an SMTP host, TLS encryption, sender email, and valid port before enabling notifications.';
            }
            if ($publicUrl === '' || !$this->validPublicUrl($publicUrl) || strtolower((string) parse_url($publicUrl, PHP_URL_SCHEME)) !== 'https') {
                $errors[] = 'Set the canonical HTTPS app URL before enabling email notifications with secure links.';
            }
            if ($smtpUsername !== '' && (string) ($settings['smtp']['password'] ?? '') === '') {
                $errors[] = 'Enter the SMTP password for the configured username.';
            }
        }

        $baseUrl = trim((string) ($input['base_url'] ?? ''));
        if ($baseUrl !== '' && !$this->validBaseUrl($baseUrl)) {
            $errors[] = 'Enter a valid HTTP or HTTPS server base URL without credentials, query, or fragment.';
        } else {
            $baseUrl = rtrim($baseUrl, '/');
            $this->set($settings, 'netsapiens.base_url', $baseUrl, $changed);
        }

        $savedMediaHosts = $settings['netsapiens']['media_hosts'] ?? [];
        if (!is_array($savedMediaHosts)) {
            $savedMediaHosts = [];
        }
        $savedMediaHosts = array_values(array_filter($savedMediaHosts, 'is_string'));
        $mediaHostsRaw = $input['media_hosts'] ?? implode("\n", $savedMediaHosts);
        if (!is_string($mediaHostsRaw) || strlen($mediaHostsRaw) > 2048
            || preg_match('/[^\x20-\x7E\r\n]/', $mediaHostsRaw) === 1) {
            $errors[] = 'Enter up to 10 exact media hostnames (DNS names only), one per line; no scheme, port, or path.';
        } else {
            $mediaHosts = [];
            foreach (preg_split('/[,\r\n]+/', $mediaHostsRaw) ?: [] as $mediaHost) {
                $mediaHost = strtolower(rtrim(trim($mediaHost), '.'));
                if ($mediaHost === '') {
                    continue;
                }
                if (!$this->validProviderMediaHostname($mediaHost)) {
                    $errors[] = 'Enter up to 10 exact media hostnames (DNS names only), one per line; no scheme, port, or path.';
                    break;
                }
                $mediaHosts[] = $mediaHost;
            }
            $mediaHosts = array_values(array_unique($mediaHosts));
            if (count($mediaHosts) > 10) {
                $errors[] = 'Enter up to 10 exact media hostnames (DNS names only), one per line; no scheme, port, or path.';
            }
            if (!in_array('Enter up to 10 exact media hostnames (DNS names only), one per line; no scheme, port, or path.', $errors, true)) {
                $this->set($settings, 'netsapiens.media_hosts', $mediaHosts, $changed);
            }
        }

        $apiPath = trim((string) ($input['api_version_path'] ?? '/ns-api/v2'));
        if (!preg_match('#^/[A-Za-z0-9._~/-]+$#D', $apiPath) || str_contains($apiPath, '..') || str_contains($apiPath, '//')) {
            $errors[] = 'Enter a valid API version path, for example /ns-api/v2.';
        } else {
            $apiPath = '/' . trim($apiPath, '/');
            $this->set($settings, 'netsapiens.api_version_path', $apiPath, $changed);
        }

        $authMode = (string) ($input['auth_mode'] ?? 'api_key');
        if (!in_array($authMode, ['api_key', 'oauth'], true)) {
            $errors[] = 'Choose a supported NetSapiens authentication mode.';
        } else {
            $this->set($settings, 'netsapiens.auth_mode', $authMode, $changed);
        }

        $verifyTls = (string) ($input['verify_tls'] ?? '1');
        if (!in_array($verifyTls, ['0', '1'], true)) {
            $errors[] = 'Choose whether TLS certificate verification is enabled.';
        } else {
            $this->set($settings, 'netsapiens.verify_tls', $verifyTls === '1', $changed);
        }

        $this->validateInteger($input, $settings, $changed, $errors, 'connect_timeout', 2, 30);
        $this->validateInteger($input, $settings, $changed, $errors, 'request_timeout', 5, 120);
        $this->validateInteger($input, $settings, $changed, $errors, 'rate_limit_per_minute', 1, 600);

        foreach (['client_id', 'username', 'default_domain', 'reseller'] as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if (strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $errors[] = 'One or more NetSapiens settings have an invalid value.';
                continue;
            }
            $this->set($settings, 'netsapiens.' . $field, $value, $changed);
        }

        foreach (['api_key', 'client_secret', 'password'] as $secretField) {
            $value = (string) ($input[$secretField] ?? '');
            if ($value !== '') {
                if (strlen($value) > 4096 || preg_match('/[\x00\r\n]/', $value)) {
                    $errors[] = 'One or more secret values have an invalid format.';
                    continue;
                }
                $this->set($settings, 'netsapiens.' . $secretField, $value, $changed);
            }
        }

        return ['settings' => $settings, 'changed' => array_values(array_unique($changed)), 'errors' => $errors];
    }

    private function validateInteger(array $input, array &$settings, array &$changed, array &$errors, string $field, int $minimum, int $maximum): void
    {
        $raw = (string) ($input[$field] ?? '');
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false || $value < $minimum || $value > $maximum) {
            $errors[] = 'One or more numeric NetSapiens settings are outside the allowed range.';
            return;
        }
        $this->set($settings, 'netsapiens.' . $field, $value, $changed);
    }

    private function validSmtpHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 255 || preg_match('/[\x00-\x20\x7F]/', $host) === 1
            || strpbrk($host, '/' . chr(92) . '@?#') !== false) {
            return false;
        }
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match('/^(?=.{1,255}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?$/D', $host) === 1;
    }

    private function validProviderMediaHostname(string $host): bool
    {
        return $host !== '' && strlen($host) <= 253
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function validBaseUrl(string $url): bool
    {
        if (strlen($url) > 255 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (!in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return false;
        }
        $host = trim((string) $parts['host'], '[]');
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function validPublicUrl(string $url): bool
    {
        if (strlen($url) > 500 || preg_match('/[\\x00-\\x20\\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && (!preg_match('#^/[A-Za-z0-9._~/-]*$#D', $path)
            || str_contains($path, '//') || preg_match('~(?:^|/)\\.\\.(?:/|$)~', $path))) {
            return false;
        }
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return false;
        }
        $host = trim((string) $parts['host'], '[]');
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function set(array &$settings, string $path, mixed $value, array &$changed): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        if (!is_string($last)) {
            return;
        }
        $cursor =& $settings;
        foreach ($segments as $segment) {
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor =& $cursor[$segment];
        }
        $previous = $cursor[$last] ?? null;
        $cursor[$last] = $value;
        if ($previous !== $value) {
            $changed[] = $path;
        }
    }
}
