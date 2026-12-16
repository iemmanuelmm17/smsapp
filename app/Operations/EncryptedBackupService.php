<?php
declare(strict_types=1);

namespace SmsApp\Operations;

use PDO;
use PDOException;
use RuntimeException;
use SmsApp\Support\Crypto;
use Throwable;

/** Authenticated, chunk-encrypted SQLite snapshots; the backup key must be stored separately from the app key. */
final class EncryptedBackupService
{
    private const MAGIC = "SMSAPP-BACKUP-V1\n";
    private const PACKAGE_MAGIC = "SMSAPP-PACKAGE-V1\n";
    private const CHUNK_BYTES = 1_048_576;
    private const MAX_ENTRY_BYTES = 2_147_483_647;
    private const MAX_PACKAGE_BYTES = 2_149_000_000;
    private const EXPECTED_ENTRIES = [
        'manifest.json',
        'data/app.sqlite',
        'config/settings.enc',
        'config/master.key',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $databasePath,
        private readonly string $settingsPath,
        private readonly string $masterKeyPath,
        private readonly string $backupDirectory
    ) {
    }

    /** @return array{path:string,filename:string,bytes:int,created_at:string} */
    public function create(string $backupKey): array
    {
        $this->validateKey($backupKey);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new RuntimeException('An SQLite connection is required for a backup.');
        }
        $this->ensureDirectory($this->backupDirectory);
        foreach ([$this->databasePath, $this->settingsPath, $this->masterKeyPath] as $requiredPath) {
            if (!is_file($requiredPath) || !is_readable($requiredPath)) {
                throw new RuntimeException('A required private backup input is unavailable.');
            }
        }

        $appKey = file_get_contents($this->masterKeyPath);
        $settingsBytes = file_get_contents($this->settingsPath);
        if (!is_string($appKey) || strlen($appKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || !is_string($settingsBytes)) {
            throw new RuntimeException('The private backup configuration is invalid.');
        }
        $settingsJson = (new Crypto($appKey))->decrypt($settingsBytes);
        if (!is_array(json_decode($settingsJson, true))) {
            throw new RuntimeException('The encrypted settings could not be validated.');
        }

        $token = bin2hex(random_bytes(8));
        $snapshotPath = $this->backupDirectory . DIRECTORY_SEPARATOR . '.snapshot-' . $token . '.sqlite';
        $packagePath = $this->backupDirectory . DIRECTORY_SEPARATOR . '.package-' . $token . '.tmp';
        $encryptedTempPath = $this->backupDirectory . DIRECTORY_SEPARATOR . '.encrypted-' . $token . '.tmp';
        $createdAt = gmdate('Y-m-d\TH:i:s\Z');

        try {
            $this->vacuumInto($snapshotPath);
            @chmod($snapshotPath, 0600);
            $this->assertDatabase($snapshotPath);
            $databaseHash = hash_file('sha256', $snapshotPath);
            if (!is_string($databaseHash)) {
                throw new RuntimeException('The SQLite snapshot checksum could not be generated.');
            }
            $manifest = [
                'format' => 'smsapp-backup-v1',
                'created_at' => $createdAt,
                'database_sha256' => $databaseHash,
                'settings_sha256' => hash('sha256', $settingsBytes),
                'master_key_sha256' => hash('sha256', $appKey),
            ];
            $this->createPackage($packagePath, $snapshotPath, $settingsBytes, $appKey, $manifest);
            @chmod($packagePath, 0600);
            $this->encryptFile($packagePath, $encryptedTempPath, $backupKey);
            @chmod($encryptedTempPath, 0600);
            $verified = $this->verifyPackageFile($encryptedTempPath, $backupKey);
            if (($verified['created_at'] ?? '') !== $createdAt) {
                throw new RuntimeException('The encrypted backup did not pass verification.');
            }

            $filename = 'smsapp-backup-' . gmdate('Ymd\THis\Z') . '-' . $token . '.sbak';
            $finalPath = $this->backupDirectory . DIRECTORY_SEPARATOR . $filename;
            if (file_exists($finalPath) || !@rename($encryptedTempPath, $finalPath)) {
                throw new RuntimeException('The encrypted backup could not be published.');
            }
            @chmod($finalPath, 0600);
            $size = filesize($finalPath);
            if (!is_int($size)) {
                @unlink($finalPath);
                throw new RuntimeException('The encrypted backup size could not be verified.');
            }
            return ['path' => $finalPath, 'filename' => $filename, 'bytes' => $size, 'created_at' => $createdAt];
        } finally {
            @unlink($snapshotPath);
            @unlink($packagePath);
            @unlink($encryptedTempPath);
        }
    }

    /** Verify authentication, bundle membership, settings decryption, SQLite integrity, and foreign keys. */
    public function verify(string $backupPath, string $backupKey): array
    {
        $this->validateKey($backupKey);
        if (!is_file($backupPath) || !is_readable($backupPath)) {
            throw new RuntimeException('The encrypted backup could not be read.');
        }
        $this->ensureDirectory($this->backupDirectory);
        return $this->verifyPackageFile($backupPath, $backupKey);
    }

    /**
     * Restore verified files into a new, private directory without overwriting an existing installation.
     * The caller should stop Apache before moving these files into the application.
     *
     * @return array{path:string,format:string,created_at:string,database_integrity:string,foreign_key_errors:int,migrations:int}
     */
    public function restoreTo(string $backupPath, string $backupKey, string $destinationDirectory): array
    {
        $this->validateKey($backupKey);
        if (!is_file($backupPath) || !is_readable($backupPath) || is_link($backupPath)) {
            throw new RuntimeException('The encrypted backup could not be read.');
        }
        $parent = realpath(dirname($destinationDirectory));
        $leaf = basename($destinationDirectory);
        if ($parent === false || !is_dir($parent) || $leaf === '' || $leaf === '.' || $leaf === '..') {
            throw new RuntimeException('The restore parent directory must already exist.');
        }
        $target = $parent . DIRECTORY_SEPARATOR . $leaf;
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('The restore destination already exists; it will not be overwritten.');
        }
        $stage = $parent . DIRECTORY_SEPARATOR . '.smsapp-restore-' . bin2hex(random_bytes(8));
        if (!@mkdir($stage, 0700)) {
            throw new RuntimeException('A private restore staging directory could not be created.');
        }
        @chmod($stage, 0700);
        $packagePath = $stage . DIRECTORY_SEPARATOR . '.restore-package.tmp';
        $databasePath = $stage . DIRECTORY_SEPARATOR . 'app.sqlite';
        try {
            $this->decryptFile($backupPath, $packagePath, $backupKey);
            @chmod($packagePath, 0600);
            $bundle = $this->readPackage($packagePath, $databasePath);
            $metadata = $this->validateBundle($bundle, $databasePath);
            $this->writePrivateFile($stage . DIRECTORY_SEPARATOR . 'settings.enc', $bundle['config/settings.enc']);
            $this->writePrivateFile($stage . DIRECTORY_SEPARATOR . 'master.key', $bundle['config/master.key']);
            $this->writePrivateFile($stage . DIRECTORY_SEPARATOR . 'manifest.json', $bundle['manifest.json']);
            @unlink($packagePath);
            if (file_exists($target) || is_link($target) || !@rename($stage, $target)) {
                throw new RuntimeException('The verified restore could not be published.');
            }
            @chmod($target, 0700);
            return ['path' => $target] + $metadata;
        } finally {
            if (is_dir($stage)) {
                foreach (['.restore-package.tmp', 'app.sqlite', 'settings.enc', 'master.key', 'manifest.json'] as $name) {
                    @unlink($stage . DIRECTORY_SEPARATOR . $name);
                }
                @rmdir($stage);
            }
        }
    }

    private function validateKey(string $backupKey): void
    {
        if (strlen($backupKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The external backup key must contain exactly 32 bytes.');
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('Private backup storage must not be a symbolic link.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private backup storage is unavailable.');
        }
        @chmod($directory, 0700);
    }

    private function vacuumInto(string $snapshotPath): void
    {
        if (file_exists($snapshotPath) || is_link($snapshotPath)) {
            throw new RuntimeException('A private backup temporary file already exists.');
        }
        $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($snapshotPath));
        if (!is_file($snapshotPath) || !is_int(filesize($snapshotPath)) || filesize($snapshotPath) < 1) {
            throw new RuntimeException('A consistent SQLite snapshot could not be created.');
        }
    }

    private function createPackage(string $packagePath, string $databaseSnapshot, string $settingsBytes, string $appKey, array $manifest): void
    {
        $manifestBytes = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $output = @fopen($packagePath, 'xb');
        if (!is_resource($output)) {
            throw new RuntimeException('The private backup bundle could not be opened.');
        }
        @chmod($packagePath, 0600);
        try {
            $this->writeAll($output, self::PACKAGE_MAGIC . pack('N', count(self::EXPECTED_ENTRIES)));
            $this->writePackageBytes($output, 'manifest.json', $manifestBytes);
            $this->writePackageFile($output, 'data/app.sqlite', $databaseSnapshot);
            $this->writePackageBytes($output, 'config/settings.enc', $settingsBytes);
            $this->writePackageBytes($output, 'config/master.key', $appKey);
            if (!fflush($output)) {
                throw new RuntimeException('The private backup bundle could not be flushed.');
            }
        } finally {
            fclose($output);
        }
        $size = filesize($packagePath);
        if (!is_int($size) || $size < 1 || $size > self::MAX_PACKAGE_BYTES) {
            throw new RuntimeException('The private backup bundle exceeds its allowed size.');
        }
    }

    /** @param resource $output */
    private function writePackageBytes($output, string $name, string $bytes): void
    {
        $this->writePackageHeader($output, $name, strlen($bytes));
        $this->writeAll($output, $bytes);
    }

    /** @param resource $output */
    private function writePackageFile($output, string $name, string $path): void
    {
        $size = filesize($path);
        $input = @fopen($path, 'rb');
        if (!is_int($size) || $size < 1 || $size > self::MAX_ENTRY_BYTES || !is_resource($input)) {
            if (is_resource($input)) {
                fclose($input);
            }
            throw new RuntimeException('A required backup bundle file is outside the allowed size.');
        }
        $this->writePackageHeader($output, $name, $size);
        try {
            $copied = stream_copy_to_stream($input, $output, $size + 1);
            if (!is_int($copied) || $copied !== $size) {
                throw new RuntimeException('A required backup bundle file could not be copied.');
            }
        } finally {
            fclose($input);
        }
    }

    /** @param resource $output */
    private function writePackageHeader($output, string $name, int $size): void
    {
        if ($name === '' || strlen($name) > 128 || $size < 0 || $size > self::MAX_ENTRY_BYTES) {
            throw new RuntimeException('A backup bundle entry is invalid.');
        }
        $this->writeAll($output, pack('N', strlen($name)) . pack('N2', 0, $size) . $name);
    }

    private function encryptFile(string $sourcePath, string $destinationPath, string $backupKey): void
    {
        $source = @fopen($sourcePath, 'rb');
        $destination = @fopen($destinationPath, 'xb');
        if (!is_resource($source) || !is_resource($destination)) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }
            throw new RuntimeException('The encrypted backup could not be written.');
        }
        @chmod($destinationPath, 0600);
        try {
            $this->writeAll($destination, self::MAGIC);
            $index = 0;
            while (!feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);
                if (!is_string($chunk)) {
                    throw new RuntimeException('The backup bundle could not be read.');
                }
                if ($chunk === '' && feof($source)) {
                    break;
                }
                $payload = "\x00" . pack('N', $index) . $chunk;
                $this->writeEncryptedRecord($destination, $payload, $backupKey);
                $index++;
            }
            $this->writeEncryptedRecord($destination, "\x01" . pack('N', $index), $backupKey);
            if (!fflush($destination)) {
                throw new RuntimeException('The encrypted backup could not be flushed.');
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }

    /** @param resource $destination */
    private function writeEncryptedRecord($destination, string $payload, string $backupKey): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($payload, $nonce, $backupKey);
        $this->writeAll($destination, pack('N', strlen($ciphertext)) . $nonce . $ciphertext);
    }

    private function verifyPackageFile(string $encryptedPath, string $backupKey): array
    {
        $token = bin2hex(random_bytes(8));
        $packagePath = $this->backupDirectory . DIRECTORY_SEPARATOR . '.verify-' . $token . '.tmp';
        $databasePath = $this->backupDirectory . DIRECTORY_SEPARATOR . '.verify-' . $token . '.sqlite';
        try {
            $this->decryptFile($encryptedPath, $packagePath, $backupKey);
            @chmod($packagePath, 0600);
            $bundle = $this->readPackage($packagePath, $databasePath);
            return $this->validateBundle($bundle, $databasePath);
        } finally {
            @unlink($packagePath);
            @unlink($databasePath);
        }
    }

    /** @param array<string,string> $bundle @return array{format:string,created_at:string,database_integrity:string,foreign_key_errors:int,migrations:int} */
    private function validateBundle(array $bundle, string $databasePath): array
    {
        $manifest = json_decode($bundle['manifest.json'] ?? '', true);
        $settingsBytes = $bundle['config/settings.enc'] ?? '';
        $appKey = $bundle['config/master.key'] ?? '';
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'smsapp-backup-v1'
            || !is_string($manifest['created_at'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $manifest['created_at']) !== 1) {
            throw new RuntimeException('The backup manifest is invalid.');
        }
        if (strlen($settingsBytes) > 1_048_576 || strlen($appKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The backup configuration files are invalid.');
        }
        $settingsJson = (new Crypto($appKey))->decrypt($settingsBytes);
        if (!is_array(json_decode($settingsJson, true))) {
            throw new RuntimeException('The saved settings in this backup are invalid.');
        }
        foreach (['database_sha256', 'settings_sha256', 'master_key_sha256'] as $field) {
            if (!is_string($manifest[$field] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $manifest[$field]) !== 1) {
                throw new RuntimeException('The backup manifest checksum is invalid.');
            }
        }
        $databaseHash = hash_file('sha256', $databasePath);
        if (!is_string($databaseHash)
            || !hash_equals($manifest['database_sha256'], $databaseHash)
            || !hash_equals($manifest['settings_sha256'], hash('sha256', $settingsBytes))
            || !hash_equals($manifest['master_key_sha256'], hash('sha256', $appKey))) {
            throw new RuntimeException('The backup bundle checksum verification failed.');
        }
        $this->assertDatabase($databasePath);
        return [
            'format' => 'smsapp-backup-v1',
            'created_at' => (string) $manifest['created_at'],
            'database_integrity' => 'ok',
            'foreign_key_errors' => 0,
            'migrations' => $this->migrationCount($databasePath),
        ];
    }

    /** @param resource $input */
    private function writePrivateFile(string $path, string $bytes): void
    {
        $output = @fopen($path, 'xb');
        if (!is_resource($output)) {
            throw new RuntimeException('The verified restore files could not be written.');
        }
        @chmod($path, 0600);
        try {
            $this->writeAll($output, $bytes);
            if (!fflush($output)) {
                throw new RuntimeException('The verified restore files could not be flushed.');
            }
        } finally {
            fclose($output);
        }
    }

    /** @return array<string,string> */
    private function readPackage(string $packagePath, string $databasePath): array
    {
        $input = @fopen($packagePath, 'rb');
        if (!is_resource($input)) {
            throw new RuntimeException('The private backup bundle could not be opened.');
        }
        @chmod($packagePath, 0600);
        $entries = [];
        try {
            if ($this->readExact($input, strlen(self::PACKAGE_MAGIC)) !== self::PACKAGE_MAGIC) {
                throw new RuntimeException('The backup bundle format is not recognized.');
            }
            $entryCount = (int) (unpack('Ncount', $this->readExact($input, 4))['count'] ?? 0);
            if ($entryCount !== count(self::EXPECTED_ENTRIES)) {
                throw new RuntimeException('The backup bundle is incomplete or invalid.');
            }
            $bytesRead = strlen(self::PACKAGE_MAGIC) + 4;
            foreach (self::EXPECTED_ENTRIES as $expectedName) {
                $nameLength = (int) (unpack('Nlength', $this->readExact($input, 4))['length'] ?? 0);
                $sizeParts = unpack('Nhigh/Nlow', $this->readExact($input, 8));
                $high = (int) ($sizeParts['high'] ?? -1);
                $size = (int) ($sizeParts['low'] ?? -1);
                if ($nameLength < 1 || $nameLength > 128 || $high !== 0 || $size < 1 || $size > self::MAX_ENTRY_BYTES) {
                    throw new RuntimeException('The backup bundle contains an invalid entry header.');
                }
                $name = $this->readExact($input, $nameLength);
                $bytesRead += 12 + $nameLength + $size;
                if ($name !== $expectedName || $bytesRead > self::MAX_PACKAGE_BYTES) {
                    throw new RuntimeException('The backup bundle contains an unexpected entry.');
                }
                if ($name === 'data/app.sqlite') {
                    $this->copyExactToFile($input, $databasePath, $size);
                    continue;
                }
                if ($size > 1_048_576) {
                    throw new RuntimeException('The backup configuration entry exceeds its allowed size.');
                }
                $entries[$name] = $this->readExact($input, $size);
            }
            if (fread($input, 1) !== '' || !feof($input)) {
                throw new RuntimeException('The backup bundle has trailing or unreadable data.');
            }
        } finally {
            fclose($input);
        }
        return $entries;
    }

    /** @param resource $input */
    private function copyExactToFile($input, string $destinationPath, int $length): void
    {
        if (file_exists($destinationPath) || is_link($destinationPath)) {
            throw new RuntimeException('A private backup verification file already exists.');
        }
        $output = @fopen($destinationPath, 'xb');
        if (!is_resource($output)) {
            throw new RuntimeException('The SQLite snapshot could not be extracted for verification.');
        }
        @chmod($destinationPath, 0600);
        try {
            $remaining = $length;
            while ($remaining > 0) {
                $chunk = $this->readExact($input, min(self::CHUNK_BYTES, $remaining));
                $this->writeAll($output, $chunk);
                $remaining -= strlen($chunk);
            }
            if (!fflush($output)) {
                throw new RuntimeException('The SQLite snapshot could not be verified.');
            }
        } finally {
            fclose($output);
        }
    }

    /** @param resource $stream */
    private function readExact($stream, int $length): string
    {
        $result = '';
        while (strlen($result) < $length) {
            $chunk = fread($stream, $length - strlen($result));
            if (!is_string($chunk) || $chunk === '') {
                throw new RuntimeException('The encrypted backup is truncated.');
            }
            $result .= $chunk;
        }
        return $result;
    }

    /** @param resource $stream */
    private function writeAll($stream, string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($stream, substr($bytes, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('The encrypted backup could not be written.');
            }
            $offset += $written;
        }
    }

    private function decryptFile(string $sourcePath, string $destinationPath, string $backupKey): void
    {
        $source = @fopen($sourcePath, 'rb');
        $destination = @fopen($destinationPath, 'xb');
        if (!is_resource($source) || !is_resource($destination)) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }
            throw new RuntimeException('The encrypted backup could not be opened.');
        }
        @chmod($destinationPath, 0600);
        try {
            if ($this->readExact($source, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('The encrypted backup format is not recognized.');
            }
            $expectedIndex = 0;
            $sawFinal = false;
            $outputBytes = 0;
            while (!$sawFinal) {
                $lengthBytes = fread($source, 4);
                if (!is_string($lengthBytes) || strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('The encrypted backup is truncated.');
                }
                $length = (int) (unpack('Nlength', $lengthBytes)['length'] ?? 0);
                if ($length < SODIUM_CRYPTO_SECRETBOX_MACBYTES + 5
                    || $length > self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES + 5) {
                    throw new RuntimeException('The encrypted backup contains an invalid frame.');
                }
                $nonce = $this->readExact($source, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $ciphertext = $this->readExact($source, $length);
                $payload = sodium_crypto_secretbox_open($ciphertext, $nonce, $backupKey);
                if (!is_string($payload) || strlen($payload) < 5) {
                    throw new RuntimeException('The encrypted backup authentication failed.');
                }
                $tag = $payload[0];
                $index = (int) (unpack('Nindex', substr($payload, 1, 4))['index'] ?? -1);
                if ($index !== $expectedIndex) {
                    throw new RuntimeException('The encrypted backup frame sequence is invalid.');
                }
                if ($tag === "\x00") {
                    $chunk = substr($payload, 5);
                    if ($chunk === '' || strlen($chunk) > self::CHUNK_BYTES) {
                        throw new RuntimeException('The encrypted backup contains an invalid data frame.');
                    }
                    $outputBytes += strlen($chunk);
                    if ($outputBytes > self::MAX_PACKAGE_BYTES) {
                        throw new RuntimeException('The encrypted backup exceeds its allowed size.');
                    }
                    $this->writeAll($destination, $chunk);
                    $expectedIndex++;
                } elseif ($tag === "\x01" && strlen($payload) === 5) {
                    $sawFinal = true;
                } else {
                    throw new RuntimeException('The encrypted backup contains an invalid final frame.');
                }
            }
            if (fread($source, 1) !== '' || !feof($source) || !fflush($destination)) {
                throw new RuntimeException('The encrypted backup has trailing or unreadable data.');
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }

    /** @param resource $input */
    private function assertDatabase(string $path): void
    {
        try {
            $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $check->exec('PRAGMA foreign_keys = ON');
            $integrity = $check->query('PRAGMA integrity_check')->fetchColumn();
            if ($integrity !== 'ok') {
                throw new RuntimeException('The SQLite snapshot failed its integrity check.');
            }
            if ($check->query('PRAGMA foreign_key_check')->fetch(PDO::FETCH_ASSOC) !== false) {
                throw new RuntimeException('The SQLite snapshot contains a foreign-key violation.');
            }
        } catch (PDOException $exception) {
            throw new RuntimeException('The SQLite snapshot could not be validated.', 0, $exception);
        }
    }

    private function migrationCount(string $path): int
    {
        $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $count = $check->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'")->fetchColumn();
        if ((int) $count !== 1) {
            throw new RuntimeException('The backup database is missing its migration ledger.');
        }
        return (int) $check->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    }
}
