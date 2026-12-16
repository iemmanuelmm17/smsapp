<?php
declare(strict_types=1);

use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$output = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--output=(.+)$/D', $argument, $matches) === 1) {
        $output = $matches[1];
    } else {
        fwrite(STDERR, "Usage: php cli/backup-keygen.php --output=<path-outside-app-root>\n");
        exit(2);
    }
}
if (!is_string($output) || trim($output) === '') {
    fwrite(STDERR, "Usage: php cli/backup-keygen.php --output=<path-outside-app-root>\n");
    exit(2);
}

$directory = realpath(dirname($output));
if ($directory === false || !is_dir($directory)) {
    fwrite(STDERR, "The backup-key directory must already exist.\n");
    exit(2);
}
$root = realpath(Paths::root());
$normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/');
$normalizedRoot = rtrim(str_replace('\\', '/', (string) $root), '/');
if ($root === false || strncasecmp($normalizedDirectory, $normalizedRoot, strlen($normalizedRoot)) === 0) {
    fwrite(STDERR, "Keep the external backup key outside the application directory.\n");
    exit(2);
}
$destination = $directory . DIRECTORY_SEPARATOR . basename($output);
if (file_exists($destination) || is_link($destination)) {
    fwrite(STDERR, "The backup-key file already exists; it will not be overwritten.\n");
    exit(2);
}
$key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$handle = @fopen($destination, 'xb');
if (!is_resource($handle)) {
    sodium_memzero($key);
    fwrite(STDERR, "The external backup key could not be written without replacing an existing file.\n");
    exit(1);
}
@chmod($destination, 0600);
$offset = 0;
while ($offset < strlen($key)) {
    $written = fwrite($handle, substr($key, $offset));
    if (!is_int($written) || $written < 1) {
        break;
    }
    $offset += $written;
}
$flushed = fflush($handle);
fclose($handle);
sodium_memzero($key);
if ($offset !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || !$flushed) {
    @unlink($destination);
    fwrite(STDERR, "The external backup key could not be written.\n");
    exit(1);
}
@chmod($destination, 0600);
fwrite(STDOUT, "Created a 32-byte external backup key. Protect it with restrictive filesystem permissions and store a separate recovery copy.\n");
