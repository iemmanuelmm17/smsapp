<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Read-only, not routed. A future unified Inbox must also protect threads,
 * actions, media, exports, notifications, sync and sends before enabling it.
 */
final class SharedConversationDirectory
{
    private const BATCH_SIZE = 100;
    private const MAX_SCAN = 1000;
    private readonly SharedConversationAccess $access;

    public function __construct(private readonly PDO $pdo)
    {
        $this->access = new SharedConversationAccess($pdo);
    }

    /**
     * @return array{sessions:list<array<string,mixed>>,has_more:bool,next_cursor:?string}
     * The cursor includes the visible owner's ID, session ID and timestamp to
     * make ordering stable even when identities have the same session ID.
     */
    public function page(int $actorId, string $folder = 'inbox', string $status = 'all', ?int $numberId = null, ?string $cursor = null, int $limit = 30): array
    {
        if ($actorId < 1 || !in_array($folder, ['inbox', 'spam', 'deleted'], true)
            || !in_array($status, ['all', 'read', 'unread'], true) || ($numberId !== null && $numberId < 1)) {
            throw new HttpException(400, 'invalid_shared_inbox_filter', 'Choose a valid conversation filter.');
        }
        $limit = max(1, min(50, $limit));
        $position = $cursor === null ? null : $this->decodeCursor($cursor);
        $rows = [];
        $scanned = 0;
        $hasMore = false;
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            while (true) {
                $batch = $this->candidates($actorId, $folder, $status, $position);
                if ($batch === []) break;
                foreach ($batch as $row) {
                    if (++$scanned > self::MAX_SCAN) {
                        // Do not return an incomplete or misleading list, or a cursor for hidden rows.
                        throw new HttpException(503, 'shared_inbox_scan_limit', 'The conversation list cannot be safely loaded yet.');
                    }
                    $position = $this->position($row);
                    $grant = $this->access->resolve($actorId, (int) $row['owner_user_id'], (string) $row['session_id']);
                    if ($grant === null || ($numberId !== null && $grant['sms_number_id'] !== $numberId)) continue;
                    if (count($rows) === $limit) {
                        $hasMore = true;
                        break 2;
                    }
                    $row['owner_user_id'] = (int) $row['owner_user_id'];
                    $row['sms_number_id'] = $grant['sms_number_id'];
                    $rows[] = $row;
                }
                if (count($batch) < self::BATCH_SIZE) break;
            }
            $next = $hasMore ? $this->encodeCursor($this->position($rows[array_key_last($rows)])) : null;
            if ($ownsTransaction) $this->pdo->commit();
            return ['sessions' => $rows, 'has_more' => $hasMore, 'next_cursor' => $next];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return list<array<string,mixed>> */
    private function candidates(int $actorId, string $folder, string $status, ?array $position): array
    {
        $where = [
            'actor.id = :actor_id', "actor.status = 'active'",
            'owner_link.ns_user = i.ns_user', 'owner_link.ns_domain = i.ns_domain', 's.ns_domain = i.ns_domain',
            's.local_deleted_at IS NULL', 's.remote_deleted_at IS NULL',
            // Two owner records for the same provider conversation need migration,
            // not arbitrary selection or duplication in the unified list.
            "NOT EXISTS (SELECT 1 FROM sessions_cache duplicate
                JOIN user_ns_links duplicate_link ON duplicate_link.user_id = duplicate.owner_user_id
                WHERE duplicate.owner_user_id <> s.owner_user_id AND duplicate.session_id = s.session_id
                  AND duplicate.ns_domain = i.ns_domain AND duplicate_link.ns_user = i.ns_user AND duplicate_link.ns_domain = i.ns_domain)",
        ];
        $params = [':actor_id' => $actorId];
        if ($folder === 'inbox') {
            $where[] = "(sf.folder_id IS NULL OR assigned.folder_key = 'inbox')";
        } else {
            $where[] = 'assigned.folder_key = :folder';
            $params[':folder'] = $folder;
        }
        if ($status !== 'all') {
            $where[] = $status === 'unread' ? "LOWER(COALESCE(s.local_read_status,s.last_status)) = 'unread'" : "LOWER(COALESCE(s.local_read_status,s.last_status)) <> 'unread'";
        }
        if ($position !== null) {
            $where[] = "(COALESCE(julianday(s.last_timestamp),0) < COALESCE(julianday(:time_before),0)
                OR (COALESCE(julianday(s.last_timestamp),0) = COALESCE(julianday(:time_equal),0)
                    AND (s.session_id < :session_before OR (s.session_id = :session_equal AND s.owner_user_id < :owner_before))))";
            $params += [':time_before' => $position['timestamp'], ':time_equal' => $position['timestamp'],
                ':session_before' => $position['session'], ':session_equal' => $position['session'], ':owner_before' => $position['owner']];
        }
        $sql = "SELECT s.owner_user_id, s.session_id, s.ns_domain, s.remote, s.smsani, s.last_timestamp,
                    s.session_name, s.participants, s.last_mesg_type, s.last_mesg_media_type, s.last_mesg_media_size,
                    COALESCE(s.local_read_status, s.last_status) AS current_status,
                    COALESCE(assigned.folder_key, 'inbox') AS current_folder_key,
                    CASE WHEN latest.id IS NOT NULL AND (s.last_timestamp IS NULL OR
                            COALESCE(julianday(latest.occurred_at),0) >= COALESCE(julianday(s.last_timestamp),0))
                        THEN COALESCE(NULLIF(latest.text,''),NULLIF(s.last_mesg,''),'')
                        ELSE COALESCE(NULLIF(s.last_mesg,''),NULLIF(latest.text,''),'') END AS last_mesg
                FROM sessions_cache s
                JOIN user_ns_links owner_link ON owner_link.user_id = s.owner_user_id
                JOIN provider_identity_memberships owner_membership ON owner_membership.user_id = s.owner_user_id
                JOIN provider_identities i ON i.id = owner_membership.identity_id
                JOIN provider_identity_memberships actor_membership ON actor_membership.identity_id = i.id
                JOIN users actor ON actor.id = actor_membership.user_id
                LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
                LEFT JOIN folders assigned ON assigned.id = sf.folder_id AND assigned.owner_user_id = sf.owner_user_id
                LEFT JOIN messages latest ON latest.id = (SELECT m.id FROM messages m
                    WHERE m.owner_user_id = s.owner_user_id AND m.session_id = s.session_id AND m.deleted_at IS NULL
                    ORDER BY COALESCE(julianday(m.occurred_at),0) DESC, m.id DESC LIMIT 1)
                WHERE " . implode(' AND ', $where) . "
                ORDER BY COALESCE(julianday(s.last_timestamp),0) DESC, s.session_id DESC, s.owner_user_id DESC LIMIT " . self::BATCH_SIZE;
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) $statement->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{timestamp:string,session:string,owner:int} */
    private function position(array $row): array
    {
        return ['timestamp' => (string) ($row['last_timestamp'] ?? ''), 'session' => (string) $row['session_id'], 'owner' => (int) $row['owner_user_id']];
    }

    private function encodeCursor(array $position): string
    {
        return rtrim(strtr(base64_encode(json_encode($position, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    private function decodeCursor(string $cursor): array
    {
        if ($cursor === '' || strlen($cursor) > 2048 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new HttpException(400, 'invalid_cursor', 'Choose a valid conversation page.');
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $value = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($value) || !is_string($value['timestamp'] ?? null) || strlen($value['timestamp']) > 64
            || !is_string($value['session'] ?? null) || $value['session'] === '' || strlen($value['session']) > 255
            || !is_int($value['owner'] ?? null) || $value['owner'] < 1) {
            throw new HttpException(400, 'invalid_cursor', 'Choose a valid conversation page.');
        }
        return $value;
    }
}
