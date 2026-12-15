<?php
declare(strict_types=1);

namespace SmsApp\Security;

use DateTimeZone;
use PDO;
use RuntimeException;
use SmsApp\Config\SettingsRepository;
use SmsApp\Database\AuditLog;
use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Database\Seeder;
use SmsApp\Support\Crypto;
use SmsApp\Support\Paths;
use Throwable;

final class InstallerService
{
    public function __construct(private readonly PasswordHasher $passwords)
    {
    }

    /** @return list<string> validation errors */
    public function validate(array $input): array
    {
        $errors = [];
        $username = trim((string) ($input['username'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $username)) {
            $errors[] = 'Use 3 to 64 letters, numbers, dots, underscores, or hyphens for the administrator username.';
        }
        $email = trim((string) ($input['email'] ?? ''));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Enter a valid administrator email address.';
        }
        $password = (string) ($input['password'] ?? '');
        $confirmation = (string) ($input['password_confirmation'] ?? '');
        if (strlen($password) < 14 || strlen($password) > 1024) {
            $errors[] = 'Use an administrator password that is at least 14 characters long.';
        }
        if (!hash_equals($password, $confirmation)) {
            $errors[] = 'The password confirmation does not match.';
        }
        $appName = trim((string) ($input['app_name'] ?? 'SMSApp'));
        if ($appName === '' || strlen($appName) > 60 || preg_match('/[\x00-\x1F\x7F]/', $appName)) {
            $errors[] = 'Enter an app name no longer than 60 characters.';
        }
        $timezone = trim((string) ($input['timezone'] ?? 'UTC'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') {
            $errors[] = 'Choose a valid timezone.';
        }
        return $errors;
    }

    public function install(array $input, string $ipAddress, string $userAgent): void
    {
        if (is_file(Paths::path('config', 'install.lock'))) {
            throw new RuntimeException('The installer is already locked.');
        }
        $errors = $this->validate($input);
        if ($errors !== []) {
            throw new RuntimeException('Please correct the setup form and try again.');
        }
        if (!defined('PASSWORD_ARGON2ID')) {
            throw new RuntimeException('Argon2id password hashing is not available in this PHP build.');
        }

        Paths::ensurePrivateDirectories();
        $lockPath = Paths::path('config', 'installing.lock');
        $lock = @fopen($lockPath, 'x');
        if ($lock === false) {
            throw new RuntimeException('Another installation request is already running.');
        }

        try {
            if (is_file(Paths::path('config', 'settings.enc')) && !is_file(Paths::path('config', 'master.key'))) {
                throw new RuntimeException('The installation encryption key is missing. Restore it from the private backup before continuing.');
            }
            $crypto = Crypto::createKeyFile(Paths::path('config', 'master.key'));
            $pdo = Connection::open(Paths::path('data', 'app.sqlite'));
            (new Migrator())->migrate($pdo, Paths::path('database', 'migrations'));

            $existingUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($existingUsers > 0) {
                throw new RuntimeException('An administrator account already exists; the installer will not replace it.');
            }

            $settingsRepository = new SettingsRepository(Paths::path('config', 'settings.enc'), $crypto);
            $settings = SettingsRepository::defaults();
            $settings['app']['name'] = trim((string) $input['app_name']);
            $settings['app']['timezone'] = trim((string) $input['timezone']);
            $settingsRepository->save($settings);

            $now = gmdate('Y-m-d\TH:i:s\Z');
            $username = trim((string) $input['username']);
            $email = trim((string) $input['email']);
            $passwordHash = $this->passwords->hash((string) $input['password']);

            $pdo->beginTransaction();
            try {
                $insert = $pdo->prepare(
                    'INSERT INTO users (username, email, password_hash, role, status, auth_version, timezone, created_at, updated_at)
                     VALUES (:username, :email, :password_hash, \'super_admin\', \'active\', 1, :timezone, :created_at, :updated_at)'
                );
                $insert->execute([
                    ':username' => $username,
                    ':email' => $email,
                    ':password_hash' => $passwordHash,
                    ':timezone' => trim((string) $input['timezone']),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                $userId = (int) $pdo->lastInsertId();
                (new Seeder())->seedFirstUser($pdo, $userId);
                $audit = new AuditLog($pdo);
                $audit->record($userId, 'installer.completed', 'user', (string) $userId, 'super_admin', $ipAddress, $userAgent);
                $meta = $pdo->prepare('INSERT OR REPLACE INTO app_meta (meta_key, meta_value, updated_at) VALUES (\'installed_at\', :installed_at, :updated_at)');
                $meta->execute([':installed_at' => $now, ':updated_at' => $now]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }

            $marker = "installed\n" . gmdate('c') . "\n";
            $markerFile = Paths::path('config', 'install.lock');
            if (file_put_contents($markerFile, $marker, LOCK_EX) === false) {
                throw new RuntimeException('The installer lock could not be written.');
            }
            @chmod($markerFile, 0600);
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
            @unlink($lockPath);
        }
    }
}
