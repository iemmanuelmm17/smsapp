<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/** Read-only aggregate preflight; it does not authorize, copy or serve media. */
final class SharedMediaReadiness
{
    public function __construct(private readonly PDO $pdo, private readonly string $root) {}

    /** @return array<string,int> File issue counters count files, not unique media. */
    public function inspect(): array
    {
        $result = array_fill_keys(['media_rows','referenced_media','unlinked_media','direct_owner_mismatches',
            'linked_owner_mismatches','missing_path_metadata','invalid_paths','symlink_paths','missing_or_unreadable_files',
            'invalid_file_sizes','invalid_hash_metadata','compressed_hash_mismatches'], 0);
        $result['media_rows'] = (int) $this->pdo->query('SELECT COUNT(*) FROM media')->fetchColumn();
        $result['direct_owner_mismatches'] = (int) $this->pdo->query('SELECT COUNT(*) FROM media a LEFT JOIN messages m ON m.id=a.message_id WHERE a.message_id IS NOT NULL AND (m.id IS NULL OR a.owner_user_id<>m.owner_user_id)')->fetchColumn();
        $result['linked_owner_mismatches'] = (int) $this->pdo->query('SELECT COUNT(*) FROM message_media mm LEFT JOIN media a ON a.id=mm.media_id LEFT JOIN messages m ON m.id=mm.message_id WHERE a.id IS NULL OR m.id IS NULL OR a.owner_user_id<>mm.owner_user_id OR m.owner_user_id<>mm.owner_user_id')->fetchColumn();
        $media = $this->pdo->query('SELECT a.* FROM media a WHERE a.message_id IS NOT NULL OR EXISTS (SELECT 1 FROM message_media mm WHERE mm.media_id=a.id) ORDER BY a.id');
        while ($row = $media->fetch(PDO::FETCH_ASSOC)) {
            $result['referenced_media']++;
            $owner = (int) $row['owner_user_id'];
            $compressedHash = (string) $row['sha256'];
            $validHash = preg_match('/^[a-f0-9]{64}$/D', $compressedHash) === 1;
            if (!$validHash) $result['invalid_hash_metadata']++;
            foreach (['original'=>['original_path', 'original_size', 10_485_760], 'compressed'=>['compressed_path', 'compressed_size', 5_000_000], 'thumb'=>['thumbnail_path', null, 5_000_000]] as $kind => [$pathColumn, $sizeColumn, $maxSize]) {
                $relative = $row[$pathColumn];
                if (!is_string($relative) || $relative === '') {
                    $result['missing_path_metadata']++;
                    continue;
                }
                $pattern = '~^storage/media/' . preg_quote((string) $owner, '~') . '/[a-f0-9]{32}-' . $kind . '\\.' . ($kind === 'original' ? '(?:jpg|png|webp)' : 'jpg') . '$~D';
                if ($owner < 1 || preg_match($pattern, $relative) !== 1) {
                    $result['invalid_paths']++;
                    continue;
                }
                $segments = explode('/', $relative);
                $path = rtrim($this->root, '/\\');
                $symlink = false;
                foreach ($segments as $segment) {
                    $path .= DIRECTORY_SEPARATOR . $segment;
                    if (is_link($path)) { $symlink = true; break; }
                }
                if ($symlink) { $result['symlink_paths']++; continue; }
                if (!is_file($path) || !is_readable($path)) { $result['missing_or_unreadable_files']++; continue; }
                $size = @filesize($path);
                if (!is_int($size) || $size < 1 || $size > $maxSize || ($sizeColumn !== null && ($row[$sizeColumn] === null || (int) $row[$sizeColumn] !== $size))) {
                    $result['invalid_file_sizes']++;
                    continue;
                }
                if ($kind === 'compressed' && $validHash) {
                    $actual = @hash_file('sha256', $path);
                    if (!is_string($actual)) $result['missing_or_unreadable_files']++;
                    elseif (!hash_equals($compressedHash, $actual)) $result['compressed_hash_mismatches']++;
                }
            }
        }
        $result['unlinked_media'] = $result['media_rows'] - $result['referenced_media'];
        return $result;
    }
}
