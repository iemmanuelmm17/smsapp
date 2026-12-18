<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;

/**
 * Read-only database comparison, not a migration, authorization check or
 * cutover decision. It intentionally never reads message text into its output.
 */
final class SharedHistoryComparison
{
    private const SESSION_FIELDS = ['ns_domain','remote','smsani','last_timestamp','start_timestamp','last_mesg','last_sender','last_status','muted','last_email','rx_hostname','term_queue','queue_status','queue_session_id','agent_start_timestamp','last_mesg_type','last_mesg_media_type','last_mesg_media_size','session_type','session_name','participants','last_update_sec','last_agent_pickup_sec','local_deleted_at','remote_deleted_at','local_read_status','synced_at','created_at','updated_at'];
    private const MESSAGE_FIELDS = ['ns_message_id','direction','type','status_raw','status','text','from_num','to_num','provider_error_code','provider_error_message','media_type','media_size','occurred_at','deleted_at','source','status_updated_at','created_at','updated_at'];
    private const NOTICE_FIELDS = ['status','attempts','retry_count','next_attempt_at','claimed_at','claim_token','sent_at','last_error_code','created_at','updated_at'];
    private const MEDIA_FIELDS = ['original_name','mime_type','extension','original_size','compressed_size','width','height','sha256','created_at','expires_at'];

    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,int> Aggregate database counts; no paths or messages. */
    public function inspect(): array
    {
        $versions = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        if (count($versions) !== 22 || end($versions) !== '022_shared_dependency_archives.sql') throw new RuntimeException('Unsupported schema.');
        $compare = static fn (array $fields, string $a, string $b): string => implode(' OR ', array_map(static fn (string $field): string => "$a.$field IS NOT $b.$field", $fields));
        $sessionDiff = $compare(self::SESSION_FIELDS, 's', 'c');
        $messageDiff = $compare(self::MESSAGE_FIELDS, 'm', 'sm');
        $noticeDiff = $compare(self::NOTICE_FIELDS, 'n', 'a');
        $mediaDiff = $compare(self::MEDIA_FIELDS, 'm', 'a');
        $sourceLinks = "SELECT a.message_id AS message_id,a.id AS media_id,'direct' AS kind,NULL AS linked_at FROM media a WHERE a.message_id IS NOT NULL
            UNION ALL SELECT mm.message_id,mm.media_id,'linked',mm.created_at FROM message_media mm";
        $queries = [
            'source_sessions' => 'SELECT COUNT(*) FROM sessions_cache',
            'shared_sessions' => 'SELECT COUNT(*) FROM shared_conversations',
            'missing_sessions' => 'SELECT COUNT(*) FROM sessions_cache s LEFT JOIN shared_conversations c ON c.legacy_session_row_id=s.id WHERE c.id IS NULL',
            'extra_sessions' => 'SELECT COUNT(*) FROM shared_conversations c LEFT JOIN sessions_cache s ON s.id=c.legacy_session_row_id WHERE s.id IS NULL',
            'changed_sessions' => "SELECT COUNT(*) FROM sessions_cache s JOIN shared_conversations c ON c.legacy_session_row_id=s.id LEFT JOIN session_folder sf ON sf.owner_user_id=s.owner_user_id AND sf.session_id=s.session_id LEFT JOIN folders f ON f.id=sf.folder_id AND f.owner_user_id=sf.owner_user_id WHERE c.provider_session_id IS NOT s.session_id OR c.folder_key IS NOT f.folder_key OR $sessionDiff",
            'unsupported_folders' => "SELECT COUNT(*) FROM session_folder sf LEFT JOIN folders f ON f.id=sf.folder_id AND f.owner_user_id=sf.owner_user_id WHERE f.id IS NULL OR f.is_system<>1 OR f.folder_key NOT IN ('inbox','spam','deleted')",
            'source_messages' => 'SELECT COUNT(*) FROM messages',
            'shared_messages' => 'SELECT COUNT(*) FROM shared_messages',
            'missing_messages' => 'SELECT COUNT(*) FROM messages m LEFT JOIN shared_messages sm ON sm.legacy_message_id=m.id WHERE sm.id IS NULL',
            'extra_messages' => 'SELECT COUNT(*) FROM shared_messages sm LEFT JOIN messages m ON m.id=sm.legacy_message_id WHERE m.id IS NULL',
            'changed_messages' => "SELECT COUNT(*) FROM messages m JOIN shared_messages sm ON sm.legacy_message_id=m.id LEFT JOIN shared_conversations c ON c.id=sm.conversation_id LEFT JOIN sessions_cache s ON s.owner_user_id=m.owner_user_id AND s.session_id=m.session_id WHERE s.id IS NULL OR c.id IS NULL OR c.legacy_session_row_id IS NOT s.id OR $messageDiff",
            'source_notifications' => 'SELECT COUNT(*) FROM smtp_notifications',
            'archived_notifications' => 'SELECT COUNT(*) FROM shared_notification_archive',
            'missing_notifications' => 'SELECT COUNT(*) FROM smtp_notifications n LEFT JOIN shared_notification_archive a ON a.legacy_notification_id=n.id WHERE a.id IS NULL',
            'extra_notifications' => 'SELECT COUNT(*) FROM shared_notification_archive a LEFT JOIN smtp_notifications n ON n.id=a.legacy_notification_id WHERE n.id IS NULL',
            'changed_notifications' => "SELECT COUNT(*) FROM smtp_notifications n JOIN shared_notification_archive a ON a.legacy_notification_id=n.id LEFT JOIN shared_messages sm ON sm.id=a.shared_message_id WHERE sm.id IS NULL OR sm.legacy_message_id IS NOT n.message_id OR a.recipient_user_id IS NOT n.owner_user_id OR $noticeDiff",
            'referenced_media' => "SELECT COUNT(*) FROM media m WHERE EXISTS (SELECT 1 FROM ($sourceLinks) l WHERE l.media_id=m.id)",
            'archived_media' => 'SELECT COUNT(*) FROM shared_media_archive',
            'missing_media' => "SELECT COUNT(*) FROM media m WHERE EXISTS (SELECT 1 FROM ($sourceLinks) l WHERE l.media_id=m.id) AND NOT EXISTS (SELECT 1 FROM shared_media_archive a WHERE a.legacy_media_id=m.id)",
            'extra_media' => "SELECT COUNT(*) FROM shared_media_archive a WHERE NOT EXISTS (SELECT 1 FROM media m JOIN ($sourceLinks) l ON l.media_id=m.id WHERE m.id=a.legacy_media_id)",
            'changed_media' => "SELECT COUNT(*) FROM media m JOIN shared_media_archive a ON a.legacy_media_id=m.id WHERE $mediaDiff",
            'source_media_links' => "SELECT COUNT(*) FROM ($sourceLinks)",
            'archived_media_links' => 'SELECT COUNT(*) FROM shared_media_archive_links',
            'missing_media_links' => "SELECT COUNT(*) FROM ($sourceLinks) l LEFT JOIN shared_messages sm ON sm.legacy_message_id=l.message_id LEFT JOIN shared_media_archive a ON a.legacy_media_id=l.media_id LEFT JOIN shared_media_archive_links al ON al.shared_message_id=sm.id AND al.shared_media_id=a.id AND al.link_kind=l.kind WHERE al.shared_message_id IS NULL",
            'changed_media_links' => "SELECT COUNT(*) FROM ($sourceLinks) l JOIN shared_messages sm ON sm.legacy_message_id=l.message_id JOIN shared_media_archive a ON a.legacy_media_id=l.media_id JOIN shared_media_archive_links al ON al.shared_message_id=sm.id AND al.shared_media_id=a.id AND al.link_kind=l.kind WHERE al.linked_at IS NOT l.linked_at",
            'extra_media_links' => "SELECT COUNT(*) FROM shared_media_archive_links al JOIN shared_messages sm ON sm.id=al.shared_message_id JOIN shared_media_archive a ON a.id=al.shared_media_id WHERE NOT EXISTS (SELECT 1 FROM ($sourceLinks) l WHERE l.message_id=sm.legacy_message_id AND l.media_id=a.legacy_media_id AND l.kind=al.link_kind)",
            'media_owner_mismatches' => "SELECT (SELECT COUNT(*) FROM media a LEFT JOIN messages m ON m.id=a.message_id WHERE a.message_id IS NOT NULL AND (m.id IS NULL OR m.owner_user_id<>a.owner_user_id)) + (SELECT COUNT(*) FROM message_media mm LEFT JOIN media a ON a.id=mm.media_id LEFT JOIN messages m ON m.id=mm.message_id WHERE a.id IS NULL OR m.id IS NULL OR a.owner_user_id<>mm.owner_user_id OR m.owner_user_id<>mm.owner_user_id)",
            'source_media_import_attempts' => 'SELECT COUNT(*) FROM message_media_import_attempts',
            'archived_media_import_attempts' => 'SELECT COUNT(*) FROM shared_media_import_archive',
            'missing_media_import_attempts' => 'SELECT COUNT(*) FROM message_media_import_attempts i LEFT JOIN shared_media_import_archive a ON a.legacy_message_id=i.message_id WHERE a.shared_message_id IS NULL',
            'extra_media_import_attempts' => 'SELECT COUNT(*) FROM shared_media_import_archive a LEFT JOIN message_media_import_attempts i ON i.message_id=a.legacy_message_id WHERE i.message_id IS NULL',
            'changed_media_import_attempts' => 'SELECT COUNT(*) FROM message_media_import_attempts i JOIN shared_media_import_archive a ON a.legacy_message_id=i.message_id LEFT JOIN shared_messages m ON m.id=a.shared_message_id WHERE m.id IS NULL OR m.legacy_message_id IS NOT i.message_id OR a.legacy_owner_user_id IS NOT i.owner_user_id OR a.attempted_at IS NOT i.attempted_at OR a.result IS NOT i.result',
            'source_automation_events' => 'SELECT COUNT(*) FROM auto_reply_events',
            'archived_automation_events' => 'SELECT COUNT(*) FROM shared_automation_archive',
            'missing_automation_events' => 'SELECT COUNT(*) FROM auto_reply_events e LEFT JOIN shared_automation_archive a ON a.legacy_event_id=e.id WHERE a.id IS NULL',
            'extra_automation_events' => 'SELECT COUNT(*) FROM shared_automation_archive a LEFT JOIN auto_reply_events e ON e.id=a.legacy_event_id WHERE e.id IS NULL',
            'changed_automation_events' => 'SELECT COUNT(*) FROM auto_reply_events e JOIN shared_automation_archive a ON a.legacy_event_id=e.id LEFT JOIN shared_messages m ON m.id=a.shared_message_id WHERE m.id IS NULL OR m.legacy_message_id IS NOT e.message_id OR a.legacy_owner_user_id IS NOT e.owner_user_id OR a.sms_number IS NOT e.sms_number OR a.remote_number IS NOT e.remote_number OR a.event_kind IS NOT e.event_kind OR a.legacy_auto_reply_id IS NOT e.auto_reply_id OR a.legacy_scheduled_message_id IS NOT e.scheduled_message_id OR a.status IS NOT e.status OR a.detail_code IS NOT e.detail_code OR a.created_at IS NOT e.created_at OR a.updated_at IS NOT e.updated_at',
            'automation_scheduled_dependencies' => 'SELECT COUNT(*) FROM auto_reply_events WHERE scheduled_message_id IS NOT NULL',
            'campaign_message_references' => 'SELECT COUNT(*) FROM campaign_recipients WHERE message_id IS NOT NULL',
            'scheduled_history_references' => 'SELECT COUNT(*) FROM scheduled_messages WHERE session_id IS NOT NULL OR message_id IS NOT NULL OR source_message_id IS NOT NULL',
        ];
        $result = [];
        foreach ($queries as $name => $sql) $result[$name] = (int) $this->pdo->query($sql)->fetchColumn();
        $result['unresolved_or_mismatched_identity'] = 0;
        $sessions = $this->pdo->query('SELECT s.owner_user_id,s.session_id,c.identity_id,c.sms_number_id FROM sessions_cache s JOIN shared_conversations c ON c.legacy_session_row_id=s.id ORDER BY s.id');
        $resolver = new CanonicalHistoryResolver($this->pdo);
        while ($row = $sessions->fetch(PDO::FETCH_ASSOC)) {
            $resolved = $resolver->resolve((int) $row['identity_id'], (string) $row['session_id']);
            if ($resolved['status'] !== 'resolved' || $resolved['owner_user_id'] !== (int) $row['owner_user_id'] || $resolved['sms_number_id'] !== (int) $row['sms_number_id']) $result['unresolved_or_mismatched_identity']++;
        }
        return $result;
    }
}
