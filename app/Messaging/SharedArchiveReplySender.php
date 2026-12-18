<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use Throwable;

/**
 * Fixture-only sender identity lookup for an archived conversation. This is
 * not permission to send: consent, recipient, queue and delivery checks are
 * still required. No live route or worker uses this resolver.
 */
final class SharedArchiveReplySender
{
    private readonly SharedArchiveReader $access;

    public function __construct(private readonly PDO $pdo)
    {
        $this->access = new SharedArchiveReader($pdo);
    }

    /** @return array{id:int,identity_id:int,ns_number:string,ns_domain:string,owner_ns_user:string,label:string}|null */
    public function resolve(int $actorId, int $conversationId, int $numberId): ?array
    {
        if ($actorId < 1 || $conversationId < 1 || $numberId < 1) {
            return null;
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $grant = $this->access->resolveAccess($actorId, $conversationId);
            $result = null;
            if ($grant !== null && $grant['sms_number_id'] === $numberId) {
                $query = $this->pdo->prepare(
                    'SELECT n.id, i.id AS identity_id, n.ns_number, n.ns_domain, n.owner_ns_user, n.label
                     FROM sms_numbers n JOIN provider_identities i
                       ON i.ns_user = n.owner_ns_user AND i.ns_domain = n.ns_domain
                     WHERE n.id = :number AND i.id = :identity AND n.active = 1 LIMIT 1'
                );
                $query->execute([':number' => $numberId, ':identity' => $grant['identity_id']]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $result = [
                        'id' => (int) $row['id'],
                        'identity_id' => (int) $row['identity_id'],
                        'ns_number' => (string) $row['ns_number'],
                        'ns_domain' => (string) $row['ns_domain'],
                        'owner_ns_user' => (string) $row['owner_ns_user'],
                        'label' => (string) $row['label'],
                    ];
                }
            }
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
}
