<?php
declare(strict_types=1);

namespace SmsApp\Config;

use JsonException;
use RuntimeException;
use SmsApp\Support\Crypto;

final class SettingsRepository
{
    public function __construct(
        private readonly string $settingsFile,
        private readonly Crypto $crypto
    ) {
    }

    public static function defaults(): array
    {
        return [
            'app' => [
                'name' => 'SMSApp',
                'timezone' => 'UTC',
                'public_url' => '',
                'idle_timeout_minutes' => 30,
            ],
            'smtp' => [
                'enabled' => false,
                'host' => '',
                'port' => 587,
                'encryption' => 'starttls',
                'username' => '',
                'password' => '',
                'from_email' => '',
                'from_name' => 'SMSApp',
                'timeout' => 15,
            ],
            'netsapiens' => [
                'base_url' => '',
                'media_hosts' => [],
                'api_version_path' => '/ns-api/v2',
                'auth_mode' => 'api_key',
                'api_key' => '',
                'client_id' => '',
                'client_secret' => '',
                'username' => '',
                'password' => '',
                'default_domain' => '',
                'reseller' => '',
                'verify_tls' => true,
                'connect_timeout' => 5,
                'request_timeout' => 20,
                'rate_limit_per_minute' => 60,
            ],
        ];
    }

    public function all(): array
    {
        if (!is_file($this->settingsFile)) {
            return self::defaults();
        }
        $encoded = file_get_contents($this->settingsFile);
        if (!is_string($encoded) || $encoded === '') {
            throw new RuntimeException('Encrypted application settings are unavailable.');
        }

        try {
            $json = $this->crypto->decrypt($encoded);
            $settings = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Encrypted application settings are invalid.', 0, $exception);
        }
        if (!is_array($settings)) {
            throw new RuntimeException('Encrypted application settings are invalid.');
        }
        return array_replace_recursive(self::defaults(), $settings);
    }

    public function save(array $settings): void
    {
        try {
            $json = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Application settings could not be encoded.', 0, $exception);
        }
        $directory = dirname($this->settingsFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private application storage could not be initialized.');
        }

        $temporary = $this->settingsFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $encrypted = $this->crypto->encrypt($json);
        if (file_put_contents($temporary, $encrypted, LOCK_EX) !== strlen($encrypted)) {
            @unlink($temporary);
            throw new RuntimeException('Application settings could not be saved.');
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $this->settingsFile)) {
            @unlink($temporary);
            throw new RuntimeException('Application settings could not be saved.');
        }
        @chmod($this->settingsFile, 0600);
    }

    public function maskSecret(string $secret): string
    {
        if ($secret === '') {
            return 'Not configured';
        }
        $lastFour = substr($secret, -4);
        return '••••' . $lastFour;
    }
}
