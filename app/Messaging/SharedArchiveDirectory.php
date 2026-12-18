<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/** Fixture-only, non-routed archive directory. It is not a cutover or sync mechanism. */
final class SharedArchiveDirectory
{
    private const BATCH_SIZE = 100;
    private const MAX_SCAN = 1000;
    private readonly SharedArchiveReader $reader;

    public function __construct(private readonly PDO $pdo)
    {
        $this->reader = new SharedArchiveReader($pdo);
    }

    /**
     * Page boundaries use stored last_timestamp and row ID, not provider chronology.
     * As with any keyset pagination, changes between requests can change results.
     * @return array{sessions:list<array<string,mixed>>,has_more:bool,next_cursor:?string}
     */
    public function page(int $actorId, string $folder = 'inbox', string $status = 'all', ?int $numberId = null, ?string $cursor = null, int $limit = 30, ?string $search = null): array
    {
        if ($actorId < 1 || !in_array($folder, ['inbox', 'spam', 'deleted'], true)
            || !in_array($status, ['all', 'read', 'unread'], true) || ($numberId !== null && $numberId < 1)
            || ($search !== null && (strlen($search) > 200 || preg_match('//u', $search) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $search) === 1))) {
            throw new HttpException(400, 'invalid_shared_inbox_filter', 'Choose a valid conversation filter.');
        }
        $search = $search === null ? '' : strtolower(trim($search));
        // Scope prevents accidental cursor reuse; the token is unsigned and is
        // never an authorization grant. Access is checked for every result.
        $scope = hash('sha256', json_encode([$actorId, $folder, $status, $numberId, $search], JSON_THROW_ON_ERROR));
        $position = $cursor === null ? null : $this->decodeCursor($cursor, $scope);
        $limit = max(1, min(50, $limit));
        $rows = [];
        $hasMore = false;
        $scanned = 0;
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            while (true) {
                $batch = $this->candidates($actorId, $folder, $status, $numberId, $position, $search);
                foreach ($batch as $row) {
                    if (++$scanned > self::MAX_SCAN) {
                        throw new HttpException(503, 'shared_inbox_scan_limit', 'The conversation list cannot be safely loaded yet.');
                    }
                    $position = $this->position($row);
                    if ($this->reader->resolveAccess($actorId, (int) $row['conversation_id']) === null) {
                        continue;
                    }
                    if (count($rows) === $limit) {
                        $hasMore = true;
                        break 2;
                    }
                    $row['conversation_id'] = (int) $row['conversation_id'];
                    $row['identity_id'] = (int) $row['identity_id'];
                    $row['sms_number_id'] = (int) $row['sms_number_id'];
                    $row['sms_number_active'] = (int) $row['sms_number_active'];
                    $rows[] = $row;
                }
                if (count($batch) < self::BATCH_SIZE) {
                    break;
                }
            }
            $next = $hasMore ? $this->encodeCursor($this->position($rows[array_key_last($rows)]), $scope) : null;
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return ['sessions' => $rows, 'has_more' => $hasMore, 'next_cursor' => $next];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string,mixed>> */
    private function candidates(int $actorId, string $folder, string $status, ?int $numberId, ?array $position, string $search): array
    {
        $where = [
            'u.id = :actor', "u.status = 'active'", 'c.local_deleted_at IS NULL', 'c.remote_deleted_at IS NULL',
            'c.ns_domain = i.ns_domain', 'n.ns_domain = i.ns_domain', 'n.owner_ns_user = i.ns_user',
        ];
        $params = [':actor' => $actorId];
        if ($folder === 'inbox') {
            $where[] = "(c.folder_key IS NULL OR c.folder_key = 'inbox')";
        } else {
            $where[] = 'c.folder_key = :folder';
            $params[':folder'] = $folder;
        }
        if ($status !== 'all') {
            $where[] = $status === 'unread' ? "LOWER(COALESCE(c.local_read_status,c.last_status)) = 'unread'" : "LOWER(COALESCE(c.local_read_status,c.last_status)) <> 'unread'";
        }
        if ($numberId !== null) {
            $where[] = 'c.sms_number_id = :number';
            $params[':number'] = $numberId;
        }
        if ($search !== '') {
            // Literal substring matching; SQLite's built-in LOWER folds ASCII only.
            // Exclude deleted message text, and do not search cached preview text.
            $where[] = '(instr(lower(c.remote), lower(:search_remote)) > 0
                OR instr(lower(c.session_name), lower(:search_name)) > 0
                OR instr(lower(c.participants), lower(:search_participants)) > 0
                OR EXISTS (SELECT 1 FROM shared_messages sm
                    WHERE sm.conversation_id = c.id AND sm.deleted_at IS NULL
                      AND instr(lower(sm.text), lower(:search_message)) > 0))';
            $params += [':search_remote' => $search, ':search_name' => $search,
                ':search_participants' => $search, ':search_message' => $search];
        }
        if ($position !== null) {
            $where[] = '(COALESCE(julianday(c.last_timestamp),-1) < COALESCE(julianday(:before),-1)
                OR (COALESCE(julianday(c.last_timestamp),-1) = COALESCE(julianday(:equal),-1) AND c.id < :id))';
            $params += [':before' => $position['timestamp'], ':equal' => $position['timestamp'], ':id' => $position['id']];
        }
        $sql = "SELECT c.id AS conversation_id, c.identity_id, c.sms_number_id, c.provider_session_id,
                    c.ns_domain, c.remote, c.smsani, c.last_timestamp, c.session_name, c.participants,
                    COALESCE(latest.text, '') AS last_mesg,
                    COALESCE(latest.type, '') AS last_mesg_type,
                    COALESCE(latest.media_type, '') AS last_mesg_media_type,
                    COALESCE(latest.media_size, 0) AS last_mesg_media_size,
                    COALESCE(c.local_read_status,c.last_status) AS current_status,
                    COALESCE(c.folder_key,'inbox') AS current_folder_key,
                    n.ns_number, n.label AS sms_number_label, n.active AS sms_number_active
                FROM shared_conversations c
                JOIN provider_identities i ON i.id = c.identity_id
                JOIN sms_numbers n ON n.id = c.sms_number_id
                JOIN provider_identity_memberships m ON m.identity_id = i.id
                JOIN users u ON u.id = m.user_id
                JOIN user_numbers un ON un.user_id = u.id AND un.sms_number_id = n.id
                LEFT JOIN shared_messages latest ON latest.id = (
                    SELECT sm.id FROM shared_messages sm
                    WHERE sm.conversation_id = c.id AND sm.deleted_at IS NULL
                    ORDER BY COALESCE(julianday(sm.occurred_at), -1) DESC,
                        CASE WHEN julianday(sm.occurred_at) IS NULL THEN sm.occurred_at ELSE '' END DESC,
                        sm.id DESC LIMIT 1
                )
                WHERE " . implode(' AND ', $where) . '
                ORDER BY COALESCE(julianday(c.last_timestamp),-1) DESC, c.id DESC LIMIT ' . self::BATCH_SIZE;
        $query = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $query->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{timestamp:string,id:int} */
    private function position(array $row): array
    {
        $timestamp = (string) ($row['last_timestamp'] ?? '');
        if (strlen($timestamp) > 256) {
            throw new HttpException(503, 'shared_inbox_invalid_timestamp', 'The conversation list cannot be safely loaded yet.');
        }
        return ['timestamp' => $timestamp, 'id' => (int) $row['conversation_id']];
    }

    private function encodeCursor(array $position, string $scope): string
    {
        $data = ['v' => 2, 'timestamp_b64' => base64_encode($position['timestamp']), 'id' => $position['id'], 'scope' => $scope];
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{timestamp:string,id:int} */
    private function decodeCursor(string $cursor, string $scope): array
    {
        if ($cursor === '' || strlen($cursor) > 1024 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new HttpException(400, 'invalid_cursor', 'Choose a valid conversation page.');
        }
        $encoded = strtr($cursor, '-_', '+/');
        $raw = base64_decode($encoded . str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
        $value = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($value) || ($value['v'] ?? null) !== 2 || !is_string($value['scope'] ?? null)
            || !hash_equals($scope, $value['scope']) || !is_string($value['timestamp_b64'] ?? null)
            || strlen($value['timestamp_b64']) > 344 || !is_int($value['id'] ?? null) || $value['id'] < 1) {
            throw new HttpException(400, 'invalid_cursor', 'Choose a valid conversation page.');
        }
        $timestamp = base64_decode($value['timestamp_b64'], true);
        if (!is_string($timestamp) || strlen($timestamp) > 256 || base64_encode($timestamp) !== $value['timestamp_b64']) {
            throw new HttpException(400, 'invalid_cursor', 'Choose a valid conversation page.');
        }
        return ['timestamp' => $timestamp, 'id' => $value['id']];
    }
}
