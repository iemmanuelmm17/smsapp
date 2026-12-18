<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Non-routed, fixture-tested reader for `shared_conversations` and
 * `shared_messages`. Live Inbox, exports, attachments, sync, sends and
 * notifications do not use this class yet.
 *
 * Message pagination uses stored timestamp + row ID for a deterministic page
 * boundary across equal timestamps; that tiebreaker does not prove provider
 * chronology.
 */
final class SharedArchiveReader
{
    private const SYSTEM_FOLDERS = ['inbox', 'spam', 'deleted'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $stagingRoot = null,
    ) {
    }

    /** @return array{conversation_id:int,identity_id:int,sms_number_id:int}|null */
    public function resolveAccess(int $actorId, int $conversationId): ?array
    {
        if ($actorId < 1 || $conversationId < 1) {
            return null;
        }
        // The assignment and equivalent-number collision queries must see the
        // same snapshot, including when called outside an authorized operation.
        // This remains a point-in-time result, not a lock against later changes.
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $result = $this->resolveAccessInSnapshot($actorId, $conversationId);
            if ($ownsTransaction) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return array{conversation_id:int,identity_id:int,sms_number_id:int}|null */
    private function resolveAccessInSnapshot(int $actorId, int $conversationId): ?array
    {
        $query = $this->pdo->prepare(
            "SELECT c.id AS conversation_id, c.identity_id, c.sms_number_id,
                    c.ns_domain, c.smsani, n.ns_number
             FROM shared_conversations c
             JOIN provider_identities i ON i.id = c.identity_id
             JOIN sms_numbers n ON n.id = c.sms_number_id
             JOIN provider_identity_memberships m ON m.identity_id = i.id AND m.user_id = :actor_id
             JOIN users u ON u.id = m.user_id AND u.status = 'active'
             JOIN user_numbers un ON un.user_id = u.id AND un.sms_number_id = n.id
             WHERE c.id = :conversation_id
               AND c.local_deleted_at IS NULL AND c.remote_deleted_at IS NULL
               AND c.ns_domain = i.ns_domain
               AND n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
             LIMIT 1"
        );
        $query->execute([
            ':actor_id' => $actorId,
            ':conversation_id' => $conversationId,
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $conversationNumber = $this->numberKey((string) $row['smsani']);
        $assignedNumber = $this->numberKey((string) $row['ns_number']);
        if ($conversationNumber === null || $assignedNumber === null || $conversationNumber !== $assignedNumber) {
            return null;
        }
        // Fail closed if another number on the same identity normalizes to the same endpoint.
        $collisionQuery = $this->pdo->prepare(
            'SELECT id, ns_number FROM sms_numbers WHERE owner_ns_user = (SELECT ns_user FROM provider_identities WHERE id = :identity_id)
                AND ns_domain = (SELECT ns_domain FROM provider_identities WHERE id = :identity_domain)'
        );
        $collisionQuery->execute([
            ':identity_id' => (int) $row['identity_id'],
            ':identity_domain' => (int) $row['identity_id'],
        ]);
        while ($candidate = $collisionQuery->fetch(PDO::FETCH_ASSOC)) {
            if ((int) $candidate['id'] !== (int) $row['sms_number_id']
                && $this->numberKey((string) $candidate['ns_number']) === $assignedNumber) {
                return null;
            }
        }
        return [
            'conversation_id' => (int) $row['conversation_id'],
            'identity_id' => (int) $row['identity_id'],
            'sms_number_id' => (int) $row['sms_number_id'],
        ];
    }

    /** Change shared local read state only; no provider action or live route. */
    public function setReadStatus(int $actorId, int $conversationId, bool $unread): void
    {
        $this->authorized($actorId, $conversationId, function () use ($conversationId, $unread): void {
            $query = $this->pdo->prepare(
                'UPDATE shared_conversations SET local_read_status = :status, updated_at = :updated_at
                 WHERE id = :id AND local_deleted_at IS NULL AND remote_deleted_at IS NULL'
            );
            $query->execute([
                ':status' => $unread ? 'unread' : 'read',
                ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ':id' => $conversationId,
            ]);
        });
    }

    /** Move shared local state only; even the deleted folder does not delete provider data. */
    public function moveToFolder(int $actorId, int $conversationId, string $folder): void
    {
        $this->authorized($actorId, $conversationId, function () use ($conversationId, $folder): void {
            if (!in_array($folder, self::SYSTEM_FOLDERS, true)) {
                throw new HttpException(422, 'invalid_inbox_action', 'Choose a valid conversation action.');
            }
            $query = $this->pdo->prepare(
                'UPDATE shared_conversations SET folder_key = :folder, updated_at = :updated_at
                 WHERE id = :id AND local_deleted_at IS NULL AND remote_deleted_at IS NULL'
            );
            $query->execute([
                ':folder' => $folder,
                ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ':id' => $conversationId,
            ]);
        });
    }

    /**
     * Fixture-only bounded snapshot, independent of the current folder filter.
     * It contains no attachment links or bytes and is not a routed export.
     * Stored timestamps and the row-ID tiebreaker do not establish chronology.
     * @return array{conversation:array<string,mixed>,messages:list<array<string,mixed>>}
     */
    public function conversationSnapshot(int $actorId, int $conversationId): array
    {
        return $this->authorized($actorId, $conversationId, function () use ($conversationId): array {
            // Check byte and count limits in SQLite before fetching message bodies into PHP.
            $size = $this->pdo->prepare(
                "SELECT COUNT(*) AS message_count, COALESCE(SUM(
                    length(CAST(ns_message_id AS BLOB)) + length(CAST(direction AS BLOB)) +
                    length(CAST(type AS BLOB)) + length(CAST(status AS BLOB)) +
                    length(CAST(text AS BLOB)) + length(CAST(from_num AS BLOB)) +
                    length(CAST(to_num AS BLOB)) + length(CAST(media_type AS BLOB)) +
                    length(CAST(occurred_at AS BLOB))
                ), 0) AS message_bytes FROM shared_messages
                WHERE conversation_id = :id AND deleted_at IS NULL"
            );
            $size->execute([':id' => $conversationId]);
            $totals = $size->fetch(PDO::FETCH_ASSOC);
            if (!is_array($totals) || (int) $totals['message_count'] > 5000 || (int) $totals['message_bytes'] > 5_242_880) {
                throw new HttpException(413, 'conversation_export_too_large', 'This conversation exceeds the snapshot size limit.');
            }
            $conversation = $this->pdo->prepare(
                "SELECT id AS conversation_id, identity_id, sms_number_id, provider_session_id, ns_domain,
                        remote, smsani, session_name, participants, COALESCE(local_read_status, last_status) AS current_status,
                        COALESCE(folder_key, 'inbox') AS current_folder_key
                 FROM shared_conversations WHERE id = :id AND local_deleted_at IS NULL AND remote_deleted_at IS NULL
                   AND (length(CAST(provider_session_id AS BLOB)) + length(CAST(ns_domain AS BLOB)) +
                        length(CAST(remote AS BLOB)) + length(CAST(smsani AS BLOB)) +
                        length(CAST(session_name AS BLOB)) + length(CAST(participants AS BLOB)) +
                        length(CAST(COALESCE(local_read_status, last_status) AS BLOB)) +
                        length(CAST(COALESCE(folder_key, 'inbox') AS BLOB))) <= :remaining"
            );
            $conversation->bindValue(':id', $conversationId, PDO::PARAM_INT);
            $conversation->bindValue(':remaining', 5_242_880 - (int) $totals['message_bytes'], PDO::PARAM_INT);
            $conversation->execute();
            $header = $conversation->fetch(PDO::FETCH_ASSOC);
            if (!is_array($header)) {
                throw new HttpException(413, 'conversation_export_too_large', 'This conversation exceeds the snapshot size limit.');
            }
            foreach (['conversation_id', 'identity_id', 'sms_number_id'] as $key) {
                $header[$key] = (int) $header[$key];
            }
            $query = $this->pdo->prepare(
                "SELECT id, ns_message_id, direction, type, status, text, from_num, to_num,
                        media_type, media_size, occurred_at
                 FROM shared_messages WHERE conversation_id = :id AND deleted_at IS NULL
                 ORDER BY COALESCE(julianday(occurred_at), -1) ASC,
                          CASE WHEN julianday(occurred_at) IS NULL THEN occurred_at ELSE '' END ASC, id ASC"
            );
            $query->execute([':id' => $conversationId]);
            $messages = $query->fetchAll(PDO::FETCH_ASSOC);
            foreach ($messages as &$message) {
                $message['id'] = (int) $message['id'];
                $message['media_size'] = (int) $message['media_size'];
            }
            unset($message);
            return ['conversation' => $header, 'messages' => $messages];
        });
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{conversation:?array<string,mixed>,messages:list<array<string,mixed>>,cached_count:int,has_older:bool,older_cursor:?string,is_latest:bool}
     */
    public function thread(
        int $actorId,
        int $conversationId,
        array $filters = [],
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        return $this->authorized($actorId, $conversationId, function (array $grant) use ($actorId, $conversationId, $filters, $cursor, $limit): array {
            $folder = (string) ($filters['folder'] ?? 'inbox');
            if (!in_array($folder, self::SYSTEM_FOLDERS, true)) {
                throw new HttpException(400, 'invalid_shared_inbox_filter', 'Choose a valid conversation filter.');
            }
            $status = (string) ($filters['status'] ?? 'all');
            if (!in_array($status, ['all', 'read', 'unread'], true)) {
                throw new HttpException(400, 'invalid_shared_inbox_filter', 'Choose a valid conversation filter.');
            }
            // An unsigned cursor is only a page boundary, never authorization.
            $scope = hash('sha256', json_encode([$actorId, $conversationId, $folder, $status], JSON_THROW_ON_ERROR));
            $decodedCursor = $this->decodeCursor($cursor, $scope);
            $limit = max(1, min(100, $limit));

            $where = [
                'c.id = :conversation_id',
                'c.local_deleted_at IS NULL',
                'c.remote_deleted_at IS NULL',
            ];
            $params = [':conversation_id' => $conversationId];
            if ($folder === 'inbox') {
                $where[] = "(c.folder_key IS NULL OR c.folder_key = 'inbox')";
            } else {
                $where[] = 'c.folder_key = :folder_key';
                $params[':folder_key'] = $folder;
            }
            if ($status === 'unread') {
                $where[] = "LOWER(COALESCE(c.local_read_status, c.last_status)) = 'unread'";
            } elseif ($status === 'read') {
                $where[] = "LOWER(COALESCE(c.local_read_status, c.last_status)) <> 'unread'";
            }

            $conversationQuery = $this->pdo->prepare(
                "SELECT c.id AS conversation_id, c.identity_id, c.sms_number_id, c.provider_session_id,
                        c.ns_domain, c.remote, c.smsani, c.last_timestamp, c.session_name, c.participants,
                        n.ns_number, n.label AS sms_number_label, n.active AS sms_number_active,
                        COALESCE(c.local_read_status, c.last_status) AS current_status,
                        COALESCE(c.folder_key, 'inbox') AS current_folder_key
                 FROM shared_conversations c
                 JOIN sms_numbers n ON n.id = c.sms_number_id
                 WHERE " . implode(' AND ', $where) . ' LIMIT 1'
            );
            foreach ($params as $key => $value) {
                $conversationQuery->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $conversationQuery->execute();
            $conversation = $conversationQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($conversation)) {
                return [
                    'conversation' => null,
                    'messages' => [],
                    'cached_count' => 0,
                    'has_older' => false,
                    'older_cursor' => null,
                    'is_latest' => $cursor === null,
                ];
            }
            $conversation['conversation_id'] = (int) $conversation['conversation_id'];
            $conversation['identity_id'] = $grant['identity_id'];
            $conversation['sms_number_id'] = $grant['sms_number_id'];
            $conversation['sms_number_active'] = (int) $conversation['sms_number_active'];

            $countQuery = $this->pdo->prepare(
                'SELECT COUNT(*) FROM shared_messages WHERE conversation_id = :conversation_id AND deleted_at IS NULL'
            );
            $countQuery->execute([':conversation_id' => $conversationId]);
            $cachedCount = (int) $countQuery->fetchColumn();

            $messageConditions = ['m.conversation_id = :conversation_id', 'm.deleted_at IS NULL'];
            $messageParameters = [':conversation_id' => $conversationId];
            if ($decodedCursor !== null) {
                $messageConditions[] = "(
                    COALESCE(julianday(m.occurred_at), -1) < COALESCE(julianday(:cursor_time_before), -1)
                    OR (
                        COALESCE(julianday(m.occurred_at), -1) = COALESCE(julianday(:cursor_time_equal), -1)
                        AND (
                            (julianday(m.occurred_at) IS NULL AND m.occurred_at < :cursor_raw_before)
                            OR ((julianday(m.occurred_at) IS NOT NULL OR m.occurred_at = :cursor_raw_equal) AND m.id < :cursor_id)
                        )
                    )
                )";
                $messageParameters[':cursor_time_before'] = $decodedCursor['timestamp'];
                $messageParameters[':cursor_time_equal'] = $decodedCursor['timestamp'];
                $messageParameters[':cursor_raw_before'] = $decodedCursor['timestamp'];
                $messageParameters[':cursor_raw_equal'] = $decodedCursor['timestamp'];
                $messageParameters[':cursor_id'] = $decodedCursor['id'];
            }

            $messagesQuery = $this->pdo->prepare(
                "SELECT m.id, m.ns_message_id, m.direction, m.type, m.status_raw, m.status,
                        m.text, m.from_num, m.to_num, m.media_type, m.media_size, m.occurred_at,
                        CASE
                            WHEN m.direction = 'inbound' THEN 'received'
                            WHEN m.direction = 'outbound' AND m.source = 'reconcile'
                                AND LOWER(COALESCE(NULLIF(m.status, ''), 'unknown')) IN ('unknown', 'queued', 'sending')
                                THEN 'sent'
                            ELSE COALESCE(NULLIF(LOWER(m.status), ''), 'unknown')
                        END AS inbox_status
                 FROM shared_messages m
                 WHERE " . implode(' AND ', $messageConditions) . '
                 ORDER BY COALESCE(julianday(m.occurred_at), -1) DESC,
                          CASE WHEN julianday(m.occurred_at) IS NULL THEN m.occurred_at ELSE \'\' END DESC,
                          m.id DESC
                 LIMIT :page_limit'
            );
            foreach ($messageParameters as $key => $value) {
                $messagesQuery->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $messagesQuery->bindValue(':page_limit', $limit + 1, PDO::PARAM_INT);
            $messagesQuery->execute();
            $rows = $messagesQuery->fetchAll(PDO::FETCH_ASSOC);
            $hasOlder = count($rows) > $limit;
            if ($hasOlder) {
                $rows = array_slice($rows, 0, $limit);
            }
            $olderCursor = null;
            if ($hasOlder && $rows !== []) {
                $oldest = $rows[array_key_last($rows)];
                $olderCursor = $this->encodeCursor((string) $oldest['occurred_at'], (int) $oldest['id'], $scope);
            }
            $messages = $this->attachArchivedMedia(array_reverse($rows));
            return [
                'conversation' => $conversation,
                'messages' => $messages,
                'cached_count' => $cachedCount,
                'has_older' => $hasOlder,
                'older_cursor' => $olderCursor,
                'is_latest' => $cursor === null,
            ];
        });
    }

    /** @return array{mime_type:string,bytes:string}|null */
    public function mediaPreview(int $actorId, int $conversationId, int $sharedMediaId): ?array
    {
        return $this->authorized($actorId, $conversationId, function () use ($conversationId, $sharedMediaId): ?array {
            $media = $this->linkedArchivedMedia($conversationId, $sharedMediaId);
            // Thumbnail digests exist only in the mutable manifest. Until they
            // have a trusted DB binding, return the DB-verified compressed image.
            $bytes = $this->verifiedCompressedImage($media);
            return $bytes === null ? null : ['mime_type' => 'image/jpeg', 'bytes' => $bytes];
        });
    }

    /** @return array{mime_type:string,bytes:string,filename:string}|null */
    public function mediaDownload(int $actorId, int $conversationId, int $sharedMediaId): ?array
    {
        return $this->authorized($actorId, $conversationId, function () use ($conversationId, $sharedMediaId): ?array {
            $media = $this->linkedArchivedMedia($conversationId, $sharedMediaId);
            $bytes = $this->verifiedCompressedImage($media);
            if ($bytes === null) {
                return null;
            }
            $name = basename(str_replace('\\', '/', (string) $media['original_name']));
            $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? 'image';
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $filename = substr(trim($stem) !== '' ? $stem : 'image', 0, 120) . '.jpg';
            return ['mime_type' => 'image/jpeg', 'bytes' => $bytes, 'filename' => $filename];
        });
    }

    /** @param list<array<string,mixed>> $messages @return list<array<string,mixed>> */
    private function attachArchivedMedia(array $messages): array
    {
        $indexes = [];
        foreach ($messages as $index => &$message) {
            $message['id'] = (int) $message['id'];
            $message['media_size'] = (int) $message['media_size'];
            $message['media_files'] = [];
            $indexes[$message['id']] = $index;
        }
        unset($message);
        if ($indexes === []) {
            return $messages;
        }

        $availability = [];
        foreach (array_chunk(array_keys($indexes), 450) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $query = $this->pdo->prepare(
                'SELECT DISTINCT l.shared_message_id, a.id, a.legacy_media_id, a.original_name, a.mime_type,
                        COALESCE(a.compressed_size, a.original_size, 0) AS size, a.compressed_size, a.width, a.height, a.sha256
                 FROM shared_media_archive_links l
                 JOIN shared_media_archive a ON a.id = l.shared_media_id
                 WHERE l.shared_message_id IN (' . $placeholders . ')
                 ORDER BY l.shared_message_id, a.id'
            );
            $query->execute($batch);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $file) {
                $messageIndex = $indexes[(int) $file['shared_message_id']] ?? null;
                if ($messageIndex === null) {
                    continue;
                }
                $sharedMediaId = (int) $file['id'];
                $availability[$sharedMediaId] ??= $this->isAvailableStagedImage($file);
                if (!$availability[$sharedMediaId]) {
                    continue;
                }
                $messages[$messageIndex]['media_files'][] = [
                    'id' => $sharedMediaId,
                    'original_name' => (string) $file['original_name'],
                    'mime_type' => (string) $file['mime_type'],
                    'size' => max(0, (int) $file['size']),
                    'width' => $file['width'] !== null ? (int) $file['width'] : null,
                    'height' => $file['height'] !== null ? (int) $file['height'] : null,
                ];
            }
        }
        return $messages;
    }

    /** @return array<string,mixed> */
    private function linkedArchivedMedia(int $conversationId, int $sharedMediaId): array
    {
        if ($sharedMediaId < 1) {
            throw new HttpException(404, 'media_not_found', 'The attachment could not be found.');
        }
        $query = $this->pdo->prepare(
            'SELECT a.id, a.legacy_media_id, a.original_name, a.mime_type, a.compressed_size, a.sha256
             FROM shared_media_archive a
             WHERE a.id = :media_id
               AND EXISTS (
                   SELECT 1 FROM shared_media_archive_links l
                   JOIN shared_messages m ON m.id = l.shared_message_id
                   JOIN shared_conversations c ON c.id = m.conversation_id
                   WHERE l.shared_media_id = a.id
                     AND m.conversation_id = :conversation_id
                     AND m.deleted_at IS NULL
                     AND c.local_deleted_at IS NULL
                     AND c.remote_deleted_at IS NULL
               )
             LIMIT 1'
        );
        $query->execute([
            ':media_id' => $sharedMediaId,
            ':conversation_id' => $conversationId,
        ]);
        $media = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($media)) {
            throw new HttpException(404, 'media_not_found', 'The attachment could not be found.');
        }
        return $media;
    }

    /** @param array<string,mixed> $media */
    private function isAvailableStagedImage(array $media): bool
    {
        return $this->verifiedCompressedImage($media) !== null;
    }

    /** @param array<string,mixed> $media */
    private function verifiedCompressedImage(array $media): ?string
    {
        $hash = $media['sha256'] ?? null;
        if (($media['mime_type'] ?? null) !== 'image/jpeg' || !is_string($hash)
            || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return null;
        }
        return $this->readStagedAsset(
            (int) ($media['legacy_media_id'] ?? 0),
            $media['compressed_size'] !== null ? (int) $media['compressed_size'] : null,
            $hash,
        );
    }

    private function readStagedAsset(int $legacyMediaId, ?int $expectedSize, string $expectedHash): ?string
    {
        if ($this->stagingRoot === null || $this->stagingRoot === '' || $legacyMediaId < 1) {
            return null;
        }
        if (is_link($this->stagingRoot)) {
            return null;
        }
        $root = realpath($this->stagingRoot);
        if ($root === false || !is_dir($root)) {
            return null;
        }
        $assetDirectory = $root . DIRECTORY_SEPARATOR . $legacyMediaId;
        if (is_link($assetDirectory) || !is_dir($assetDirectory)) {
            return null;
        }
        $manifestPath = $assetDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
        if (is_link($manifestPath) || !is_file($manifestPath) || !is_readable($manifestPath)) {
            return null;
        }
        clearstatcache(true, $manifestPath);
        $manifestSize = @filesize($manifestPath);
        if (!is_int($manifestSize) || $manifestSize < 2 || $manifestSize > 16_384) {
            return null;
        }
        $manifestRaw = @file_get_contents($manifestPath);
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (!is_array($manifest)
            || ($manifest['version'] ?? null) !== 1
            || ($manifest['media_id'] ?? null) !== $legacyMediaId
            || !is_array($manifest['files']['compressed'] ?? null)) {
            return null;
        }
        $info = $manifest['files']['compressed'];
        $expectedName = 'compressed.jpg';
        if (($info['name'] ?? null) !== $expectedName
            || !is_int($info['size'] ?? null)
            || $info['size'] < 1
            || $info['size'] > 5_000_000
            || !is_string($info['sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $info['sha256']) !== 1) {
            return null;
        }
        if (($expectedSize !== null && $info['size'] !== $expectedSize)
            || !hash_equals($expectedHash, $info['sha256'])) {
            return null;
        }
        $filePath = $assetDirectory . DIRECTORY_SEPARATOR . $expectedName;
        clearstatcache(true, $filePath);
        if (is_link($filePath) || !is_file($filePath) || !is_readable($filePath) || @filesize($filePath) !== $info['size']) {
            return null;
        }
        $bytes = @file_get_contents($filePath);
        if (!is_string($bytes) || strlen($bytes) !== $info['size'] || !hash_equals($info['sha256'], hash('sha256', $bytes))) {
            return null;
        }
        return $bytes;
    }

    private function authorized(int $actorId, int $conversationId, callable $action): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $grant = $this->resolveAccess($actorId, $conversationId);
            if ($grant === null) {
                throw new HttpException(404, 'session_not_found', 'The conversation could not be found.');
            }
            $result = $action($grant);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function numberKey(string $value): ?string
    {
        try {
            $number = PhoneNumber::normalize($value);
        } catch (HttpException) {
            return null;
        }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }

    private function encodeCursor(string $timestamp, int $id, string $scope): string
    {
        // Legacy timestamps may be malformed or non-UTF-8. Preserve their exact
        // bytes for the SQL page boundary instead of emitting an unusable cursor.
        if (strlen($timestamp) > 256) {
            throw new HttpException(503, 'shared_inbox_invalid_timestamp', 'The message page cannot be safely loaded yet.');
        }
        $json = json_encode(['v' => 2, 'timestamp_b64' => base64_encode($timestamp), 'id' => $id, 'scope' => $scope], JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{timestamp:string,id:int}|null */
    private function decodeCursor(?string $cursor, string $scope): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (strlen($cursor) > 1024 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
        }
        $encoded = strtr($cursor, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $raw = base64_decode($encoded, true);
        if (!is_string($raw)) {
            throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
        }
        try {
            $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
        }
        if (!is_array($value)) {
            throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
        }
        if (array_key_exists('v', $value) || array_key_exists('scope', $value)) {
            if (($value['v'] ?? null) !== 2 || !is_string($value['scope'] ?? null) || !hash_equals($scope, $value['scope'])) {
                throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
            }
        }
        // Unscoped pre-v2 cursors remain supported for prototype compatibility.
        $id = isset($value['id']) ? filter_var($value['id'], FILTER_VALIDATE_INT) : false;
        $timestamp = false;
        if (isset($value['timestamp_b64']) && is_string($value['timestamp_b64']) && strlen($value['timestamp_b64']) <= 344) {
            $timestamp = base64_decode($value['timestamp_b64'], true);
            // Reject non-canonical representations, not just bad characters.
            if (!is_string($timestamp) || base64_encode($timestamp) !== $value['timestamp_b64']) {
                $timestamp = false;
            }
        } elseif (isset($value['timestamp']) && is_string($value['timestamp']) && strlen($value['timestamp']) <= 64
            && !array_key_exists('timestamp_b64', $value)) {
            // Continue to accept cursors issued before binary-safe encoding.
            $timestamp = $value['timestamp'];
        }
        if (!is_string($timestamp) || strlen($timestamp) > 256 || $id === false || $id < 1) {
            throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
        }
        return ['timestamp' => $timestamp, 'id' => $id];
    }
}
