<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/** Tenant-scoped inbox queries and local folder/read-state actions. */
final class InboxService
{
    private const DEFAULT_PAGE_SIZE = 30;
    private const MAX_PAGE_SIZE = 50;
    private const MAX_SEARCH_LENGTH = 128;
    private const MAX_SEARCH_TERMS = 8;
    private const SYSTEM_FOLDERS = ['inbox', 'spam', 'deleted'];

    private readonly MediaStorage $media;

    public function __construct(private readonly PDO $pdo, ?MediaStorage $media = null)
    {
        $this->media = $media ?? new MediaStorage($pdo);
    }

    /** @return list<array{id: int, name: string, folder_key: string, session_count: int}> */
    public function foldersForOwner(int $ownerId): array
    {
        $query = $this->pdo->prepare(
            "SELECT id, name, folder_key FROM folders
             WHERE owner_user_id = :owner_id AND is_system = 1 AND folder_key IN ('inbox', 'spam', 'deleted')
             ORDER BY CASE folder_key WHEN 'inbox' THEN 0 WHEN 'spam' THEN 1 ELSE 2 END"
        );
        $query->execute([':owner_id' => $ownerId]);
        $folders = $query->fetchAll();

        $inboxCount = $this->pdo->prepare(
            "SELECT COUNT(*) FROM sessions_cache s
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders assigned ON assigned.id = sf.folder_id AND assigned.owner_user_id = sf.owner_user_id
             WHERE s.owner_user_id = :owner_id AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
                AND (sf.folder_id IS NULL OR assigned.folder_key = 'inbox')"
        );
        $inboxCount->execute([':owner_id' => $ownerId]);
        $counts = ['inbox' => (int) $inboxCount->fetchColumn()];

        $otherCount = $this->pdo->prepare(
            'SELECT COUNT(*) FROM sessions_cache s
             JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             JOIN folders assigned ON assigned.id = sf.folder_id AND assigned.owner_user_id = sf.owner_user_id
             WHERE s.owner_user_id = :owner_id AND assigned.folder_key = :folder_key
                AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL'
        );
        foreach (['spam', 'deleted'] as $folderKey) {
            $otherCount->execute([':owner_id' => $ownerId, ':folder_key' => $folderKey]);
            $counts[$folderKey] = (int) $otherCount->fetchColumn();
        }

        foreach ($folders as &$folder) {
            $folder['id'] = (int) $folder['id'];
            $folder['session_count'] = $counts[(string) $folder['folder_key']] ?? 0;
        }
        unset($folder);
        return $folders;
    }

    /** @return list<array{ns_number:string,label:string,active:int}> */
    public function assignedNumbers(int $ownerId): array
    {
        return (new SenderAccess($this->pdo))->assignedNumbers($ownerId, false);
    }

    /** @param array<string, mixed> $input @param list<array<string, mixed>> $folders @return array{folder: string, q: string, status: string, type: string} */
    public function normalizeFilters(array $input, array $folders): array
    {
        $folderKeys = array_map(static fn (array $folder): string => (string) ($folder['folder_key'] ?? ''), $folders);
        $requestedFolder = is_string($input['folder'] ?? null) ? (string) $input['folder'] : 'inbox';
        $folder = in_array($requestedFolder, $folderKeys, true) ? $requestedFolder : 'inbox';
        $query = is_string($input['q'] ?? null) ? trim((string) $input['q']) : '';
        $query = substr($query, 0, self::MAX_SEARCH_LENGTH);
        $status = is_string($input['status'] ?? null) ? (string) $input['status'] : 'all';
        if (!in_array($status, ['all', 'unread', 'read'], true)) {
            $status = 'all';
        }
        $type = is_string($input['type'] ?? null) ? strtolower((string) $input['type']) : 'all';
        if (!in_array($type, ['all', 'sms', 'mms'], true)) {
            $type = 'all';
        }
        $number = $input['number'] ?? '';
        if (!is_string($number) || ($number !== '' && preg_match('/^[0-9]{7,15}$/D', $number) !== 1)) {
            throw new HttpException(400, 'invalid_inbox_number', 'Choose a valid assigned number.');
        }
        return ['folder' => $folder, 'q' => $query, 'status' => $status, 'type' => $type, 'number' => $number];
    }

    /** @param array{folder: string, q: string, status: string, type: string} $filters
     *  @return array{sessions: list<array<string, mixed>>, has_more: bool, next_cursor: ?string}
     */
    public function pageSessions(int $ownerId, array $filters, ?string $cursor = null, int $limit = self::DEFAULT_PAGE_SIZE): array
    {
        [$conditions, $parameters] = $this->sessionConditions($ownerId, $filters);
        $decodedCursor = $this->decodeCursor($cursor);
        if ($decodedCursor !== null) {
            $conditions[] = "(COALESCE(julianday(s.last_timestamp), 0) < COALESCE(julianday(:cursor_timestamp_before), 0)
                OR (COALESCE(julianday(s.last_timestamp), 0) = COALESCE(julianday(:cursor_timestamp_equal), 0) AND s.session_id < :cursor_session_id))";
            $parameters[':cursor_timestamp_before'] = $decodedCursor['timestamp'];
            $parameters[':cursor_timestamp_equal'] = $decodedCursor['timestamp'];
            $parameters[':cursor_session_id'] = $decodedCursor['id'];
        }

        $limit = max(1, min(self::MAX_PAGE_SIZE, $limit));
        $sql = 'SELECT s.session_id, s.ns_domain, s.remote, s.smsani, s.last_timestamp,
                       CASE WHEN latest_message.id IS NOT NULL
                                  AND (s.last_timestamp IS NULL OR COALESCE(julianday(latest_message.occurred_at), 0) >= COALESCE(julianday(s.last_timestamp), 0))
                            THEN COALESCE(NULLIF(latest_message.text, \'\'), NULLIF(s.last_mesg, \'\'), \'\')
                            ELSE COALESCE(NULLIF(s.last_mesg, \'\'), NULLIF(latest_message.text, \'\'), \'\') END AS last_mesg,
                       CASE WHEN latest_message.id IS NOT NULL
                                  AND (s.last_timestamp IS NULL OR COALESCE(julianday(latest_message.occurred_at), 0) >= COALESCE(julianday(s.last_timestamp), 0))
                            THEN COALESCE(NULLIF(latest_message.from_num, \'\'), s.last_sender)
                            ELSE s.last_sender END AS last_sender,
                       COALESCE(s.local_read_status, s.last_status) AS current_status,
                       CASE WHEN latest_message.id IS NOT NULL
                                  AND (s.last_timestamp IS NULL OR COALESCE(julianday(latest_message.occurred_at), 0) >= COALESCE(julianday(s.last_timestamp), 0))
                            THEN COALESCE(NULLIF(latest_message.type, \'\'), s.last_mesg_type)
                            ELSE s.last_mesg_type END AS last_mesg_type,
                       CASE WHEN latest_message.id IS NOT NULL
                                  AND (s.last_timestamp IS NULL OR COALESCE(julianday(latest_message.occurred_at), 0) >= COALESCE(julianday(s.last_timestamp), 0))
                            THEN COALESCE(NULLIF(latest_message.media_type, \'\'), s.last_mesg_media_type)
                            ELSE s.last_mesg_media_type END AS last_mesg_media_type,
                       CASE WHEN latest_message.id IS NOT NULL
                                  AND (s.last_timestamp IS NULL OR COALESCE(julianday(latest_message.occurred_at), 0) >= COALESCE(julianday(s.last_timestamp), 0))
                            THEN CASE WHEN latest_message.media_size > 0 THEN latest_message.media_size ELSE s.last_mesg_media_size END
                            ELSE s.last_mesg_media_size END AS last_mesg_media_size,
                       s.session_name, s.participants,
                       COALESCE(assigned.folder_key, \'inbox\') AS current_folder_key
                FROM sessions_cache s
                LEFT JOIN messages latest_message ON latest_message.id = (
                    SELECT m.id FROM messages m
                    WHERE m.owner_user_id = s.owner_user_id AND m.session_id = s.session_id AND m.deleted_at IS NULL
                    ORDER BY COALESCE(julianday(m.occurred_at), 0) DESC, m.id DESC LIMIT 1
                )
                LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
                LEFT JOIN folders assigned ON assigned.id = sf.folder_id AND assigned.owner_user_id = sf.owner_user_id
                WHERE ' . implode(' AND ', $conditions) . '
                ORDER BY COALESCE(julianday(s.last_timestamp), 0) DESC, s.session_id DESC LIMIT :page_limit';
        $statement = $this->pdo->prepare($sql);
        foreach ($parameters as $key => $value) {
            $statement->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(':page_limit', $limit + 1, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last = $rows[array_key_last($rows)];
            $nextCursor = $this->encodeCursor((string) ($last['last_timestamp'] ?? ''), (string) $last['session_id']);
        }
        return ['sessions' => $rows, 'has_more' => $hasMore, 'next_cursor' => $nextCursor];
    }

    /** @param array{folder: string, q: string, status: string, type: string} $filters
     *  @return array{session: ?array<string, mixed>, messages: list<array<string, mixed>>, cached_count: int, has_older: bool, older_cursor: ?string, is_latest: bool}
     */
    public function thread(int $ownerId, string $sessionId, array $filters, ?string $messageCursor = null, int $limit = 50): array
    {
        if ($sessionId === '' || strlen($sessionId) > 255) {
            return ['session' => null, 'messages' => [], 'cached_count' => 0, 'has_older' => false, 'older_cursor' => null, 'is_latest' => true];
        }
        [$conditions, $parameters] = $this->sessionConditions($ownerId, $filters);
        $conditions[] = 's.session_id = :selected_session_id';
        $parameters[':selected_session_id'] = $sessionId;
        $sessionQuery = $this->pdo->prepare(
            'SELECT s.session_id, s.ns_domain, s.remote, s.smsani, s.last_timestamp, s.session_name,
                    s.participants, COALESCE(s.local_read_status, s.last_status) AS current_status,
                    COALESCE(assigned.folder_key, \'inbox\') AS current_folder_key
             FROM sessions_cache s
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders assigned ON assigned.id = sf.folder_id AND assigned.owner_user_id = sf.owner_user_id
             WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1'
        );
        foreach ($parameters as $key => $value) {
            $sessionQuery->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $sessionQuery->execute();
        $session = $sessionQuery->fetch();
        if (!is_array($session)) {
            return ['session' => null, 'messages' => [], 'cached_count' => 0, 'has_older' => false, 'older_cursor' => null, 'is_latest' => $messageCursor === null];
        }

        $cachedCountQuery = $this->pdo->prepare(
            'SELECT COUNT(*) FROM messages WHERE owner_user_id = :owner_id AND session_id = :session_id AND deleted_at IS NULL'
        );
        $cachedCountQuery->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $cachedCount = (int) $cachedCountQuery->fetchColumn();

        $messageConditions = ['owner_user_id = :owner_id', 'session_id = :session_id', 'deleted_at IS NULL'];
        $messageParameters = [':owner_id' => $ownerId, ':session_id' => $sessionId];
        $decodedCursor = $this->decodeCursor($messageCursor);
        if ($decodedCursor !== null) {
            $messageConditions[] = '(COALESCE(julianday(occurred_at), 0) < COALESCE(julianday(:cursor_timestamp_before), 0) OR (COALESCE(julianday(occurred_at), 0) = COALESCE(julianday(:cursor_timestamp_equal), 0) AND id < :cursor_message_id))';
            $messageParameters[':cursor_timestamp_before'] = $decodedCursor['timestamp'];
            $messageParameters[':cursor_timestamp_equal'] = $decodedCursor['timestamp'];
            $messageParameters[':cursor_message_id'] = filter_var($decodedCursor['id'], FILTER_VALIDATE_INT);
            if ($messageParameters[':cursor_message_id'] === false || $messageParameters[':cursor_message_id'] < 1) {
                throw new HttpException(400, 'invalid_cursor', 'The message page cursor is invalid. Return to the latest messages and try again.');
            }
        }
        $limit = max(1, min(100, $limit));
        $messagesQuery = $this->pdo->prepare(
            'SELECT messages.id, messages.ns_message_id, messages.direction, messages.type,
                    messages.status_raw, messages.status, messages.text, messages.from_num, messages.to_num,
                    messages.media_type, messages.media_size, messages.occurred_at,
                    CASE WHEN messages.direction = \'outbound\'
                        AND (SELECT COUNT(*) FROM scheduled_messages attribution_count
                            WHERE attribution_count.owner_user_id = messages.owner_user_id
                              AND attribution_count.provider_message_id = messages.ns_message_id) = 1
                        THEN (SELECT attribution.initiated_by_username FROM scheduled_messages attribution
                            WHERE attribution.owner_user_id = messages.owner_user_id
                              AND attribution.provider_message_id = messages.ns_message_id
                              AND attribution.status = \'sent\'
                              AND (attribution.session_id IS NULL OR attribution.session_id = \'\'
                                   OR attribution.session_id = messages.session_id)
                            LIMIT 1)
                        ELSE NULL END AS initiated_by_username,
                    CASE
                        WHEN messages.direction = \'outbound\'
                            AND LOWER(COALESCE(NULLIF(messages.status, \'\'), \'unknown\')) IN (\'unknown\', \'queued\', \'sending\')
                            AND EXISTS (SELECT 1 FROM campaign_recipients cr
                                JOIN campaigns c ON c.id = cr.campaign_id
                                WHERE c.owner_user_id = messages.owner_user_id
                                    AND (cr.message_id = messages.id OR cr.provider_message_id = messages.ns_message_id)
                                    AND cr.status = \'delivered\') THEN \'delivered\'
                        WHEN messages.direction = \'outbound\'
                            AND LOWER(COALESCE(NULLIF(messages.status, \'\'), \'unknown\')) IN (\'unknown\', \'queued\', \'sending\')
                            AND (
                                EXISTS (SELECT 1 FROM scheduled_messages sm
                                    WHERE sm.owner_user_id = messages.owner_user_id
                                        AND (sm.message_id = messages.id OR sm.provider_message_id = messages.ns_message_id)
                                        AND sm.status = \'sent\')
                                OR EXISTS (SELECT 1 FROM campaign_recipients cr
                                    JOIN campaigns c ON c.id = cr.campaign_id
                                    WHERE c.owner_user_id = messages.owner_user_id
                                        AND (cr.message_id = messages.id OR cr.provider_message_id = messages.ns_message_id)
                                        AND cr.status = \'sent\')
                            ) THEN \'sent\'
                        WHEN messages.direction = \'inbound\'
                            THEN \'received\'
                        WHEN messages.direction = \'outbound\' AND messages.source = \'reconcile\'
                            AND LOWER(COALESCE(NULLIF(messages.status, \'\'), \'unknown\')) IN (\'unknown\', \'queued\', \'sending\')
                            THEN \'sent\'
                        ELSE COALESCE(NULLIF(LOWER(messages.status), \'\'), \'unknown\')
                    END AS inbox_status
             FROM messages WHERE ' . implode(' AND ', $messageConditions) . '
             ORDER BY COALESCE(julianday(messages.occurred_at), 0) DESC, messages.id DESC LIMIT :page_limit'
        );
        foreach ($messageParameters as $key => $value) {
            $messagesQuery->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $messagesQuery->bindValue(':page_limit', $limit + 1, PDO::PARAM_INT);
        $messagesQuery->execute();
        $messages = $messagesQuery->fetchAll();
        $hasOlder = count($messages) > $limit;
        if ($hasOlder) {
            $messages = array_slice($messages, 0, $limit);
        }
        $olderCursor = null;
        if ($hasOlder && $messages !== []) {
            $oldest = $messages[array_key_last($messages)];
            $olderCursor = $this->encodeCursor((string) $oldest['occurred_at'], (string) $oldest['id']);
        }
        $messages = $this->attachMediaFiles($ownerId, array_reverse($messages));
        return [
            'session' => $session,
            'messages' => $messages,
            'cached_count' => $cachedCount,
            'has_older' => $hasOlder,
            'older_cursor' => $olderCursor,
            'is_latest' => $messageCursor === null,
        ];
    }

    /** Owner-scoped counts only; polling does not expose message contents. */
    public function notificationState(int $ownerId, int $afterId = 0): array
    {
        $query = $this->pdo->prepare(
            "SELECT COALESCE(MAX(m.id), 0) AS newest_id,
                    COALESCE(SUM(CASE WHEN m.id > :after_id THEN 1 ELSE 0 END), 0) AS new_count
             FROM messages m JOIN sessions_cache s ON s.owner_user_id = m.owner_user_id AND s.session_id = m.session_id
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = s.owner_user_id
             WHERE m.owner_user_id = :owner AND m.direction = 'inbound' AND m.source = 'netsapiens'
               AND m.deleted_at IS NULL AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
               AND (sf.folder_id IS NULL OR f.folder_key = 'inbox')"
        );
        $query->execute([':owner' => $ownerId, ':after_id' => max(0, $afterId)]);
        $row = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        $unread = $this->pdo->prepare(
            "SELECT COUNT(*) FROM sessions_cache s
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = s.owner_user_id
             WHERE s.owner_user_id = :owner AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
               AND (sf.folder_id IS NULL OR f.folder_key = 'inbox')
               AND LOWER(COALESCE(s.local_read_status, s.last_status)) = 'unread'"
        );
        $unread->execute([':owner' => $ownerId]);
        return ['newest_id' => (int) ($row['newest_id'] ?? 0), 'new_count' => (int) ($row['new_count'] ?? 0), 'unread_count' => (int) $unread->fetchColumn()];
    }

    public function moveToFolder(int $ownerId, string $sessionId, string $folderKey): void
    {
        if ($sessionId === '' || strlen($sessionId) > 255 || !in_array($folderKey, self::SYSTEM_FOLDERS, true)) {
            throw new HttpException(422, 'invalid_inbox_action', 'Choose a valid conversation action.');
        }
        $folderQuery = $this->pdo->prepare(
            'SELECT id FROM folders WHERE owner_user_id = :owner_id AND folder_key = :folder_key AND is_system = 1 LIMIT 1'
        );
        $folderQuery->execute([':owner_id' => $ownerId, ':folder_key' => $folderKey]);
        $folderId = $folderQuery->fetchColumn();
        if ($folderId === false) {
            throw new HttpException(409, 'folder_unavailable', 'The selected folder is unavailable for this account.');
        }
        $sessionQuery = $this->pdo->prepare(
            'SELECT 1 FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id
                AND local_deleted_at IS NULL AND remote_deleted_at IS NULL LIMIT 1'
        );
        $sessionQuery->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        if ($sessionQuery->fetchColumn() === false) {
            throw new HttpException(404, 'session_not_found', 'The conversation could not be found.');
        }
        $update = $this->pdo->prepare(
            'INSERT INTO session_folder (owner_user_id, session_id, folder_id, updated_at)
             VALUES (:owner_id, :session_id, :folder_id, :updated_at)
             ON CONFLICT(owner_user_id, session_id) DO UPDATE SET folder_id = excluded.folder_id, updated_at = excluded.updated_at'
        );
        $update->execute([
            ':owner_id' => $ownerId,
            ':session_id' => $sessionId,
            ':folder_id' => (int) $folderId,
            ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public function setReadStatus(int $ownerId, string $sessionId, bool $unread): void
    {
        if ($sessionId === '' || strlen($sessionId) > 255) {
            throw new HttpException(422, 'invalid_inbox_action', 'Choose a valid conversation.');
        }
        $update = $this->pdo->prepare(
            'UPDATE sessions_cache SET local_read_status = :last_status, updated_at = :updated_at
             WHERE owner_user_id = :owner_id AND session_id = :session_id
                AND local_deleted_at IS NULL AND remote_deleted_at IS NULL'
        );
        $update->execute([
            ':last_status' => $unread ? 'unread' : 'read',
            ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ':owner_id' => $ownerId,
            ':session_id' => $sessionId,
        ]);
        if ($update->rowCount() === 0) {
            $exists = $this->pdo->prepare(
                'SELECT 1 FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id
                    AND local_deleted_at IS NULL AND remote_deleted_at IS NULL LIMIT 1'
            );
            $exists->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
            if ($exists->fetchColumn() === false) {
                throw new HttpException(404, 'session_not_found', 'The conversation could not be found.');
            }
        }
    }

    /** @param list<array<string, mixed>> $messages @return list<array<string, mixed>> */
    private function attachMediaFiles(int $ownerId, array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        $messageIndexes = [];
        foreach ($messages as $index => &$message) {
            $message['media_files'] = [];
            $messageId = filter_var($message['id'] ?? null, FILTER_VALIDATE_INT);
            if ($messageId !== false && $messageId > 0) {
                $messageIndexes[(int) $messageId] = $index;
            }
        }
        unset($message);
        if ($messageIndexes === []) {
            return $messages;
        }

        $placeholders = implode(',', array_fill(0, count($messageIndexes), '?'));
        $query = $this->pdo->prepare(
            'SELECT message_id, id, original_name, mime_type, size, width, height FROM (
                SELECT mm.message_id AS message_id, media.id AS id, media.original_name AS original_name,
                       media.mime_type AS mime_type, COALESCE(media.compressed_size, media.original_size, 0) AS size,
                       media.width AS width, media.height AS height
                FROM message_media mm
                JOIN messages linked_message ON linked_message.id = mm.message_id
                    AND linked_message.owner_user_id = mm.owner_user_id
                JOIN media ON media.id = mm.media_id AND media.owner_user_id = mm.owner_user_id
                WHERE mm.owner_user_id = ? AND mm.message_id IN (' . $placeholders . ')
                UNION
                SELECT media.message_id AS message_id, media.id AS id, media.original_name AS original_name,
                       media.mime_type AS mime_type, COALESCE(media.compressed_size, media.original_size, 0) AS size,
                       media.width AS width, media.height AS height
                FROM media
                JOIN messages legacy_message ON legacy_message.id = media.message_id
                    AND legacy_message.owner_user_id = media.owner_user_id
                WHERE media.owner_user_id = ? AND media.message_id IN (' . $placeholders . ')
             ) ORDER BY message_id, id'
        );
        $messageIds = array_keys($messageIndexes);
        $query->execute(array_merge([$ownerId], $messageIds, [$ownerId], $messageIds));
        $availability = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $messageIndex = $messageIndexes[(int) $file['message_id']] ?? null;
            if ($messageIndex === null) {
                continue;
            }
            $mediaId = (int) $file['id'];
            $availability[$mediaId] ??= $this->media->isAvailablePrivateImage($ownerId, $mediaId);
            if (!$availability[$mediaId]) {
                continue;
            }
            $messages[$messageIndex]['media_files'][] = [
                'id' => $mediaId,
                'original_name' => (string) $file['original_name'],
                'mime_type' => (string) $file['mime_type'],
                'size' => max(0, (int) $file['size']),
                'width' => $file['width'] !== null ? (int) $file['width'] : null,
                'height' => $file['height'] !== null ? (int) $file['height'] : null,
            ];
        }
        return $messages;
    }

    /** @return array{0: list<string>, 1: array<string, int|string>} */
    private function sessionConditions(int $ownerId, array $filters): array
    {
        $folder = in_array((string) ($filters['folder'] ?? 'inbox'), self::SYSTEM_FOLDERS, true)
            ? (string) $filters['folder']
            : 'inbox';
        $conditions = [
            's.owner_user_id = :owner_id',
            's.local_deleted_at IS NULL',
            's.remote_deleted_at IS NULL',
        ];
        $parameters = [':owner_id' => $ownerId];
        if ($folder === 'inbox') {
            $conditions[] = "(sf.folder_id IS NULL OR assigned.folder_key = 'inbox')";
        } else {
            $conditions[] = 'assigned.folder_key = :folder_key';
            $parameters[':folder_key'] = $folder;
        }
        $number = is_string($filters['number'] ?? null) ? $filters['number'] : '';
        if ($number !== '') {
            // Provider data may omit the session number or use NANP numbers with/without country code.
            // Prefer an explicit session number. If absent, use only direction-specific local
            // message endpoints; never infer a local number from the remote participant.
            $alternate = strlen($number) === 10 ? '1' . $number
                : (strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number);
            $normalize = static fn (string $column): string => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM($column), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
            $sessionNumber = $normalize('s.smsani');
            $localTo = $normalize('m.to_num');
            $localFrom = $normalize('m.from_num');
            $conditions[] = "(($sessionNumber IN (:inbox_number, :inbox_alternate)) OR
                ($sessionNumber = '' AND EXISTS (SELECT 1 FROM messages m
                    WHERE m.owner_user_id = s.owner_user_id AND m.session_id = s.session_id AND m.deleted_at IS NULL
                    AND ((m.direction = 'inbound' AND $localTo IN (:inbound_number, :inbound_alternate))
                      OR (m.direction = 'outbound' AND $localFrom IN (:outbound_number, :outbound_alternate))))))";
            $conditions[] = 'EXISTS (SELECT 1 FROM user_numbers un JOIN sms_numbers sn ON sn.id = un.sms_number_id
                JOIN user_ns_links l ON l.user_id = un.user_id WHERE un.user_id = s.owner_user_id
                AND sn.ns_number = :assigned_number AND sn.ns_domain = l.ns_domain AND sn.owner_ns_user = l.ns_user)';
            $parameters[':inbox_number'] = $number;
            $parameters[':inbox_alternate'] = $alternate;
            $parameters[':inbound_number'] = $number;
            $parameters[':inbound_alternate'] = $alternate;
            $parameters[':outbound_number'] = $number;
            $parameters[':outbound_alternate'] = $alternate;
            $parameters[':assigned_number'] = $number;
        }
        $status = (string) ($filters['status'] ?? 'all');
        if ($status === 'unread') {
            $conditions[] = "LOWER(COALESCE(s.local_read_status, s.last_status)) = 'unread'";
        } elseif ($status === 'read') {
            $conditions[] = "LOWER(COALESCE(s.local_read_status, s.last_status)) <> 'unread'";
        }
        $type = (string) ($filters['type'] ?? 'all');
        if (in_array($type, ['sms', 'mms'], true)) {
            $conditions[] = 'LOWER(s.last_mesg_type) = :message_type';
            $parameters[':message_type'] = $type;
        }
        $search = is_string($filters['q'] ?? null) ? trim((string) $filters['q']) : '';
        if ($search !== '') {
            $ftsQuery = $this->ftsQuery($search);
            if ($ftsQuery === null) {
                $conditions[] = '0 = 1';
            } else {
                $conditions[] = "EXISTS (
                    SELECT 1 FROM message_search
                    JOIN messages indexed_message ON indexed_message.id = message_search.rowid
                    WHERE message_search MATCH :fts_query
                        AND indexed_message.owner_user_id = s.owner_user_id
                        AND indexed_message.session_id = s.session_id
                        AND indexed_message.deleted_at IS NULL
                )";
                $parameters[':fts_query'] = $ftsQuery;
            }
        }
        return [$conditions, $parameters];
    }

    private function ftsQuery(string $query): ?string
    {
        $matched = preg_match_all('/[\\p{L}\\p{N}]+/u', $query, $matches);
        if (!is_int($matched) || $matched === 0) {
            return null;
        }
        $tokens = array_slice(array_values(array_unique($matches[0] ?? [])), 0, self::MAX_SEARCH_TERMS);
        if ($tokens === []) {
            return null;
        }
        return implode(' AND ', array_map(static fn (string $token): string => '"' . str_replace('"', '""', $token) . '"', $tokens));
    }

    private function encodeCursor(string $timestamp, string $id): string
    {
        $json = json_encode(['timestamp' => $timestamp, 'id' => $id], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{timestamp: string, id: string}|null */
    private function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (strlen($cursor) > 512 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new HttpException(400, 'invalid_cursor', 'The inbox page cursor is invalid. Return to the first page and try again.');
        }
        $encoded = strtr($cursor, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $json = base64_decode($encoded, true);
        if (!is_string($json)) {
            throw new HttpException(400, 'invalid_cursor', 'The inbox page cursor is invalid. Return to the first page and try again.');
        }
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'invalid_cursor', 'The inbox page cursor is invalid. Return to the first page and try again.');
        }
        if (!is_array($value)
            || !isset($value['timestamp'], $value['id'])
            || !is_string($value['timestamp']) || strlen($value['timestamp']) > 64
            || (!is_string($value['id']) && !is_int($value['id']))
            || strlen((string) $value['id']) > 255) {
            throw new HttpException(400, 'invalid_cursor', 'The inbox page cursor is invalid. Return to the first page and try again.');
        }
        return ['timestamp' => $value['timestamp'], 'id' => (string) $value['id']];
    }
}
