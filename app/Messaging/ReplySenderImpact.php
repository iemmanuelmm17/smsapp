<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/** Read-only, aggregate comparison of queued sender strings and current legacy session numbers. */
final class ReplySenderImpact
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Caller provides a consistent read transaction. Current session data may
     * have changed since a job was created, so this is not historical proof.
     * @return array<string,int>
     */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'jobs_total', 'jobs_without_session', 'jobs_with_session',
            'session_jobs_missing_session', 'session_jobs_invalid_number', 'session_jobs_matching_number', 'session_jobs_different_number',
            'active_session_jobs', 'active_missing_session', 'active_invalid_number', 'active_matching_number', 'active_different_number',
            'active_automatic_or_compliance_jobs',
        ], 0);
        $query = $this->pdo->query(
            "SELECT j.status,j.sms_number,j.session_id,j.source_message_id,j.auto_reply_rule_id,j.compliance_kind,
                    s.id AS session_row_id,s.smsani
             FROM scheduled_messages j LEFT JOIN sessions_cache s ON s.owner_user_id=j.owner_user_id AND s.session_id=j.session_id
             ORDER BY j.id"
        );
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $result['jobs_total']++;
            if ($row['session_id'] === null || $row['session_id'] === '') {
                $result['jobs_without_session']++;
                continue;
            }
            $result['jobs_with_session']++;
            $active = in_array($row['status'], ['queued','claimed'], true);
            if ($active) {
                $result['active_session_jobs']++;
                if ($row['source_message_id'] !== null || $row['auto_reply_rule_id'] !== null || $row['compliance_kind'] !== null) {
                    $result['active_automatic_or_compliance_jobs']++;
                }
            }
            if ($row['session_row_id'] === null) $category = 'missing_session';
            else {
                $sender = $this->numberKey((string) $row['sms_number']);
                $session = $this->numberKey((string) $row['smsani']);
                $category = $sender === null || $session === null ? 'invalid_number' : ($sender === $session ? 'matching_number' : 'different_number');
            }
            $result['session_jobs_' . $category]++;
            if ($active) $result['active_' . $category]++;
        }
        return $result;
    }

    private function numberKey(string $number): ?string
    {
        try { $number = PhoneNumber::normalize($number); } catch (HttpException) { return null; }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
