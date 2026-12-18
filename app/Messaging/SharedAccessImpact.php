<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/**
 * Aggregate impact of applying the dormant legacy shared-conversation check to
 * each visible conversation's current owner. This is not live authorization.
 */
final class SharedAccessImpact
{
    private readonly SharedConversationAccess $access;

    public function __construct(private readonly PDO $pdo)
    {
        $this->access = new SharedConversationAccess($pdo);
    }

    /**
     * Caller must use a consistent read transaction. Counts rows, not distinct
     * provider conversations. No identifiers, messages or phone numbers returned.
     * @return array<string,int>
     */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'visible_sessions','visible_messages','active_owner_sessions','inactive_or_missing_owner_sessions',
            'prototype_allowed_sessions','prototype_allowed_messages','prototype_blocked_sessions','prototype_blocked_messages',
            'prototype_blocked_active_owner_sessions','prototype_blocked_inactive_or_missing_owner_sessions',
        ], 0);
        $sessions = $this->pdo->query(
            "SELECT s.owner_user_id,s.session_id,u.status,
                    (SELECT COUNT(*) FROM messages m WHERE m.owner_user_id=s.owner_user_id
                        AND m.session_id=s.session_id AND m.deleted_at IS NULL) AS message_count
             FROM sessions_cache s LEFT JOIN users u ON u.id=s.owner_user_id
             WHERE s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL ORDER BY s.id"
        );
        while ($session = $sessions->fetch(PDO::FETCH_ASSOC)) {
            $messages = (int) $session['message_count'];
            $active = $session['status'] === 'active';
            $result['visible_sessions']++;
            $result['visible_messages'] += $messages;
            $result[$active ? 'active_owner_sessions' : 'inactive_or_missing_owner_sessions']++;
            $grant = $this->access->resolve((int) $session['owner_user_id'], (int) $session['owner_user_id'], (string) $session['session_id']);
            if ($grant !== null) {
                $result['prototype_allowed_sessions']++;
                $result['prototype_allowed_messages'] += $messages;
            } else {
                $result['prototype_blocked_sessions']++;
                $result['prototype_blocked_messages'] += $messages;
                $result[$active ? 'prototype_blocked_active_owner_sessions' : 'prototype_blocked_inactive_or_missing_owner_sessions']++;
            }
        }
        return $result;
    }
}
