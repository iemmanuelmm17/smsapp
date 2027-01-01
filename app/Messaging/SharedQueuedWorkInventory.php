<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/**
 * Read-only aggregate of legacy queued work against current prepared assignment
 * data. This is not authorization, cancellation, or a shared delivery queue.
 */
final class SharedQueuedWorkInventory
{
    public function __construct(private readonly PDO $pdo) {}

    /** Caller supplies one consistent read transaction. @return array<string,int> */
    public function inspect(): array
    {
        $result = [];
        // These statuses describe stored rows, not proof an operation is due,
        // actually in flight, retryable, deliverable, or safe to cancel.
        $sources = [
            'scheduled_queued' => "SELECT owner_user_id,sms_number FROM scheduled_messages WHERE status='queued'",
            'scheduled_claimed' => "SELECT owner_user_id,sms_number FROM scheduled_messages WHERE status='claimed'",
            'campaign_queued_recipients' => "SELECT c.owner_user_id,c.sms_number FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id
                WHERE r.status='queued' AND c.status IN ('queued','running','paused')",
            'campaign_sending_recipients' => "SELECT c.owner_user_id,c.sms_number FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id
                WHERE r.status='sending' AND c.status IN ('queued','running','paused')",
            'other_campaign_queued_recipients' => "SELECT c.owner_user_id,c.sms_number FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id
                WHERE r.status='queued' AND c.status NOT IN ('queued','running','paused')",
            'other_campaign_sending_recipients' => "SELECT c.owner_user_id,c.sms_number FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id
                WHERE r.status='sending' AND c.status NOT IN ('queued','running','paused')",
        ];
        foreach ($sources as $name => $source) {
            // Existence checks keep a work row from being multiplied by joins.
            // Exact string matching mirrors the current outbound sender lookup;
            // it is intentionally not phone-number normalization.
            $sql = "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN EXISTS (
                    SELECT 1 FROM user_numbers un JOIN sms_numbers n ON n.id=un.sms_number_id
                    WHERE un.user_id=w.owner_user_id AND n.ns_number=w.sms_number
                ) THEN 1 ELSE 0 END),0) AS assigned,
                COALESCE(SUM(CASE WHEN EXISTS (
                    SELECT 1 FROM user_numbers un JOIN sms_numbers n ON n.id=un.sms_number_id
                    JOIN provider_identities i ON i.ns_user=n.owner_ns_user AND i.ns_domain=n.ns_domain
                    JOIN provider_identity_memberships m ON m.identity_id=i.id AND m.user_id=un.user_id
                    JOIN users u ON u.id=un.user_id
                    WHERE un.user_id=w.owner_user_id AND n.ns_number=w.sms_number AND n.active=1 AND u.status='active'
                ) THEN 1 ELSE 0 END),0) AS prepared_active
                FROM (" . $source . ") w";
            $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
            $result[$name . '_total'] = (int) $row['total'];
            $result[$name . '_exact_assignment'] = (int) $row['assigned'];
            $result[$name . '_no_exact_assignment'] = (int) $row['total'] - (int) $row['assigned'];
            $result[$name . '_prepared_active_match'] = (int) $row['prepared_active'];
            $result[$name . '_no_prepared_active_match'] = (int) $row['total'] - (int) $row['prepared_active'];
        }
        // Orphans must not disappear behind the campaign inner join. These
        // integrity indicators describe only the selected work statuses and
        // are not a substitute for a full foreign_key_check.
        $integrityQueries = [
            'orphan_queued_campaign_recipients' => "SELECT COUNT(*) FROM campaign_recipients r LEFT JOIN campaigns c ON c.id=r.campaign_id WHERE r.status='queued' AND c.id IS NULL",
            'orphan_sending_campaign_recipients' => "SELECT COUNT(*) FROM campaign_recipients r LEFT JOIN campaigns c ON c.id=r.campaign_id WHERE r.status='sending' AND c.id IS NULL",
            'queued_scheduled_missing_owner' => "SELECT COUNT(*) FROM scheduled_messages s LEFT JOIN users u ON u.id=s.owner_user_id WHERE s.status='queued' AND u.id IS NULL",
            'claimed_scheduled_missing_owner' => "SELECT COUNT(*) FROM scheduled_messages s LEFT JOIN users u ON u.id=s.owner_user_id WHERE s.status='claimed' AND u.id IS NULL",
            'queued_campaign_recipients_missing_owner' => "SELECT COUNT(*) FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id LEFT JOIN users u ON u.id=c.owner_user_id WHERE r.status='queued' AND u.id IS NULL",
            'sending_campaign_recipients_missing_owner' => "SELECT COUNT(*) FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id LEFT JOIN users u ON u.id=c.owner_user_id WHERE r.status='sending' AND u.id IS NULL",
        ];
        foreach ($integrityQueries as $name => $sql) $result[$name] = (int) $this->pdo->query($sql)->fetchColumn();
        return $result;
    }
}
