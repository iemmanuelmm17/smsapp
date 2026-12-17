<?php
declare(strict_types=1);

namespace SmsApp\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;

/** Aggregated owner-scoped reports and Super Admin operational summaries. */
final class OperationsReportService
{
    private const REPORT_DAYS = [7, 30, 90];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{conversations:int,unread:int,messages_30d:int,inbound_30d:int,outbound_30d:int,pending_sends:int,active_campaigns:int,contacts:int,notifications_queued:int} */
    public function ownerDashboard(int $ownerId): array
    {
        if ($ownerId < 1) {
            throw new RuntimeException('A valid report owner is required.');
        }
        $counts = [
            'conversations' => $this->scalarCount(
                'SELECT COUNT(*) FROM sessions_cache WHERE owner_user_id = :owner_id
                 AND local_deleted_at IS NULL AND remote_deleted_at IS NULL',
                [':owner_id' => $ownerId]
            ),
            'unread' => $this->scalarCount(
                "SELECT COUNT(*) FROM sessions_cache s
                 LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
                 LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = sf.owner_user_id
                 WHERE s.owner_user_id = :owner_id AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
                   AND COALESCE(s.local_read_status, s.last_status) = 'unread'
                   AND (sf.folder_id IS NULL OR f.folder_key = 'inbox')",
                [':owner_id' => $ownerId]
            ),
            'messages_30d' => 0,
            'inbound_30d' => 0,
            'outbound_30d' => 0,
            'pending_sends' => 0,
            'active_campaigns' => $this->scalarCount(
                "SELECT COUNT(*) FROM campaigns WHERE owner_user_id = :owner_id AND status IN ('queued', 'running', 'paused')",
                [':owner_id' => $ownerId]
            ),
            'contacts' => $this->scalarCount(
                "SELECT COUNT(*) FROM contacts_cache WHERE owner_user_id = :owner_id AND scope IN ('personal', 'app_shared')",
                [':owner_id' => $ownerId]
            ),
            'notifications_queued' => $this->scalarCount(
                "SELECT COUNT(*) FROM smtp_notifications WHERE owner_user_id = :owner_id AND status IN ('queued', 'claimed')",
                [':owner_id' => $ownerId]
            ),
        ];

        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400);
        $messages = $this->pdo->prepare(
            'SELECT direction, COUNT(*) AS total FROM messages
             WHERE owner_user_id = :owner_id AND occurred_at >= :since AND deleted_at IS NULL GROUP BY direction'
        );
        $messages->execute([':owner_id' => $ownerId, ':since' => $since]);
        foreach ($messages->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['direction'] ?? '') === 'inbound') {
                $counts['inbound_30d'] = (int) $row['total'];
            } elseif (($row['direction'] ?? '') === 'outbound') {
                $counts['outbound_30d'] = (int) $row['total'];
            }
        }
        $counts['messages_30d'] = $counts['inbound_30d'] + $counts['outbound_30d'];
        $counts['pending_sends'] = $this->scalarCount(
            "SELECT
                (SELECT COUNT(*) FROM scheduled_messages WHERE owner_user_id = :scheduled_owner_id AND status IN ('queued', 'claimed'))
                +
                (SELECT COUNT(*) FROM campaign_recipients r JOIN campaigns c ON c.id = r.campaign_id
                 WHERE c.owner_user_id = :campaign_owner_id AND r.status IN ('queued', 'sending'))",
            [':scheduled_owner_id' => $ownerId, ':campaign_owner_id' => $ownerId]
        );
        return $counts;
    }

    /** @return array<string,mixed> */
    public function ownerReport(int $ownerId, int $days = 30): array
    {
        if ($ownerId < 1) {
            throw new RuntimeException('A valid report owner is required.');
        }
        $days = $this->normalizeDays($days);
        [$start, $end] = $this->range($days);

        $dailyQuery = $this->pdo->prepare(
            'SELECT substr(occurred_at, 1, 10) AS day, direction, type, status, COUNT(*) AS total
             FROM messages WHERE owner_user_id = :owner_id AND deleted_at IS NULL
               AND occurred_at >= :start_at AND occurred_at < :end_at
             GROUP BY substr(occurred_at, 1, 10), direction, type, status
             ORDER BY day, direction, type, status'
        );
        $dailyQuery->execute([':owner_id' => $ownerId, ':start_at' => $start, ':end_at' => $end]);
        $dailyMessages = $this->normalizeRows($dailyQuery->fetchAll(PDO::FETCH_ASSOC), ['total']);

        $messageSummaryQuery = $this->pdo->prepare(
            'SELECT direction, status, COUNT(*) AS total FROM messages
             WHERE owner_user_id = :owner_id AND deleted_at IS NULL
               AND occurred_at >= :start_at AND occurred_at < :end_at
             GROUP BY direction, status ORDER BY direction, status'
        );
        $messageSummaryQuery->execute([':owner_id' => $ownerId, ':start_at' => $start, ':end_at' => $end]);
        $messageSummary = $this->normalizeRows($messageSummaryQuery->fetchAll(PDO::FETCH_ASSOC), ['total']);

        $deliveries = [
            'scheduled' => $this->ownerStatusCounts(
                "SELECT status, COUNT(*) AS total FROM scheduled_messages
                 WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at GROUP BY status ORDER BY status",
                $ownerId,
                $start,
                $end
            ),
            'campaign_recipients' => $this->ownerStatusCounts(
                "SELECT r.status, COUNT(*) AS total FROM campaign_recipients r
                 JOIN campaigns c ON c.id = r.campaign_id
                 WHERE c.owner_user_id = :owner_id AND r.created_at >= :start_at AND r.created_at < :end_at
                 GROUP BY r.status ORDER BY r.status",
                $ownerId,
                $start,
                $end
            ),
            'email_notifications' => $this->ownerStatusCounts(
                "SELECT status, COUNT(*) AS total FROM smtp_notifications
                 WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at
                 GROUP BY status ORDER BY status",
                $ownerId,
                $start,
                $end
            ),
        ];

        $usage = [
            'messages' => array_sum(array_map(static fn (array $row): int => (int) $row['total'], $messageSummary)),
            'contacts_created' => $this->periodCount('SELECT COUNT(*) FROM contacts_cache WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at', $ownerId, $start, $end),
            'campaigns_created' => $this->periodCount('SELECT COUNT(*) FROM campaigns WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at', $ownerId, $start, $end),
            'scheduled_messages_created' => $this->periodCount('SELECT COUNT(*) FROM scheduled_messages WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at', $ownerId, $start, $end),
            'media_added' => $this->periodCount('SELECT COUNT(*) FROM media WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at', $ownerId, $start, $end),
        ];

        return [
            'days' => $days,
            'start' => substr($start, 0, 10),
            'end' => gmdate('Y-m-d', strtotime($end . ' -1 day') ?: time()),
            'daily_messages' => $dailyMessages,
            'message_summary' => $messageSummary,
            'deliveries' => $deliveries,
            'usage' => $usage,
        ];
    }

    /** Owner-scoped queue rows matching the same creation window and status as the aggregate. */
    public function ownerDeliveryDetails(int $ownerId, int $days, string $type, string $status, int $page = 1): array
    {
        if ($ownerId < 1) {
            throw new HttpException(403, 'access_denied', 'A valid account is required.');
        }
        $types = [
            'scheduled' => ['queued', 'claimed', 'sent', 'failed', 'cancelled'],
            'campaign_recipients' => ['queued', 'sending', 'sent', 'delivered', 'failed', 'opted_out', 'invalid', 'cancelled'],
            'email_notifications' => ['queued', 'claimed', 'sent', 'failed', 'uncertain', 'cancelled'],
        ];
        if (!isset($types[$type]) || !in_array($status, $types[$type], true)) {
            throw new HttpException(400, 'invalid_delivery_filter', 'Choose a valid delivery type and status.');
        }
        [$start, $end] = $this->range($days);
        $page = max(1, min(100000, $page));
        $limit = 50;
        $sql = match ($type) {
            'scheduled' => "SELECT id, status, created_at, updated_at, sent_at, scheduled_at AS due_at, attempts,
                    last_error_code, sms_number, recipient_number, recipients_json, message_type, '' AS campaign_name
                FROM scheduled_messages WHERE owner_user_id = :owner_id AND created_at >= :start_at AND created_at < :end_at AND status = :status
                ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset",
            'campaign_recipients' => "SELECT r.id, r.status, r.created_at, r.updated_at, r.sent_at, r.next_attempt_at AS due_at, r.attempts,
                    r.last_error_code, c.sms_number, r.recipient_number, '' AS recipients_json, '' AS message_type, c.name AS campaign_name
                FROM campaign_recipients r JOIN campaigns c ON c.id = r.campaign_id
                WHERE c.owner_user_id = :owner_id AND r.created_at >= :start_at AND r.created_at < :end_at AND r.status = :status
                ORDER BY r.created_at DESC, r.id DESC LIMIT :limit OFFSET :offset",
            'email_notifications' => "SELECT n.id, n.status, n.created_at, n.updated_at, n.sent_at, n.next_attempt_at AS due_at, n.attempts,
                    n.last_error_code, '' AS sms_number, '' AS recipient_number, '' AS recipients_json, '' AS message_type, '' AS campaign_name,
                    m.session_id
                FROM smtp_notifications n JOIN messages m ON m.id = n.message_id AND m.owner_user_id = n.owner_user_id
                WHERE n.owner_user_id = :owner_id AND n.created_at >= :start_at AND n.created_at < :end_at AND n.status = :status
                ORDER BY n.created_at DESC, n.id DESC LIMIT :limit OFFSET :offset",
        };
        $query = $this->pdo->prepare($sql);
        $query->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $query->bindValue(':start_at', $start);
        $query->bindValue(':end_at', $end);
        $query->bindValue(':status', $status);
        $query->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $query->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$row) {
            $recipients = json_decode((string) ($row['recipients_json'] ?? ''), true);
            $numbers = is_array($recipients) ? array_values(array_filter($recipients, 'is_string')) : [];
            $row['recipient_display'] = $numbers !== [] ? implode(', ', $numbers) : (string) ($row['recipient_number'] ?? '');
            unset($row['recipients_json']);
        }
        unset($row);
        return ['type' => $type, 'status' => $status, 'days' => $this->normalizeDays($days), 'page' => $page, 'has_more' => $hasMore, 'rows' => $rows];
    }

    /** @return array<string,mixed> */
    public function globalOverview(): array
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400);
        $overview = [
            'active_users' => $this->scalarCount("SELECT COUNT(*) FROM users WHERE status = 'active'"),
            'active_conversations' => $this->scalarCount('SELECT COUNT(*) FROM sessions_cache WHERE local_deleted_at IS NULL AND remote_deleted_at IS NULL'),
            'messages_30d' => $this->scalarCount('SELECT COUNT(*) FROM messages WHERE occurred_at >= :since AND deleted_at IS NULL', [':since' => $since]),
            'queued_webhooks' => $this->scalarCount("SELECT COUNT(*) FROM webhook_events WHERE status = 'queued'"),
            'processing_webhooks' => $this->scalarCount("SELECT COUNT(*) FROM webhook_events WHERE status = 'processing'"),
            'failed_webhooks_30d' => $this->scalarCount("SELECT COUNT(*) FROM webhook_events WHERE status = 'failed' AND received_at >= :since", [':since' => $since]),
            'queued_sends' => $this->scalarCount("SELECT COUNT(*) FROM scheduled_messages WHERE status IN ('queued', 'claimed')")
                + $this->scalarCount("SELECT COUNT(*) FROM campaign_recipients WHERE status IN ('queued', 'sending')"),
            'uncertain_sends' => $this->scalarCount("SELECT COUNT(*) FROM scheduled_messages WHERE last_error_code = 'delivery_uncertain'")
                + $this->scalarCount("SELECT COUNT(*) FROM campaign_recipients WHERE last_error_code = 'delivery_uncertain'"),
            'uncertain_emails' => $this->scalarCount("SELECT COUNT(*) FROM smtp_notifications WHERE status = 'uncertain'"),
        ];
        $overview['webhook_health'] = $this->webhookHealth();
        $overview['owners'] = $this->ownerUsageSummary(200);
        return $overview;
    }

    /** @return array<string,mixed> */
    public function globalReport(int $days = 30): array
    {
        $days = $this->normalizeDays($days);
        [$start, $end] = $this->range($days);
        $daily = $this->pdo->prepare(
            'SELECT u.id AS owner_id, u.username, substr(m.occurred_at, 1, 10) AS day,
                    m.direction, m.type, m.status, COUNT(*) AS total
             FROM users u JOIN messages m ON m.owner_user_id = u.id
             WHERE m.deleted_at IS NULL AND m.occurred_at >= :start_at AND m.occurred_at < :end_at
             GROUP BY u.id, u.username, substr(m.occurred_at, 1, 10), m.direction, m.type, m.status
             ORDER BY day, u.username, m.direction, m.type, m.status'
        );
        $daily->execute([':start_at' => $start, ':end_at' => $end]);
        $dailyMessages = $this->normalizeRows($daily->fetchAll(PDO::FETCH_ASSOC), ['owner_id', 'total']);
        $deliveries = [
            'scheduled' => $this->globalStatusCounts(
                'SELECT status, COUNT(*) AS total FROM scheduled_messages
                 WHERE created_at >= :start_at AND created_at < :end_at GROUP BY status ORDER BY status',
                $start,
                $end
            ),
            'campaign_recipients' => $this->globalStatusCounts(
                'SELECT r.status, COUNT(*) AS total FROM campaign_recipients r
                 WHERE r.created_at >= :start_at AND r.created_at < :end_at GROUP BY r.status ORDER BY r.status',
                $start,
                $end
            ),
            'email_notifications' => $this->globalStatusCounts(
                'SELECT status, COUNT(*) AS total FROM smtp_notifications
                 WHERE created_at >= :start_at AND created_at < :end_at GROUP BY status ORDER BY status',
                $start,
                $end
            ),
        ];
        $usage = [
            'messages' => array_sum(array_map(static fn (array $row): int => (int) $row['total'], $dailyMessages)),
            'contacts_created' => $this->globalPeriodCount('SELECT COUNT(*) FROM contacts_cache WHERE created_at >= :start_at AND created_at < :end_at', $start, $end),
            'campaigns_created' => $this->globalPeriodCount('SELECT COUNT(*) FROM campaigns WHERE created_at >= :start_at AND created_at < :end_at', $start, $end),
            'scheduled_messages_created' => $this->globalPeriodCount('SELECT COUNT(*) FROM scheduled_messages WHERE created_at >= :start_at AND created_at < :end_at', $start, $end),
            'media_added' => $this->globalPeriodCount('SELECT COUNT(*) FROM media WHERE created_at >= :start_at AND created_at < :end_at', $start, $end),
        ];
        return [
            'days' => $days,
            'start' => substr($start, 0, 10),
            'end' => gmdate('Y-m-d', strtotime($end . ' -1 day') ?: time()),
            'daily_messages' => $dailyMessages,
            'deliveries' => $deliveries,
            'usage' => $usage,
            'owners' => $this->ownerUsageSummary(200),
        ];
    }

    /** @return array{counts:array<string,int>,oldest_queued_at:?string,oldest_processing_at:?string,subscriptions:list<array<string,mixed>>,purged_payloads:int} */
    public function webhookHealth(): array
    {
        $counts = array_fill_keys(['queued', 'processing', 'processed', 'failed', 'ignored'], 0);
        $query = $this->pdo->query('SELECT status, COUNT(*) AS total FROM webhook_events GROUP BY status');
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $row['total'];
            }
        }
        $queue = $this->pdo->query(
            "SELECT MIN(CASE WHEN status = 'queued' THEN received_at END) AS oldest_queued_at,
                    MIN(CASE WHEN status = 'processing' THEN processing_at END) AS oldest_processing_at
             FROM webhook_events WHERE status IN ('queued', 'processing')"
        )->fetch(PDO::FETCH_ASSOC);
        $subscriptions = $this->pdo->query(
            'SELECT s.id, s.owner_user_id, u.username AS owner_username, s.model, s.subscription_domain,
                    s.subscription_user, s.status, s.remote_status, s.remote_error_count, s.remote_posts_count,
                    s.last_verified_at, s.last_reconciled_at, s.expires_at
             FROM ns_subscriptions s LEFT JOIN users u ON u.id = s.owner_user_id
             ORDER BY CASE s.status WHEN \'error\' THEN 0 WHEN \'missing\' THEN 1 WHEN \'expired\' THEN 2 ELSE 3 END,
                      s.last_verified_at ASC, s.id ASC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($subscriptions as &$subscription) {
            foreach (['id', 'owner_user_id', 'remote_error_count', 'remote_posts_count'] as $field) {
                $subscription[$field] = (int) ($subscription[$field] ?? 0);
            }
        }
        unset($subscription);
        return [
            'counts' => $counts,
            'oldest_queued_at' => is_array($queue) && is_string($queue['oldest_queued_at'] ?? null) ? $queue['oldest_queued_at'] : null,
            'oldest_processing_at' => is_array($queue) && is_string($queue['oldest_processing_at'] ?? null) ? $queue['oldest_processing_at'] : null,
            'subscriptions' => is_array($subscriptions) ? $subscriptions : [],
            'purged_payloads' => $this->scalarCount('SELECT COUNT(*) FROM webhook_events WHERE payload_purged_at IS NOT NULL'),
        ];
    }

    public function reportCsv(array $report, bool $includeOwner = false): string
    {
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) {
            throw new RuntimeException('The report could not be generated.');
        }
        $write = function (array $values) use ($stream): void {
            fputcsv($stream, array_map([$this, 'safeCsvCell'], $values), ',', '"', '\\');
        };
        $write(['record_type', 'date_utc', 'owner', 'category', 'status', 'count']);
        foreach (($report['daily_messages'] ?? []) as $row) {
            $write([
                'message',
                (string) ($row['day'] ?? ''),
                $includeOwner ? (string) ($row['username'] ?? '') : '',
                (string) ($row['direction'] ?? '') . '/' . (string) ($row['type'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($row['total'] ?? 0),
            ]);
        }
        foreach (($report['deliveries'] ?? []) as $workType => $rows) {
            foreach ($rows as $row) {
                $write([
                    'delivery',
                    '',
                    '',
                    (string) $workType,
                    (string) ($row['status'] ?? ''),
                    (string) ($row['total'] ?? 0),
                ]);
            }
        }
        foreach (($report['usage'] ?? []) as $metric => $count) {
            $write(['usage', '', '', (string) $metric, '', (string) $count]);
        }
        if ($includeOwner) {
            foreach (($report['owners'] ?? []) as $owner) {
                foreach (['conversations', 'messages_30d', 'active_campaigns', 'queued_emails'] as $metric) {
                    $write([
                        'tenant_usage',
                        '',
                        (string) ($owner['username'] ?? ''),
                        $metric,
                        (string) ($owner['account_status'] ?? ''),
                        (string) ($owner[$metric] ?? 0),
                    ]);
                }
            }
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if (!is_string($content)) {
            throw new RuntimeException('The report could not be generated.');
        }
        return $content;
    }

    public function normalizeDays(int $days): int
    {
        return in_array($days, self::REPORT_DAYS, true) ? $days : 30;
    }

    /** @return array{0:string,1:string} */
    private function range(int $days): array
    {
        $days = $this->normalizeDays($days);
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $start = $today->modify('-' . ($days - 1) . ' days');
        $end = $today->modify('+1 day');
        return [$start->format('Y-m-d\TH:i:s\Z'), $end->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return list<array<string,mixed>> */
    private function ownerUsageSummary(int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $statement = $this->pdo->prepare(
            'SELECT u.id AS owner_id, u.username, u.status AS account_status,
                    (SELECT COUNT(*) FROM sessions_cache s WHERE s.owner_user_id = u.id AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL) AS conversations,
                    (SELECT COUNT(*) FROM messages m WHERE m.owner_user_id = u.id AND m.occurred_at >= :since AND m.deleted_at IS NULL) AS messages_30d,
                    (SELECT COUNT(*) FROM campaigns c WHERE c.owner_user_id = u.id AND c.status IN (\'queued\', \'running\', \'paused\')) AS active_campaigns,
                    (SELECT COUNT(*) FROM smtp_notifications n WHERE n.owner_user_id = u.id AND n.status = \'queued\') AS queued_emails
             FROM users u ORDER BY u.status, u.username COLLATE NOCASE LIMIT :limit'
        );
        $statement->bindValue(':since', gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400), PDO::PARAM_STR);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $this->normalizeRows($statement->fetchAll(PDO::FETCH_ASSOC), ['owner_id', 'conversations', 'messages_30d', 'active_campaigns', 'queued_emails']);
    }

    /** @return list<array<string,mixed>> */
    private function ownerStatusCounts(string $sql, int $ownerId, string $start, string $end): array
    {
        $query = $this->pdo->prepare($sql);
        $query->execute([':owner_id' => $ownerId, ':start_at' => $start, ':end_at' => $end]);
        return $this->normalizeRows($query->fetchAll(PDO::FETCH_ASSOC), ['total']);
    }

    private function periodCount(string $sql, int $ownerId, string $start, string $end): int
    {
        $query = $this->pdo->prepare($sql);
        $query->execute([':owner_id' => $ownerId, ':start_at' => $start, ':end_at' => $end]);
        return (int) $query->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    private function globalStatusCounts(string $sql, string $start, string $end): array
    {
        $query = $this->pdo->prepare($sql);
        $query->execute([':start_at' => $start, ':end_at' => $end]);
        return $this->normalizeRows($query->fetchAll(PDO::FETCH_ASSOC), ['total']);
    }

    private function globalPeriodCount(string $sql, string $start, string $end): int
    {
        $query = $this->pdo->prepare($sql);
        $query->execute([':start_at' => $start, ':end_at' => $end]);
        return (int) $query->fetchColumn();
    }

    private function scalarCount(string $sql, array $parameters = []): int
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return (int) $query->fetchColumn();
    }

    /** @param list<array<string,mixed>> $rows @param list<string> $integerFields @return list<array<string,mixed>> */
    private function normalizeRows(array $rows, array $integerFields): array
    {
        foreach ($rows as &$row) {
            foreach ($integerFields as $field) {
                if (array_key_exists($field, $row)) {
                    $row[$field] = (int) $row[$field];
                }
            }
        }
        unset($row);
        return $rows;
    }

    private function safeCsvCell(string $value): string
    {
        if (preg_match('/^[\\x00-\\x20]*[=+\\-@]/u', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }
}
