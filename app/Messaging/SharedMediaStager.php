<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use RuntimeException;

/**
 * Non-routed file staging experiment. No authorization, DB integration, file
 * cutover or garbage collection. Do not use on production data: source files
 * and links can change independently of SQLite, and power-loss durability,
 * filesystem junctions and platform-specific permissions need further review.
 */
final class SharedMediaStager
{
    public function __construct(private readonly string $sourceRoot, private readonly string $stagingRoot) {}

    /**
     * Caller supplies one trusted legacy media row. Only fixture data is
     * supported until database/file coordination and authorization exist.
     * @param array<string,mixed> $media
     * @return array{media_id:int,files:int}
     */
    public function stage(array $media): array
    {
        $id = filter_var($media['id'] ?? null, FILTER_VALIDATE_INT);
        $owner = filter_var($media['owner_user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1 || $owner === false || $owner < 1) throw new RuntimeException('Invalid media identity.');
        $sourceRoot = realpath($this->sourceRoot);
        $stageRoot = realpath($this->stagingRoot);
        if ($sourceRoot === false || $stageRoot === false || !is_dir($sourceRoot) || !is_dir($stageRoot)
            || is_link($this->sourceRoot) || is_link($this->stagingRoot)) throw new RuntimeException('Private storage roots are unavailable.');
        $assetDirectory = $stageRoot . DIRECTORY_SEPARATOR . $id;
        if (is_link($assetDirectory) || (!is_dir($assetDirectory) && !@mkdir($assetDirectory, 0700) && !is_dir($assetDirectory)) || is_link($assetDirectory)) {
            throw new RuntimeException('Private staging directory is unavailable.');
        }
        @chmod($assetDirectory, 0700);
        $lockPath = $assetDirectory . DIRECTORY_SEPARATOR . '.lock';
        if (is_link($lockPath)) throw new RuntimeException('Invalid staging lock.');
        $lock = @fopen($lockPath, 'c+b');
        if (!is_resource($lock)) throw new RuntimeException('Could not open staging lock.');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock staged media.');
            $spec = [
                'original' => ['original_path','original_size',10_485_760],
                'compressed' => ['compressed_path','compressed_size',5_000_000],
                'thumb' => ['thumbnail_path',null,5_000_000],
            ];
            $files = [];
            foreach ($spec as $kind => [$field, $sizeField, $max]) {
                $relative = $media[$field] ?? null;
                $pattern = '~^storage/media/' . preg_quote((string) $owner, '~') . '/[a-f0-9]{32}-' . $kind . '\\.' . ($kind === 'original' ? '(?:jpg|png|webp)' : 'jpg') . '$~D';
                if (!is_string($relative) || preg_match($pattern, $relative) !== 1) throw new RuntimeException('Invalid private media path.');
                $source = $sourceRoot;
                foreach (explode('/', $relative) as $segment) {
                    $source .= DIRECTORY_SEPARATOR . $segment;
                    if (is_link($source)) throw new RuntimeException('Symbolic link in media path.');
                }
                if (!is_file($source) || !is_readable($source)) throw new RuntimeException('Private media file unavailable.');
                clearstatcache(true, $source);
                $size = @filesize($source);
                if (!is_int($size) || $size < 1 || $size > $max || ($sizeField !== null && (!isset($media[$sizeField]) || (int) $media[$sizeField] !== $size))) {
                    throw new RuntimeException('Private media size mismatch.');
                }
                $digest = @hash_file('sha256', $source);
                if (!is_string($digest)) throw new RuntimeException('Private media cannot be hashed.');
                if ($kind === 'compressed' && (!is_string($media['sha256'] ?? null) || !hash_equals($media['sha256'], $digest))) {
                    throw new RuntimeException('Private media hash mismatch.');
                }
                $extension = pathinfo($relative, PATHINFO_EXTENSION);
                $files[$kind] = ['source'=>$source, 'name'=>$kind . '.' . $extension, 'size'=>$size, 'sha256'=>$digest];
            }
            $public = [];
            foreach ($files as $kind => $info) {
                $this->stageFile($assetDirectory, $info);
                $public[$kind] = ['name'=>$info['name'], 'size'=>$info['size'], 'sha256'=>$info['sha256']];
            }
            $manifest = json_encode(['version'=>1, 'media_id'=>$id, 'files'=>$public], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->stageBytes($assetDirectory, 'manifest.json', $manifest);
            return ['media_id'=>(int) $id, 'files'=>count($files)];
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array{source:string,name:string,size:int,sha256:string} $info */
    private function stageFile(string $directory, array $info): void
    {
        $destination = $directory . DIRECTORY_SEPARATOR . $info['name'];
        if (file_exists($destination) || is_link($destination)) {
            $this->verifyFile($destination, $info['size'], $info['sha256']);
            return;
        }
        $input = @fopen($info['source'], 'rb');
        if (!is_resource($input)) throw new RuntimeException('Private source is unreadable.');
        try {
            $this->writeTemporary($directory, $info['name'], $input, $info['size'], $info['sha256']);
        } finally {
            fclose($input);
        }
    }

    private function stageBytes(string $directory, string $name, string $bytes): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $size = strlen($bytes); $hash = hash('sha256', $bytes);
        if (file_exists($path) || is_link($path)) { $this->verifyFile($path, $size, $hash); return; }
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) throw new RuntimeException('Could not create staging stream.');
        try {
            if (fwrite($stream, $bytes) !== $size || !rewind($stream)) throw new RuntimeException('Could not prepare staging metadata.');
            $this->writeTemporary($directory, $name, $stream, $size, $hash);
        } finally { fclose($stream); }
    }

    /** @param resource $input */
    private function writeTemporary(string $directory, string $name, $input, int $size, string $hash): void
    {
        $destination = $directory . DIRECTORY_SEPARATOR . $name;
        $temporary = $directory . DIRECTORY_SEPARATOR . '.part-' . bin2hex(random_bytes(16));
        $output = @fopen($temporary, 'x+b');
        if (!is_resource($output)) throw new RuntimeException('Could not create private staging file.');
        try {
            @chmod($temporary, 0600);
            $copied = stream_copy_to_stream($input, $output, $size + 1);
            if ($copied !== $size || !fflush($output)) throw new RuntimeException('Incomplete private media copy.');
            if (function_exists('fsync') && !fsync($output)) throw new RuntimeException('Could not flush staged media.');
            fclose($output); $output = null;
            $this->verifyFile($temporary, $size, $hash);
            if (file_exists($destination) || is_link($destination) || !@rename($temporary, $destination)) throw new RuntimeException('Could not publish staged media.');
        } finally {
            if (is_resource($output)) fclose($output);
            @unlink($temporary);
        }
    }

    private function verifyFile(string $path, int $size, string $hash): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || !is_readable($path) || @filesize($path) !== $size) throw new RuntimeException('Existing staged file does not match.');
        $actual = @hash_file('sha256', $path);
        if (!is_string($actual) || !hash_equals($hash, $actual)) throw new RuntimeException('Existing staged file does not match.');
    }
}
