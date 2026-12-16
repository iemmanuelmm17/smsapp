<?php
declare(strict_types=1);

use SmsApp\Database\Connection;
use SmsApp\Operations\EncryptedBackupService;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$verifyName = null;
$restoreName = null;
$restoreDirectoryInput = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--verify=([A-Za-z0-9._-]{1,180}\\.sbak)$/D', $argument, $matches) === 1 && $verifyName === null && $restoreName === null) {
        $verifyName = $matches[1];
    } elseif (preg_match('/^--restore=([A-Za-z0-9._-]{1,180}\\.sbak)$/D', $argument, $matches) === 1 && $verifyName === null && $restoreName === null) {
        $restoreName = $matches[1];
    } elseif (preg_match('/^--output-dir=(.+)$/D', $argument, $matches) === 1 && $restoreDirectoryInput === null) {
        $restoreDirectoryInput = $matches[1];
    } else {
        fwrite(STDERR, "Usage: php cli/backup.php [--verify=<filename.sbak>] | [--restore=<filename.sbak> --output-dir=<new-directory-outside-app-root>]\n");
        exit(2);
    }
}
if (($restoreName === null && $restoreDirectoryInput !== null) || ($restoreName !== null && $restoreDirectoryInput === null)) {
    fwrite(STDERR, "Restore requires both --restore and --output-dir; the output directory must not already exist.\n");
    exit(2);
}

$keyPathRaw = getenv('SMSAPP_BACKUP_KEY_FILE');
$keyPath = is_string($keyPathRaw) ? realpath($keyPathRaw) : false;
$root = realpath(Paths::root());
if ($keyPath === false || !is_file($keyPath) || !is_readable($keyPath) || $root === false) {
    fwrite(STDERR, "Set SMSAPP_BACKUP_KEY_FILE to a readable 32-byte key stored outside the application directory.\n");
    exit(2);
}
$normalizedKeyPath = str_replace('\\', '/', $keyPath);
$normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
if (strncasecmp($normalizedKeyPath, $normalizedRoot . '/', strlen($normalizedRoot) + 1) === 0
    || strcasecmp($normalizedKeyPath, $normalizedRoot) === 0) {
    fwrite(STDERR, "The external backup key must be stored outside the application directory.\n");
    exit(2);
}
$backupKey = file_get_contents($keyPath);
if (!is_string($backupKey) || strlen($backupKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
    fwrite(STDERR, "The external backup key must contain exactly 32 bytes.\n");
    exit(2);
}

try {
    $databasePath = Paths::path('data', 'app.sqlite');
    $pdo = Connection::open($databasePath);
    $service = new EncryptedBackupService(
        $pdo,
        $databasePath,
        Paths::path('config', 'settings.enc'),
        Paths::path('config', 'master.key'),
        Paths::path('storage', 'backups')
    );
    if (is_string($verifyName)) {
        $verified = $service->verify(Paths::path('storage', 'backups', $verifyName), $backupKey);
        printf(
            "Backup verified: %s; SQLite integrity=%s; foreign-key errors=%d; migrations=%d.\n",
            $verifyName,
            $verified['database_integrity'],
            $verified['foreign_key_errors'],
            $verified['migrations']
        );
    } elseif (is_string($restoreName) && is_string($restoreDirectoryInput)) {
        $parent = realpath(dirname($restoreDirectoryInput));
        $leaf = basename($restoreDirectoryInput);
        if ($parent === false || !is_dir($parent) || $leaf === '' || $leaf === '.' || $leaf === '..') {
            throw new RuntimeException('The restore parent directory must already exist.');
        }
        $restoreTarget = $parent . DIRECTORY_SEPARATOR . $leaf;
        $normalizedTarget = str_replace('\\', '/', $restoreTarget);
        if (strncasecmp($normalizedTarget, $normalizedRoot . '/', strlen($normalizedRoot) + 1) === 0
            || strcasecmp($normalizedTarget, $normalizedRoot) === 0) {
            throw new RuntimeException('The extracted restore files must be outside the application directory.');
        }
        $restored = $service->restoreTo(Paths::path('storage', 'backups', $restoreName), $backupKey, $restoreTarget);
        printf(
            "Verified restore set created at %s (SQLite integrity=%s; foreign-key errors=%d; migrations=%d). Stop Apache before manually moving the three private files into the application.\n",
            $restored['path'],
            $restored['database_integrity'],
            $restored['foreign_key_errors'],
            $restored['migrations']
        );
    } else {
        $created = $service->create($backupKey);
        printf("Encrypted backup created: %s (%d bytes); creation verified.\n", $created['filename'], $created['bytes']);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, "The backup operation failed. Review XAMPP storage permissions and the private application log.\n");
    exit(1);
} finally {
    sodium_memzero($backupKey);
}
