<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use SmsApp\Support\Paths;
use Throwable;

final class MediaStorage
{
    private const MAX_UPLOAD_BYTES = 10_485_760;
    private const MAX_COMPRESSED_BYTES = 5_000_000;
    private const MAX_PIXELS = 16_000_000;
    private const MAX_DIMENSION = 16_000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string, mixed> $upload @return array<string, mixed>|null */
    public function storeUploaded(int $ownerId, array $upload): ?array
    {
        $error = filter_var($upload['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpException(422, 'image_upload_failed', 'The image could not be uploaded. Check the file size and try again.');
        }
        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === ''
            || (PHP_SAPI !== 'cli' && !is_uploaded_file($temporaryPath))
            || (PHP_SAPI === 'cli' && !is_file($temporaryPath))) {
            throw new HttpException(422, 'invalid_image_upload', 'Choose a valid image file and try again.');
        }
        $size = filesize($temporaryPath);
        if (!is_int($size) || $size < 1 || $size > self::MAX_UPLOAD_BYTES) {
            throw new HttpException(422, 'image_size_invalid', 'Images must be smaller than 10 MiB.');
        }
        $bytes = file_get_contents($temporaryPath);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new HttpException(422, 'image_upload_failed', 'The image could not be read. Choose it again and retry.');
        }
        return $this->storeImageBytes($ownerId, $bytes, is_string($upload['name'] ?? null) ? $upload['name'] : 'image');
    }

    /** @return array<string, mixed> */
    public function storeProviderImage(int $ownerId, string $bytes): array
    {
        if ($ownerId < 1 || $bytes === '' || strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            throw new HttpException(422, 'provider_image_invalid', 'The provider image is outside the accepted size limits.');
        }
        return $this->storeImageBytes($ownerId, $bytes, 'MMS image.jpg');
    }

    /** @return array<string, mixed> */
    private function storeImageBytes(int $ownerId, string $bytes, string $filename): array
    {
        if ($ownerId < 1 || $bytes === '' || strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            throw new HttpException(422, 'image_size_invalid', 'Images must be smaller than 10 MiB.');
        }
        foreach (['getimagesizefromstring', 'imagecreatefromstring', 'imagecreatetruecolor', 'imagecolorallocate', 'imagefilledrectangle', 'imagecopyresampled', 'imagejpeg'] as $function) {
            if (!function_exists($function)) {
                throw new HttpException(503, 'image_processing_unavailable', 'Image uploads are unavailable until the PHP GD extension is enabled with JPEG support.');
            }
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (!is_array($imageInfo) || !isset($imageInfo[0], $imageInfo[1], $imageInfo['mime'])) {
            throw new HttpException(422, 'invalid_image', 'The selected file is not a supported image.');
        }
        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        $mime = (string) $imageInfo['mime'];
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || $width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION
            || $width * $height > self::MAX_PIXELS) {
            throw new HttpException(422, 'invalid_image', 'Use a JPEG, PNG, or WebP image with dimensions no larger than 16,000 by 16,000 pixels.');
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new HttpException(422, 'invalid_image', 'The selected image could not be decoded.');
        }
        try {
            $compressed = null;
            $compressedWidth = 0;
            $compressedHeight = 0;
            foreach ([1600, 1400, 1200] as $maxEdge) {
                $scale = min(1.0, $maxEdge / max($width, $height));
                $compressedWidth = max(1, (int) round($width * $scale));
                $compressedHeight = max(1, (int) round($height * $scale));
                $canvas = imagecreatetruecolor($compressedWidth, $compressedHeight);
                if ($canvas === false) {
                    throw new HttpException(503, 'image_processing_failed', 'The image could not be compressed on this server.');
                }
                $white = imagecolorallocate($canvas, 255, 255, 255);
                imagefilledrectangle($canvas, 0, 0, $compressedWidth, $compressedHeight, $white);
                if (!imagecopyresampled($canvas, $source, 0, 0, 0, 0, $compressedWidth, $compressedHeight, $width, $height)) {
                    unset($canvas);
                    throw new HttpException(422, 'image_processing_failed', 'The image could not be compressed.');
                }
                foreach ([82, 74, 66, 58] as $quality) {
                    ob_start();
                    $encodedOk = imagejpeg($canvas, null, $quality);
                    $encoded = ob_get_clean();
                    if ($encodedOk && is_string($encoded)) {
                        $compressed = $encoded;
                        if (strlen($encoded) <= self::MAX_COMPRESSED_BYTES) {
                            break;
                        }
                    }
                }
                $withinLimit = is_string($compressed) && strlen($compressed) <= self::MAX_COMPRESSED_BYTES;
                unset($canvas);
                if ($withinLimit) {
                    break;
                }
            }
            if (!is_string($compressed) || strlen($compressed) > self::MAX_COMPRESSED_BYTES) {
                throw new HttpException(422, 'image_too_large_after_compression', 'The image is still too large after compression. Choose a smaller image.');
            }
        } finally {
            unset($source);
        }

        $thumbnail = $this->thumbnailBytes($compressed, $compressedWidth, $compressedHeight);
        $ownerDirectory = Paths::path('storage', 'media', (string) $ownerId);
        if (!is_dir($ownerDirectory) && !mkdir($ownerDirectory, 0700, true) && !is_dir($ownerDirectory)) {
            throw new HttpException(500, 'media_storage_unavailable', 'Private image storage is unavailable.');
        }
        @chmod($ownerDirectory, 0700);
        $token = bin2hex(random_bytes(16));
        $sourceExtension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $relativePrefix = 'storage/media/' . $ownerId . '/' . $token;
        $relativeOriginal = $relativePrefix . '-original.' . $sourceExtension;
        $relativeCompressed = $relativePrefix . '-compressed.jpg';
        $relativeThumbnail = $relativePrefix . '-thumb.jpg';
        $originalPath = Paths::path(...explode('/', $relativeOriginal));
        $compressedPath = Paths::path(...explode('/', $relativeCompressed));
        $thumbnailPath = Paths::path(...explode('/', $relativeThumbnail));

        try {
            $this->writePrivateFile($originalPath, $bytes);
            $this->writePrivateFile($compressedPath, $compressed);
            $this->writePrivateFile($thumbnailPath, $thumbnail);
            $originalName = $this->safeOriginalName($filename);
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $insert = $this->pdo->prepare(
                'INSERT INTO media (owner_user_id, original_name, mime_type, extension, original_path, compressed_path,
                    thumbnail_path, original_size, compressed_size, width, height, sha256, created_at)
                 VALUES (:owner_user_id, :original_name, \'image/jpeg\', \'jpg\', :original_path, :compressed_path,
                    :thumbnail_path, :original_size, :compressed_size, :width, :height, :sha256, :created_at)'
            );
            $insert->execute([
                ':owner_user_id' => $ownerId,
                ':original_name' => $originalName !== '' ? $originalName : 'image',
                ':original_path' => $relativeOriginal,
                ':compressed_path' => $relativeCompressed,
                ':thumbnail_path' => $relativeThumbnail,
                ':original_size' => strlen($bytes),
                ':compressed_size' => strlen($compressed),
                ':width' => $compressedWidth,
                ':height' => $compressedHeight,
                ':sha256' => hash('sha256', $compressed),
                ':created_at' => $now,
            ]);
        } catch (Throwable $exception) {
            @unlink($originalPath);
            @unlink($compressedPath);
            @unlink($thumbnailPath);
            throw $exception;
        }

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'original_name' => $originalName !== '' ? $originalName : 'image',
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'compressed_size' => strlen($compressed),
            'width' => $compressedWidth,
            'height' => $compressedHeight,
        ];
    }

    /** @return array{mime_type: string, bytes: string}|null */
    public function preview(int $ownerId, int $mediaId): ?array
    {
        return $this->withVisibleMedia($ownerId, $mediaId, fn (): ?array => $this->readPreview($ownerId, $mediaId));
    }

    /** @return array{mime_type:string,bytes:string}|null */
    private function readPreview(int $ownerId, int $mediaId): ?array
    {
        $statement = $this->pdo->prepare('SELECT thumbnail_path FROM media WHERE id = :id AND owner_user_id = :owner_id LIMIT 1');
        $statement->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        $relativePath = $statement->fetchColumn();
        if (!is_string($relativePath)) {
            return null;
        }
        $path = $this->resolvePrivatePath($relativePath, $ownerId);
        $bytes = $path !== null ? file_get_contents($path) : false;
        if (!is_string($bytes)) {
            return null;
        }
        return ['mime_type' => 'image/jpeg', 'bytes' => $bytes];
    }

    /** @return array{mime_type: string, bytes: string, filename: string}|null */
    public function download(int $ownerId, int $mediaId): ?array
    {
        return $this->withVisibleMedia($ownerId, $mediaId, fn (): ?array => $this->readDownload($ownerId, $mediaId));
    }

    /** @return array{mime_type:string,bytes:string,filename:string}|null */
    private function readDownload(int $ownerId, int $mediaId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT original_name, mime_type, compressed_path, compressed_size FROM media WHERE id = :id AND owner_user_id = :owner_id LIMIT 1'
        );
        $statement->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        $media = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($media) || $media['mime_type'] !== 'image/jpeg' || !is_string($media['compressed_path'])) {
            return null;
        }
        $path = $this->resolvePrivatePath($media['compressed_path'], $ownerId);
        $bytes = $path !== null ? file_get_contents($path) : false;
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_COMPRESSED_BYTES
            || (int) $media['compressed_size'] !== strlen($bytes)) {
            return null;
        }
        $name = basename(str_replace('\\', '/', (string) $media['original_name']));
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? 'image';
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $filename = substr(trim($stem) !== '' ? $stem : 'image', 0, 120) . '.jpg';
        return ['mime_type' => 'image/jpeg', 'bytes' => $bytes, 'filename' => $filename];
    }

    /**
     * Legacy owner-only policy for known message links, not shared access.
     * All known linked messages must be visible and authorized. Unlinked
     * uploads retain legacy owner access: old storage has no trusted provenance
     * to distinguish a draft from media whose links were removed.
     */
    private function withVisibleMedia(int $ownerId, int $mediaId, callable $read): ?array
    {
        if ($ownerId < 1 || $mediaId < 1) return null;
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            $owner = $this->pdo->prepare('SELECT 1 FROM media WHERE id=:id AND owner_user_id=:owner');
            $owner->execute([':id'=>$mediaId, ':owner'=>$ownerId]);
            $allowed = $owner->fetchColumn() !== false;
            if ($allowed) {
                $query = $this->pdo->prepare(
                    'SELECT m.owner_user_id AS message_owner,m.session_id,m.deleted_at,:direct_owner AS link_owner
                     FROM media a LEFT JOIN messages m ON m.id=a.message_id
                     WHERE a.id=:direct_id AND a.message_id IS NOT NULL
                     UNION ALL
                     SELECT m.owner_user_id,m.session_id,m.deleted_at,mm.owner_user_id
                     FROM message_media mm LEFT JOIN messages m ON m.id=mm.message_id
                     WHERE mm.media_id=:link_id LIMIT 101'
                );
                $query->execute([':direct_owner'=>$ownerId, ':direct_id'=>$mediaId, ':link_id'=>$mediaId]);
                $access = new SharedConversationAccess($this->pdo);
                $visible = $this->pdo->prepare('SELECT 1 FROM sessions_cache WHERE owner_user_id=:owner AND session_id=:session AND local_deleted_at IS NULL AND remote_deleted_at IS NULL');
                $count = 0;
                while ($link = $query->fetch(PDO::FETCH_ASSOC)) {
                    if (++$count > 100 || (int) $link['link_owner'] !== $ownerId
                        || (int) $link['message_owner'] !== $ownerId || $link['deleted_at'] !== null
                        || !is_string($link['session_id']) || $link['session_id'] === '') {
                        $allowed = false; break;
                    }
                    $visible->execute([':owner'=>$ownerId, ':session'=>$link['session_id']]);
                    if ($visible->fetchColumn() === false || $access->resolve($ownerId, $ownerId, $link['session_id']) === null) {
                        $allowed = false; break;
                    }
                }
            }
            $result = $allowed ? $read() : null;
            if ($owns) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return array{mime_type: string, bytes: string}|null */
    public function attachmentForSend(int $ownerId, int $mediaId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT mime_type, compressed_path, compressed_size FROM media WHERE id = :id AND owner_user_id = :owner_id LIMIT 1'
        );
        $statement->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        $media = $statement->fetch();
        if (!is_array($media) || $media['mime_type'] !== 'image/jpeg' || !is_string($media['compressed_path'])) {
            return null;
        }
        $path = $this->resolvePrivatePath($media['compressed_path'], $ownerId);
        $bytes = $path !== null ? file_get_contents($path) : false;
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_COMPRESSED_BYTES
            || (int) $media['compressed_size'] !== strlen($bytes)) {
            return null;
        }
        return ['mime_type' => 'image/jpeg', 'bytes' => $bytes];
    }

    public function isAvailablePrivateImage(int $ownerId, int $mediaId): bool
    {
        if ($ownerId < 1 || $mediaId < 1) {
            return false;
        }
        $query = $this->pdo->prepare(
            'SELECT mime_type, compressed_path, compressed_size, thumbnail_path
             FROM media WHERE id = :id AND owner_user_id = :owner_id LIMIT 1'
        );
        $query->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        $media = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($media) || ($media['mime_type'] ?? null) !== 'image/jpeg'
            || !is_string($media['compressed_path'] ?? null) || !is_string($media['thumbnail_path'] ?? null)) {
            return false;
        }

        $compressed = $this->resolvePrivatePath($media['compressed_path'], $ownerId);
        $thumbnail = $this->resolvePrivatePath($media['thumbnail_path'], $ownerId);
        if ($compressed === null || $thumbnail === null || !is_readable($compressed) || !is_readable($thumbnail)) {
            return false;
        }
        $compressedSize = @filesize($compressed);
        $thumbnailSize = @filesize($thumbnail);
        return is_int($compressedSize) && $compressedSize > 0 && $compressedSize <= self::MAX_COMPRESSED_BYTES
            && (int) $media['compressed_size'] === $compressedSize
            && is_int($thumbnailSize) && $thumbnailSize > 0 && $thumbnailSize <= self::MAX_COMPRESSED_BYTES;
    }

    /** @param list<int> $mediaIds */
    public function linkToMessage(int $ownerId, int $messageId, array $mediaIds): int
    {
        if ($ownerId < 1 || $messageId < 1 || $mediaIds === []) {
            return 0;
        }
        $message = $this->pdo->prepare(
            "SELECT 1 FROM messages WHERE id = :message_id AND owner_user_id = :owner_id
                AND direction = 'outbound' LIMIT 1"
        );
        $message->execute([':message_id' => $messageId, ':owner_id' => $ownerId]);
        if ($message->fetchColumn() === false) {
            return 0;
        }

        $insert = $this->pdo->prepare(
            'INSERT OR IGNORE INTO message_media (owner_user_id, message_id, media_id, created_at)
             SELECT :owner_id, :message_id, id, :created_at FROM media
             WHERE id = :media_id AND owner_user_id = :owner_id AND mime_type = \'image/jpeg\'
                AND compressed_path IS NOT NULL'
        );
        $linked = 0;
        $validIds = [];
        foreach ($mediaIds as $candidate) {
            $validId = filter_var($candidate, FILTER_VALIDATE_INT);
            if ($validId !== false && $validId > 0) {
                $validIds[] = (int) $validId;
            }
        }
        foreach (array_values(array_unique($validIds)) as $mediaId) {
            $insert->execute([
                ':owner_id' => $ownerId,
                ':message_id' => $messageId,
                ':media_id' => $mediaId,
                ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $linked += $insert->rowCount();
        }
        return $linked;
    }

    public function hasMessageMedia(int $ownerId, int $messageId): bool
    {
        if ($ownerId < 1 || $messageId < 1) {
            return false;
        }
        $query = $this->pdo->prepare(
            'SELECT EXISTS (
                SELECT 1 FROM message_media
                WHERE owner_user_id = :owner_one AND message_id = :message_one
            ) OR EXISTS (
                SELECT 1 FROM media
                WHERE owner_user_id = :owner_two AND message_id = :message_two
            )'
        );
        $query->execute([
            ':owner_one' => $ownerId,
            ':message_one' => $messageId,
            ':owner_two' => $ownerId,
            ':message_two' => $messageId,
        ]);
        return (int) $query->fetchColumn() === 1;
    }

    public function hasAvailableMessageMedia(int $ownerId, int $messageId): bool
    {
        if ($ownerId < 1 || $messageId < 1) {
            return false;
        }
        $query = $this->pdo->prepare(
            'SELECT id FROM media WHERE owner_user_id = :owner_one AND message_id = :message_one
             UNION
             SELECT media.id FROM message_media
             JOIN media ON media.id = message_media.media_id AND media.owner_user_id = message_media.owner_user_id
             WHERE message_media.owner_user_id = :owner_two AND message_media.message_id = :message_two'
        );
        $query->execute([
            ':owner_one' => $ownerId,
            ':message_one' => $messageId,
            ':owner_two' => $ownerId,
            ':message_two' => $messageId,
        ]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $mediaId) {
            if ($this->isAvailablePrivateImage($ownerId, (int) $mediaId)) {
                return true;
            }
        }
        return false;
    }

    public function linkProviderImageToMessage(int $ownerId, int $messageId, int $mediaId): bool
    {
        if ($ownerId < 1 || $messageId < 1 || $mediaId < 1) {
            return false;
        }
        $insert = $this->pdo->prepare(
            'INSERT OR IGNORE INTO message_media (owner_user_id, message_id, media_id, created_at)
             SELECT :owner_id, message.id, media.id, :created_at
             FROM messages AS message
             JOIN media ON media.id = :media_id AND media.owner_user_id = message.owner_user_id
                AND media.mime_type = \'image/jpeg\' AND media.compressed_path IS NOT NULL
                AND media.thumbnail_path IS NOT NULL AND media.message_id IS NULL
             WHERE message.id = :message_id AND message.owner_user_id = :message_owner_id'
        );
        $insert->execute([
            ':owner_id' => $ownerId,
            ':message_id' => $messageId,
            ':message_owner_id' => $ownerId,
            ':media_id' => $mediaId,
            ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        return $insert->rowCount() === 1;
    }

    public function removeIfUnattached(int $ownerId, int $mediaId): void
    {
        $statement = $this->pdo->prepare('SELECT * FROM media WHERE id = :id AND owner_user_id = :owner_id LIMIT 1');
        $statement->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        $media = $statement->fetch();
        if (!is_array($media) || $media['message_id'] !== null) {
            return;
        }
        $messageReference = $this->pdo->prepare(
            'SELECT 1 FROM message_media WHERE owner_user_id = :owner_id AND media_id = :media_id LIMIT 1'
        );
        $messageReference->execute([':owner_id' => $ownerId, ':media_id' => $mediaId]);
        if ($messageReference->fetchColumn() !== false) {
            return;
        }
        foreach (['scheduled_messages' => 'attachment_ids_json', 'campaigns' => 'attachment_ids_json'] as $table => $column) {
            $references = $this->pdo->prepare('SELECT ' . $column . ' FROM ' . $table . ' WHERE owner_user_id = :owner_id');
            $references->execute([':owner_id' => $ownerId]);
            foreach ($references->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $ids = is_string($json) ? json_decode($json, true) : null;
                if (is_array($ids) && in_array($mediaId, $ids, true)) {
                    return;
                }
            }
        }
        $delete = $this->pdo->prepare('DELETE FROM media WHERE id = :id AND owner_user_id = :owner_id');
        $delete->execute([':id' => $mediaId, ':owner_id' => $ownerId]);
        foreach (['original_path', 'compressed_path', 'thumbnail_path'] as $field) {
            if (is_string($media[$field] ?? null)) {
                $path = $this->resolvePrivatePath($media[$field], $ownerId);
                if ($path !== null) {
                    @unlink($path);
                }
            }
        }
    }

    private function safeOriginalName(string $filename): string
    {
        $name = basename(str_replace(chr(92), '/', $filename));
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? '';
        $name = substr(trim($name), 0, 160);
        return $name !== '' ? $name : 'image';
    }

    private function thumbnailBytes(string $compressed, int $width, int $height): string
    {
        $source = @imagecreatefromstring($compressed);
        if ($source === false) {
            throw new HttpException(422, 'image_processing_failed', 'The image preview could not be generated.');
        }
        $scale = min(1.0, 320 / max($width, $height));
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));
        $thumbnail = imagecreatetruecolor($thumbWidth, $thumbHeight);
        if ($thumbnail === false || !imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height)) {
            unset($source);
            if ($thumbnail !== false) {
                unset($thumbnail);
            }
            throw new HttpException(503, 'image_processing_failed', 'The image preview could not be generated.');
        }
        ob_start();
        $success = imagejpeg($thumbnail, null, 78);
        $bytes = ob_get_clean();
        unset($source);
        unset($thumbnail);
        if (!$success || !is_string($bytes)) {
            throw new HttpException(503, 'image_processing_failed', 'The image preview could not be generated.');
        }
        return $bytes;
    }

    private function writePrivateFile(string $path, string $bytes): void
    {
        if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
            @unlink($path);
            throw new HttpException(500, 'media_storage_failed', 'The image could not be saved to private storage.');
        }
        @chmod($path, 0600);
    }

    private function resolvePrivatePath(string $relativePath, int $ownerId): ?string
    {
        $prefix = 'storage/media/' . $ownerId . '/';
        if (!str_starts_with($relativePath, $prefix)
            || preg_match('~^storage/media/' . preg_quote((string) $ownerId, '~') . '/[a-f0-9]{32}-(?:original|compressed|thumb)\.(?:jpg|png|webp)$~D', $relativePath) !== 1) {
            return null;
        }
        $path = Paths::path(...explode('/', $relativePath));
        return is_file($path) ? $path : null;
    }
}
