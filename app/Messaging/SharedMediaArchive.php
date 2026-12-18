<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Non-routed fixture-tested experiment, not an authorization or cutover path.
 * Files are staged before the DB commit; failure may leave inert staged files.
 * Do not use on production data until full filesystem/DB recovery, permissions,
 * retention and coordinated sync have been designed and validated.
 */
final class SharedMediaArchive
{
    private const MEDIA_FIELDS = ['original_name','mime_type','extension','original_size','compressed_size','width','height','sha256','created_at','expires_at'];

    public function __construct(private readonly PDO $pdo, private readonly SharedMediaStager $stager) {}

    /** @return array{media_id:int,links:int,existing:bool} */
    public function archive(int $legacyMessageId, int $legacyMediaId, int $sharedMessageId): array
    {
        if ($legacyMessageId < 1 || $legacyMediaId < 1 || $sharedMessageId < 1 || $this->pdo->inTransaction()
            || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Archive requires valid IDs, its own transaction and enabled foreign keys.');
        }
        $this->pdo->beginTransaction();
        try {
            $before = $this->snapshot($legacyMessageId, $legacyMediaId, $sharedMessageId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        // A failed or interrupted later commit intentionally leaves inert files;
        // retry verifies them. No unrelated or original files are removed.
        $this->stager->stage($before['media']);
        $this->pdo->beginTransaction();
        try {
            $current = $this->snapshot($legacyMessageId, $legacyMediaId, $sharedMessageId);
            if ($current !== $before) throw new RuntimeException('Media or conversation changed while staging.');
            $result = $this->persist($current, $legacyMediaId, $sharedMessageId);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Internal fixture-only integration. The caller owns the transaction and MUST
     * roll it back on any exception; staged files remain inert after rollback.
     * @return array{media_id:int,links:int,existing:bool}
     */
    public function archiveInTransaction(int $legacyMessageId, int $legacyMediaId, int $sharedMessageId): array
    {
        if ($legacyMessageId < 1 || $legacyMediaId < 1 || $sharedMessageId < 1 || !$this->pdo->inTransaction()
            || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Archive requires valid IDs and an active foreign-key transaction.');
        }
        $before = $this->snapshot($legacyMessageId, $legacyMediaId, $sharedMessageId);
        $this->stager->stage($before['media']);
        $current = $this->snapshot($legacyMessageId, $legacyMediaId, $sharedMessageId);
        if ($current !== $before) throw new RuntimeException('Media or conversation changed while staging.');
        return $this->persist($current, $legacyMediaId, $sharedMessageId);
    }

    /** @param array{media:array<string,mixed>,links:array<string,?string>} $current
     * @return array{media_id:int,links:int,existing:bool}
     */
    private function persist(array $current, int $legacyMediaId, int $sharedMessageId): array
    {
        $media = $current['media'];
        $values = ['legacy_media_id'=>$legacyMediaId];
        foreach (self::MEDIA_FIELDS as $field) $values[$field] = $media[$field];
        $find = $this->pdo->prepare('SELECT * FROM shared_media_archive WHERE legacy_media_id=:id');
        $find->execute([':id'=>$legacyMediaId]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        $existing = is_array($row);
        if ($existing) {
            $this->assertSame($values, $row);
            $archiveId = (int) $row['id'];
        } else {
            $columns = array_keys($values);
            $this->pdo->prepare('INSERT INTO shared_media_archive (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')')->execute(array_values($values));
            $archiveId = (int) $this->pdo->lastInsertId();
        }
        $findLink = $this->pdo->prepare('SELECT linked_at FROM shared_media_archive_links WHERE shared_media_id=:media AND shared_message_id=:message AND link_kind=:kind');
        $insertLink = $this->pdo->prepare('INSERT INTO shared_media_archive_links (shared_media_id,shared_message_id,link_kind,linked_at) VALUES (:media,:message,:kind,:at)');
        foreach ($current['links'] as $kind => $linkedAt) {
            $parameters = [':media'=>$archiveId, ':message'=>$sharedMessageId, ':kind'=>$kind];
            $findLink->execute($parameters);
            $existingLink = $findLink->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingLink)) {
                if ($existingLink['linked_at'] !== $linkedAt) throw new RuntimeException('Archived media link changed.');
            } else {
                $insertLink->execute($parameters + [':at'=>$linkedAt]);
            }
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_media_archive_links WHERE shared_media_id=:media AND shared_message_id=:message');
        $count->execute([':media'=>$archiveId, ':message'=>$sharedMessageId]);
        if ((int) $count->fetchColumn() !== count($current['links'])) throw new RuntimeException('Unexpected archived media links.');
        return ['media_id'=>$archiveId, 'links'=>count($current['links']), 'existing'=>$existing];
    }

    /** @return array{media:array<string,mixed>,links:array<string,?string>} */
    private function snapshot(int $legacyMessageId, int $legacyMediaId, int $sharedMessageId): array
    {
        $versions = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        if (count($versions) !== 22 || end($versions) !== '022_shared_dependency_archives.sql') throw new RuntimeException('Unsupported migration version.');
        $query = $this->pdo->prepare('SELECT m.owner_user_id,m.session_id,m.ns_message_id,s.id AS legacy_session_id,
                c.identity_id,c.sms_number_id,c.legacy_session_row_id,c.provider_session_id,sm.legacy_message_id,sm.ns_message_id AS shared_provider_id
            FROM messages m JOIN sessions_cache s ON s.owner_user_id=m.owner_user_id AND s.session_id=m.session_id
            JOIN shared_messages sm ON sm.id=:shared_message JOIN shared_conversations c ON c.id=sm.conversation_id
            WHERE m.id=:legacy_message');
        $query->execute([':shared_message'=>$sharedMessageId, ':legacy_message'=>$legacyMessageId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['legacy_message_id'] !== $legacyMessageId
            || (int) $row['legacy_session_row_id'] !== (int) $row['legacy_session_id']
            || $row['ns_message_id'] !== $row['shared_provider_id'] || $row['session_id'] !== $row['provider_session_id']) {
            throw new RuntimeException('Message mapping does not match.');
        }
        $resolved = (new CanonicalHistoryResolver($this->pdo))->resolve((int) $row['identity_id'], (string) $row['session_id']);
        if ($resolved['status'] !== 'resolved' || $resolved['owner_user_id'] !== (int) $row['owner_user_id'] || $resolved['sms_number_id'] !== (int) $row['sms_number_id']) {
            throw new RuntimeException('Conversation ownership is ambiguous.');
        }
        $query = $this->pdo->prepare('SELECT * FROM media WHERE id=:id AND owner_user_id=:owner');
        $query->execute([':id'=>$legacyMediaId, ':owner'=>$row['owner_user_id']]);
        $media = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($media)) throw new RuntimeException('Media owner mismatch.');
        $links = [];
        if ($media['message_id'] !== null && (int) $media['message_id'] === $legacyMessageId) $links['direct'] = null;
        $query = $this->pdo->prepare('SELECT created_at FROM message_media WHERE owner_user_id=:owner AND message_id=:message AND media_id=:media');
        $query->execute([':owner'=>$row['owner_user_id'], ':message'=>$legacyMessageId, ':media'=>$legacyMediaId]);
        $linked = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($linked)) $links['linked'] = (string) $linked['created_at'];
        if ($links === []) throw new RuntimeException('Media is not attached to that message.');
        return ['media'=>$media, 'links'=>$links];
    }

    /** @param array<string,mixed> $expected @param array<string,mixed> $actual */
    private function assertSame(array $expected, array $actual): void
    {
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $actual) || ($value === null ? $actual[$field] !== null : ($actual[$field] === null || (string) $value !== (string) $actual[$field]))) {
                throw new RuntimeException('Archived media metadata changed.');
            }
        }
    }
}
